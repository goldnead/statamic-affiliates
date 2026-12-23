<?php

use Goldnead\Affiliates\Facades\Affiliates;
use Goldnead\Affiliates\Http\Controllers\Cp\CommissionsController;
use Goldnead\Affiliates\Integrations\PaymentsBridge;
use Goldnead\Affiliates\Models\Commission;
use Goldnead\Affiliates\Models\Payout;
use Goldnead\Affiliates\Models\Referral;
use Goldnead\Affiliates\Support\Ledger;
use Goldnead\Affiliates\Support\Payouts;
use Goldnead\StatamicPayments\Events\PaymentChargedBack;
use Goldnead\StatamicPayments\Events\RefundReversed;
use Goldnead\StatamicPayments\Support\Refunds;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

/*
 * A refund that was booked and then failed at the provider: payments lowers
 * `refunded_cent` and dispatches RefundReversed. Refunds run through payments'
 * own Refunds class here, so the events carry what they carry on a site.
 */

beforeEach(function () {
    // The event exists since payments 1.33; older versions never send it.
    class_exists(RefundReversed::class) || $this->markTestSkipped('payments before 1.33 has no RefundReversed');

    config()->set('affiliates.commissions.hold_days', 0);
    config()->set('affiliates.payouts.minimum_cent', 0);

    $this->partner = $this->makePartner();
    $this->payment = $this->makePayment();
    Referral::query()->create(['partner_id' => $this->partner->id, 'payment_id' => $this->payment->id, 'source' => 'link']);
});

function bookRefund($payment, string $id, int $amount): void
{
    app(Refunds::class)->record($payment->fresh(), $amount, $id);
}

function failRefund($payment, string $id, int $amount): void
{
    app(Refunds::class)->releaseFailed($payment->fresh(), ['id' => $id, 'amount' => $amount]);
}

/** What the partner has or gets for all rows together. */
function ledgerTotal(): int
{
    return (int) Commission::query()->get()->sum(fn (Commission $c) => $c->payableCent());
}

function payOut(): void
{
    $payouts = app(Payouts::class);
    $payouts->markPaid($payouts->build()->sole());
}

function saleRow(): Commission
{
    return Commission::query()->where('kind', Commission::KIND_SALE)->sole();
}

it('gives the full commission back when a full refund fails', function () {
    $this->pay($this->payment);
    bookRefund($this->payment, 're_1', 10000);
    expect(saleRow()->status)->toBe(Commission::STATUS_REVERSED)
        ->and(Affiliates::stats($this->partner)['sales'])->toBe(0);

    failRefund($this->payment, 're_1', 10000);

    $c = Commission::query()->sole();
    expect($c->payableCent())->toBe(3000)
        ->and($c->status)->toBe(Commission::STATUS_APPROVED)
        ->and($c->reason)->toBeNull()
        ->and($c->reversed_at)->toBeNull()
        ->and(Affiliates::stats($this->partner)['sales'])->toBe(1);

    // It is payable again, once.
    expect(app(Payouts::class)->build()->sole()->amount_cent)->toBe(3000);
});

it('returns to the hold period, not past it', function () {
    config()->set('affiliates.commissions.hold_days', 30);
    $this->pay($this->payment);
    bookRefund($this->payment, 're_1', 10000);
    failRefund($this->payment, 're_1', 10000);

    expect(saleRow()->status)->toBe(Commission::STATUS_PENDING)
        ->and(app(Payouts::class)->build())->toHaveCount(0);

    $this->travel(31)->days();
    expect(app(Payouts::class)->build()->sole()->amount_cent)->toBe(3000);
});

it('balances a refund that fails after the payout with a counter-entry, once', function () {
    $this->pay($this->payment);
    payOut();
    bookRefund($this->payment, 're_1', 10000);
    expect(ledgerTotal())->toBe(0);

    failRefund($this->payment, 're_1', 10000);
    // Told twice by payments, and dispatched twice.
    failRefund($this->payment, 're_1', 10000);
    RefundReversed::dispatch($this->payment->fresh(), 're_1', 10000);

    expect(ledgerTotal())->toBe(3000)
        ->and(saleRow()->status)->toBe(Commission::STATUS_PAID)
        ->and(Commission::query()->where('kind', Commission::KIND_CLAWBACK)->orderBy('id')->pluck('amount_cent')->all())->toBe([-3000, 3000])
        // Minus and plus cancel out: nothing more to pay.
        ->and(app(Payouts::class)->build())->toHaveCount(0);

    $credit = Commission::query()->orderByDesc('id')->first();
    expect($credit->reverses_id)->toBe(saleRow()->id)
        ->and(CommissionsController::row($credit, false)['kind_label'])->toBe(__('affiliates::cp.kind_credit'));
});

it('pays the credit out when the claw-back was already deducted', function () {
    $this->pay($this->payment);
    payOut();
    bookRefund($this->payment, 're_1', 10000);

    $second = $this->makePayment(['amount_cent' => 20000]);
    Referral::query()->create(['partner_id' => $this->partner->id, 'payment_id' => $second->id, 'source' => 'link']);
    $this->pay($second);
    payOut();

    failRefund($this->payment, 're_1', 10000);
    payOut();

    expect(Payout::query()->orderBy('id')->pluck('amount_cent')->all())->toBe([3000, 3000, 3000])
        ->and(ledgerTotal())->toBe(9000);
});

it('gives back only the failed one of several partial refunds', function (bool $paidOut) {
    $this->pay($this->payment);
    $paidOut && payOut();
    bookRefund($this->payment, 're_1', 2500);
    bookRefund($this->payment, 're_2', 5000);
    expect(ledgerTotal())->toBe(750);

    failRefund($this->payment, 're_1', 2500);
    expect(ledgerTotal())->toBe(1500);

    failRefund($this->payment, 're_2', 5000);
    expect(ledgerTotal())->toBe(3000);
})->with(['before the payout' => false, 'after the payout' => true]);

