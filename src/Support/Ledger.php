<?php

namespace Goldnead\Affiliates\Support;

use Closure;
use Goldnead\Affiliates\Events\CommissionEarned;
use Goldnead\Affiliates\Events\CommissionReversed;
use Goldnead\Affiliates\Integrations\PaymentsBridge;
use Goldnead\Affiliates\Models\Commission;
use Goldnead\Affiliates\Models\JvContract;
use Goldnead\Affiliates\Models\Partner;
use Goldnead\Affiliates\Models\Payout;
use Goldnead\Affiliates\Models\Rate;
use Goldnead\Affiliates\Models\Referral;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Books, reverses and releases commissions.
 *
 * Every write is keyed ({@see Commission::$dedupe_key}), so booking the same
 * payment twice books it once, and a refund applied twice takes back once.
 */
class Ledger
{
    public function __construct(protected Attribution $attribution) {}

    /**
     * Everything a paid sale earns: the referring partner's commission and
     * every joint venture that covers it.
     *
     * `$settle` gets the ids of the new rows and takes back what was refunded
     * before this booking. It runs before anybody is told, so the partner reads
     * what is left. Call it in one transaction with the booking.
     *
     * @param  (Closure(list<int>): void)|null  $settle
     * @return list<Commission> the rows booked now
     */
    public function book(Sale $sale, ?Closure $settle = null): array
    {
        $booked = [];
        $jvPartners = [];

        $referral = $this->attribution->forSale($sale);
        $partner = $referral ? Partner::query()->acrossBrands()->find($referral->partner_id) : null;

        $contracts = JvContract::query()->acrossBrands()->where('active', true)->get();

        foreach ($contracts as $contract) {
            if (! Brands::same($contract->brand_id, $sale->brandId)) {
                continue;
            }

            $jvPartner = Partner::query()->acrossBrands()->find($contract->partner_id);

            if ($jvPartner === null || ! $jvPartner->isActive()) {
                continue;
            }

            $row = Brands::runFor($contract->brand_id, fn () => $this->bookJv($jvPartner, $contract, $sale));

            if ($row !== null) {
                $booked[] = $row;
            }

            // A contract that covers the sale counts even when this delivery
            // found it already booked: the stacking rule must not depend on
            // whether PaymentPaid arrived once or twice.
            if ($row !== null || $this->jvCovers($contract, $sale)) {
                $jvPartners[] = $jvPartner->getKey();
            }
        }

        if ($referral !== null && $partner !== null && $sale->role === Sale::ROLE_FIRST && $this->isSelfReferral($partner, $sale) && ! $referral->self_purchase) {
            $referral->forceFill(['self_purchase' => true])->save();
        }

        if ($partner !== null && ! $partner->isActive()) {
            Log::info('statamic-affiliates: a referral names a partner who is not active; nothing is booked for it.', [
                'partner_id' => $partner->getKey(),
                'payment_id' => $sale->paymentId,
                'status' => $partner->status,
            ]);
        }

        if ($partner !== null && $partner->isActive() && ! $this->isSelfReferral($partner, $sale)) {
            $stack = (bool) Brands::runFor($partner->brand_id, fn () => config('affiliates.jv.stack_with_referral', false));

            // A joint-venture partner already has their share of this sale.
            // Paying the referral on top would pay them twice for one buyer.
            if ($stack || ! in_array($partner->getKey(), $jvPartners, true)) {
                $booked = [...$booked, ...Brands::runFor($partner->brand_id, fn () => $this->bookReferral($partner, $sale))];
            }
        }

        if ($settle !== null) {
            $settle(array_map(fn (Commission $c) => (int) $c->getKey(), $booked));
        }

        foreach ($booked as $commission) {
            $this->announce($commission->refresh());
        }

        return $booked;
    }

