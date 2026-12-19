<?php

namespace App\Services\Storefront;

use App\Business;
use App\BusinessLocation;
use App\Events\StockAdjustmentCreatedOrModified;
use App\Exceptions\PurchaseSellMismatch;
use App\Product;
use App\Services\Stock\StockLedgerGuard;
use App\Transaction;
use App\Utils\ProductUtil;
use App\Utils\TransactionUtil;
use App\Variation;
use App\VariationLocationDetails;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Writes Online-location stock to zero for every POS product currently listed on the storefront.
 * Branch qty is left unchanged. Products stay listed and show as out of stock when Online was their only selling qty.
 */
class ZeroOnlineStorefrontStockService
{
    public const CONFIRM_PHRASE = 'ZERO ONLINE STOCK';

    private const ADJUSTMENT_CHUNK = 40;

    private const SELLABLE_CHUNK = 400;

    public function __construct(
        private StorefrontSettingService $storefrontSettings,
        private ProductUtil $productUtil,
        private TransactionUtil $transactionUtil,
        private StockLedgerGuard $ledgerGuard
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(int $businessId): array
    {
        $context = $this->context($businessId);
        $rows = $this->stockRows($businessId, $context['online_location_id'], $context['listed_product_ids']);

        $adjustRows = 0;
        $alignRows = 0;
        $onlineVld = 0.0;
        $onlineSellable = 0.0;
        $samples = [];

        foreach ($rows as $row) {
            $onlineVld += max(0, $row['vld']);
            $onlineSellable += max(0, $row['sellable']);
            if (abs($row['vld'] - $row['sellable']) > StockLedgerGuard::EPSILON) {
                $alignRows++;
            }
            if ($row['sellable'] > StockLedgerGuard::EPSILON) {
                $adjustRows++;
            }
            if (count($samples) < 8 && ($row['vld'] > StockLedgerGuard::EPSILON || $row['sellable'] > StockLedgerGuard::EPSILON)) {
                $samples[] = [
                    'sku' => $row['sku'],
                    'name' => $row['name'],
                    'vld' => $row['vld'],
                    'sellable' => $row['sellable'],
                ];
            }
        }

        return [
            'online_location_id' => $context['online_location_id'],
            'online_location_name' => $context['online_location_name'],
            'selling_location_ids' => $context['selling_location_ids'],
            'selling_location_names' => $context['selling_location_names'],
            'online_is_selling_location' => $context['online_is_selling_location'],
            'other_selling_location_names' => $context['other_selling_location_names'],
            'listed_product_count' => count($context['listed_product_ids']),
            'untracked_listed_count' => $context['untracked_listed_count'],
            'variation_count' => count($rows),
            'adjust_variation_count' => $adjustRows,
            'align_variation_count' => $alignRows,
            'online_vld_units' => round($onlineVld, 4),
            'online_sellable_units' => round($onlineSellable, 4),
            'other_selling_vld_units' => $this->otherSellingQty(
                $context['listed_product_ids'],
                $context['other_selling_location_ids']
            ),
            'samples' => $samples,
            'confirm_phrase' => self::CONFIRM_PHRASE,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(int $businessId, int $userId): array
    {
        $lock = Cache::lock('storefront-zero-online-stock-'.$businessId, 300);
        if (! $lock->get()) {
            throw new RuntimeException('A zero Online stock run is already in progress.');
        }

        try {
            $preview = $this->preview($businessId);
            $context = $this->context($businessId);
            $rows = $this->stockRows($businessId, $context['online_location_id'], $context['listed_product_ids']);

            $aligned = 0;

            foreach ($rows as $row) {
                if (abs($row['vld'] - $row['sellable']) > StockLedgerGuard::EPSILON) {
                    $this->ledgerGuard->alignScreenStockToSellable(
                        $businessId,
                        $context['online_location_id'],
                        $row['variation_id'],
                        'ZeroOnlineStorefrontStockService::execute',
                        $userId
                    );
                    $aligned++;
                }
            }

            $adjustmentLines = array_values(array_filter(
                $this->stockRows($businessId, $context['online_location_id'], $context['listed_product_ids']),
                fn (array $row) => $row['sellable'] > StockLedgerGuard::EPSILON
            ));

            $adjustmentIds = [];
            foreach (array_chunk($adjustmentLines, self::ADJUSTMENT_CHUNK) as $chunk) {
                $adjustmentIds[] = $this->writeAdjustmentChunk(
                    $businessId,
                    $userId,
                    $context['online_location_id'],
                    $chunk
                );
            }

            $adjustedIds = array_map(fn (array $row) => $row['variation_id'], $adjustmentLines);
            if ($adjustedIds !== []) {
                $vldAfter = VariationLocationDetails::query()
                    ->where('location_id', $context['online_location_id'])
                    ->whereIn('variation_id', $adjustedIds)
                    ->pluck('qty_available', 'variation_id');
                $sellableAfter = [];
                foreach (array_chunk($adjustedIds, self::SELLABLE_CHUNK) as $chunk) {
                    $sellableAfter += $this->productUtil->sellableQtyByVariation(
                        $businessId,
                        $context['online_location_id'],
                        $chunk
                    );
                }
                foreach ($adjustedIds as $variationId) {
                    $vld = (float) ($vldAfter[$variationId] ?? 0);
                    $sellable = (float) ($sellableAfter[$variationId] ?? 0);
                    if (abs($vld - $sellable) > StockLedgerGuard::EPSILON) {
                        $this->ledgerGuard->alignScreenStockToSellable(
                            $businessId,
                            $context['online_location_id'],
                            $variationId,
                            'ZeroOnlineStorefrontStockService::execute',
                            $userId
                        );
                    }
                }
            }

            $after = $this->preview($businessId);

            return [
                'preview_before' => $preview,
                'aligned_variations' => $aligned,
                'adjusted_variations' => count($adjustmentLines),
                'stock_adjustment_ids' => $adjustmentIds,
                'preview_after' => $after,
            ];
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{
     *   online_location_id:int,
     *   online_location_name:string,
     *   selling_location_ids:int[],
     *   selling_location_names:string[],
     *   other_selling_location_ids:int[],
     *   other_selling_location_names:string[],
     *   online_is_selling_location:bool,
     *   listed_product_ids:int[],
     *   untracked_listed_count:int
     * }
     */
    private function context(int $businessId): array
    {
        $online = $this->onlineLocation($businessId);
        $sellingIds = $this->storefrontSettings->getSellingLocationIds($businessId);
        $sellingLocations = $sellingIds === []
            ? collect()
            : BusinessLocation::query()
                ->where('business_id', $businessId)
                ->whereIn('id', $sellingIds)
                ->orderBy('name')
                ->get(['id', 'name']);

        $listedIds = $this->listedProductIds($businessId, $sellingIds);
        $untracked = 0;
        if ($listedIds !== []) {
            $untracked = Product::query()
                ->whereIn('id', $listedIds)
                ->where('enable_stock', 0)
                ->count();
        }

        $otherSelling = $sellingLocations->filter(fn ($loc) => (int) $loc->id !== (int) $online->id);

        return [
            'online_location_id' => (int) $online->id,
            'online_location_name' => (string) $online->name,
            'selling_location_ids' => $sellingIds,
            'selling_location_names' => $sellingLocations->pluck('name')->all(),
            'other_selling_location_ids' => $otherSelling->pluck('id')->map(fn ($id) => (int) $id)->all(),
            'other_selling_location_names' => $otherSelling->pluck('name')->all(),
            'online_is_selling_location' => in_array((int) $online->id, $sellingIds, true),
            'listed_product_ids' => $listedIds,
            'untracked_listed_count' => $untracked,
        ];
    }

    private function onlineLocation(int $businessId): BusinessLocation
    {
        $matches = BusinessLocation::query()
            ->where('business_id', $businessId)
            ->whereRaw('LOWER(TRIM(name)) = ?', ['online'])
            ->orderByDesc('is_active')
            ->get(['id', 'name', 'is_active']);

        if ($matches->count() !== 1) {
            throw new RuntimeException(
                $matches->isEmpty()
                    ? 'No business location named Online was found.'
                    : 'More than one business location is named Online. Keep a single Online location before zeroing stock.'
            );
        }

        return $matches->first();
    }

    /**
     * Same catalog eligibility as the storefront listing, without locale filtering.
     *
     * @param  int[]  $sellingIds
     * @return int[]
     */
    private function listedProductIds(int $businessId, array $sellingIds): array
    {
        if ($sellingIds === []) {
            return [];
        }

        return Product::query()
            ->where('products.business_id', $businessId)
            ->active()
            ->where('products.not_for_selling', 0)
            ->where('products.type', '!=', 'modifier')
            ->whereHas('product_locations', fn ($q) => $q->whereIn('product_locations.location_id', $sellingIds))
            ->whereHas('variations', fn ($q) => $q->whereNull('deleted_at'))
            ->orderBy('products.id')
            ->pluck('products.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @param  int[]  $productIds
     * @return list<array{product_id:int,variation_id:int,sku:string,name:string,vld:float,sellable:float,unit_price:float}>
     */
    private function stockRows(int $businessId, int $locationId, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $variations = Variation::query()
            ->join('products', 'products.id', '=', 'variations.product_id')
            ->whereIn('variations.product_id', $productIds)
            ->whereNull('variations.deleted_at')
            ->where('products.enable_stock', 1)
            ->orderBy('variations.id')
            ->get([
                'variations.id',
                'variations.product_id',
                'variations.sub_sku',
                'variations.dpp_inc_tax',
                'variations.default_purchase_price',
                'products.name',
                'products.sku',
            ]);

        if ($variations->isEmpty()) {
            return [];
        }

        $variationIds = $variations->pluck('id')->map(fn ($id) => (int) $id)->all();
        $vldMap = VariationLocationDetails::query()
            ->where('location_id', $locationId)
            ->whereIn('variation_id', $variationIds)
            ->pluck('qty_available', 'variation_id');

        $sellableMap = [];
        foreach (array_chunk($variationIds, self::SELLABLE_CHUNK) as $chunk) {
            $sellableMap += $this->productUtil->sellableQtyByVariation($businessId, $locationId, $chunk);
        }

        $rows = [];
        foreach ($variations as $variation) {
            $variationId = (int) $variation->id;
            $unitPrice = (float) ($variation->dpp_inc_tax ?: $variation->default_purchase_price ?: 0);
            $rows[] = [
                'product_id' => (int) $variation->product_id,
                'variation_id' => $variationId,
                'sku' => (string) ($variation->sub_sku ?: $variation->sku),
                'name' => (string) $variation->name,
                'vld' => (float) ($vldMap[$variationId] ?? 0),
                'sellable' => (float) ($sellableMap[$variationId] ?? 0),
                'unit_price' => $unitPrice,
            ];
        }

        return $rows;
    }

    /**
     * @param  int[]  $productIds
     * @param  int[]  $locationIds
     */
    private function otherSellingQty(array $productIds, array $locationIds): float
    {
        if ($productIds === [] || $locationIds === []) {
            return 0.0;
        }

        return (float) VariationLocationDetails::query()
            ->whereIn('product_id', $productIds)
            ->whereIn('location_id', $locationIds)
            ->sum('qty_available');
    }

    /**
     * @param  list<array{product_id:int,variation_id:int,sellable:float,unit_price:float}>  $chunk
     */
    private function writeAdjustmentChunk(int $businessId, int $userId, int $locationId, array $chunk): int
    {
        $business = Business::query()->findOrFail($businessId);

        return (int) DB::transaction(function () use ($business, $businessId, $userId, $locationId, $chunk) {
            $lines = [];
            $finalTotal = 0.0;

            foreach ($chunk as $row) {
                $qty = (float) $row['sellable'];
                $unitPrice = (float) $row['unit_price'];
                $lines[] = [
                    'product_id' => $row['product_id'],
                    'variation_id' => $row['variation_id'],
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                ];
                $finalTotal += $qty * $unitPrice;

                $this->productUtil->decreaseProductQuantity(
                    $row['product_id'],
                    $row['variation_id'],
                    $locationId,
                    $qty
                );
            }

            $refCount = $this->productUtil->setAndGetReferenceCount('stock_adjustment', $businessId);
            $adjustment = Transaction::create([
                'type' => 'stock_adjustment',
                'business_id' => $businessId,
                'location_id' => $locationId,
                'transaction_date' => now(),
                'adjustment_type' => 'abnormal',
                'additional_notes' => 'Zero Online stock for storefront-listed products',
                'total_amount_recovered' => 0,
                'final_total' => $finalTotal,
                'ref_no' => $this->productUtil->generateReferenceNumber('stock_adjustment', $refCount, $businessId),
                'created_by' => $userId,
            ]);
            $adjustment->stock_adjustment_lines()->createMany($lines);

            try {
                $this->transactionUtil->mapPurchaseSell(
                    [
                        'id' => $businessId,
                        'accounting_method' => $business->accounting_method ?: 'fifo',
                        'location_id' => $locationId,
                    ],
                    $adjustment->stock_adjustment_lines,
                    'stock_adjustment'
                );
            } catch (PurchaseSellMismatch $e) {
                throw new RuntimeException($e->getMessage(), 0, $e);
            }

            event(new StockAdjustmentCreatedOrModified($adjustment, 'added'));
            $this->transactionUtil->activityLog($adjustment, 'added', null, [], false, $businessId);

            return $adjustment->id;
        });
    }
}
