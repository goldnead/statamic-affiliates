<?php

use Goldnead\Affiliates\Events\CommissionEarned;
use Goldnead\Affiliates\Events\CommissionReversed;
use Goldnead\Affiliates\Mail\CommissionEarnedMail;
use Goldnead\Affiliates\Models\Commission;
use Goldnead\Affiliates\Models\Referral;
use Goldnead\StatamicPayments\Events\PaymentChargedBack;
use Goldnead\StatamicPayments\Events\PaymentPaid;
use Goldnead\StatamicPayments\Events\RefundReversed;
use Goldnead\StatamicPayments\Support\Refunds;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/*
 * What the partner is told when a refund reached the site before the booking:
 * the amount that is left, nothing at zero, and the sale once it does earn
 * something because the refund failed. No PaymentPaid arrives a second time
 * for that, payments has marked the payment as fulfilled.
 */

beforeEach(function () {
    class_exists(RefundReversed::class) || $this->markTestSkipped('payments before 1.33 has no RefundReversed');

    config()->set('affiliates.commissions.hold_days', 0);
    Mail::fake();

    $this->payment = $this->makePayment();
    Referral::query()->create(['partner_id' => $this->makePartner()->id, 'payment_id' => $this->payment->id, 'source' => 'link']);

    // Every event in order, with what was left when it was sent.
    $this->seen = [];
    Event::listen([CommissionEarned::class, CommissionReversed::class], function (object $e): void {
        $this->seen[] = [class_basename($e), $e->commission->payableCent()];
    });

    $this->total = fn (): int => (int) Commission::query()->get()->sum(fn (Commission $c) => $c->payableCent());
    $this->refund = fn (int $cent, string $id = 're_1') => app(Refunds::class)->record($this->payment->fresh(), $cent, $id);
    $this->fail = fn (int $cent, string $id = 're_1') => app(Refunds::class)->releaseFailed($this->payment->fresh(), ['id' => $id, 'amount' => $cent]);

    $this->assertMailed = function (string ...$amounts): void {
        Mail::assertSent(CommissionEarnedMail::class, count($amounts));

        foreach (Mail::sent(CommissionEarnedMail::class) as $i => $mail) {
            preg_match_all('/\d+[.,]\d{2}(?=\D)/', $mail->envelope()->subject.' '.strip_tags($mail->render()).' ', $found);
            expect(array_values(array_unique(str_replace(',', '.', $found[0]))))->toBe([$amounts[$i]]);
        }
    };
});

it('names what is left in the subject and the body', function (bool $byCommand) {
    ($this->refund)(5000);

    $byCommand
        ? $this->artisan('affiliates:book', ['payment' => $this->payment->id])->assertSuccessful()->run()
        : PaymentPaid::dispatch($this->payment);

    ($this->assertMailed)('15.00');
    expect($this->seen)->toBe([['CommissionEarned', 1500], ['CommissionReversed', 1500]]);
})->with(['event' => false, 'command' => true]);

it('still names the full amount when nothing is refunded', function () {
    $this->pay($this->payment);

    ($this->assertMailed)('30.00');
    expect($this->seen)->toBe([['CommissionEarned', 3000]]);
});

it('says nothing at all about a sale that earns nothing', function (bool $chargeback, string $when) {
    $undo = fn () => $chargeback
        ? tap($this->payment->fresh()->forceFill(['charged_back_at' => now()]))->save()
            && PaymentChargedBack::dispatch($this->payment->fresh(), 'chb_1', 10000, 'fraud')
        : ($this->refund)(10000);

    if ($when === 'first') {
        $undo();
    } else {
        $done = false;
        Event::listen('eloquent.creating: '.Commission::class, function () use (&$done, $undo): void {
            if (! $done) {
                $done = true;
                $undo();
            }
        });
    }

    PaymentPaid::dispatch($this->payment);
    PaymentPaid::dispatch($this->payment);

    ($this->assertMailed)();
    expect(($this->total)())->toBe(0)->and($this->seen)->toBe([]);
})->with(['full refund' => false, 'chargeback' => true])->with(['refunded first' => 'first', 'refunded while it books' => 'during']);