    /**
     * Tell the partner and the receivers about a commission, once it is
     * committed: a mail must not hold the payment's lock, nor go out for a
     * booking that is rolled back. Nothing is said about one that earns nothing.
     *
     * Never throws. After a failed refund this runs at the end of payments' own
     * transaction, where nobody here could catch it any more.
     */
    protected function announce(Commission $commission): void
    {
        if ($commission->payableCent() <= 0) {
            return;
        }

        DB::afterCommit(function () use ($commission): void {
            try {
                CommissionEarned::dispatch($commission);

                if ($commission->reversed_cent > 0) {
                    CommissionReversed::dispatch($commission);
                }
            } catch (Throwable $e) {
                Log::error('statamic-affiliates: a commission is booked, but a listener failed when it was announced.', [
                    'payment_id' => $commission->payment_id,
                    'commission_id' => $commission->getKey(),
                    'exception' => $e,
                ]);
            }
        });
    }

    /**
     * Take back what a refund or chargeback undid. `$refundedCent` is the
     * running total refunded on the payment, so applying the same refund twice
     * changes nothing. `$lines` says how much of each payment item went back,
     * where that is known. `$unannounced` are rows booked in this transaction:
     * {@see book()} tells about them afterwards.
     *
     * @param  array<int, array{product: string, kind: string, total_cent: int, share: float}>  $lines
     * @param  list<int>  $unannounced
     */
    public function reverse(int $paymentId, int $paymentAmountCent, int|float $refundedCent, string $reason, array $lines = [], array $unannounced = []): void
    {
        if ($paymentAmountCent <= 0) {
            return;
        }

        $share = min(1, max(0, $refundedCent / $paymentAmountCent));

        // A sale refunded in full is no sale in the partner's figures.
        if ($share >= 1) {
            Referral::query()->acrossBrands()
                ->where('payment_id', $paymentId)
                ->whereNull('refunded_at')
                ->update(['refunded_at' => now()]);
        }

        $rows = Commission::query()
            ->acrossBrands()
            ->where('payment_id', $paymentId)
            ->where('kind', '!=', Commission::KIND_CLAWBACK)
            ->get();

        foreach ($rows as $commission) {
            $own = $share >= 1 ? 1 : $this->refundedShare($commission, $share, $lines);
            $target = (int) round($commission->amount_cent * $own);

            $new = in_array((int) $commission->getKey(), $unannounced, true);

            DB::transaction(function () use ($commission, $target, $own, $reason, $new): void {
                $fresh = Commission::query()->acrossBrands()->lockForUpdate()->find($commission->getKey());

                if ($fresh === null) {
                    return;
                }

                if ($fresh->status === Commission::STATUS_PAID) {
                    $this->clawBack($fresh, $target, $reason);

                    return;
                }

                if ($target <= $fresh->reversed_cent) {
                    return;
                }

                $full = $own >= 1 || $target >= $fresh->amount_cent;

                $fresh->forceFill([
                    'reversed_cent' => min($fresh->amount_cent, $target),
                    'status' => $full ? Commission::STATUS_REVERSED : $fresh->status,
                    'reversed_at' => now(),
                    // Nobody heard of it yet; restore() announces it if it earns after all.
                    'reason' => $new && $full && $reason === 'refund' ? Commission::REASON_UNANNOUNCED : $reason,
                ])->save();

                // Listed but not yet paid: the open list owes less now.
                Payout::refreshTotals($fresh->payout_id);

                if (! $new) {
                    CommissionReversed::dispatch($fresh);
                }
            });
        }
    }

