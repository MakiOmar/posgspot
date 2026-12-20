<?php

namespace Modules\InstallmentCredit\Listeners;

use App\Events\TransactionPaymentAdded;
use Modules\InstallmentCredit\Utils\InstallmentCreditUtil;

class CreateReceivableFromPayment
{
    public function handle(TransactionPaymentAdded $event)
    {
        try {
            $util = new InstallmentCreditUtil();
            $payment = $event->transactionPayment;
            $transaction = ! empty($payment->transaction_id)
                ? \App\Transaction::find($payment->transaction_id)
                : null;

            if (! empty($transaction) && $transaction->type === 'sell') {
                $util->syncReceivablesForSellTransaction($transaction->fresh(['payment_lines']));

                return;
            }

            $util->createReceivableFromPayment($payment, $transaction);
        } catch (\Throwable $e) {
            \Log::error('InstallmentCredit CreateReceivableFromPayment: '.$e->getMessage());
        }
    }
}
