<?php

use Goldnead\Affiliates\Models\Commission;
use Goldnead\Affiliates\Models\JvContract;
use Goldnead\Affiliates\Models\Rate;
use Goldnead\Affiliates\Models\Referral;
use Goldnead\BrandContext\Facades\BrandSettings;
use Goldnead\BrandContext\Models\Brand;
use Goldnead\StatamicPayments\Events\PaymentRefunded;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Models\PaymentItem;
use Illuminate\Support\Facades\DB;

// Delivery lines and refunds by line exist since payments 1.33; older versions
// are supported and have neither.
beforeEach(fn () => defined(PaymentItem::class.'::KIND_SHIPPING') || $this->markTestSkipped('payments before 1.33 has no shipping lines'));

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
        'payment_item_id' => $payment->items()->where('kind', $kind)->orderBy('id')->value('id'), 'quantity' => 1, 'amount_cent' => $cent,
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

it('rounds a mixed refund once', function () {
    $payment = shippedAndPaid($this);
    refundLine($payment, PaymentItem::KIND_PRIMARY, 1000);
    refundLine($payment, null, 5);

    // 1000 + 5 × 9000/10000 = 1004.5, and 30 % of that is 301.35.
    expect(Commission::query()->sole()->reversed_cent)->toBe(301);
});

it('takes back the commission of the line that was refunded, not an average', function () {
    Rate::query()->create(['product' => 'buch', 'type' => Rate::TYPE_PERCENT, 'percent' => 10, 'active' => true]);
    $partner = $this->makePartner();
    $jv = JvContract::query()->create(['brand_id' => $partner->brand_id, 'partner_id' => $this->makePartner(['email' => 'jv@example.com', 'code' => 'jv'])->id, 'name' => 'Buch', 'percent' => 50, 'products' => ['buch'], 'active' => true]);
    $payment = $this->makePayment(['amount_cent' => 20000], [[], ['product' => 'buch', 'name' => 'Buch']]);
    Referral::query()->create(['partner_id' => $partner->id, 'payment_id' => $payment->id, 'source' => 'link']);
    $this->pay($payment);

    refundLine($payment, PaymentItem::KIND_PRIMARY, 10000);

    $left = fn (array $where) => Commission::query()->acrossBrands()->where($where)->sole()->payableCent();
    expect($left(['kind' => 'sale', 'product' => 'kurs']))->toBe(0)
        ->and($left(['kind' => 'sale', 'product' => 'buch']))->toBe(1000)
        ->and($left(['jv_contract_id' => $jv->id]))->toBe(5000);
});

it('takes back from a joint venture exactly what the line had earned', function () {
    JvContract::query()->create(['partner_id' => $this->makePartner()->id, 'name' => 'JV', 'products' => [], 'percent' => 10]);
    $payment = $this->makePayment(['amount_cent' => 3014], [
        ['product' => 'a', 'amount_cent' => 1004, 'kind' => PaymentItem::KIND_PRIMARY],
        ['product' => 'b', 'amount_cent' => 1005, 'kind' => PaymentItem::KIND_BUMP],
        ['product' => 'c', 'amount_cent' => 1005, 'kind' => PaymentItem::KIND_BUMP],
    ]);
    $this->pay($payment);
    expect(Commission::query()->sole()->amount_cent)->toBe(302);

    refundLine($payment, PaymentItem::KIND_PRIMARY, 1004);
    expect(Commission::query()->sole()->reversed_cent)->toBe(100);
});

it('takes back a joint venture at the VAT rate of its brand', function () {
    config(['brand-context.multi_brand' => true]);
    $brand = Brand::create(['handle' => 'other', 'name' => 'Other'])->id;
    app('brand-context')->runFor($brand, function () {
        BrandSettings::for('affiliates')->save(['commissions.vat_percent' => 20]);
        JvContract::query()->create(['partner_id' => $this->makePartner()->id, 'name' => 'JV', 'products' => [], 'percent' => 10]);
    });
    app('brand-context')->forget();

    $payment = $this->makePayment(['amount_cent' => 2020, 'brand_id' => $brand], [
        ['product' => 'a', 'amount_cent' => 1006, 'kind' => PaymentItem::KIND_PRIMARY],
        ['product' => 'b', 'amount_cent' => 1014, 'kind' => PaymentItem::KIND_BUMP],
    ]);
    $this->pay($payment);
    expect(Commission::query()->acrossBrands()->sole()->amount_cent)->toBe(169);

    refundLine($payment, PaymentItem::KIND_PRIMARY, 1006);
    expect(Commission::query()->acrossBrands()->sole()->reversed_cent)->toBe(84);
});

it('pays no fixed commission when only delivery was paid', function (string $role) {
    Rate::query()->create(['product' => 'kurs', 'type' => Rate::TYPE_FIXED, 'amount_cent' => 1000, 'active' => true, 'upsells' => true, 'recurring' => Rate::RECURRING_ALWAYS]);
    $first = $this->makePayment();
    Referral::query()->create(['partner_id' => $this->makePartner()->id, 'payment_id' => $first->id, 'source' => 'link']);

    $payment = $this->makePayment(['amount_cent' => 500, ...match ($role) {
        'upsell' => ['parent_payment_id' => $first->id],
        'cycle' => ['meta' => ['cycle_of' => ['first_payment_id' => $first->id]]],
        default => [],
    }], [
        ['amount_cent' => 5000, 'discount_cent' => 5000],
        ['product' => 'shipping:dhl', 'name' => 'DHL', 'amount_cent' => 500, 'kind' => PaymentItem::KIND_SHIPPING],
    ]);

    if ($role === 'first') {
        Referral::query()->create(['partner_id' => Referral::query()->sole()->partner_id, 'payment_id' => $payment->id, 'source' => 'link']);
    }

    $this->pay($payment);
    expect(Commission::query()->count())->toBe(0);
})->with(['first', 'upsell', 'cycle']);