    /**
     * Give back what a refund took that then failed at the provider.
     * `$refundedCent` is the running total still refunded, so applying the
     * same failure twice changes nothing.
     *
     * Only what a refund took comes back: a commission cancelled by hand or
     * charged back stays as it is. The caller leaves out charged-back payments,
     * since a chargeback after a full refund finds nothing left to mark.
     *
     * @param  array<int, array{product: string, kind: string, total_cent: int, share: float}>  $lines
     * @return int how many commissions got something back
     */
    public function restore(int $paymentId, int $paymentAmountCent, int|float $refundedCent, array $lines = []): int
    {
        if ($paymentAmountCent <= 0) {
            return 0;
        }

        $share = min(1, max(0, $refundedCent / $paymentAmountCent));

        // No longer refunded in full: a sale in the partner's figures again.
        if ($share < 1) {
            Referral::query()->acrossBrands()
                ->where('payment_id', $paymentId)
                ->whereNotNull('refunded_at')
                ->update(['refunded_at' => null]);
        }

        $rows = Commission::query()
            ->acrossBrands()
            ->where('payment_id', $paymentId)
            ->where('kind', '!=', Commission::KIND_CLAWBACK)
            ->get();

        $restored = 0;

        foreach ($rows as $commission) {
            // Nothing refunded, or no lines known: the contract has no say.
            if ($share > 0 && $share < 1 && $lines !== [] && ! $this->contractAsBooked($commission, $lines)) {
                Log::warning('statamic-affiliates: the contract of a joint-venture commission changed since the sale, so its part of a refund is unknown; nothing was given back. Check it by hand.', [
                    'payment_id' => $paymentId,
                    'commission_id' => $commission->getKey(),
                    'jv_contract_id' => $commission->jv_contract_id,
                ]);

                continue;
            }

            $own = $share >= 1 ? 1 : $this->refundedShare($commission, $share, $lines);
            $target = (int) round($commission->amount_cent * $own);

            $restored += (int) DB::transaction(function () use ($commission, $target): bool {
                $fresh = Commission::query()->acrossBrands()->lockForUpdate()->find($commission->getKey());

                if ($fresh === null) {
                    return false;
                }

                if ($fresh->status === Commission::STATUS_PAID) {
                    return $this->credit($fresh, $target);
                }

                $unannounced = $fresh->reason === Commission::REASON_UNANNOUNCED;

                if ((! $unannounced && $fresh->reason !== 'refund') || $target >= $fresh->reversed_cent) {
                    return false;
                }

                // Back to where the hold period left it; release() moves on
                // what became due in the meantime.
                $open = $fresh->approved_at === null ? Commission::STATUS_PENDING : Commission::STATUS_APPROVED;

                $fresh->forceFill([
                    'reversed_cent' => $target,
                    'status' => $fresh->status === Commission::STATUS_REVERSED ? $open : $fresh->status,
                    'reversed_at' => $target > 0 ? $fresh->reversed_at : null,
                    'reason' => $target > 0 ? 'refund' : null,
                ])->save();

                // Listed but not yet paid: the open list owes more now.
                Payout::refreshTotals($fresh->payout_id);

                if ($unannounced) {
                    $this->announce($fresh);
                }

                return true;
            });
        }

        return $restored;
    }

    /**
     * How much of what earned this commission went back: its own line where it
     * has one, the lines its contract covers for a joint venture, the whole
     * sale otherwise.
     *
     * @param  array<int, array{product: string, kind: string, total_cent: int, share: float}>  $lines
     */
    protected function refundedShare(Commission $commission, float $share, array $lines): float
    {
        if ($commission->kind === Commission::KIND_JV) {
            // ponytail: weighed by today's contract, the row keeps no lines. A
            // contract ended since then falls back to the share of the sale.
            $contract = JvContract::query()->acrossBrands()->find($commission->jv_contract_id);
            $weights = $contract === null ? [] : $this->jvWeights($contract, $commission, $lines);
            $earned = array_sum($weights);
            $back = 0;

            foreach ($weights as $id => $weight) {
                $back += $weight * $lines[$id]['share'];
            }

            return $earned > 0 ? $back / $earned : $share;
        }

        // A fixed commission is for the sale; the line it sits on is only the first.
        if ($commission->kind === Commission::KIND_SALE && $commission->rate === Rate::TYPE_FIXED) {
            return $share;
        }

        return $lines[$commission->payment_item_id]['share'] ?? $share;
    }

    /**
     * Whether today's contract still says what this joint-venture commission
     * was booked for. Untouched since, and it adds up to the booked amount:
     * the sum alone would accept another product at the same price, the date
     * alone a changed VAT rate.
     *
     * @param  array<int, array{product: string, kind: string, total_cent: int, share: float}>  $lines
     */
    protected function contractAsBooked(Commission $commission, array $lines): bool
    {
        if ($commission->kind !== Commission::KIND_JV) {
            return true;
        }

        $contract = JvContract::query()->acrossBrands()->find($commission->jv_contract_id);

        return $contract?->updated_at !== null && $commission->created_at !== null
            && $contract->updated_at->lte($commission->created_at)
            && array_sum($this->jvWeights($contract, $commission, $lines)) === $commission->amount_cent;
    }

