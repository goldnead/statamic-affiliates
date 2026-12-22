<?php

/*
 * The partner moments as triggers of the real webhook manager, booted with its
 * own migrations and dispatch pipeline. The install without it is proved in a
 * separate process (tests/Unit/BootWithoutWebhookManagerTest.php).
 */

use Goldnead\Affiliates\Affiliates;
use Goldnead\Affiliates\Events\CommissionEarned;
use Goldnead\Affiliates\Events\CommissionReversed;
use Goldnead\Affiliates\Events\PartnerApproved;
use Goldnead\Affiliates\Integrations\WebhookManager\AffiliatesTrigger;
use Goldnead\Affiliates\Integrations\WebhookManager\WebhookManagerBridge;
use Goldnead\Affiliates\Models\Commission;
use Goldnead\Affiliates\Models\Referral;
use Goldnead\Affiliates\Tests\WebhookManagerTestCase;
use Goldnead\StatamicPayments\Events\PaymentRefunded;
use Goldnead\StatamicPayments\Events\RefundReversed;
use Goldnead\StatamicPayments\Support\Refunds;
use Goldnead\WebhookManager\Domain\OutboundWebhook\Models\OutboundWebhook;
use Goldnead\WebhookManager\Events\TriggerDetected;
use Goldnead\WebhookManager\Facades\WebhookManager;
use Goldnead\WebhookManager\Jobs\ProcessOutboundDeliveryJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(WebhookManagerTestCase::class);

function wmDetected(string $handle): TriggerDetected
{
    $found = collect(Event::dispatched(TriggerDetected::class))
        ->map(fn ($call) => $call[0])
        ->first(fn (TriggerDetected $d) => $d->trigger->triggerHandle === $handle);

    expect($found)->not->toBeNull("No TriggerDetected for [{$handle}].");

    return $found;
}

function wmHook(string $trigger, string $handle = 'hook'): OutboundWebhook
{
    return OutboundWebhook::create([
        'uuid' => (string) Str::uuid(), 'name' => $handle, 'handle' => $handle, 'enabled' => true,
        'trigger_type' => $trigger, 'url' => 'https://example.test/hook', 'method' => 'POST',
        'payload_type' => 'raw_json', 'queue_enabled' => true,
    ]);
}

function wmReferredAndPaid($test): array
{
    $partner = $test->makePartner([
        'payout_method' => 'iban',
        'payout_details' => 'DE89370400440532013000',
        'invite_token' => 'einladung-geheim',
        'notes' => 'interne Notiz',
    ]);
    $payment = $test->makePayment();
    Referral::query()->create(['partner_id' => $partner->id, 'payment_id' => $payment->id, 'source' => 'link']);
    $test->pay($payment);

    return [$partner, $payment];
}

it('offers the four moments under the automations handles, labelled in the viewers language', function () {
    $registered = array_values(array_filter(
        array_keys(WebhookManager::triggers()->all()),
        fn (string $handle) => str_starts_with($handle, 'affiliates.'),
    ));
    sort($registered);

    expect($registered)->toBe([
        'affiliates.commission_earned', 'affiliates.commission_reversed',
        'affiliates.partner_applied', 'affiliates.partner_approved',
    ])->and(WebhookManager::triggers()->get('affiliates.commission_earned'))->toBeInstanceOf(AffiliatesTrigger::class);

    app()->setLocale('de');
    expect(WebhookManager::triggers()->options()['affiliates.commission_earned'])->toBe('Partner: Provision verdient');
    app()->setLocale('en');
    expect(WebhookManager::triggers()->options()['affiliates.commission_earned'])->toBe('Affiliates: commission earned');
});

