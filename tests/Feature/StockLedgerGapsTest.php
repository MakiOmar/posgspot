<?php

namespace Tests\Feature;

use App\BusinessLocation;
use App\Jobs\AlignStockLedgerGapJob;
use App\Product;
use App\PurchaseLine;
use App\Services\Stock\StockLedgerAuditor;
use App\Services\Stock\StockLedgerGuard;
use App\StockLedgerAuditEvent;
use App\Transaction;
use App\TransactionSellLine;
use App\TransactionSellLinesPurchaseLines;
use App\User;
use App\Utils\ProductUtil;
use App\Utils\TransactionUtil;
use App\Variation;
use App\VariationLocationDetails;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class StockLedgerGapsTest extends TestCase
{
    use DatabaseTransactions;

    private const BUSINESS_ID = 1;

    protected function setUp(): void
    {
        parent::setUp();
        config(['stock.ledger_audit_enabled' => true]);
        config(['stock.ledger_guard_enabled' => true]);
        app(StockLedgerAuditor::class)->beginRequestContext();
    }

    public function test_align_sets_vld_to_clamped_sellable_and_logs(): void
    {
        [$product, $variation, $locationId] = $this->stockProduct();
        $guard = app(StockLedgerGuard::class);
        $sellable = $guard->clampedSellable(self::BUSINESS_ID, $locationId, $variation->id);
        $this->ensureVld($product, $variation, $locationId, $sellable + 5);

        $user = $this->adminUser();
        $response = $this->actingAs($user)
            ->post('/reports/stock-ledger-gaps/align', [
                'variation_id' => $variation->id,
                'location_id' => $locationId,
                'confirm' => '1',
            ]);

        $response->assertRedirect();
        $vld = (float) VariationLocationDetails::where('variation_id', $variation->id)
            ->where('location_id', $locationId)
            ->value('qty_available');
        $this->assertEqualsWithDelta($sellable, $vld, 0.0001);

        $event = StockLedgerAuditEvent::where('variation_id', $variation->id)
            ->where('location_id', $locationId)
            ->where('event_type', 'admin_align_vld')
            ->latest('id')
            ->first();
        $this->assertNotNull($event);
        $this->assertSame('StockLedgerGapsController::align', $event->source);
    }

    public function test_gaps_index_requires_permission_and_renders(): void
    {
        $user = $this->adminUser();
        $this->actingAs($user)
            ->get('/reports/stock-ledger-gaps')
            ->assertOk()
            ->assertSee(__('report.stock_ledger_gaps'), false);
    }

    public function test_bulk_align_queues_jobs_for_alignable_gaps(): void
    {
        Queue::fake();

        [$product, $variation, $locationId] = $this->stockProduct();
        $guard = app(StockLedgerGuard::class);
        $sellable = $guard->clampedSellable(self::BUSINESS_ID, $locationId, $variation->id);
        $this->ensureVld($product, $variation, $locationId, $sellable + 4);

        $user = $this->adminUser();
        $this->actingAs($user)
            ->post('/reports/stock-ledger-gaps/bulk-align', [
                'confirm' => '1',
                'variation_id' => $variation->id,
                'location_id' => $locationId,
            ])
            ->assertRedirect();

        Queue::assertPushed(AlignStockLedgerGapJob::class, function (AlignStockLedgerGapJob $job) use ($variation, $locationId) {
            return $job->variationId === (int) $variation->id
                && $job->locationId === $locationId
                && $job->businessId === self::BUSINESS_ID
                && $job->source === 'StockLedgerGapsController::bulkAlign';
        });
    }

    public function test_align_job_sets_vld_when_handled(): void
    {
        [$product, $variation, $locationId] = $this->stockProduct();
        $guard = app(StockLedgerGuard::class);
        $sellable = $guard->clampedSellable(self::BUSINESS_ID, $locationId, $variation->id);
        $this->ensureVld($product, $variation, $locationId, $sellable + 3);

        (new AlignStockLedgerGapJob(
            self::BUSINESS_ID,
            $locationId,
            (int) $variation->id,
            1,
            'test_job'
        ))->handle($guard);

        $vld = (float) VariationLocationDetails::where('variation_id', $variation->id)
            ->where('location_id', $locationId)
            ->value('qty_available');
        $this->assertEqualsWithDelta($sellable, $vld, 0.0001);
    }

    public function test_stock_history_does_not_write_vld(): void
    {
        [$product, $variation, $locationId] = $this->stockProduct();
        $this->ensureVld($product, $variation, $locationId, 42);
        $before = (float) VariationLocationDetails::where('variation_id', $variation->id)
            ->where('location_id', $locationId)
            ->value('qty_available');

        $user = $this->adminUser();
        $this->actingAs($user)
            ->get('/products/stock-history/'.$variation->id.'?location_id='.$locationId, [
                'HTTP_X-Requested-With' => 'XMLHttpRequest',
            ])
            ->assertOk();

        $after = (float) VariationLocationDetails::where('variation_id', $variation->id)
            ->where('location_id', $locationId)
            ->value('qty_available');
        $this->assertEqualsWithDelta($before, $after, 0.0001);
    }

    public function test_map_decrement_purchase_quantity_partial_mapping(): void
    {
        [$product, $variation, $locationId] = $this->stockProduct();

        $purchase = Transaction::create([
            'business_id' => self::BUSINESS_ID,
            'location_id' => $locationId,
            'type' => 'purchase',
            'status' => 'received',
            'transaction_date' => now(),
            'total_before_tax' => 10,
            'final_total' => 10,
            'created_by' => 1,
        ]);
        $pl = PurchaseLine::create([
            'transaction_id' => $purchase->id,
            'product_id' => $product->id,
            'variation_id' => $variation->id,
            'quantity' => 10,
            'quantity_sold' => 5,
            'pp_without_discount' => 1,
            'purchase_price' => 1,
            'purchase_price_inc_tax' => 1,
        ]);

        $sell = Transaction::create([
            'business_id' => self::BUSINESS_ID,
            'location_id' => $locationId,
            'type' => 'sell',
            'status' => 'final',
            'transaction_date' => now(),
            'total_before_tax' => 5,
            'final_total' => 5,
            'created_by' => 1,
        ]);
        $sellLine = TransactionSellLine::create([
            'transaction_id' => $sell->id,
            'product_id' => $product->id,
            'variation_id' => $variation->id,
            'quantity' => 5,
            'unit_price' => 1,
            'unit_price_inc_tax' => 1,
            'item_tax' => 0,
        ]);
        // Two mapping rows: 2 + 3 (simulates split mapping)
        TransactionSellLinesPurchaseLines::create([
            'sell_line_id' => $sellLine->id,
            'purchase_line_id' => $pl->id,
            'quantity' => 2,
        ]);
        TransactionSellLinesPurchaseLines::create([
            'sell_line_id' => $sellLine->id,
            'purchase_line_id' => $pl->id,
            'quantity' => 3,
        ]);

        $util = app(TransactionUtil::class);
        $method = new \ReflectionMethod(TransactionUtil::class, 'mapDecrementPurchaseQuantity');
        $method->setAccessible(true);
        // Decrement only 2 — must not subtract 2 from both rows / over-decrement purchase.
        $method->invoke($util, $sellLine->id, 2);

        $pl->refresh();
        $this->assertEqualsWithDelta(3.0, (float) $pl->quantity_sold, 0.0001);
        $remainingMaps = TransactionSellLinesPurchaseLines::where('sell_line_id', $sellLine->id)->sum('quantity');
        $this->assertEqualsWithDelta(3.0, (float) $remainingMaps, 0.0001);
    }

    public function test_transfer_update_status_does_not_double_apply(): void
    {
        [$product, $variation, $locA] = $this->stockProduct();
        $locB = (int) BusinessLocation::where('business_id', self::BUSINESS_ID)
            ->where('id', '!=', $locA)
            ->value('id');
        if (! $locB) {
            $this->markTestSkipped('Need two locations.');
        }

        $this->ensureVld($product, $variation, $locA, 10);
        $this->ensureVld($product, $variation, $locB, 0);

        // Seed a sellable lot at source so mapPurchaseSell can succeed if re-run.
        $purchase = Transaction::create([
            'business_id' => self::BUSINESS_ID,
            'location_id' => $locA,
            'type' => 'opening_stock',
            'status' => 'received',
            'transaction_date' => now(),
            'total_before_tax' => 10,
            'final_total' => 10,
            'created_by' => 1,
        ]);
        PurchaseLine::create([
            'transaction_id' => $purchase->id,
            'product_id' => $product->id,
            'variation_id' => $variation->id,
            'quantity' => 10,
            'pp_without_discount' => 1,
            'purchase_price' => 1,
            'purchase_price_inc_tax' => 1,
        ]);

        $sellTransfer = Transaction::create([
            'business_id' => self::BUSINESS_ID,
            'location_id' => $locA,
            'type' => 'sell_transfer',
            'status' => 'final',
            'transaction_date' => now(),
            'total_before_tax' => 2,
            'final_total' => 2,
            'created_by' => 1,
            'ref_no' => 'ST-TEST-'.random_int(1000, 9999),
        ]);
        $sellLine = TransactionSellLine::create([
            'transaction_id' => $sellTransfer->id,
            'product_id' => $product->id,
            'variation_id' => $variation->id,
            'quantity' => 2,
            'unit_price' => 1,
            'unit_price_inc_tax' => 1,
            'item_tax' => 0,
        ]);
        $purchaseTransfer = Transaction::create([
            'business_id' => self::BUSINESS_ID,
            'location_id' => $locB,
            'type' => 'purchase_transfer',
            'status' => 'received',
            'transaction_date' => now(),
            'total_before_tax' => 2,
            'final_total' => 2,
            'created_by' => 1,
            'transfer_parent_id' => $sellTransfer->id,
            'ref_no' => $sellTransfer->ref_no,
        ]);
        PurchaseLine::create([
            'transaction_id' => $purchaseTransfer->id,
            'product_id' => $product->id,
            'variation_id' => $variation->id,
            'quantity' => 2,
            'transaction_sell_line_id' => $sellLine->id,
            'pp_without_discount' => 1,
            'purchase_price' => 1,
            'purchase_price_inc_tax' => 1,
        ]);

        // Simulate already-applied stock move
        app(ProductUtil::class)->decreaseProductQuantity($product->id, $variation->id, $locA, 2);
        app(ProductUtil::class)->updateProductQuantity($locB, $product->id, $variation->id, 2, 0, null, false);

        $vldABefore = (float) VariationLocationDetails::where('variation_id', $variation->id)->where('location_id', $locA)->value('qty_available');
        $vldBBefore = (float) VariationLocationDetails::where('variation_id', $variation->id)->where('location_id', $locB)->value('qty_available');

        $user = $this->adminUser();
        $this->actingAs($user)
            ->post('/stock-transfers/update-status/'.$sellTransfer->id, [
                'status' => 'completed',
            ]);

        $vldAAfter = (float) VariationLocationDetails::where('variation_id', $variation->id)->where('location_id', $locA)->value('qty_available');
        $vldBAfter = (float) VariationLocationDetails::where('variation_id', $variation->id)->where('location_id', $locB)->value('qty_available');
        $this->assertEqualsWithDelta($vldABefore, $vldAAfter, 0.0001);
        $this->assertEqualsWithDelta($vldBBefore, $vldBAfter, 0.0001);
    }

    public function test_opening_stock_qty_zero_applies_vld_delta(): void
    {
        [$product, $variation, $locationId] = $this->stockProduct();
        $this->ensureVld($product, $variation, $locationId, 7);

        $tx = Transaction::create([
            'business_id' => self::BUSINESS_ID,
            'location_id' => $locationId,
            'type' => 'opening_stock',
            'status' => 'received',
            'transaction_date' => now(),
            'total_before_tax' => 7,
            'final_total' => 7,
            'created_by' => 1,
            'opening_stock_product_id' => $product->id,
        ]);
        $pl = PurchaseLine::create([
            'transaction_id' => $tx->id,
            'product_id' => $product->id,
            'variation_id' => $variation->id,
            'quantity' => 7,
            'pp_without_discount' => 1,
            'purchase_price' => 1,
            'purchase_price_inc_tax' => 1,
        ]);

        // Mimic OpeningStockController edit path: remaining 0 + used 0 → qty_remaining 0
        $oldQty = (float) $pl->quantity;
        $qtyRemaining = 0.0;
        app(ProductUtil::class)->updateProductQuantity($locationId, $product->id, $variation->id, $qtyRemaining, $oldQty, null, false);
        $pl->quantity = $qtyRemaining;
        $pl->save();

        $vld = (float) VariationLocationDetails::where('variation_id', $variation->id)
            ->where('location_id', $locationId)
            ->value('qty_available');
        $this->assertEqualsWithDelta(0.0, $vld, 0.0001);
    }

    public function test_guard_classify_and_assert_no_new_drift(): void
    {
        [$product, $variation, $locationId] = $this->stockProduct();
        $guard = app(StockLedgerGuard::class);
        $sellable = $guard->clampedSellable(self::BUSINESS_ID, $locationId, $variation->id);
        $this->ensureVld($product, $variation, $locationId, $sellable + 3);
        $before = $guard->snapshot(self::BUSINESS_ID, $locationId, $variation->id);
        $this->assertContains($guard->classify($before), ['phantom', 'screen_high']);

        // Same gap preserved → ok
        $guard->assertNoNewDrift(self::BUSINESS_ID, $locationId, $variation->id, $before, 'test');

        // Widen gap without matching sellable → throws
        $this->ensureVld($product, $variation, $locationId, $sellable + 9);
        $this->expectException(\App\Exceptions\StockLedgerImbalance::class);
        $guard->assertNoNewDrift(self::BUSINESS_ID, $locationId, $variation->id, $before, 'test');
    }

    private function adminUser(): User
    {
        $user = User::where('business_id', self::BUSINESS_ID)->where('allow_login', 1)->whereNotNull('username')->first();
        if (! $user) {
            $this->markTestSkipped('No login user for business 1.');
        }
        config(['constants.administrator_usernames' => $user->username]);

        return $user;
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
