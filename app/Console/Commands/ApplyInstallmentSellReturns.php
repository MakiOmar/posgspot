<?php

namespace App\Console\Commands;

use App\Transaction;
use Illuminate\Console\Command;
use Modules\InstallmentCredit\Entities\InstallmentReceivable;
use Modules\InstallmentCredit\Utils\InstallmentCreditUtil;

/**
 * Re-sync pending installment receivables whose sale already has a sell return.
 * Paid full returns cancel the pending row; paid partial BNPL refunds reduce it.
 */
class ApplyInstallmentSellReturns extends Command
{
    protected $signature = 'installment:apply-sell-returns
                            {--invoice= : Limit to one sell invoice number}
                            {--business= : Limit lookup to business_id}
                            {--dry-run : List matching pending receivables without changing them}';

    protected $description = 'Cancel or reduce pending installment receivables for paid sell returns.';

    public function handle(InstallmentCreditUtil $util): int
    {
        if (! $util->isInstalled()) {
            $this->error('Installment Credit module is not installed.');

            return self::FAILURE;
        }

        $query = InstallmentReceivable::query()
            ->where('status', 'pending')
            ->whereNotNull('transaction_id')
            ->whereIn('transaction_id', function ($q) {
                $q->select('return_parent_id')
                    ->from('transactions')
                    ->where('type', 'sell_return')
                    ->whereNotNull('return_parent_id');
            });

        if ($this->option('business')) {
            $query->where('business_id', $this->option('business'));
        }

        if ($this->option('invoice')) {
            $invoice = (string) $this->option('invoice');
            $sellIds = Transaction::where('type', 'sell')
                ->where('invoice_no', $invoice)
                ->when($this->option('business'), fn ($q) => $q->where('business_id', $this->option('business')))
                ->pluck('id');
            $query->whereIn('transaction_id', $sellIds);
        }

        $receivables = $query->orderBy('id')->get(['id', 'invoice_no', 'transaction_id', 'due_amount', 'status']);
        if ($receivables->isEmpty()) {
            $this->info('No pending receivables linked to a sell return.');

            return self::SUCCESS;
        }

        $this->table(
            ['recv_id', 'invoice_no', 'transaction_id', 'due_amount', 'status'],
            $receivables->map(fn ($row) => [
                $row->id,
                $row->invoice_no,
                $row->transaction_id,
                $row->due_amount,
                $row->status,
            ])->all()
        );

        if ($this->option('dry-run')) {
            $this->comment('Dry run only — no receivables were changed.');

            return self::SUCCESS;
        }

        $sellIds = $receivables->pluck('transaction_id')->unique()->values();
        foreach ($sellIds as $sellId) {
            $util->syncReceivablesForSellId($sellId);
        }

        $this->info('Synced '.$sellIds->count().' sale(s).');

        return self::SUCCESS;
    }
}
