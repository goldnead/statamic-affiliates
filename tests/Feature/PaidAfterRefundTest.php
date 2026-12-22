<?php

use Goldnead\Affiliates\Events\CommissionEarned;
use Goldnead\Affiliates\Events\CommissionReversed;
use Goldnead\Affiliates\Models\Commission;
use Goldnead\Affiliates\Models\Referral;
use Goldnead\Affiliates\Support\Ledger;
use Goldnead\Affiliates\Support\Payouts;
use Goldnead\StatamicPayments\Events\PaymentChargedBack;
use Goldnead\StatamicPayments\Events\PaymentPaid;
use Goldnead\StatamicPayments\Events\RefundReversed;
use Goldnead\StatamicPayments\Support\Refunds;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Event;

/*
 * A refund can reach the site before PaymentPaid does. Its own event then
 * finds no commission to take back, so the booking has to. SQLite has no row
 * locks: these tests prove the fresh read and its order, not the waiting.
 */

beforeEach(function () {
    class_exists(RefundReversed::class) || $this->markTestSkipped('payments before 1.33 has no RefundReversed');

    config()->set('affiliates.commissions.hold_days', 0);
    config()->set('affiliates.payouts.minimum_cent', 0);

    // Held on to: this is the model as it was before anything was refunded.
    $this->payment = $this->makePayment();
    Referral::query()->create(['partner_id' => $this->makePartner()->id, 'payment_id' => $this->payment->id, 'source' => 'link']);

    $this->total = fn (): int => (int) Commission::query()->get()->sum(fn (Commission $c) => $c->payableCent());
    $this->refund = fn (int $cent, string $id = 're_1') => app(Refunds::class)->record($this->payment->fresh(), $cent, $id);
    $this->fail = fn (int $cent) => app(Refunds::class)->releaseFailed($this->payment->fresh(), ['id' => 're_1', 'amount' => $cent]);
    $this->payOut = fn () => app(Payouts::class)->markPaid(app(Payouts::class)->build()->sole());
    $this->chargeBack = function (): void {
        $this->payment->fresh()->forceFill(['charged_back_at' => now()])->save();
        PaymentChargedBack::dispatch($this->payment->fresh(), 'chb_1', 10000, 'fraud');
    };

    // Runs once, at the first `$moment` from now on.
    $this->once = function (string $moment, Closure $meanwhile): void {
        $done = false;
        Event::listen($moment, function () use (&$done, $meanwhile): void {
            if (! $done) {
                $done = true;
                $meanwhile();
            }
        });
    };
});

dataset('payout state', ['before the payout' => false, 'after the payout' => true]);

dataset('event model', ['fresh model' => false, 'stale model' => true]);

it('books only what is left after a refund that came first', function (bool $stale) {
    ($this->refund)(5000);

    PaymentPaid::dispatch($stale ? $this->payment : $this->payment->fresh());

    $c = Commission::query()->sole();
    expect(($this->total)())->toBe(1500)
        ->and($c->amount_cent)->toBe(3000)
        ->and($c->reversed_cent)->toBe(1500)
        ->and($c->reason)->toBe('refund');
})->with('event model');

it('adds up several refunds that came first', function () {
    ($this->refund)(2000);
    ($this->refund)(3000, 're_2');
    $this->pay($this->payment);

    expect(($this->total)())->toBe(1500);
});

it('matches affiliates:book, whichever runs first', function (bool $commandFirst) {
    ($this->refund)(5000);
    $command = fn () => $this->artisan('affiliates:book', ['payment' => $this->payment->id])->assertSuccessful()->run();

    $commandFirst && $command();
    $this->pay($this->payment);
    expect(($this->total)())->toBe(1500);
    $command();

    expect(($this->total)())->toBe(1500)
        ->and(Commission::query()->count())->toBe(1);
})->with(['event first' => false, 'command first' => true]);

it('announces and takes back once, however often the event arrives', function () {
    $seen = [];
    Event::listen([CommissionEarned::class, CommissionReversed::class], function (object $e) use (&$seen): void {
        $seen[] = $e::class;
    });
    ($this->refund)(5000);

    foreach (range(1, 3) as $_) {
        PaymentPaid::dispatch($this->payment);
    }

    expect(($this->total)())->toBe(1500)
        ->and($seen)->toBe([CommissionEarned::class, CommissionReversed::class]);
});

it('owes nothing for a payment that is refunded in full or charged back', function (bool $chargeback, bool $stale) {
    Event::fake([CommissionEarned::class, CommissionReversed::class]);
    $chargeback ? ($this->chargeBack)() : ($this->refund)(10000);

    PaymentPaid::dispatch($stale ? $this->payment : $this->payment->fresh());

    // The row stays, so a refund that fails later has something to give back.
    $c = Commission::query()->sole();
    expect($c->payableCent())->toBe(0)
        ->and($c->status)->toBe(Commission::STATUS_REVERSED);
    Event::assertNotDispatched(CommissionEarned::class);
    Event::assertNotDispatched(CommissionReversed::class);
})->with(['full refund' => false, 'chargeback' => true])->with('event model');

it('pays in full once a refund that came first has failed', function (int $cent) {
    ($this->refund)($cent);
    $this->pay($this->payment);
    ($this->fail)($cent);
    $this->pay($this->payment);

    expect(($this->total)())->toBe(3000);
})->with(['part refund' => 5000, 'full refund' => 10000]);

it('takes back what arrives while it books', function (string $moment, string $what, int $left) {
    ($this->once)($moment, fn () => match ($what) {
        'part' => ($this->refund)(5000),
        'full' => ($this->refund)(10000),
        'chargeback' => ($this->chargeBack)(),
    });

    PaymentPaid::dispatch($this->payment);

    expect(($this->total)())->toBe($left)
        ->and(Commission::query()->sole()->reason)->toBe(['part' => 'refund', 'full' => 'refund_unannounced', 'chargeback' => 'chargeback'][$what]);
})->with([
    'before the row is written' => 'eloquent.creating: '.Commission::class,
    'before the lock' => TransactionBeginning::class,
])->with([
    'part refund' => ['part', 1500],
    'full refund' => ['full', 0],
    'chargeback' => ['chargeback', 0],
]);

it('leaves the full commission when the refund fails while it books', function () {
    ($this->refund)(5000);
    ($this->once)('eloquent.creating: '.Commission::class, fn () => ($this->fail)(5000));

    $this->pay($this->payment);

    expect(($this->total)())->toBe(3000);
});

it('catches up a refund the listener missed when the event arrives again', function (bool $paidOut, int $cent, int $left) {
    $this->pay($this->payment);
    $paidOut && ($this->payOut)();
    $this->payment->fresh()->forceFill(['refunded_cent' => $cent])->saveQuietly();

    $this->pay($this->payment);
    $this->pay($this->payment);

    expect(($this->total)())->toBe($left);
})->with('payout state')->with(['part refund' => [5000, 1500], 'full refund' => [10000, 0]]);

it('leaves a commission alone that was cancelled by hand', function (bool $paidOut) {
    $this->pay($this->payment);
    $paidOut && ($this->payOut)();
    app(Ledger::class)->cancel(Commission::query()->sole());
    ($this->refund)(5000);

    $this->pay($this->payment);

    expect(($this->total)())->toBe(0)
        ->and(Commission::query()->latest('id')->first()->reason)->toBe('manual');
})->with('payout state');
