<?php

namespace App\Services\Stock;

use App\Business;
use App\Exceptions\StockLedgerImbalance;
use App\Product;
use App\PurchaseLine;
use App\StockLedgerAuditEvent;
use App\Utils\ProductUtil;
use App\Variation;
use App\VariationLocationDetails;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Single source of truth for VLD vs clamped sellable remaining.
 */
class StockLedgerGuard
{
    public const EPSILON = 0.00005;

    public function __construct(
        private ProductUtil $productUtil,
        private StockLedgerAuditor $auditor
    ) {
    }

    /**
     * Clamped sellable lot remaining (same pool as mapPurchaseSell / sellableQtyByVariation).
     */
    public function clampedSellable(int $businessId, int $locationId, int $variationId): float
    {
        $map = $this->productUtil->sellableQtyByVariation($businessId, $locationId, [$variationId]);

        return (float) ($map[$variationId] ?? 0);
    }

    /**
     * @return array{business_id:int,product_id:int,variation_id:int,location_id:int,vld:float,sellable:float,gap:float,raw_rem:float,poisoned:bool}|null
     */
    public function snapshot(int $businessId, int $locationId, int $variationId): ?array
    {
        $variation = Variation::query()->select(['id', 'product_id'])->find($variationId);
        if (! $variation) {
            return null;
        }

        $product = Product::query()->select(['id', 'business_id', 'enable_stock'])->find($variation->product_id);
        if (! $product || (int) $product->enable_stock !== 1) {
            return null;
        }

        $vld = (float) (VariationLocationDetails::query()
            ->where('variation_id', $variationId)
            ->where('location_id', $locationId)
            ->value('qty_available') ?? 0);

        $sellable = $this->clampedSellable((int) $product->business_id ?: $businessId, $locationId, $variationId);
        $rawRem = $this->rawPurchaseRemaining((int) $product->business_id ?: $businessId, $locationId, $variationId);

        return [
            'business_id' => (int) $product->business_id,
            'product_id' => (int) $product->id,
            'variation_id' => $variationId,
            'location_id' => $locationId,
            'vld' => $vld,
            'sellable' => $sellable,
            'gap' => $vld - $sellable,
            'raw_rem' => $rawRem,
            'poisoned' => $rawRem < -self::EPSILON,
        ];
    }

    /**
     * Unclamped sum of purchase-line remaining (can be negative when lots are over-consumed).
     */
    public function rawPurchaseRemaining(int $businessId, int $locationId, int $variationId): float
    {
        $value = PurchaseLine::query()
            ->join('transactions', 'transactions.id', '=', 'purchase_lines.transaction_id')
            ->where('transactions.business_id', $businessId)
            ->where('transactions.location_id', $locationId)
            ->where('transactions.status', 'received')
            ->whereIn('transactions.type', ['purchase', 'purchase_transfer', 'opening_stock', 'production_purchase'])
            ->where('purchase_lines.variation_id', $variationId)
            ->selectRaw('SUM(purchase_lines.quantity - (purchase_lines.quantity_sold + purchase_lines.quantity_adjusted + purchase_lines.quantity_returned + COALESCE(purchase_lines.mfg_quantity_used, 0))) as rem')
            ->value('rem');

        return (float) ($value ?? 0);
    }

    public function allowsOverselling(int $businessId): bool
    {
        $business = Business::query()->select(['id', 'pos_settings'])->find($businessId);
        if (! $business) {
            return false;
        }
        $settings = $business->pos_settings;
        if (is_string($settings)) {
            $settings = json_decode($settings, true) ?: [];
        }
        if (! is_array($settings)) {
            return false;
        }

        return ! empty($settings['allow_overselling']);
    }

    /**
     * Absolute VLD ≈ sellable. Use after align, or when the row must be clean.
     *
     * @throws StockLedgerImbalance
     */
    public function assertBalanced(int $businessId, int $locationId, int $variationId, string $context = ''): void
    {
        if (! $this->guardEnabled($businessId)) {
            return;
        }

        $snap = $this->snapshot($businessId, $locationId, $variationId);
        if ($snap === null) {
            return;
        }

        if (abs($snap['gap']) <= self::EPSILON) {
            return;
        }

        $suffix = $context !== '' ? ' ('.$context.')' : '';
        throw new StockLedgerImbalance(
            sprintf(
                'Stock ledger imbalance%s: variation %d at location %d — screen=%s sellable=%s gap=%s',
                $suffix,
                $variationId,
                $locationId,
                $snap['vld'],
                $snap['sellable'],
                $snap['gap']
            )
        );
    }