    /**
     * What each covered line earned under the contract, keyed as `$lines`.
     *
     * @param  array<int, array{product: string, kind: string, total_cent: int, share: float}>  $lines
     * @return array<int, int>
     */
    protected function jvWeights(JvContract $contract, Commission $commission, array $lines): array
    {
        $covered = array_filter($lines, fn (array $line) => $contract->covers($line['product'], $commission->sold_at ?? Carbon::now()));

        // The VAT rate is the brand's, as it was when booking.
        return Brands::runFor($contract->brand_id, fn () => array_map(
            fn (array $line) => $this->jvAmount($contract, $line['kind'], $line['total_cent']), $covered,
        ));
    }

    /**
     * Cancel one commission by hand, from the Control Panel.
     *
     * @return bool false when nothing was cancelled: a claw-back row is the
     *              counter-entry of a paid commission and is not cancelled itself,
     *              and a reversed one is already gone.
     */
    public function cancel(Commission $commission, string $reason = 'manual'): bool
    {
        if ($commission->kind === Commission::KIND_CLAWBACK) {
            return false;
        }

        $done = DB::transaction(function () use ($commission, $reason): ?Commission {
            // Match the refund catch-up lock order. Otherwise its repeatable-read
            // snapshot may predate the manual claw-back even after it waits for us.
            if ($commission->payment_id !== null && PaymentsBridge::available()) {
                $payment = PaymentsBridge::PAYMENT;
                $payment::query()->lockForUpdate()->find($commission->payment_id);
            }

            // Read afresh under a lock: a payout build may have listed the
            // commission since the caller loaded it.
            $fresh = Commission::query()->acrossBrands()->lockForUpdate()->find($commission->getKey());

            if ($fresh === null || $fresh->kind === Commission::KIND_CLAWBACK || $fresh->status === Commission::STATUS_REVERSED) {
                return null;
            }

            if ($fresh->status === Commission::STATUS_PAID) {
                return $this->clawBack($fresh, $fresh->amount_cent, $reason) ? $fresh : null;
            }

            $payoutId = $fresh->payout_id;

            $fresh->forceFill([
                'reversed_cent' => $fresh->amount_cent,
                'status' => Commission::STATUS_REVERSED,
                'reversed_at' => now(),
                'reason' => $reason,
                'payout_id' => null,
            ])->save();

            Payout::refreshTotals($payoutId);

            return $fresh;
        });

        if ($done === null) {
            return false;
        }

        if ($done->status === Commission::STATUS_REVERSED) {
            CommissionReversed::dispatch($done);
        }

        return true;
    }

    /**
     * Move every commission whose hold period is over to approved.
     *
     * @return int how many
     */
    public function release(?Carbon $now = null): int
    {
        $now ??= Carbon::now();

        return Commission::query()
            ->acrossBrands()
            ->where('status', Commission::STATUS_PENDING)
            ->where('available_at', '<=', $now)
            ->update(['status' => Commission::STATUS_APPROVED, 'approved_at' => $now, 'updated_at' => $now]);
    }

