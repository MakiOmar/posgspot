<?php

namespace Tests\Feature;

use App\Business;
use App\BusinessLocation;
use App\Exceptions\PurchaseSellMismatch;
use App\Product;
use App\Services\Stock\StockLedgerAuditor;
use App\StockAdjustmentLine;
use App\StockLedgerAuditEvent;
use App\Transaction;
use App\Utils\ProductUtil;
use App\Utils\TransactionUtil;
use App\Variation;
use App\VariationLocationDetails;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class StockLedgerAuditTest extends TestCase
{
    use DatabaseTransactions;

    private const BUSINESS_ID = 1;

    protected function setUp(): void
    {
        parent::setUp();
        config(['stock.ledger_audit_enabled' => true]);
        app(StockLedgerAuditor::class)->beginRequestContext();
    }

    public function test_flag_off_records_nothing(): void
    {
        config(['stock.ledger_audit_enabled' => false]);

        [$product, $variation, $locationId] = $this->stockProduct();
        $this->ensureVld($product, $variation, $locationId, 5);

        app(ProductUtil::class)->updateProductQuantity($locationId, $product->id, $variation->id, 1, 0, null, false);

        $this->assertSame(0, StockLedgerAuditEvent::where('variation_id', $variation->id)->count());
    }

    public function test_gap_change_on_vld_update_is_recorded(): void
    {
        [$product, $variation, $locationId] = $this->stockProduct();
        $auditor = app(StockLedgerAuditor::class);
        $baseline = $auditor->snapshot($locationId, $variation->id);
        $this->assertNotNull($baseline);
        // Force a known gap relative to current sellable lots.
        $this->ensureVld($product, $variation, $locationId, $baseline['sellable'] + 2);

        app(ProductUtil::class)->updateProductQuantity($locationId, $product->id, $variation->id, 1, 0, null, false);

        $event = StockLedgerAuditEvent::where('variation_id', $variation->id)
            ->where('location_id', $locationId)
            ->where('source', 'ProductUtil::updateProductQuantity')
            ->latest('id')
            ->first();

        $this->assertNotNull($event);
        $this->assertContains($event->event_type, ['gap_changed', 'gap_nonzero']);
        $this->assertEqualsWithDelta(2.0, (float) $event->gap_before, 0.0001);
        $this->assertEqualsWithDelta(3.0, (float) $event->gap_after, 0.0001);
    }

    public function test_mismatch_is_recorded(): void
    {
        [$product, $variation, $locationId] = $this->stockProduct();
        $auditor = app(StockLedgerAuditor::class);
        $snap = $auditor->snapshot($locationId, $variation->id);
        $this->assertNotNull($snap);
        // Ask for one more unit than sellable lots can cover.
        $qty = (int) floor($snap['sellable']) + 1;
        $this->ensureVld($product, $variation, $locationId, max(1, $qty));

        $adjustment = Transaction::create([
            'business_id' => self::BUSINESS_ID,
            'location_id' => $locationId,
            'type' => 'stock_adjustment',
            'status' => 'received',
            'transaction_date' => now(),
            'total_before_tax' => 0,
            'final_total' => 0,
            'created_by' => 1,
        ]);
        $line = StockAdjustmentLine::create([
            'transaction_id' => $adjustment->id,
            'product_id' => $product->id,
            'variation_id' => $variation->id,
            'quantity' => $qty,
            'unit_price' => 1,
        ]);

        $business = Business::find(self::BUSINESS_ID)->toArray();
        $business['location_id'] = $locationId;
        $business['accounting_method'] = 'fifo';
        $business['pos_settings'] = json_encode(['allow_overselling' => 0]);

        try {
            app(TransactionUtil::class)->mapPurchaseSell($business, [$line], 'stock_adjustment', false);
            $this->fail('Expected PurchaseSellMismatch');
        } catch (PurchaseSellMismatch $e) {
            // expected
        }

        $event = StockLedgerAuditEvent::where('variation_id', $variation->id)
            ->where('event_type', 'mismatch_thrown')
            ->latest('id')
            ->first();

        $this->assertNotNull($event);
        $this->assertSame('TransactionUtil::mapPurchaseSell', $event->source);
        $this->assertNotEmpty($event->context['exception_message'] ?? null);
    }

    public function test_silent_vld_rewrite_is_recorded(): void
    {
        [$product, $variation, $locationId] = $this->stockProduct();
        $this->ensureVld($product, $variation, $locationId, 4);

        $auditor = app(StockLedgerAuditor::class);
        $before = $auditor->snapshot($locationId, $variation->id);
        $this->assertNotNull($before);

        VariationLocationDetails::where('variation_id', $variation->id)
            ->where('location_id', $locationId)
            ->update(['qty_available' => 9]);

        $after = $auditor->snapshot($locationId, $variation->id);
        $this->assertNotNull($after);

        $auditor->recordSilentVldRewrite(
            $after,
            $before,
            'ProductController::productStockHistory',
            ['history_stock' => 9.0, 'previous_vld' => 4.0]
        );

        $event = StockLedgerAuditEvent::where('variation_id', $variation->id)
            ->where('event_type', 'silent_vld_rewrite')
            ->latest('id')
            ->first();

        $this->assertNotNull($event);
        $this->assertEqualsWithDelta(4.0, (float) $event->vld_before, 0.0001);
        $this->assertEqualsWithDelta(9.0, (float) $event->vld_after, 0.0001);
    }

    /** @return array{0: Product, 1: Variation, 2: int} */
    private function stockProduct(): array
    {
        $product = Product::where('business_id', self::BUSINESS_ID)->where('enable_stock', 1)->whereHas('variations')->first();
        if (! $product) {
            $this->markTestSkipped('No stock-enabled product for business 1.');
        }
        $variation = Variation::where('product_id', $product->id)->first();
        $locationId = (int) BusinessLocation::where('business_id', self::BUSINESS_ID)->value('id');

        return [$product, $variation, $locationId];
    }

    private function ensureVld(Product $product, Variation $variation, int $locationId, float $qty): void
    {
        $row = VariationLocationDetails::firstOrNew([
            'product_id' => $product->id,
            'variation_id' => $variation->id,
            'location_id' => $locationId,
        ]);
        $row->product_variation_id = $variation->product_variation_id;
        $row->qty_available = $qty;
        $row->save();
    }
}