it('opens a commission two partial refunds had taken in full, by the failed part', function () {
    $this->pay($this->payment);
    bookRefund($this->payment, 're_1', 4000);
    bookRefund($this->payment, 're_2', 6000);
    expect(saleRow()->status)->toBe(Commission::STATUS_REVERSED);

    failRefund($this->payment, 're_2', 6000);

    expect(saleRow()->status)->toBe(Commission::STATUS_APPROVED)
        ->and(saleRow()->reversed_cent)->toBe(1200)
        ->and(saleRow()->reason)->toBe('refund');
});

it('survives refund, failure and refund again', function (bool $paidOut) {
    $this->pay($this->payment);
    $paidOut && payOut();

    foreach (['re_1', 're_2', 're_3'] as $id) {
        bookRefund($this->payment, $id, 10000);
        expect(ledgerTotal())->toBe(0);
        failRefund($this->payment, $id, 10000);
        expect(ledgerTotal())->toBe(3000);
    }

    bookRefund($this->payment, 're_4', 2500);
    expect(ledgerTotal())->toBe(2250);
})->with(['before the payout' => false, 'after the payout' => true]);

it('settles a refund from before the payout that fails after it', function () {
    $this->pay($this->payment);
    bookRefund($this->payment, 're_1', 5000);
    payOut();
    expect(Payout::query()->sole()->amount_cent)->toBe(1500);

    failRefund($this->payment, 're_1', 5000);
    expect(ledgerTotal())->toBe(3000);

    // The next refund is measured against both rows, not against the first.
    bookRefund($this->payment, 're_2', 2500);
    expect(ledgerTotal())->toBe(2250);

    bookRefund($this->payment, 're_3', 7500);
    expect(ledgerTotal())->toBe(0);
});

it('raises an open payout list again', function () {
    $this->pay($this->payment);
    $payout = app(Payouts::class)->build()->sole();
    bookRefund($this->payment, 're_1', 5000);
    expect($payout->fresh()->amount_cent)->toBe(1500);

    failRefund($this->payment, 're_1', 5000);

    expect($payout->fresh()->amount_cent)->toBe(3000);
});

it('leaves a commission cancelled by hand alone', function (bool $paidOut, ?int $refundBefore) {
    $this->pay($this->payment);
    $paidOut && payOut();
    $refundBefore && bookRefund($this->payment, 're_1', $refundBefore);

    expect(app(Ledger::class)->cancel(saleRow()))->toBeTrue();
    $refundBefore || bookRefund($this->payment, 're_1', 10000);
    expect(ledgerTotal())->toBe(0);

    failRefund($this->payment, 're_1', $refundBefore ?? 10000);

    expect(ledgerTotal())->toBe(0);
    $paidOut || expect(saleRow()->status)->toBe(Commission::STATUS_REVERSED)->and(saleRow()->reason)->toBe('manual');
})->with([
    'before the payout, then refunded' => [false, null],
    'before the payout, partly refunded first' => [false, 2500],
    'after the payout, then refunded' => [true, null],
    'after the payout, partly refunded first' => [true, 2500],
]);

it('can be cancelled by hand after the commission came back', function () {
    $this->pay($this->payment);
    payOut();
    bookRefund($this->payment, 're_1', 10000);
    failRefund($this->payment, 're_1', 10000);

    expect(app(Ledger::class)->cancel(saleRow()))->toBeTrue()
        ->and(ledgerTotal())->toBe(0);
});

it('leaves a charged-back payment alone', function (bool $paidOut, int $refund) {
    $this->pay($this->payment);
    $paidOut && payOut();
    bookRefund($this->payment, 're_1', $refund);

    $this->payment->fresh()->forceFill(['charged_back_at' => now()])->save();
    PaymentChargedBack::dispatch($this->payment->fresh(), 'chb_1', 10000, 'fraud');
    expect(ledgerTotal())->toBe(0);

    failRefund($this->payment, 're_1', $refund);

    expect(ledgerTotal())->toBe(0)
        ->and(Affiliates::stats($this->partner)['sales'])->toBe(0);
})->with([
    'before the payout, partial' => [false, 2500],
    'before the payout, full' => [false, 10000],
    'after the payout, partial' => [true, 2500],
    'after the payout, full' => [true, 10000],
]);

it('catches up a failed refund the listener missed with affiliates:book --reverse', function () {
    $this->pay($this->payment);
    bookRefund($this->payment, 're_1', 10000);
    Event::fakeFor(fn () => failRefund($this->payment, 're_1', 10000), [RefundReversed::class]);
    expect(ledgerTotal())->toBe(0);

    $this->artisan('affiliates:book', ['payment' => $this->payment->id, '--reverse' => true])->assertSuccessful();
    expect(ledgerTotal())->toBe(3000);

    // Nothing left to do the second time.
    $this->artisan('affiliates:book', ['payment' => $this->payment->id, '--reverse' => true])->assertFailed();
    expect(ledgerTotal())->toBe(3000);
});

it('logs a failed refund it could not apply and does not throw into payments', function () {
    $this->mock(Ledger::class)->shouldReceive('restore')->andThrow(new RuntimeException('db gone'));
    Log::spy();

    PaymentsBridge::refundReversed((object) ['payment' => $this->payment]);

    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context) => $context['payment_id'] === $this->payment->getKey()
        && $context['event'] === 'refund_reversed'
        && $context['exception'] instanceof RuntimeException
        && str_contains($message, 'affiliates:book'));
});