    /** @return list<Commission> */
    protected function bookReferral(Partner $partner, Sale $sale): array
    {
        // Only the postage was paid. Nothing sold, so no fixed commission either.
        if ($sale->lines === []) {
            return [];
        }

        $booked = [];

        if ($sale->role === Sale::ROLE_UPSELL) {
            $rate = $this->rateFor($sale->product);

            if (! $rate['upsells']) {
                return [];
            }

            $amount = $this->amount($rate, $partner, $this->net($sale->amountCent), $rate['percent']);
            $row = $this->write($partner, $sale, Commission::KIND_UPSELL, null, $sale->product, $this->net($sale->amountCent), $amount, null, null, $this->describe($rate, $partner, $rate['percent']));

            return $row ? [$row] : [];
        }

        if ($sale->isRecurring()) {
            $rate = $this->rateFor($sale->product);
            $cycle = $this->nextCycle($partner, $sale);

            if ($rate['recurring'] === Rate::RECURRING_NONE
                || ($rate['recurring'] === Rate::RECURRING_LIMITED && $cycle > (int) ($rate['recurring_times'] ?? 0))) {
                return [];
            }

            $percent = $rate['recurring_percent'] ?? $rate['percent'];
            $amount = $this->amount($rate, $partner, $this->net($sale->amountCent), $percent, false);
            // A plan switch earns within the commissioned period, but carries
            // no cycle number: it is not a renewal and uses up no slot.
            $row = $this->write($partner, $sale, Commission::KIND_RECURRING, null, $sale->product, $this->net($sale->amountCent), $amount, $sale->role === Sale::ROLE_SWITCH ? null : $cycle, null, $this->describe($rate, $partner, $percent, false));

            return $row ? [$row] : [];
        }

        $fixedTaken = false;

        foreach ($sale->lines as $line) {
            $rate = $this->rateFor($line['product']);
            $base = $this->net($line['total_cent']);

            if ($line['kind'] === 'bump') {
                if (! $rate['bumps']) {
                    continue;
                }

                $percent = $rate['bump_percent'] ?? $rate['percent'];
                $amount = $this->amount($rate, $partner, $base, $percent, false);
                $row = $this->write($partner, $sale, Commission::KIND_BUMP, $line['id'], $line['product'], $base, $amount, null, null, $this->describe($rate, $partner, $percent, false));
            } else {
                // A fixed commission is paid once per sale, not once per line.
                if ($rate['type'] === Rate::TYPE_FIXED && $fixedTaken) {
                    continue;
                }

                $fixedTaken = $fixedTaken || $rate['type'] === Rate::TYPE_FIXED;
                $amount = $this->amount($rate, $partner, $base, $rate['percent']);
                $row = $this->write($partner, $sale, Commission::KIND_SALE, $line['id'], $line['product'], $base, $amount, null, null, $this->describe($rate, $partner, $rate['percent']));
            }

            if ($row !== null) {
                $booked[] = $row;
            }
        }

        return $booked;
    }

    protected function jvCovers(JvContract $contract, Sale $sale): bool
    {
        if ($sale->isRecurring() && ! $contract->recurring) {
            return false;
        }

        foreach ($sale->lines as $line) {
            if ($contract->covers($line['product'], $sale->paidAt)) {
                return true;
            }
        }

        return false;
    }

    protected function bookJv(Partner $partner, JvContract $contract, Sale $sale): ?Commission
    {
        if ($sale->isRecurring() && ! $contract->recurring) {
            return null;
        }

        $base = 0;
        $amount = 0;

        foreach ($sale->lines as $line) {
            if (! $contract->covers($line['product'], $sale->paidAt)) {
                continue;
            }

            $base += $this->net($line['total_cent']);
            $amount += $this->jvAmount($contract, $sale->role === Sale::ROLE_UPSELL ? 'upsell' : $line['kind'], $line['total_cent']);
        }

        if ($base === 0) {
            return null;
        }

        return $this->write($partner, $sale, Commission::KIND_JV, null, $sale->product, $base, $amount, null, $contract, Percent::plain($contract->percent));
    }

    /** What one line earns a joint-venture partner. Booked and taken back alike. */
    protected function jvAmount(JvContract $contract, string $kind, int $totalCent): int
    {
        $percent = match ($kind) {
            'upsell' => $contract->upsell_percent,
            'bump' => $contract->bump_percent,
            default => null,
        } ?? $contract->percent;

        return (int) round($this->net($totalCent) * (float) $percent / 100);
    }