it('books and announces the sale when the full refund fails, without a second PaymentPaid', function (bool $byCommand) {
    ($this->refund)(10000);
    PaymentPaid::dispatch($this->payment);
    expect($this->seen)->toBe([]);

    if ($byCommand) {
        // The listener missed it: the payment knows, the ledger does not.
        $this->payment->fresh()->forceFill(['refunded_cent' => 0])->saveQuietly();
        $this->artisan('affiliates:book', ['payment' => $this->payment->id, '--reverse' => true])->assertSuccessful()->run();
    } else {
        ($this->fail)(10000);
    }

    $c = Commission::query()->sole();
    expect($c->payableCent())->toBe(3000)
        ->and($c->status)->toBe(Commission::STATUS_APPROVED)
        ->and($c->reason)->toBeNull()
        ->and($c->reversed_at)->toBeNull()
        ->and(Referral::query()->sole()->refunded_at)->toBeNull();

    // The same news again, and PaymentPaid after all: once is enough.
    ($this->fail)(10000);
    $this->pay($this->payment);

    ($this->assertMailed)('30.00');
    expect(($this->total)())->toBe(3000)->and($this->seen)->toBe([['CommissionEarned', 3000]]);
})->with(['event' => false, 'command' => true]);

it('announces what a failed part of a full refund gives back, once', function () {
    ($this->refund)(5000);
    ($this->refund)(5000, 're_2');
    PaymentPaid::dispatch($this->payment);

    ($this->fail)(5000, 're_2');
    ($this->assertMailed)('15.00');
    expect($this->seen)->toBe([['CommissionEarned', 1500], ['CommissionReversed', 1500]]);

    ($this->fail)(5000);
    ($this->assertMailed)('15.00');
    expect(($this->total)())->toBe(3000)->and($this->seen)->toHaveCount(2);
});

it('stays silent when a chargeback follows the refund', function () {
    ($this->refund)(10000);
    PaymentPaid::dispatch($this->payment);
    $this->payment->fresh()->forceFill(['charged_back_at' => now()])->save();
    PaymentChargedBack::dispatch($this->payment->fresh(), 'chb_1', 10000, 'fraud');

    ($this->fail)(10000);

    ($this->assertMailed)();
    expect(($this->total)())->toBe(0)->and($this->seen)->toBe([]);
});

it('does not announce a sale again that was announced before its refund', function () {
    $this->pay($this->payment);
    ($this->refund)(10000);
    ($this->fail)(10000);

    ($this->assertMailed)('30.00');
    expect(($this->total)())->toBe(3000)
        ->and($this->seen)->toBe([['CommissionEarned', 3000], ['CommissionReversed', 0]]);
});

it('books and announces nothing when the refund cannot be taken off, and a retry does both', function (int $refunded) {
    ($this->refund)($refunded);
    $broken = true;
    Event::listen('eloquent.updating: '.Commission::class, function () use (&$broken): void {
        $broken && throw new RuntimeException('db gone');
    });
    Log::spy();

    PaymentPaid::dispatch($this->payment);

    Log::shouldHaveReceived('error')->once();
    ($this->assertMailed)();
    expect(Commission::query()->count())->toBe(0)->and($this->seen)->toBe([]);

    $broken = false;
    PaymentPaid::dispatch($this->payment);

    $refunded === 10000 ? ($this->assertMailed)() : ($this->assertMailed)('15.00');
    expect(($this->total)())->toBe($refunded === 10000 ? 0 : 1500);
})->with(['part refund' => 5000, 'full refund' => 10000]);

it('announces after the payment is free again', function () {
    $outside = DB::transactionLevel();
    $levels = [];
    Event::listen(CommissionEarned::class, function () use (&$levels): void {
        $levels[] = DB::transactionLevel();
    });

    $this->pay($this->payment);

    $other = $this->makePayment();
    Referral::query()->create(['partner_id' => Referral::query()->sole()->partner_id, 'payment_id' => $other->id, 'source' => 'link']);
    $this->payment = $other;
    ($this->refund)(10000, 're_2');
    $this->pay($other);
    ($this->fail)(10000, 're_2');

    expect($levels)->toBe([$outside, $outside]);
});

it('never lets a failing listener undo the booking or reach payments', function () {
    Event::listen(CommissionEarned::class, fn () => throw new RuntimeException('listener down'));
    Log::spy();
    ($this->refund)(10000);
    PaymentPaid::dispatch($this->payment);

    ($this->fail)(10000);

    expect(($this->total)())->toBe(3000)
        ->and($this->payment->fresh()->refunded_cent)->toBe(0);
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context) => $context['commission_id'] === Commission::query()->sole()->id);
});
