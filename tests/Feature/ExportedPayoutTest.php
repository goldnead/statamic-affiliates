<?php

use Goldnead\Affiliates\Models\Commission;
use Goldnead\Affiliates\Models\Payout;
use Goldnead\Affiliates\Models\Rate;
use Goldnead\Affiliates\Models\Referral;
use Goldnead\Affiliates\Support\Payouts;
use Goldnead\StatamicPayments\Events\RefundReversed;
use Goldnead\StatamicPayments\Support\Refunds;

/**
 * The CSV is what gets transferred. A list whose sum moves after the export
 * must book the difference for the next list, not call it paid.
 */
beforeEach(function () {
    class_exists(RefundReversed::class) || $this->markTestSkipped('payments before 1.33 has no RefundReversed');

    config()->set('affiliates.commissions.hold_days', 0);
    config()->set('affiliates.payouts.minimum_cent', 0);

    $this->partner = $this->makePartner();
    $this->payment = $this->makePayment();
    Referral::query()->create(['partner_id' => $this->partner->id, 'payment_id' => $this->payment->id, 'source' => 'link']);
    $this->pay($this->payment);
});

function exportList(): Payout
{
    $payouts = app(Payouts::class);
    $payout = $payouts->build()->sole();
    $payouts->csv([$payout]);

    return $payout;
}

/** @return array{paid: int, open: int} */
function books(): array
{
    $sum = fn (string $status) => (int) Commission::query()->where('status', $status)->get()->sum(fn (Commission $c) => $c->payableCent());

    return ['paid' => $sum(Commission::STATUS_PAID), 'open' => $sum(Commission::STATUS_APPROVED)];
}

it('carries what a list gained after the export to the next one', function () {
    app(Refunds::class)->record($this->payment->fresh(), 5000, 're_1');
    $payout = exportList();
    app(Refunds::class)->releaseFailed($this->payment->fresh(), ['id' => 're_1', 'amount' => 5000]);

    app(Payouts::class)->markPaid($payout->fresh());

    expect($payout->fresh()->amount_cent)->toBe(1500)
        ->and(books())->toBe(['paid' => 1500, 'open' => 1500])
        ->and(app(Payouts::class)->build()->sole()->amount_cent)->toBe(1500);
});

it('takes what a list lost after the export off the next one', function () {
    $payout = exportList();
    app(Refunds::class)->record($this->payment->fresh(), 5000, 're_1');

    app(Payouts::class)->markPaid($payout->fresh());

    expect($payout->fresh()->amount_cent)->toBe(3000)
        ->and(books())->toBe(['paid' => 3000, 'open' => -1500])
        ->and(app(Payouts::class)->build())->toHaveCount(0);
});

it('books nothing extra when the sum still matches, or was never exported', function (bool $exported) {
    $payout = $exported ? exportList() : app(Payouts::class)->build()->sole();

    app(Payouts::class)->markPaid($payout->fresh());
    app(Payouts::class)->markPaid($payout->fresh());

    expect(Commission::query()->count())->toBe(1)
        ->and(books())->toBe(['paid' => 3000, 'open' => 0]);
})->with(['exported' => true, 'not exported' => false]);

it('keeps an exported list a refund would otherwise dissolve', function (int $minimum, int $refund, int $open) {
    $second = $this->makePayment();
    Referral::query()->create(['partner_id' => $this->partner->id, 'payment_id' => $second->id, 'source' => 'link']);
    $this->pay($second);
    config()->set('affiliates.payouts.minimum_cent', $minimum);
    $payout = exportList();

    app(Refunds::class)->record($this->payment->fresh(), $refund, 're_1');
    app(Refunds::class)->record($second->fresh(), $refund, 're_2');

    expect(app(Payouts::class)->markPaid($payout->fresh()))->not->toBeNull()
        ->and($payout->fresh()->amount_cent)->toBe(6000)
        ->and(books())->toBe(['paid' => 6000, 'open' => $open]);
})->with([
    'below the minimum' => [5000, 2500, -1500],
    'all refunded' => [0, 10000, -6000],
]);

it('says the same sum in every export of a list, so any of the files can be paid', function () {
    $payout = exportList();
    app(Refunds::class)->record($this->payment->fresh(), 5000, 're_1');

    $again = app(Payouts::class)->csv([$payout->fresh()]);
    app(Payouts::class)->markPaid($payout->fresh());

    expect($again)->toContain('30.00;EUR')
        ->and($payout->fresh()->amount_cent)->toBe(3000)
        ->and(books())->toBe(['paid' => 3000, 'open' => -1500]);
});

it('never lists a commission twice when the refund fails before the list is marked', function () {
    $payout = exportList();
    app(Refunds::class)->record($this->payment->fresh(), 10000, 're_1');
    app(Refunds::class)->releaseFailed($this->payment->fresh(), ['id' => 're_1', 'amount' => 10000]);

    expect(app(Payouts::class)->build())->toHaveCount(0);

    app(Payouts::class)->markPaid($payout->fresh());

    expect(books())->toBe(['paid' => 3000, 'open' => 0]);
});

it('evens out when the refund fails after the list was marked', function () {
    $payout = exportList();
    app(Refunds::class)->record($this->payment->fresh(), 10000, 're_1');
    app(Payouts::class)->markPaid($payout->fresh());
    app(Refunds::class)->releaseFailed($this->payment->fresh(), ['id' => 're_1', 'amount' => 10000]);

    expect(books())->toBe(['paid' => 3000, 'open' => 0])
        ->and(app(Payouts::class)->build())->toHaveCount(0);
});

// Decided 29.12.2026: left as it is. Both renewals were paid to the shop, so
// both earn, even though the limit says one.
it('keeps both renewals when a refunded one comes back after its place was taken', function () {
    Rate::query()->create(['product' => 'abo', 'type' => Rate::TYPE_PERCENT, 'percent' => 30, 'recurring' => Rate::RECURRING_LIMITED, 'recurring_times' => 1, 'recurring_percent' => 10]);
    $first = $this->makePayment(['product' => 'abo']);
    Referral::query()->create(['partner_id' => $this->partner->id, 'payment_id' => $first->id, 'source' => 'link']);
    $this->pay($first);
    $renew = fn () => tap($this->makePayment(['product' => 'abo', 'meta' => ['cycle_of' => ['first_payment_id' => $first->id, 'subscription_id' => 1]]]), fn ($p) => $this->pay($p));

    $one = $renew();
    app(Refunds::class)->record($one->fresh(), 10000, 're_2');
    $renew();
    app(Refunds::class)->releaseFailed($one->fresh(), ['id' => 're_2', 'amount' => 10000]);

    expect(Commission::query()->where('kind', Commission::KIND_RECURRING)->where('status', Commission::STATUS_APPROVED)->count())->toBe(2);
});
