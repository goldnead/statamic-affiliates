<?php

use Goldnead\Affiliates\Models\Commission;
use Goldnead\Affiliates\Models\JvContract;
use Goldnead\Affiliates\Support\Payouts;
use Goldnead\StatamicPayments\Events\RefundReversed;
use Goldnead\StatamicPayments\Models\PaymentItem;
use Goldnead\StatamicPayments\Support\Refunds;
use Illuminate\Support\Facades\Log;

/*
 * A joint-venture commission does not say which lines it was for. Giving it
 * back in part needs the contract as it was when the sale was booked.
 */

beforeEach(function () {
    class_exists(RefundReversed::class) || $this->markTestSkipped('payments before 1.33 has no refunds by line');

    config()->set('affiliates.commissions.hold_days', 0);
    config()->set('affiliates.payouts.minimum_cent', 0);

    // A course and a book for 100 € each; the contract pays 50 % on the book only.
    JvContract::query()->create(['partner_id' => $this->makePartner()->id, 'name' => 'Buch', 'products' => ['buch'], 'percent' => 50]);
    $this->payment = $this->makePayment(['amount_cent' => 20000], [
        [],
        ['product' => 'buch', 'name' => 'Buch', 'kind' => PaymentItem::KIND_BUMP],
    ]);
    $this->pay($this->payment);
    expect(Commission::query()->sole()->amount_cent)->toBe(5000);

    $this->total = fn (): int => (int) Commission::query()->get()->sum(fn (Commission $c) => $c->payableCent());
    $this->payOut = fn () => app(Payouts::class)->markPaid(app(Payouts::class)->build()->sole());
    $this->refund = fn (string $product) => app(Refunds::class)->record($this->payment->fresh(), 10000, 're_'.$product, [[
        'payment_item_id' => $this->payment->items()->where('product', $product)->value('id'), 'quantity' => 1, 'amount_cent' => 10000,
    ]]);
    $this->fail = fn (string $product) => app(Refunds::class)->releaseFailed($this->payment->fresh(), ['id' => 're_'.$product, 'amount' => 10000]);
    $this->change = function (string $how): void {
        $this->travel(1)->minutes();
        $contract = JvContract::query()->sole();

        match ($how) {
            'switched off' => $contract->update(['active' => false]),
            'deleted' => $contract->delete(),
            'other product, same price' => $contract->update(['products' => ['kurs']]),
            'all products, half the percentage' => $contract->update(['products' => [], 'percent' => 25]),
        };
    };
});

dataset('changes', ['switched off', 'deleted', 'other product, same price', 'all products, half the percentage']);
dataset('jv paid out', ['before the payout' => false, 'after the payout' => true]);

it('gives nothing back because the contract changed', function (string $how, bool $paidOut, bool $otherFails) {
    $paidOut && ($this->payOut)();
    ($this->refund)('buch');
    $otherFails && ($this->refund)('kurs');
    expect(($this->total)())->toBe(0);

    ($this->change)($how);
    Log::spy();
    $otherFails && ($this->fail)('kurs');

    // Twice: catching up again must not add anything either.
    foreach ([1, 2] as $run) {
        $this->artisan('affiliates:book', ['payment' => $this->payment->id, '--reverse' => true])->assertSuccessful();
        expect(($this->total)())->toBe(0);
    }

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []) => ($context['payment_id'] ?? null) === $this->payment->id);
})->with('changes')->with('jv paid out')->with(['nothing failed' => false, 'the other refund failed' => true]);

it('gives the whole share back once nothing is refunded, whatever became of the contract', function (string $how, bool $paidOut) {
    $paidOut && ($this->payOut)();
    ($this->refund)('buch');
    ($this->change)($how);

    ($this->fail)('buch');

    expect(($this->total)())->toBe(5000);
})->with('changes')->with('jv paid out');

it('gives the share of the failed line back while another stays refunded', function (bool $paidOut) {
    $paidOut && ($this->payOut)();
    ($this->refund)('kurs');
    ($this->refund)('buch');
    expect(($this->total)())->toBe(0);

    ($this->fail)('buch');

    expect(($this->total)())->toBe(5000);
})->with('jv paid out');
