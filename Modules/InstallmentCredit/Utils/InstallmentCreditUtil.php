<?php

namespace Modules\InstallmentCredit\Utils;

use App\AccountTransaction;
use App\BusinessLocation;
use App\Transaction;
use App\Utils\ModuleUtil;
use App\Utils\TransactionUtil;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\InstallmentCredit\Entities\InstallmentCompany;
use Modules\InstallmentCredit\Entities\InstallmentReceivable;
use Modules\InstallmentCredit\Entities\InstallmentSettlement;
use Modules\InstallmentCredit\Entities\InstallmentSettlementLine;

class InstallmentCreditUtil
{
    protected $transactionUtil;

    protected $moduleUtil;

    public function __construct(TransactionUtil $transactionUtil = null, ModuleUtil $moduleUtil = null)
    {
        $this->transactionUtil = $transactionUtil ?: new TransactionUtil();
        $this->moduleUtil = $moduleUtil ?: new ModuleUtil();
    }

    public function isInstalled()
    {
        return $this->moduleUtil->isModuleInstalled('InstallmentCredit');
    }

    public function isBnplPaymentMethod($business_id, $method)
    {
        return InstallmentCompany::findByPaymentMethod($business_id, $method) !== null;
    }

    /**
     * All non-return payment lines on a sell that belong to a given installment company.
     *
     * @return \Illuminate\Support\Collection<int, \App\TransactionPayment>
     */
    public function bnplPaymentsForCompany($transaction, InstallmentCompany $company)
    {
        $transaction->loadMissing('payment_lines');
        $key = (string) $company->payment_method_key;

        return $transaction->payment_lines
            ->filter(function ($payment) use ($key) {
                return empty($payment->is_return)
                    && (string) $payment->method === $key;
            })
            ->values();
    }

    /**
     * Sum BNPL payment amounts for one company on a sell (supports multiple payment lines).
     */
    public function sumBnplDueAmountForCompany($transaction, InstallmentCompany $company): float
    {
        return (float) $this->bnplPaymentsForCompany($transaction, $company)->sum('amount');
    }

    /**
     * Manually create (or import) a pending receivable row.
     *
     * @param  array  $input  company_id|company_code, location_id|branch, invoice_no, invoice_date, due_date, due_amount, actual_received, notes
     * @return InstallmentReceivable
     *
     * @throws \Exception
     */
    public function createManualPendingReceivable($business_id, array $input, $mark_imported = false)
    {
        $company = null;
        if (! empty($input['company_id'])) {
            $company = InstallmentCompany::where('business_id', $business_id)->find($input['company_id']);
        } elseif (! empty($input['company_code'])) {
            $code = strtolower(trim((string) $input['company_code']));
            if (in_array($code, ['true', 'tru', '1'], true)) {
                $code = 'tru';
            }
            $company = InstallmentCompany::where('business_id', $business_id)
                ->where(function ($q) use ($code) {
                    $q->where('code', $code)->orWhereRaw('LOWER(name) = ?', [$code]);
                })
                ->first();
        }

        if (! $company) {
            throw new \Exception(__('installmentcredit::lang.company_required'));
        }

        $due_amount = (float) ($input['due_amount'] ?? 0);
        if ($due_amount <= 0) {
            throw new \Exception(__('installmentcredit::lang.invalid_due_amount'));
        }

        $actual_received = (float) ($input['actual_received'] ?? $input['actual_received_amount'] ?? $input['amount_received'] ?? 0);
        if ($actual_received < 0) {
            $actual_received = 0;
        }

        $location_id = $input['location_id'] ?? null;
        if (empty($location_id) && ! empty($input['branch'])) {
            $location_id = $this->resolveLocationId($business_id, $input['branch']);
        }

        $invoice_no = trim((string) ($input['invoice_no'] ?? ''));
        $invoice_date = $this->parseFlexibleDate($input['invoice_date'] ?? null);
        $due_date = $this->parseFlexibleDate($input['due_date'] ?? null);
        if (! $due_date && $invoice_date) {
            $due_date = self::dueDateFromInvoiceDate($invoice_date, (int) $company->default_settlement_days);
        }
        if (! $due_date) {
            $due_date = self::dueDateFromInvoiceDate(Carbon::today()->toDateString(), (int) $company->default_settlement_days);
        }
        if (! $invoice_date) {
            $invoice_date = Carbon::today()->toDateString();
        }

        $transaction_id = null;
        if ($invoice_no !== '') {
            $txn = Transaction::where('business_id', $business_id)
                ->where('type', 'sell')
                ->where('invoice_no', $invoice_no)
                ->first();
            $transaction_id = $txn->id ?? null;
            if ($txn && empty($location_id)) {
                $location_id = $txn->location_id;
            }
        }

        if ($invoice_no !== '' || $transaction_id) {
            $exists = InstallmentReceivable::where('business_id', $business_id)
                ->where('company_id', $company->id)
                ->where('status', 'pending')
                ->where(function ($q) use ($invoice_no, $transaction_id) {
                    if ($transaction_id) {
                        $q->where('transaction_id', $transaction_id);
                    } elseif ($invoice_no !== '') {
                        $q->where('invoice_no', $invoice_no);
                    } else {
                        $q->whereRaw('1=0');
                    }
                })
                ->exists();

            if ($exists) {
                throw new \Exception(__('installmentcredit::lang.duplicate_pending_invoice', ['invoice' => $invoice_no]));
            }
        }

        $recv = InstallmentReceivable::create([
            'business_id' => $business_id,
            'location_id' => $location_id,
            'company_id' => $company->id,
            'transaction_id' => $transaction_id,
            'invoice_no' => $invoice_no !== '' ? $invoice_no : null,
            'invoice_date' => $invoice_date,
            'due_date' => $due_date,
            'due_amount' => $due_amount,
            'original_due_amount' => $due_amount,
            'booked_settled_amount' => 0,
            'actual_received_amount' => $actual_received,
            'status' => 'pending',
            'notes' => $input['notes'] ?? ($mark_imported ? 'Imported' : 'Manual entry'),
            'is_imported' => $mark_imported ? 1 : 0,
        ]);

        if (! empty($transaction_id)) {
            $this->applyPaidSellReturnsForSell($transaction_id);
            $recv->refresh();
        }

        return $recv;
    }

