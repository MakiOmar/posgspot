<?php

namespace Tests\Feature;

use App\BusinessLocation;
use App\Product;
use App\Transaction;
use App\TransactionPayment;
use App\TransactionSellLine;
use App\Variation;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Modules\InstallmentCredit\Entities\InstallmentCompany;
use Modules\InstallmentCredit\Entities\InstallmentReceivable;
use Modules\InstallmentCredit\Utils\InstallmentCreditUtil;
use Tests\TestCase;

/**
 * Paid sell returns must cancel a fully returned installment sale and reduce a
 * pending receivable only when a partial refund uses the same company method.
 */
class InstallmentSellReturnReceivableTest extends TestCase
{
    use DatabaseTransactions;

    private const BUSINESS_ID = 1;

    private InstallmentCreditUtil $util;

    private InstallmentCompany $company;

    private int $locationId;

    private Product $product;

    private Variation $variation;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('installment_receivables') || ! Schema::hasColumn('installment_receivables', 'original_due_amount')) {
            $this->markTestSkipped('Installment receivables schema is not migrated.');
        }

        $this->util = new InstallmentCreditUtil();
        if (! $this->util->isInstalled()) {
            $this->markTestSkipped('Installment Credit module is not installed.');
        }

        $locationId = BusinessLocation::where('business_id', self::BUSINESS_ID)->value('id');
        $product = Product::where('business_id', self::BUSINESS_ID)->whereHas('variations')->first();
        if (! $locationId || ! $product) {
            $this->markTestSkipped('Needs a location and product for business 1.');
        }

        $this->locationId = (int) $locationId;
        $this->product = $product;
        $this->variation = Variation::where('product_id', $product->id)->first();
        $this->company = InstallmentCompany::create([
            'business_id' => self::BUSINESS_ID,
            'name' => 'Return Test BNPL',
            'code' => 'return_test_bnpl_'.uniqid(),
            'is_active' => 1,
            'default_settlement_days' => 20,
            'fee_mode' => 'none',
            'payment_method_key' => 'test_bnpl_'.uniqid(),
        ]);
    }

    public function test_paid_full_sell_return_cancels_pending_receivable(): void
    {
        [$sell, $recv] = $this->installmentSale(37400);

        $this->sellReturn($sell, 37400, 'paid', $this->company->payment_method_key, 37400, true);

        $this->util->syncReceivablesForSellTransaction($sell->fresh(['payment_lines']));

        $recv->refresh();
        $this->assertSame('cancelled', $recv->status);
        $this->assertSame(0, InstallmentReceivable::pending()->where('id', $recv->id)->count());
    }

    public function test_unpaid_full_sell_return_keeps_pending_receivable(): void
    {
        [$sell, $recv] = $this->installmentSale(3000);

        $this->sellReturn($sell, 3000, 'due', null, 0, true);

        $this->util->syncReceivablesForSellTransaction($sell->fresh(['payment_lines']));

        $recv->refresh();
        $this->assertSame('pending', $recv->status);
        $this->assertEqualsWithDelta(3000, (float) $recv->due_amount, 0.0001);
    }

    public function test_partial_cash_refund_leaves_bnpl_receivable_unchanged(): void
    {
        [$sell, $recv] = $this->installmentSale(42350, 3000);

        $this->sellReturn($sell, 3000, 'paid', 'cash', 3000, false);

        $this->util->syncReceivablesForSellTransaction($sell->fresh(['payment_lines']));

        $recv->refresh();
        $this->assertSame('pending', $recv->status);
        $this->assertEqualsWithDelta(42350, (float) $recv->due_amount, 0.0001);
    }

    public function test_partial_bnpl_refund_reduces_pending_receivable(): void
    {
        [$sell, $recv] = $this->installmentSale(10000);

        $this->sellReturn($sell, 2500, 'paid', $this->company->payment_method_key, 2500, false);

        $this->util->syncReceivablesForSellTransaction($sell->fresh(['payment_lines']));

        $recv->refresh();
        $this->assertSame('pending', $recv->status);
        $this->assertEqualsWithDelta(7500, (float) $recv->due_amount, 0.0001);
        $this->assertEqualsWithDelta(10000, (float) $recv->original_due_amount, 0.0001);
    }

    public function test_combo_child_lines_do_not_block_full_return_cancel(): void
    {
        [$sell, $recv, $parentLine] = $this->installmentSale(36000);

        TransactionSellLine::create([
            'transaction_id' => $sell->id,
            'product_id' => $this->product->id,
            'variation_id' => $this->variation->id,
            'quantity' => 1,
            'quantity_returned' => 1,
            'unit_price' => 27913,
            'unit_price_inc_tax' => 27913,
            'item_tax' => 0,
            'parent_sell_line_id' => $parentLine->id,
            'children_type' => 'combo',
        ]);

        $this->sellReturn($sell, 73400, 'paid', $this->company->payment_method_key, 73400, false);
        $parentLine->quantity_returned = 1;
        $parentLine->save();

        $this->util->syncReceivablesForSellTransaction($sell->fresh(['payment_lines']));

        $recv->refresh();
        $this->assertSame('cancelled', $recv->status);
    }

    public function test_deleting_paid_return_state_restores_pending_receivable(): void
    {
        [$sell, $recv] = $this->installmentSale(3000);
        $sellReturn = $this->sellReturn($sell, 3000, 'paid', $this->company->payment_method_key, 3000, true);

        $this->util->syncReceivablesForSellTransaction($sell->fresh(['payment_lines']));
        $this->assertSame('cancelled', $recv->fresh()->status);

        TransactionSellLine::where('transaction_id', $sell->id)->update(['quantity_returned' => 0]);
        TransactionPayment::where('transaction_id', $sellReturn->id)->delete();
        $sellReturn->delete();

        $this->util->syncReceivablesForSellId($sell->id);

        $recv->refresh();
        $this->assertSame('pending', $recv->status);
        $this->assertEqualsWithDelta(3000, (float) $recv->due_amount, 0.0001);
    }

    /**
     * @return array{0: Transaction, 1: InstallmentReceivable, 2: TransactionSellLine}
     */
    private function installmentSale(float $bnplAmount, float $cashAmount = 0, bool $markReturned = false): array
    {
        $total = $bnplAmount + $cashAmount;
        $sell = Transaction::create([
            'business_id' => self::BUSINESS_ID,
            'location_id' => $this->locationId,
            'type' => 'sell',
            'status' => 'final',
            'payment_status' => 'paid',
            'invoice_no' => 'RTN-'.uniqid(),
            'transaction_date' => now(),
            'total_before_tax' => $total,
            'final_total' => $total,
            'created_by' => 1,
        ]);

        $line = TransactionSellLine::create([
            'transaction_id' => $sell->id,
            'product_id' => $this->product->id,
            'variation_id' => $this->variation->id,
            'quantity' => 1,
            'quantity_returned' => $markReturned ? 1 : 0,
            'unit_price' => $total,
            'unit_price_inc_tax' => $total,
            'item_tax' => 0,
        ]);

        if ($cashAmount > 0) {
            TransactionPayment::create([
                'business_id' => self::BUSINESS_ID,
                'transaction_id' => $sell->id,
                'amount' => $cashAmount,
                'method' => 'cash',
                'paid_on' => now(),
                'created_by' => 1,
                'payment_line_status' => 'completed',
            ]);
        }

        $payment = TransactionPayment::create([
            'business_id' => self::BUSINESS_ID,
            'transaction_id' => $sell->id,
            'amount' => $bnplAmount,
            'method' => $this->company->payment_method_key,
            'paid_on' => now(),
            'created_by' => 1,
            'payment_line_status' => 'completed',
        ]);

        $this->util->syncReceivablesForSellTransaction($sell->fresh(['payment_lines']));
        $recv = InstallmentReceivable::where('transaction_payment_id', $payment->id)->first();
        $this->assertNotNull($recv);
        $this->assertSame('pending', $recv->status);

        return [$sell, $recv, $line];
    }

    private function sellReturn(
        Transaction $sell,
        float $total,
        string $paymentStatus,
        ?string $method,
        float $paidAmount,
        bool $markParentReturned
    ): Transaction {
        if ($markParentReturned) {
            TransactionSellLine::where('transaction_id', $sell->id)
                ->whereNull('parent_sell_line_id')
                ->update(['quantity_returned' => 1]);
        } else {
            TransactionSellLine::where('transaction_id', $sell->id)
                ->whereNull('parent_sell_line_id')
                ->update(['quantity_returned' => 0]);
        }

        $sellReturn = Transaction::create([
            'business_id' => self::BUSINESS_ID,
            'location_id' => $this->locationId,
            'type' => 'sell_return',
            'status' => 'final',
            'payment_status' => $paymentStatus,
            'invoice_no' => 'CN-'.uniqid(),
            'return_parent_id' => $sell->id,
            'transaction_date' => now(),
            'total_before_tax' => $total,
            'final_total' => $total,
            'created_by' => 1,
        ]);

        if ($paidAmount > 0 && $method) {
            TransactionPayment::create([
                'business_id' => self::BUSINESS_ID,
                'transaction_id' => $sellReturn->id,
                'amount' => $paidAmount,
                'method' => $method,
                'paid_on' => now(),
                'created_by' => 1,
                'payment_line_status' => 'completed',
            ]);
        }

        return $sellReturn;
    }
}