it('tells a receiver about an earned commission without the payout details', function () {
    Event::fake([TriggerDetected::class]);

    [$partner, $payment] = wmReferredAndPaid($this);
    $commission = Commission::query()->sole();

    $detected = wmDetected('affiliates.commission_earned');
    $body = $detected->trigger->payload;

    expect($detected->trigger->sourceType)->toBe('affiliates')
        ->and($detected->trigger->sourceReference)->toBe((string) $commission->id)
        ->and(array_keys($body))->toBe(['event', 'event_id', 'occurred_at', 'brand', 'subject_type', 'subject_id', 'commission', 'partner'])
        ->and($body['occurred_at'])->toBe($commission->created_at->format(DATE_ATOM))
        ->and([$body['subject_type'], $body['subject_id']])->toBe(['commission', $commission->id])
        ->and($body['commission']['amount_cent'])->toBe(3000)
        ->and($body['commission']['base_cent'])->toBe(10000)
        ->and($body['commission']['currency'])->toBe('EUR')
        ->and($body['commission']['payment_id'])->toBe($payment->id)
        ->and(array_keys($body['partner']))->toBe(['id', 'name', 'email', 'code', 'status', 'commission_percent', 'website', 'created_at', 'approved_at'])
        ->and($body['partner']['email'])->toBe('clara@example.com');

    $json = json_encode($body);
    foreach (['DE89370400440532013000', 'iban', 'einladung-geheim', 'interne Notiz', 'payout'] as $secret) {
        expect($json)->not->toContain($secret);
    }
});

it('reaches an outbound hook when a commission is reversed', function () {
    Queue::fake();
    wmHook('affiliates.commission_reversed');

    [, $payment] = wmReferredAndPaid($this);
    $payment->forceFill(['refunded_cent' => 10000])->save();
    PaymentRefunded::dispatch($payment->fresh(), 10000, true);

    Queue::assertPushed(ProcessOutboundDeliveryJob::class);
    $delivery = DB::table('webhook_deliveries')->where('trigger_type', 'affiliates.commission_reversed')->first();

    expect($delivery)->not->toBeNull()
        ->and($delivery->subject_type)->toBe('commission')
        ->and((string) $delivery->request_body)->toContain('"reason":"refund"')
        ->not->toContain('DE89370400440532013000');
});

it('carries the application message when somebody applies', function () {
    Event::fake([TriggerDetected::class]);

    app(Affiliates::class)->apply($this->member('neu@example.com'), ['name' => 'Neu', 'message' => 'Ich leite drei Chöre.']);

    $body = wmDetected('affiliates.partner_applied')->trigger->payload;

    expect($body['subject_type'])->toBe('partner')
        ->and($body['partner']['email'])->toBe('neu@example.com')
        ->and($body['partner']['message'])->toBe('Ich leite drei Chöre.')
        ->and($body['partner']['status'])->toBe('pending');
});

