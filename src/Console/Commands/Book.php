<?php

namespace Goldnead\Affiliates\Console\Commands;

use Goldnead\Affiliates\Integrations\PaymentsBridge;
use Goldnead\Affiliates\Support\Ledger;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Books a paid payment again, for the case the listener logged a failure.
 * Idempotent: what is already booked stays as it is.
 */
class Book extends Command
{
    protected $signature = 'affiliates:book {payment : The statamic-payments payment id}
        {--reverse : Catch up a refund, a failed refund or a chargeback the listener missed}';

    protected $description = 'Book the commissions of a paid payment (again), or reverse them for a refunded one';

    public function handle(Ledger $ledger): int
    {
        if (! PaymentsBridge::available()) {
            $this->error('statamic-payments is not installed.');

            return self::FAILURE;
        }

        $class = PaymentsBridge::PAYMENT;
        $payment = $class::query()->find((int) $this->argument('payment'));

        if (! $payment instanceof Model || $payment->getAttribute('paid_at') === null) {
            $this->error('No paid payment with that id.');

            return self::FAILURE;
        }

        if ($this->option('reverse')) {
            return DB::transaction(fn (): int => $this->reverse($ledger, PaymentsBridge::locked($payment)));
        }

        // A refunded payment earns nothing: booking it now would pay a
        // commission on money that has been given back.
        if (PaymentsBridge::refundedInFull($payment)) {
            $this->error('The payment is refunded or charged back; nothing booked. Use --reverse to reverse commissions the refund event missed.');

            return self::FAILURE;
        }

        $this->info(count(PaymentsBridge::book($payment)).' commission(s) booked.');

        return self::SUCCESS;
    }

    protected function reverse(Ledger $ledger, Model $payment): int
    {
        $given = PaymentsBridge::given($payment);

        // A refund that failed since then: give back first, then take what
        // is still refunded. Both only move towards the payment's total.
        $restored = $payment->getAttribute('charged_back_at') !== null
            ? 0
            : $ledger->restore((int) $payment->getKey(), ...PaymentsBridge::goodsRefund($payment, $given));

        if ($restored > 0) {
            $this->info($restored.' commission(s) given back after a failed refund.');
        }

        if ($given <= 0 && $restored > 0) {
            return self::SUCCESS;
        }

        if ($given <= 0) {
            $this->error('The payment has no refund or chargeback recorded; nothing to reverse.');

            return self::FAILURE;
        }

        PaymentsBridge::settle($payment);

        $this->info('Commissions reversed for '.$given.' of '.(int) $payment->getAttribute('amount_cent').' cent.');

        return self::SUCCESS;
    }
}