    /**
     * The rate that applies to a product, as a plain array: its own row when
     * there is an active one, the configured default otherwise.
     *
     * @return array{type: string, percent: float|null, amount_cent: int|null, recurring: string, recurring_times: int|null, recurring_percent: float|null, bumps: bool, bump_percent: float|null, upsells: bool}
     */
    public function rateFor(string $product): array
    {
        $row = Rate::query()->where('product', $product)->where('active', true)->first();

        if ($row !== null) {
            return [
                'type' => $row->type,
                'percent' => $row->percent !== null ? (float) $row->percent : null,
                'amount_cent' => $row->amount_cent,
                'recurring' => $row->recurring,
                'recurring_times' => $row->recurring_times,
                'recurring_percent' => $row->recurring_percent !== null ? (float) $row->recurring_percent : null,
                'bumps' => $row->bumps,
                'bump_percent' => $row->bump_percent !== null ? (float) $row->bump_percent : null,
                'upsells' => $row->upsells,
            ];
        }

        $default = (array) config('affiliates.commissions.default', []);

        return [
            'type' => ($default['type'] ?? Rate::TYPE_PERCENT) === Rate::TYPE_FIXED ? Rate::TYPE_FIXED : Rate::TYPE_PERCENT,
            'percent' => isset($default['percent']) && is_numeric($default['percent']) ? (float) $default['percent'] : null,
            'amount_cent' => isset($default['amount_cent']) && is_numeric($default['amount_cent']) ? (int) $default['amount_cent'] : null,
            'recurring' => in_array($default['recurring'] ?? null, [Rate::RECURRING_LIMITED, Rate::RECURRING_ALWAYS], true) ? $default['recurring'] : Rate::RECURRING_NONE,
            'recurring_times' => isset($default['recurring_times']) && is_numeric($default['recurring_times']) ? (int) $default['recurring_times'] : null,
            'recurring_percent' => null,
            'bumps' => (bool) ($default['bumps'] ?? false),
            'bump_percent' => null,
            'upsells' => (bool) ($default['upsells'] ?? false),
        ];
    }

    /** The amount less VAT at the configured rate. */
    public function net(int $grossCent): int
    {
        $vat = (float) config('affiliates.commissions.vat_percent', 0);

        return $vat > 0 ? (int) round($grossCent * 100 / (100 + $vat)) : $grossCent;
    }

    /** @param  array<string, mixed>  $rate */
    protected function amount(array $rate, Partner $partner, int $base, ?float $percent, bool $main = true): int
    {
        if ($rate['type'] === Rate::TYPE_FIXED) {
            return max(0, (int) ($rate['amount_cent'] ?? 0));
        }

        return max(0, (int) round($base * $this->effectivePercent($partner, $percent, $main) / 100));
    }

    /** @param  array<string, mixed>  $rate */
    protected function describe(array $rate, Partner $partner, ?float $percent, bool $main = true): string
    {
        if ($rate['type'] === Rate::TYPE_FIXED) {
            return 'fixed';
        }

        return Percent::plain($this->effectivePercent($partner, $percent, $main));
    }

    /**
     * A partner's own percentage replaces the main rate of a sale (and of an
     * upsell, which is a sale of its own). Bump and renewal rates stay the
     * product's unless `commissions.partner_rate` is `all`: a VIP rate on the
     * course is not a promise about every add-on and every month after.
     */
    protected function effectivePercent(Partner $partner, ?float $percent, bool $main): float
    {
        $all = config('affiliates.commissions.partner_rate', 'main') === 'all';

        if ($partner->commission_percent !== null && ($main || $all)) {
            return (float) $partner->commission_percent;
        }

        return (float) $percent;
    }

    protected function isSelfReferral(Partner $partner, Sale $sale): bool
    {
        if (Brands::runFor($partner->brand_id, fn () => (bool) config('affiliates.commissions.self_referral', false))) {
            return false;
        }

        return $sale->email !== null && mb_strtolower(trim($sale->email)) === mb_strtolower(trim($partner->email));
    }

    /** Which renewal this is, counted per partner and first payment. */
    protected function nextCycle(Partner $partner, Sale $sale): int
    {
        $existing = Commission::query()->acrossBrands()
            ->where('partner_id', $partner->getKey())
            ->where('origin_payment_id', $sale->originId())
            ->where('kind', Commission::KIND_RECURRING)
            // Counted: paid renewals that were not refunded. A plan switch
            // (no cycle number) and a refunded renewal free no money, so they
            // use up none of "the first n" either.
            ->whereNotNull('cycle')
            ->where('status', '!=', Commission::STATUS_REVERSED)
            ->where('payment_id', '!=', $sale->paymentId)
            ->count();

        return $existing + 1;
    }