it('delivers through the hook of the rows brand when no brand is current', function () {
    config(['brand-context.multi_brand' => true]);
    Queue::fake();

    $zweite = (int) DB::table('brands')->insertGetId([
        'handle' => 'zweite', 'name' => 'Zweite', 'is_default' => false,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $default = (int) DB::table('brands')->where('is_default', true)->value('id');

    app('brand-context')->runFor($default, fn () => wmHook('affiliates.partner_approved', 'default-hook'));
    app('brand-context')->runFor($zweite, fn () => wmHook('affiliates.partner_approved', 'zweite-hook'));
    app('brand-context')->forget();

    Event::listen(TriggerDetected::class, function (TriggerDetected $d) use (&$body) {
        $body = $d->trigger->payload;
    });

    $partner = $this->makePartner(['brand_id' => $zweite]);
    PartnerApproved::dispatch($partner);

    $hooks = DB::table('webhook_deliveries')
        ->join('webhook_outbounds', 'webhook_outbounds.id', '=', 'webhook_deliveries.outbound_webhook_id')
        ->pluck('webhook_outbounds.handle')->all();

    expect($body['brand'])->toBe(['id' => $zweite, 'handle' => 'zweite'])
        ->and($hooks)->toBe(['zweite-hook'])
        ->and(app('brand-context')->hasCurrent())->toBeFalse();
});

it('does not deliver a row naming a brand that cannot be set through the current brand', function () {
    config(['brand-context.multi_brand' => true]);
    Queue::fake();

    $default = (int) DB::table('brands')->where('is_default', true)->value('id');
    app('brand-context')->runFor($default, fn () => wmHook('affiliates.partner_approved', 'current-hook'));

    $heard = [];
    Event::listen(TriggerDetected::class, function (TriggerDetected $d) use (&$heard) {
        $heard[] = $d->trigger->triggerHandle;
    });

    $partner = $this->makePartner(['brand_id' => 99]);
    app('brand-context')->runFor($default, fn () => PartnerApproved::dispatch($partner));

    expect($heard)->toBe([])
        ->and(DB::table('webhook_deliveries')->count())->toBe(0);
});

it('hands a moment over after the commit and never after a rollback', function () {
    $heard = [];
    Event::listen(TriggerDetected::class, function (TriggerDetected $d) use (&$heard) {
        $heard[] = $d->trigger->triggerHandle;
    });

    $partner = $this->makePartner();

    try {
        DB::transaction(function () use ($partner) {
            PartnerApproved::dispatch($partner);

            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }

    expect($heard)->toBe([]);

    DB::transaction(function () use ($partner, &$heard) {
        PartnerApproved::dispatch($partner);

        expect($heard)->toBe([]);
    });

    expect($heard)->toBe(['affiliates.partner_approved']);
});

it('gives the same moment told twice the same event_id, and a further reversal a new one', function () {
    Event::fake([TriggerDetected::class]);

    [, $payment] = wmReferredAndPaid($this);
    $commission = Commission::query()->sole();
    CommissionEarned::dispatch($commission->fresh());

    $payment->forceFill(['refunded_cent' => 2500])->save();
    PaymentRefunded::dispatch($payment->fresh(), 2500, false);
    CommissionReversed::dispatch($commission->fresh());
    $payment->forceFill(['refunded_cent' => 10000])->save();
    PaymentRefunded::dispatch($payment->fresh(), 7500, true);

    $ids = collect(Event::dispatched(TriggerDetected::class))
        ->map(fn ($call) => [$call[0]->trigger->triggerHandle, $call[0]->trigger->payload['event_id']]);
    $earned = $ids->where(0, 'affiliates.commission_earned')->pluck(1)->values()->all();
    $reversed = $ids->where(0, 'affiliates.commission_reversed')->pluck(1)->values()->all();

    expect($earned)->toHaveCount(2)
        ->and($earned[0])->toBe($earned[1])
        ->and($earned[0])->toMatch('/^[0-9a-f]{40}$/')
        ->and($reversed)->toHaveCount(3)
        ->and($reversed[0])->toBe($reversed[1])
        ->and($reversed[2])->not->toBe($reversed[0]);
});

it('tells receivers about a sale refunded before its booking only once it earns something', function (int $cent, array $before, array $after) {
    class_exists(RefundReversed::class) || $this->markTestSkipped('payments before 1.33 has no RefundReversed');

    $told = [];
    Event::listen(TriggerDetected::class, function (TriggerDetected $d) use (&$told): void {
        $c = $d->trigger->payload['commission'];
        $told[] = [$d->trigger->triggerHandle, $c['amount_cent'], $c['reversed_cent'], $c['reason']];
    });

    $payment = $this->makePayment();
    Referral::query()->create(['partner_id' => $this->makePartner()->id, 'payment_id' => $payment->id, 'source' => 'link']);
    app(Refunds::class)->record($payment->fresh(), $cent, 're_1');
    $this->pay($payment);
    expect($told)->toBe($before);

    app(Refunds::class)->releaseFailed($payment->fresh(), ['id' => 're_1', 'amount' => $cent]);
    expect($told)->toBe([...$before, ...$after]);
})->with([
    'part refund' => [5000, [
        ['affiliates.commission_earned', 3000, 1500, 'refund'],
        ['affiliates.commission_reversed', 3000, 1500, 'refund'],
    ], []],
    'full refund' => [10000, [], [['affiliates.commission_earned', 3000, 0, null]]],
]);

it('never lets a failing manager cost the commission', function () {
    Event::listen(TriggerDetected::class, fn () => throw new RuntimeException('manager down'));

    wmReferredAndPaid($this);

    expect(Commission::query()->count())->toBe(1);
});

it('registers no second listener on a second boot, and the switch turns it off', function () {
    $this->app->make(WebhookManagerBridge::class)->boot($this->app->make('events'));

    $heard = [];
    Event::listen(TriggerDetected::class, function (TriggerDetected $d) use (&$heard) {
        $heard[] = $d->trigger->triggerHandle;
    });

    wmReferredAndPaid($this);
    expect($heard)->toBe(['affiliates.commission_earned']);

    config(['affiliates.webhook_manager.enabled' => false]);
    expect(WebhookManagerBridge::available())->toBeFalse();
});