    /**
     * Prevent NEW drift while allowing historical gaps: gap after must match gap before.
     *
     * @param  array{gap:float}|null  $before
     *
     * @throws StockLedgerImbalance
     */
    public function assertNoNewDrift(
        int $businessId,
        int $locationId,
        int $variationId,
        ?array $before,
        string $context = ''
    ): void {
        if (! $this->guardEnabled($businessId)) {
            return;
        }
        if ($before === null) {
            return;
        }

        $after = $this->snapshot($businessId, $locationId, $variationId);
        if ($after === null) {
            return;
        }

        if (abs($after['gap'] - (float) $before['gap']) <= self::EPSILON) {
            return;
        }

        $suffix = $context !== '' ? ' ('.$context.')' : '';
        throw new StockLedgerImbalance(
            sprintf(
                'Stock ledger drift%s: variation %d at location %d — gap %s→%s (screen %s→%s, sellable %s→%s)',
                $suffix,
                $variationId,
                $locationId,
                $before['gap'],
                $after['gap'],
                $before['vld'] ?? '?',
                $after['vld'],
                $before['sellable'] ?? '?',
                $after['sellable']
            )
        );
    }

    /**
     * @param  list<array{location_id:int,variation_id:int,before?:?array}>  $pairs
     *
     * @throws StockLedgerImbalance
     */
    public function assertNoNewDriftMany(int $businessId, array $pairs, string $context = ''): void
    {
        foreach ($pairs as $pair) {
            $this->assertNoNewDrift(
                $businessId,
                (int) $pair['location_id'],
                (int) $pair['variation_id'],
                $pair['before'] ?? null,
                $context
            );
        }
    }

    private function guardEnabled(int $businessId): bool
    {
        if (! filter_var(config('stock.ledger_guard_enabled', true), FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }

        return ! $this->allowsOverselling($businessId);
    }

    /**
     * Set screen stock (VLD) to clamped sellable remaining.
     *
     * @return array{before:array,after:array}
     */
    public function alignScreenStockToSellable(
        int $businessId,
        int $locationId,
        int $variationId,
        string $source = 'StockLedgerGuard::alignScreenStockToSellable',
        ?int $userId = null
    ): array {
        $before = $this->snapshot($businessId, $locationId, $variationId);
        if ($before === null) {
            throw new StockLedgerImbalance('Product/variation not found or stock not managed.');
        }

        $variation = Variation::query()->findOrFail($variationId);
        $target = $before['sellable'];
        $actorId = $userId ?? (Auth::id() ? (int) Auth::id() : null);

        DB::transaction(function () use ($before, $variation, $locationId, $variationId, $target, $source, $actorId) {
            $row = VariationLocationDetails::query()
                ->where('variation_id', $variationId)
                ->where('location_id', $locationId)
                ->lockForUpdate()
                ->first();

            if (! $row) {
                $row = VariationLocationDetails::create([
                    'product_id' => $variation->product_id,
                    'location_id' => $locationId,
                    'variation_id' => $variationId,
                    'product_variation_id' => $variation->product_variation_id,
                    'qty_available' => 0,
                ]);
            }

            $row->qty_available = $target;
            $row->save();

            $after = $this->snapshot((int) $before['business_id'], $locationId, $variationId);
            if ($after === null) {
                return;
            }

            if ($this->auditor->enabled()) {
                StockLedgerAuditEvent::query()->create([
                    'business_id' => $after['business_id'],
                    'location_id' => $locationId,
                    'product_id' => $after['product_id'],
                    'variation_id' => $variationId,
                    'event_type' => 'admin_align_vld',
                    'source' => $source,
                    'transaction_id' => null,
                    'transaction_type' => null,
                    'ref_no' => null,
                    'vld_before' => $before['vld'],
                    'vld_after' => $after['vld'],
                    'sellable_before' => $before['sellable'],
                    'sellable_after' => $after['sellable'],
                    'gap_before' => $before['gap'],
                    'gap_after' => $after['gap'],
                    'request_id' => $this->auditor->requestId(),
                    'user_id' => $actorId,
                    'route' => null,
                    'ip' => null,
                    'context' => ['action' => 'align_screen_to_sellable'],
                    'created_at' => now(),
                ]);
            }
        });

        $after = $this->snapshot($businessId, $locationId, $variationId);

        return ['before' => $before, 'after' => $after ?? $before];
    }

    /**
     * Gap class for admin UI instructions.
     *
     * @param  array{vld:float,sellable:float,gap:float,raw_rem?:float,poisoned?:bool}  $snap
     */
    public function classify(array $snap): string
    {
        if (! empty($snap['poisoned']) || (isset($snap['raw_rem']) && $snap['raw_rem'] < -self::EPSILON)) {
            return 'poisoned_lots';
        }
        if ($snap['sellable'] <= self::EPSILON && $snap['vld'] > self::EPSILON) {
            return 'phantom';
        }
        if ($snap['gap'] > self::EPSILON) {
            return 'screen_high';
        }
        if ($snap['gap'] < -self::EPSILON) {
            return 'screen_low';
        }

        return 'balanced';
    }
}