    protected function write(
        Partner $partner,
        Sale $sale,
        string $kind,
        ?int $itemId,
        string $product,
        int $base,
        int $amount,
        ?int $cycle,
        ?JvContract $contract,
        string $rateLabel,
    ): ?Commission {
        if ($amount <= 0) {
            return null;
        }

        $key = implode(':', [$sale->paymentId, $partner->getKey(), $kind, $itemId ?? 0, $contract?->getKey() ?? 0]);

        if (Commission::query()->acrossBrands()->where('dedupe_key', $key)->exists()) {
            return null;
        }

        $hold = max(0, (int) config('affiliates.commissions.hold_days', 30));
        $available = $sale->paidAt->copy()->addDays($hold);
        $due = $available->lte(Carbon::now());

        try {
            return Commission::query()->create([
                'brand_id' => $partner->brand_id,
                'partner_id' => $partner->getKey(),
                'payment_id' => $sale->paymentId,
                'payment_item_id' => $itemId,
                'origin_payment_id' => $sale->originId(),
                'jv_contract_id' => $contract?->getKey(),
                'kind' => $kind,
                'product' => $product,
                'cycle' => $cycle,
                'base_cent' => $base,
                'amount_cent' => $amount,
                'currency' => $sale->currency,
                'status' => $due ? Commission::STATUS_APPROVED : Commission::STATUS_PENDING,
                'approved_at' => $due ? Carbon::now() : null,
                'rate' => $rateLabel,
                'sold_at' => $sale->paidAt,
                'available_at' => $available,
                'dedupe_key' => $key,
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * A commission already paid out cannot be edited; what the refund takes
     * back becomes a negative row that the next payout list deducts.
     */
    protected function clawBack(Commission $paid, int $target, string $reason): bool
    {
        // Only what went out can come back: a share reversed before the
        // payout (reversed_cent) was never paid, what earlier claw-backs took
        // (negative) is not taken twice, and what a failed refund gave back
        // (positive) can be taken again.
        $delta = $target - $paid->reversed_cent + (int) $this->counterEntries($paid)->sum('amount_cent');

        if ($delta <= 0) {
            return false;
        }

        CommissionReversed::dispatch($this->counterEntry($paid, -$delta, $target, $reason));

        return true;
    }

    /**
     * The other direction: a refund that failed after the payout becomes a
     * positive row the next payout list adds.
     */
    protected function credit(Commission $paid, int $target): bool
    {
        $entries = $this->counterEntries($paid);

        // Cancelled by hand or charged back: that stands, whatever the refund did.
        if ($entries->contains(fn (Commission $c) => ! in_array($c->reason, ['refund', 'refund_reversed'], true))) {
            return false;
        }

        $delta = $paid->reversed_cent - $target - (int) $entries->sum('amount_cent');

        if ($delta <= 0) {
            return false;
        }

        $this->counterEntry($paid, $delta, $target, 'refund_reversed');

        return true;
    }

    /** @return Collection<int, Commission> */
    protected function counterEntries(Commission $paid): Collection
    {
        return Commission::query()->acrossBrands()->where('reverses_id', $paid->getKey())->get();
    }

    protected function counterEntry(Commission $paid, int $amount, int $target, string $reason): Commission
    {
        return Commission::query()->create([
            'brand_id' => $paid->brand_id,
            'partner_id' => $paid->partner_id,
            'payment_id' => $paid->payment_id,
            'origin_payment_id' => $paid->origin_payment_id,
            'jv_contract_id' => $paid->jv_contract_id,
            'reverses_id' => $paid->getKey(),
            'kind' => Commission::KIND_CLAWBACK,
            'product' => $paid->product,
            'base_cent' => 0,
            'amount_cent' => $amount,
            'currency' => $paid->currency,
            'status' => Commission::STATUS_APPROVED,
            'approved_at' => now(),
            'available_at' => now(),
            'sold_at' => $paid->sold_at,
            'reason' => $reason,
            // Numbered: refund, failure and refund again reach the same target.
            'dedupe_key' => 'clawback:'.$paid->getKey().':'.$target.':'.$this->counterEntries($paid)->count(),
        ]);
    }
}
