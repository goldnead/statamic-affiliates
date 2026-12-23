<?php

use Goldnead\Affiliates\Models\Commission;
use Goldnead\Affiliates\Models\Referral;
use Goldnead\Affiliates\Support\Ledger;
use Goldnead\Affiliates\Support\Payouts;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Refunds;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

// Standalone only. The fixture must be committed so both sessions see it.
it('keeps the paid commission cancelled when a missed refund reversal catches up', function () {
    if (getenv('ISOLATED_CANCEL_TEST') !== 'yes' || DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Requires a disposable MySQL database');
    }
    config()->set('affiliates.commissions.hold_days', 0);
    config()->set('affiliates.payouts.minimum_cent', 0);
    $payment = $this->makePayment();
    Referral::query()->create(['partner_id' => $this->makePartner()->id, 'payment_id' => $payment->id, 'source' => 'link']);
    $this->pay($payment);
    app(Payouts::class)->markPaid(app(Payouts::class)->build()->sole());
    $commission = Commission::query()->sole();
    app(Refunds::class)->record($payment->fresh(), 2500, 're_1');
    Payment::query()->whereKey($payment->id)->update(['refunded_cent' => 0]);
    $total = fn () => (int) Commission::query()->get()->sum(fn ($c) => $c->payableCent());
    expect($total())->toBe(2250);
    $a = DB::getDefaultConnection();
    DB::commit();
    config()->set('database.connections.cancel', config('database.connections.'.$a));
    DB::setDefaultConnection('cancel');
    $b = DB::connection();
    $b->beginTransaction();
    expect(app(Ledger::class)->cancel(Commission::findOrFail($commission->id)))->toBeTrue();
    DB::setDefaultConnection($a);
    DB::beginTransaction();
    try {
        Payment::query()->lock('for update nowait')->findOrFail($payment->id);
        // Old path. Commit the cancellation after the consistent read.
        DB::listen(function ($q) use ($b, $a, $commission) {
            if ($q->connectionName === $a && $b->transactionLevel() && str_starts_with($q->sql, 'select') && str_contains($q->sql, $commission->getTable()) && ! str_contains($q->sql, 'for update')) {
                $b->commit();
            }
        });
    } catch (QueryException $e) {
        expect($e->errorInfo[1])->toBe(3572);
        $b->commit();
    }
    $this->artisan('affiliates:book', ['payment' => $payment->id, '--reverse' => true])->run();
    expect($b->transactionLevel())->toBe(0);
    DB::commit();
    DB::beginTransaction();
    expect($total())->toBe(0);
});
