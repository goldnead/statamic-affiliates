<?php

use Goldnead\Affiliates\Models\Commission;
use Goldnead\Affiliates\Models\Referral;
use Goldnead\Affiliates\Support\Ledger;
use Goldnead\Affiliates\Support\Payouts;
use Goldnead\StatamicPayments\Events\PaymentChargedBack;
use Goldnead\StatamicPayments\Events\RefundReversed;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Refunds;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Event;

/*
 * affiliates:book reads a payment while payments may be booking on it. What
 * arrives in between runs here from a hook: SQLite has no row locks, so these
 * tests prove the fresh read, not the lock itself.
 */

beforeEach(function () {
    class_exists(RefundReversed::class) || $this->markTestSkipped('payments before 1.33 has no RefundReversed');

    config()->set('affiliates.commissions.hold_days', 0);
    config()->set('affiliates.payouts.minimum_cent', 0);

    $this->payment = $this->makePayment();
    Referral::query()->create(['partner_id' => $this->makePartner()->id, 'payment_id' => $this->payment->id, 'source' => 'link']);

    $this->total = fn (): int => (int) Commission::query()->get()->sum(fn (Commission $c) => $c->payableCent());
    $this->refund = fn (int $cent) => app(Refunds::class)->record($this->payment->fresh(), $cent, 're_1');
    $this->fail = fn (int $cent) => app(Refunds::class)->releaseFailed($this->payment->fresh(), ['id' => 're_1', 'amount' => $cent]);
    $this->payOut = fn () => app(Payouts::class)->markPaid(app(Payouts::class)->build()->sole());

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

dataset('moments', [
    'after the first read' => 'eloquent.retrieved: '.Payment::class,
    'before the lock' => TransactionBeginning::class,
]);

dataset('paid out', ['before the payout' => false, 'after the payout' => true]);

it('does not give back what is refunded while the catch-up runs', function (string $moment, bool $paidOut) {
    $this->pay($this->payment);
    $paidOut && ($this->payOut)();
    ($this->once)($moment, fn () => ($this->refund)(10000));

    $this->artisan('affiliates:book', ['payment' => $this->payment->id, '--reverse' => true])->run();

    expect($this->payment->fresh()->refunded_cent)->toBe(10000)
        ->and(($this->total)())->toBe(0);
})->with('moments')->with('paid out');

it('does not take again what a failed refund gave back while the catch-up runs', function (string $moment, bool $paidOut) {
    $this->pay($this->payment);
    $paidOut && ($this->payOut)();
    ($this->refund)(10000);
    ($this->once)($moment, fn () => ($this->fail)(10000));

    $this->artisan('affiliates:book', ['payment' => $this->payment->id, '--reverse' => true])->run();

    expect($this->payment->fresh()->refunded_cent)->toBe(0)
        ->and(($this->total)())->toBe(3000);
})->with('moments')->with('paid out');

it('leaves a commission alone that is cancelled by hand while the catch-up runs', function (string $moment) {
    $this->pay($this->payment);
    ($this->refund)(2500);
    ($this->once)($moment, function (): void {
        app(Ledger::class)->cancel(Commission::query()->sole());
        ($this->fail)(2500);
    });

    $this->artisan('affiliates:book', ['payment' => $this->payment->id, '--reverse' => true])->run();

    expect(($this->total)())->toBe(0)
        ->and(Commission::query()->sole()->reason)->toBe('manual');
})->with('moments');

it('takes back what is refunded or charged back while a missed payment is booked', function (bool $chargeback) {
    ($this->once)('eloquent.retrieved: '.Payment::class, function () use ($chargeback): void {
        if (! $chargeback) {
            ($this->refund)(10000);

            return;
        }

        $this->payment->fresh()->forceFill(['charged_back_at' => now()])->save();
        PaymentChargedBack::dispatch($this->payment->fresh(), 'chb_1', 10000, 'fraud');
    });

    $this->artisan('affiliates:book', ['payment' => $this->payment->id])->assertSuccessful();

    expect(($this->total)())->toBe(0)
        ->and(Commission::query()->sole()->reason)->toBe($chargeback ? 'chargeback' : Commission::REASON_UNANNOUNCED);
})->with(['refund' => false, 'chargeback' => true]);