    public function resolveLocationId($business_id, $branch_name)
    {
        $branch = strtolower(trim((string) $branch_name));
        if ($branch === '') {
            return null;
        }

        $locations = \App\BusinessLocation::where('business_id', $business_id)->get();
        $location_map = [];
        foreach ($locations as $loc) {
            $location_map[strtolower(trim($loc->name))] = $loc->id;
            $aliases = [
                'biverlly hills', 'beverly hills', 'el shourok', 'el sherouk', 'alex', 'city stars',
            ];
            foreach ($aliases as $alias) {
                if (str_contains(strtolower($loc->name), explode(' ', $alias)[0]) || strtolower(trim($loc->name)) === $alias) {
                    $location_map[$alias] = $loc->id;
                }
            }
        }

        if (isset($location_map[$branch])) {
            return $location_map[$branch];
        }

        foreach ($location_map as $name => $id) {
            if (str_contains($name, $branch) || str_contains($branch, $name)) {
                return $id;
            }
        }

        return null;
    }

    public function parseFlexibleDate($value)
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance(\Carbon\Carbon::parse($value))->toDateString();
        }
        // Excel serial date
        if (is_numeric($value) && (float) $value > 20000 && (float) $value < 80000) {
            try {
                return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject((float) $value)->format('Y-m-d');
            } catch (\Throwable $e) {
                // fall through
            }
        }
        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Exception $e) {
            return null;
        }
    }

    public function createReceivableFromPayment($payment, $transaction = null)
    {
        if (! $this->isInstalled()) {
            return null;
        }

        if (empty($payment) || empty($payment->id) || empty($payment->method) || ! empty($payment->is_return)) {
            return null;
        }

        $business_id = $payment->business_id;
        $company = InstallmentCompany::findByPaymentMethod($business_id, $payment->method);
        if (! $company) {
            return null;
        }

        if (empty($transaction) && ! empty($payment->transaction_id)) {
            $transaction = Transaction::find($payment->transaction_id);
        }

        if (empty($transaction) || $transaction->type != 'sell') {
            return null;
        }

        $due_amount = (float) $payment->amount;
        if ($due_amount <= 0) {
            return null;
        }

        // Age from the sale date. paid_on is often stamped as "now" when a payment is edited.
        $invoice_date = Carbon::parse($transaction->transaction_date)->toDateString();
        $due_date = self::dueDateFromInvoiceDate($invoice_date, (int) $company->default_settlement_days);

        // Prefer exact payment-line match (one receivable per BNPL payment).
        $existing = InstallmentReceivable::where('business_id', $business_id)
            ->where('transaction_payment_id', $payment->id)
            ->first();

        // Legacy reclaim: older schema had one row per company; claim it for this payment
        // when its linked payment is missing/deleted and no other row already owns this payment.
        if (! $existing) {
            $active_payment_ids = $this->bnplPaymentsForCompany($transaction, $company)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $existing = InstallmentReceivable::where('business_id', $business_id)
                ->where('transaction_id', $transaction->id)
                ->where('company_id', $company->id)
                ->whereIn('status', ['pending', 'cancelled'])
                ->where(function ($q) use ($active_payment_ids) {
                    $q->whereNull('transaction_payment_id');
                    if (! empty($active_payment_ids)) {
                        $q->orWhereNotIn('transaction_payment_id', $active_payment_ids);
                    }
                })
                ->orderBy('id')
                ->first();
        }

        if ($existing) {
            // Never overwrite settled
            if ($existing->status === 'settled') {
                return $existing;
            }
            $was_cancelled = $existing->status === 'cancelled';
            $existing->transaction_payment_id = $payment->id;
            $existing->due_amount = $due_amount;
            $existing->original_due_amount = $due_amount;
            $existing->invoice_no = $transaction->invoice_no;
            $existing->location_id = $transaction->location_id;
            $existing->invoice_date = $invoice_date;
            $existing->due_date = $due_date;
            $existing->status = 'pending';
            if ($was_cancelled) {
                $existing->booked_settled_amount = 0;
                $existing->actual_received_amount = 0;
                $existing->settled_on = null;
            }
            $existing->save();

            return $existing;
        }

        return InstallmentReceivable::create([
            'business_id' => $business_id,
            'location_id' => $transaction->location_id,
            'company_id' => $company->id,
            'transaction_id' => $transaction->id,
            'transaction_payment_id' => $payment->id,
            'invoice_no' => $transaction->invoice_no,
            'invoice_date' => $invoice_date,
            'due_date' => $due_date,
            'due_amount' => $due_amount,
            'original_due_amount' => $due_amount,
            'booked_settled_amount' => 0,
            'actual_received_amount' => 0,
            'status' => 'pending',
        ]);
    }

    /**
     * Reconcile installment receivables with current BNPL payment lines on a sell.
     * One pending receivable per BNPL payment line (same company may appear more than once).
     *
     * @return list<InstallmentReceivable>
     */
    public function syncReceivablesForSellTransaction($transaction): array
    {
        if (! $this->isInstalled()) {
            return [];
        }

        if (! is_object($transaction)) {
            $transaction = Transaction::find($transaction);
        }

        if (empty($transaction) || $transaction->type !== 'sell' || $transaction->status === 'draft') {
            return [];
        }

        $business_id = (int) $transaction->business_id;
        $transaction->loadMissing('payment_lines');

        $active_payment_ids = [];
        $synced = [];

        foreach ($transaction->payment_lines as $payment) {
            if (! empty($payment->is_return)) {
                continue;
            }
            if (empty($payment->business_id)) {
                $payment->business_id = $business_id;
            }

            $company = InstallmentCompany::findByPaymentMethod($business_id, $payment->method);
            if (! $company) {
                continue;
            }

            $active_payment_ids[] = (int) $payment->id;
            $recv = $this->createReceivableFromPayment($payment, $transaction);
            if ($recv) {
                $synced[] = $recv;
            }
        }

        $active_payment_ids = array_values(array_unique($active_payment_ids));

        // Cancel pending (unsettled) auto-receivables whose payment line is gone.
        $orphanQuery = InstallmentReceivable::where('business_id', $business_id)
            ->where('transaction_id', $transaction->id)
            ->where('status', 'pending')
            ->whereNotNull('transaction_payment_id');

        if (! empty($active_payment_ids)) {
            $orphanQuery->whereNotIn('transaction_payment_id', $active_payment_ids);
        }

        foreach ($orphanQuery->get() as $recv) {
            if ((float) $recv->booked_settled_amount > 0) {
                continue;
            }
            $recv->status = 'cancelled';
            $recv->save();
        }

        $this->applyPaidSellReturnsForSell($transaction->fresh(['payment_lines']));

        return $synced;
    }

    /**
     * Reconcile the parent sale after a sell return is paid, edited, unpaid, or deleted.
     */
    public function syncReceivablesForSellReturn($sellReturn): void
    {
        if (! $this->isInstalled() || empty($sellReturn)) {
            return;
        }

        if (is_numeric($sellReturn)) {
            $sellReturn = Transaction::find($sellReturn);
        }

        if (empty($sellReturn) || $sellReturn->type !== 'sell_return' || empty($sellReturn->return_parent_id)) {
            return;
        }

        $this->syncReceivablesForSellId($sellReturn->return_parent_id);
    }

    public function syncReceivablesForSellId($sellId): void
    {
        if (! $this->isInstalled() || empty($sellId)) {
            return;
        }

        $sell = Transaction::with('payment_lines')->find($sellId);
        if ($sell) {
            $this->syncReceivablesForSellTransaction($sell);
        }
    }

    /**
     * Paid sell returns cancel a fully returned sale's pending receivables.
     * A partial paid return reduces a receivable only when the refund used that company's method.
     */
    public function applyPaidSellReturnsForSell($transaction): void
    {
        if (! $this->isInstalled()) {
            return;
        }

        if (! is_object($transaction)) {
            $transaction = Transaction::find($transaction);
        }

        if (empty($transaction) || $transaction->type !== 'sell') {
            return;
        }

        $receivables = InstallmentReceivable::with('company')
            ->where('business_id', $transaction->business_id)
            ->where('transaction_id', $transaction->id)
            ->whereIn('status', ['pending', 'cancelled'])
            ->orderBy('id')
            ->get();

        if ($receivables->isEmpty()) {
            return;
        }

        $transaction->loadMissing('payment_lines');
        $activePaymentIds = $transaction->payment_lines
            ->filter(fn ($payment) => empty($payment->is_return))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $adjustable = $receivables->filter(function ($recv) use ($activePaymentIds) {
            if ($recv->status === 'pending') {
                return true;
            }

            // Revive only rows cancelled by a previous return adjustment, not by a deleted payment.
            return ! empty($recv->transaction_payment_id)
                && in_array((int) $recv->transaction_payment_id, $activePaymentIds, true);
        })->values();

        if ($adjustable->isEmpty()) {
            return;
        }

        $paidReturns = Transaction::where('business_id', $transaction->business_id)
            ->where('type', 'sell_return')
            ->where('return_parent_id', $transaction->id)
            ->where('status', 'final')
            ->where('payment_status', 'paid')
            ->with('payment_lines')
            ->get();

        $fullReturn = $paidReturns->isNotEmpty() && $this->sellIsFullyReturned($transaction);
        $refundByMethod = $this->paidSellReturnRefundsByMethod($paidReturns);

        $remainingRefund = $refundByMethod;
        foreach ($adjustable as $recv) {
            $original = $this->originalDueAmount($recv, $transaction);
            $booked = (float) $recv->booked_settled_amount;
            $method = (string) optional($recv->company)->payment_method_key;
            $reduction = 0.0;

            if ($fullReturn) {
                $reduction = max(0, $original - $booked);
            } elseif ($method !== '' && ! empty($remainingRefund[$method])) {
                $reducible = max(0, $original - $booked);
                $reduction = min($reducible, (float) $remainingRefund[$method]);
                $remainingRefund[$method] = (float) $remainingRefund[$method] - $reduction;
            }

            $targetDue = max($booked, $original - $reduction);
            $this->writeReturnAdjustedReceivable($recv, $original, $targetDue, $reduction > 0.0001);
        }
    }

    protected function sellIsFullyReturned(Transaction $transaction): bool
    {
        $lines = DB::table('transaction_sell_lines')
            ->where('transaction_id', $transaction->id)
            ->get(['quantity', 'quantity_returned', 'parent_sell_line_id']);

        if ($lines->isEmpty()) {
            return false;
        }

        $parents = $lines->filter(fn ($line) => empty($line->parent_sell_line_id));
        if ($parents->isEmpty()) {
            $parents = $lines;
        }

        foreach ($parents as $line) {
            if ((float) $line->quantity_returned + 0.0001 < (float) $line->quantity) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Transaction>  $paidReturns
     * @return array<string, float>
     */
    protected function paidSellReturnRefundsByMethod($paidReturns): array
    {
        $refunds = [];
        foreach ($paidReturns as $sellReturn) {
            foreach ($sellReturn->payment_lines as $payment) {
                if (! empty($payment->is_return)) {
                    continue;
                }
                if (! empty($payment->payment_line_status) && $payment->payment_line_status !== 'completed') {
                    continue;
                }
                $method = (string) $payment->method;
                if ($method === '') {
                    continue;
                }
                $refunds[$method] = ($refunds[$method] ?? 0) + (float) $payment->amount;
            }
        }

        return $refunds;
    }

    protected function originalDueAmount(InstallmentReceivable $recv, Transaction $transaction): float
    {
        if (! empty($recv->transaction_payment_id)) {
            $payment = $transaction->payment_lines->first(
                fn ($line) => (int) $line->id === (int) $recv->transaction_payment_id
            );
            if ($payment && empty($payment->is_return)) {
                return (float) $payment->amount;
            }
        }

        if ($recv->original_due_amount !== null && (float) $recv->original_due_amount > 0) {
            return (float) $recv->original_due_amount;
        }

        return (float) $recv->due_amount;
    }

    protected function writeReturnAdjustedReceivable(InstallmentReceivable $recv, float $original, float $targetDue, bool $adjusted): void
    {
        $booked = (float) $recv->booked_settled_amount;
        $recv->original_due_amount = $original;

        if ($adjusted && $targetDue <= $booked + 0.0001) {
            $recv->due_amount = $booked > 0.0001 ? $booked : $original;
            if ($booked > 0.0001) {
                $recv->status = 'settled';
                $recv->settled_on = $recv->settled_on ?: now();
            } else {
                $recv->status = 'cancelled';
                $recv->settled_on = null;
            }
        } else {
            $recv->due_amount = $targetDue;
            $recv->status = 'pending';
            $recv->settled_on = null;
        }

        $recv->save();
    }

    /**
     * Create pending receivables from an existing POS sell invoice number.
     * Company / amount / branch / dates come from installment payment lines on the sale.
     *
     * @return array{receivables: list<InstallmentReceivable>, warnings: list<string>}
     *
     * @throws \Exception when invoice is missing or has no BNPL payment lines
     */
    public function importReceivablesFromInvoiceId($business_id, string $invoice_no, ?float $actual_received = null): array
    {
        $invoice_no = trim($invoice_no);
        if ($invoice_no === '') {
            throw new \Exception(__('installmentcredit::lang.ids_import_invoice_required'));
        }

        $transaction = Transaction::where('business_id', $business_id)
            ->where('type', 'sell')
            ->where('invoice_no', $invoice_no)
            ->with('payment_lines')
            ->first();

        if (empty($transaction)) {
            throw new \Exception(__('installmentcredit::lang.ids_import_invoice_not_found', ['invoice' => $invoice_no]));
        }

        $receivables = [];
        $warnings = [];

        foreach ($transaction->payment_lines as $payment) {
            if (! empty($payment->is_return)) {
                continue;
            }

            if (! InstallmentCompany::findByPaymentMethod($business_id, $payment->method)) {
                continue;
            }

            // Ensure payment has business_id for createReceivableFromPayment
            if (empty($payment->business_id)) {
                $payment->business_id = $business_id;
            }

            $recv = $this->createReceivableFromPayment($payment, $transaction);
            if ($recv) {
                $receivables[] = $recv;
            }
        }

        if (empty($receivables)) {
            throw new \Exception(__('installmentcredit::lang.ids_import_no_bnpl_payment', ['invoice' => $invoice_no]));
        }

        $this->applyPaidSellReturnsForSell($transaction);
        foreach ($receivables as $i => $recv) {
            $receivables[$i] = $recv->fresh();
        }

        // Optional actual_received is reference-only; apply only when a single receivable was produced.
        if ($actual_received !== null && $actual_received >= 0) {
            if (count($receivables) === 1) {
                $recv = $receivables[0];
                if ($recv->status !== 'settled') {
                    $recv->actual_received_amount = $actual_received;
                    $recv->save();
                }
            } else {
                $warnings[] = __('installmentcredit::lang.ids_import_actual_skipped_multi', ['invoice' => $invoice_no]);
            }
        }

        return [
            'receivables' => $receivables,
            'warnings' => $warnings,
        ];
    }

    public function cancelReceivableForPayment($payment)
    {
        if (empty($payment) || empty($payment->id)) {
            return;
        }

        $receivables = InstallmentReceivable::where('transaction_payment_id', $payment->id)
            ->where('status', 'pending')
            ->get();

        foreach ($receivables as $recv) {
            if ((float) $recv->booked_settled_amount > 0) {
                continue;
            }
            $recv->status = 'cancelled';
            $recv->save();
        }
    }

    /**
     * Settle one or more pending receivables.
     *
     * @param  array  $lines  [ ['receivable_id' => int, 'amount_booked' => float, 'amount_received' => float], ... ]
     */
    public function settle(array $input, array $lines, $user_id)
    {
        return DB::transaction(function () use ($input, $lines, $user_id) {
            $business_id = $input['business_id'];
            $company_id = $input['company_id'];
            $settlement_date = $input['settlement_date'];
            $account_id = $input['account_id'] ?? null;
            $external_ref = $input['external_ref'] ?? null;
            $notes = $input['notes'] ?? null;
            $location_id = $input['location_id'] ?? null;

            $amount_booked = 0;
            $amount_received = 0;
            $prepared_lines = [];

            foreach ($lines as $line) {
                $recv = InstallmentReceivable::where('business_id', $business_id)
                    ->where('id', $line['receivable_id'])
                    ->where('company_id', $company_id)
                    ->where('status', 'pending')
                    ->lockForUpdate()
                    ->firstOrFail();

                $booked = (float) $line['amount_booked'];
                $received = (float) $line['amount_received'];
                $outstanding = $recv->outstanding;

                if ($booked <= 0 || $booked > $outstanding + 0.0001) {
                    throw new \Exception(__('installmentcredit::lang.invalid_settlement_amount'));
                }

                $amount_booked += $booked;
                $amount_received += $received;
                $prepared_lines[] = compact('recv', 'booked', 'received');
            }

            // Actual received is reference-only; no BNPL fee expense from the difference.
            $fee_amount = 0;

            $settlement = InstallmentSettlement::create([
                'business_id' => $business_id,
                'company_id' => $company_id,
                'location_id' => $location_id,
                'settlement_date' => $settlement_date,
                'amount_booked' => $amount_booked,
                'amount_received' => $amount_received,
                'fee_amount' => $fee_amount,
                'account_id' => $account_id,
                'external_ref' => $external_ref,
                'notes' => $notes,
                'created_by' => $user_id,
            ]);

            foreach ($prepared_lines as $pl) {
                /** @var InstallmentReceivable $recv */
                $recv = $pl['recv'];
                InstallmentSettlementLine::create([
                    'settlement_id' => $settlement->id,
                    'receivable_id' => $recv->id,
                    'amount_booked' => $pl['booked'],
                    'amount_received' => $pl['received'],
                ]);

                $recv->booked_settled_amount = (float) $recv->booked_settled_amount + $pl['booked'];
                $recv->actual_received_amount = (float) $recv->actual_received_amount + $pl['received'];
                if ($recv->outstanding <= 0.0001) {
                    $recv->status = 'settled';
                    $recv->settled_on = Carbon::parse($settlement_date)->endOfDay();
                }
                $recv->save();
            }

            // Credit cashbook with booked amount (drives reporting / calculations).
            if (! empty($account_id) && $amount_booked > 0 && $this->moduleUtil->isModuleEnabled('account', $business_id)) {
                $at = AccountTransaction::createAccountTransaction([
                    'amount' => $amount_booked,
                    'account_id' => $account_id,
                    'type' => 'credit',
                    'operation_date' => Carbon::parse($settlement_date)->toDateTimeString(),
                    'created_by' => $user_id,
                    'transaction_id' => null,
                    'note' => 'Installment settlement #'.$settlement->id.($external_ref ? ' / '.$external_ref : ''),
                ]);
                $settlement->account_transaction_id = $at->id;
                $settlement->save();
            }

            return $settlement;
        });
    }

    /**
     * Undo receivable amounts and linked account postings for a settlement.
     * Optionally delete the settlement row (lines cascade).
     */
    public function reverseSettlement(InstallmentSettlement $settlement, bool $delete = true)
    {
        return DB::transaction(function () use ($settlement, $delete) {
            $settlement = InstallmentSettlement::with('lines')
                ->where('id', $settlement->id)
                ->lockForUpdate()
                ->firstOrFail();

            foreach ($settlement->lines as $line) {
                $recv = InstallmentReceivable::where('id', $line->receivable_id)
                    ->lockForUpdate()
                    ->first();
                if (empty($recv)) {
                    continue;
                }

                $recv->booked_settled_amount = max(
                    0,
                    (float) $recv->booked_settled_amount - (float) $line->amount_booked
                );
                $recv->actual_received_amount = max(
                    0,
                    (float) $recv->actual_received_amount - (float) $line->amount_received
                );

                if ($recv->outstanding > 0.0001) {
                    $recv->status = 'pending';
                    $recv->settled_on = null;
                }
                $recv->save();
            }

            $this->deleteSettlementAccountPostings($settlement);

            if ($delete) {
                $settlement->lines()->delete();
                $settlement->delete();

                return null;
            }

            $settlement->account_transaction_id = null;
            $settlement->fee_expense_transaction_id = null;
            $settlement->fee_amount = 0;
            $settlement->save();

            return $settlement->fresh(['lines']);
        });
    }

    /**
     * Update an existing settlement (header + line amounts) and re-post cashbook.
     *
     * @param  array  $lines  [ ['receivable_id' => int, 'amount_booked' => float, 'amount_received' => float], ... ]
     */
    public function updateSettlement(InstallmentSettlement $settlement, array $input, array $lines, $user_id)
    {
        return DB::transaction(function () use ($settlement, $input, $lines, $user_id) {
            $business_id = (int) $settlement->business_id;
            $company_id = (int) $settlement->company_id;

            // Undo previous application; keep settlement id.
            $this->reverseSettlement($settlement, false);

            $settlement = InstallmentSettlement::where('id', $settlement->id)->lockForUpdate()->firstOrFail();
            $settlement->lines()->delete();

            $settlement_date = $input['settlement_date'];
            $account_id = $input['account_id'] ?? null;
            $external_ref = $input['external_ref'] ?? null;
            $notes = $input['notes'] ?? null;
            $location_id = $input['location_id'] ?? null;

            $amount_booked = 0;
            $amount_received = 0;
            $prepared_lines = [];

            foreach ($lines as $line) {
                $recv = InstallmentReceivable::where('business_id', $business_id)
                    ->where('id', $line['receivable_id'])
                    ->where('company_id', $company_id)
                    ->whereIn('status', ['pending', 'settled'])
                    ->lockForUpdate()
                    ->firstOrFail();

                $booked = (float) $line['amount_booked'];
                $received = (float) $line['amount_received'];
                $outstanding = $recv->outstanding;

                if ($booked <= 0 || $booked > $outstanding + 0.0001) {
                    throw new \Exception(__('installmentcredit::lang.invalid_settlement_amount'));
                }

                $amount_booked += $booked;
                $amount_received += $received;
                $prepared_lines[] = compact('recv', 'booked', 'received');
            }

            $settlement->location_id = $location_id;
            $settlement->settlement_date = $settlement_date;
            $settlement->amount_booked = $amount_booked;
            $settlement->amount_received = $amount_received;
            $settlement->fee_amount = 0;
            $settlement->account_id = $account_id;
            $settlement->external_ref = $external_ref;
            $settlement->notes = $notes;
            $settlement->account_transaction_id = null;
            $settlement->fee_expense_transaction_id = null;
            $settlement->save();

            foreach ($prepared_lines as $pl) {
                /** @var InstallmentReceivable $recv */
                $recv = $pl['recv'];
                InstallmentSettlementLine::create([
                    'settlement_id' => $settlement->id,
                    'receivable_id' => $recv->id,
                    'amount_booked' => $pl['booked'],
                    'amount_received' => $pl['received'],
                ]);

                $recv->booked_settled_amount = (float) $recv->booked_settled_amount + $pl['booked'];
                $recv->actual_received_amount = (float) $recv->actual_received_amount + $pl['received'];
                if ($recv->outstanding <= 0.0001) {
                    $recv->status = 'settled';
                    $recv->settled_on = Carbon::parse($settlement_date)->endOfDay();
                } else {
                    $recv->status = 'pending';
                    $recv->settled_on = null;
                }
                $recv->save();
            }

            if (! empty($account_id) && $amount_booked > 0 && $this->moduleUtil->isModuleEnabled('account', $business_id)) {
                $at = AccountTransaction::createAccountTransaction([
                    'amount' => $amount_booked,
                    'account_id' => $account_id,
                    'type' => 'credit',
                    'operation_date' => Carbon::parse($settlement_date)->toDateTimeString(),
                    'created_by' => $user_id,
                    'transaction_id' => null,
                    'note' => 'Installment settlement #'.$settlement->id.($external_ref ? ' / '.$external_ref : ''),
                ]);
                $settlement->account_transaction_id = $at->id;
                $settlement->save();
            }

            return $settlement->fresh(['lines', 'company', 'account']);
        });
    }

    protected function deleteSettlementAccountPostings(InstallmentSettlement $settlement): void
    {
        if (! empty($settlement->account_transaction_id)) {
            AccountTransaction::where('id', $settlement->account_transaction_id)->delete();
        }

        if (! empty($settlement->fee_expense_transaction_id)) {
            $expense_id = $settlement->fee_expense_transaction_id;
            AccountTransaction::where('transaction_id', $expense_id)->delete();
            Transaction::where('id', $expense_id)->delete();
        }
    }

    /**
     * Due date is N full days after the invoice date, starting the day after the invoice.
     * Example: invoice 18 Aug, 30-day term → due 18 Sep (not 17 Sep from addDays(30)).
     */
    public static function dueDateFromInvoiceDate($invoiceDate, int $settlementDays): string
    {
        $start = Carbon::parse($invoiceDate)->startOfDay();
        if ($settlementDays <= 0) {
            return $start->toDateString();
        }

        return $start->copy()->addDays($settlementDays + 1)->toDateString();
    }

    /**
     * Pending totals for every active location × installment company (zeros included).
     *
     * @return list<array{location_id: int|null, location_name: string, location_total: float, location_rows: int, companies: list<array{company_id: int, company_name: string, pending_total: float, rows_count: int}>}>
     */
    public function pendingByBranchCompany($business_id)
    {
        $companies = InstallmentCompany::where('business_id', $business_id)
            ->orderBy('name')
            ->get();

        $aggregates = InstallmentReceivable::query()
            ->select(
                'location_id',
                'company_id',
                DB::raw('SUM(due_amount - booked_settled_amount) as pending_total'),
                DB::raw('COUNT(*) as rows_count')
            )
            ->where('business_id', $business_id)
            ->where('status', 'pending')
            ->groupBy('location_id', 'company_id')
            ->get();

        $lookup = [];
        foreach ($aggregates as $row) {
            $lookup[(int) $row->location_id.'_'.(int) $row->company_id] = $row;
        }

        $locations = BusinessLocation::where('business_id', $business_id)
            ->Active()
            ->orderBy('name')
            ->get(['id', 'name']);

        $has_unassigned = $aggregates->contains(fn ($row) => empty($row->location_id));
        $location_list = $locations->all();
        if ($has_unassigned) {
            $location_list[] = (object) [
                'id' => null,
                'name' => __('installmentcredit::lang.unassigned_location'),
            ];
        }

        $groups = [];
        foreach ($location_list as $location) {
            $location_id = $location->id;
            $companies_rows = [];
            $location_total = 0.0;
            $location_rows = 0;

            foreach ($companies as $company) {
                $key = (int) $location_id.'_'.(int) $company->id;
                $agg = $lookup[$key] ?? null;
                $pending_total = $agg ? (float) $agg->pending_total : 0.0;
                $rows_count = $agg ? (int) $agg->rows_count : 0;
                $location_total += $pending_total;
                $location_rows += $rows_count;
                $companies_rows[] = [
                    'company_id' => (int) $company->id,
                    'company_name' => $company->name,
                    'pending_total' => $pending_total,
                    'rows_count' => $rows_count,
                ];
            }

            $groups[] = [
                'location_id' => $location_id,
                'location_name' => $location->name,
                'location_total' => $location_total,
                'location_rows' => $location_rows,
                'companies' => $companies_rows,
            ];
        }

        return $groups;
    }

    /**
     * SQL expression for the aging start date (sale → invoice → due).
     */
    public static function agingDateSql(string $receivable_table = 'installment_receivables'): string
    {
        return 'DATE(COALESCE('
            .'(SELECT DATE(t.transaction_date) FROM transactions t WHERE t.id = '.$receivable_table.'.transaction_id LIMIT 1), '
            .$receivable_table.'.invoice_date, '
            .$receivable_table.'.due_date'
            .'))';
    }

    public static function agingBucketKey(int $days): string
    {
        if ($days <= 30) {
            return 'd30';
        }
        if ($days <= 60) {
            return 'd60';
        }
        if ($days <= 90) {
            return 'd90';
        }
        if ($days <= 120) {
            return 'd120';
        }

        return 'd_gt120';
    }

    /**
     * Restrict a pending-receivables query to one aging bucket (0–30 … 120+).
     */
    public function applyAgingBucketFilter($query, $aging): void
    {
        $expr = self::agingDateSql('installment_receivables');
        $today = Carbon::today();

        switch ((string) $aging) {
            case '30':
                $query->where(function ($q) use ($expr, $today) {
                    $q->whereRaw($expr.' >= ?', [$today->copy()->subDays(30)->toDateString()])
                        ->orWhereRaw($expr.' IS NULL');
                });
                break;
            case '60':
                $query->whereRaw($expr.' < ?', [$today->copy()->subDays(30)->toDateString()])
                    ->whereRaw($expr.' >= ?', [$today->copy()->subDays(60)->toDateString()]);
                break;
            case '90':
                $query->whereRaw($expr.' < ?', [$today->copy()->subDays(60)->toDateString()])
                    ->whereRaw($expr.' >= ?', [$today->copy()->subDays(90)->toDateString()]);
                break;
            case '120':
                $query->whereRaw($expr.' < ?', [$today->copy()->subDays(90)->toDateString()])
                    ->whereRaw($expr.' >= ?', [$today->copy()->subDays(120)->toDateString()]);
                break;
            case 'gt120':
                $query->whereRaw($expr.' < ?', [$today->copy()->subDays(120)->toDateString()]);
                break;
        }
    }

    public function agingByCompany($business_id)
    {
        $rows = InstallmentReceivable::query()
            ->where('business_id', $business_id)
            ->where('status', 'pending')
            ->with(['company', 'transaction'])
            ->get();

        $buckets = [];
        foreach ($rows as $row) {
            $cid = $row->company_id;
            if (! isset($buckets[$cid])) {
                $buckets[$cid] = [
                    'company_id' => $cid,
                    'company_name' => $row->company ? $row->company->name : '',
                    'd30' => 0,
                    'd60' => 0,
                    'd90' => 0,
                    'd120' => 0,
                    'd_gt120' => 0,
                    'total' => 0,
                ];
            }
            $outstanding = $row->outstanding;
            // Days since sale/invoice date (not days past due_date).
            $key = self::agingBucketKey(InstallmentReceivable::calendarDaysSince($row->agingAnchorDate()));
            $buckets[$cid][$key] += $outstanding;
            $buckets[$cid]['total'] += $outstanding;
        }

        return array_values($buckets);
    }
}
