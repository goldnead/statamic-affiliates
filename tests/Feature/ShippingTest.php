<?php

use Goldnead\Affiliates\Models\Commission;
use Goldnead\Affiliates\Models\Rate;
use Goldnead\Affiliates\Models\Referral;
use Goldnead\StatamicPayments\Events\PaymentRefunded;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Models\PaymentItem;
use Illuminate\Support\Facades\DB;

/** Goods for 100 € and 10 € delivery, sold through a partner at 30 %. */
function shippedAndPaid($test): Payment
{
    $payment = $test->makePayment(['amount_cent' => 11000], [
        [],
        ['product' => 'shipping:dhl', 'name' => 'DHL', 'amount_cent' => 1000, 'kind' => PaymentItem::KIND_SHIPPING],
    ]);
    Referral::query()->create(['partner_id' => $test->makePartner()->id, 'payment_id' => $payment->id, 'source' => 'link']);
    $test->pay($payment);

    return $payment;
}

/** A refund the way payments books it: with its lines, or without (null). */
function refundLine(Payment $payment, ?string $kind, int $cent): void
{
    $lines = $kind === null ? null : [[
        'payment_item_id' => $payment->items()->where('kind', $kind)->value('id'), 'quantity' => 1, 'amount_cent' => $cent,
    ]];

    DB::table('payment_refunds')->insert([
        'payment_id' => $payment->id, 'reference' => 're_'.uniqid(), 'amount_cent' => $cent,
        'lines' => $lines === null ? null : json_encode($lines), 'created_at' => now(),
    ]);
    $payment->increment('refunded_cent', $cent);
    PaymentRefunded::dispatch($payment->fresh(), $cent, $payment->refunded_cent >= $payment->amount_cent, $lines);
}

it('pays no commission on delivery', function () {
    shippedAndPaid($this);

    $c = Commission::query()->sole();
    expect($c->base_cent)->toBe(10000)->and($c->amount_cent)->toBe(3000);
});

it('keeps the commission when only delivery is refunded', function () {
    refundLine(shippedAndPaid($this), PaymentItem::KIND_SHIPPING, 1000);

    expect(Commission::query()->sole()->payableCent())->toBe(3000);
});

it('takes the whole commission back when all goods are refunded but delivery is kept', function () {
    refundLine(shippedAndPaid($this), PaymentItem::KIND_PRIMARY, 10000);

    expect(Commission::query()->sole()->status)->toBe(Commission::STATUS_REVERSED);
});

it('spreads a refund without lines evenly', function () {
    refundLine(shippedAndPaid($this), null, 5500);

    expect(Commission::query()->sole()->payableCent())->toBe(1500);
});

it('reverses everything on a full refund and the command agrees', function () {
    $payment = shippedAndPaid($this);
    refundLine($payment, null, 11000);

    expect(Commission::query()->sole()->payableCent())->toBe(0);

    $this->artisan('affiliates:book', ['payment' => $payment->id, '--reverse' => true])->assertSuccessful();
    expect(Commission::query()->sole()->payableCent())->toBe(0);
});

it('reverses by the goods share when booked again by command', function () {
    $payment = shippedAndPaid($this);
    refundLine($payment, PaymentItem::KIND_SHIPPING, 1000);
    Commission::query()->delete();

    $this->artisan('affiliates:book', ['payment' => $payment->id])->assertSuccessful();
    expect(Commission::query()->sole()->payableCent())->toBe(3000);
});

it('spreads the rest of a mixed refund over what is still open', function () {
    $payment = shippedAndPaid($this);
    refundLine($payment, PaymentItem::KIND_SHIPPING, 1000);
    refundLine($payment, null, 5000);

    expect(Commission::query()->sole()->payableCent())->toBe(1500);
});

it('rounds a refund without lines once', function () {
    refundLine(shippedAndPaid($this), null, 1006);

    expect(Commission::query()->sole()->reversed_cent)->toBe(274);
});

it('pays no fixed commission when only delivery was paid', function () {
    Rate::query()->create(['product' => 'kurs', 'type' => Rate::TYPE_FIXED, 'amount_cent' => 1000, 'active' => true]);
    $payment = $this->makePayment(['amount_cent' => 500], [
        ['amount_cent' => 5000, 'discount_cent' => 5000],
        ['product' => 'shipping:dhl', 'name' => 'DHL', 'amount_cent' => 500, 'kind' => PaymentItem::KIND_SHIPPING],
    ]);
    Referral::query()->create(['partner_id' => $this->makePartner()->id, 'payment_id' => $payment->id, 'source' => 'link']);
    $this->pay($payment);

    expect(Commission::query()->count())->toBe(0);
});
