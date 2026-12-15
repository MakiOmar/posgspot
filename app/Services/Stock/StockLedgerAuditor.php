<?php

namespace App\Services\Stock;

use App\Product;
use App\StockLedgerAuditEvent;
use App\Utils\ProductUtil;
use App\Variation;
use App\VariationLocationDetails;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Records when screen stock (VLD) and sellable purchase-lot remaining diverge or change.
 * Never throws into the calling stock flow.
 */
class StockLedgerAuditor
{
    private ?string $requestId = null;

    private ?int $userId = null;

    private ?string $route = null;

    private ?string $ip = null;

    private ?string $sourceOverride = null;

    public function enabled(): bool
    {
        return (bool) config('stock.ledger_audit_enabled', false);
    }

    public function beginRequestContext(?Request $request = null): void
    {
        if (! $this->enabled()) {
            return;
        }

        $request ??= request();
        $this->requestId = (string) Str::uuid();
        $this->userId = Auth::id() ? (int) Auth::id() : null;
        $this->route = null;
        $this->ip = null;

        if ($request) {
            try {
                $this->route = $request->path();
                $this->ip = $request->ip();
            } catch (\Throwable $e) {
                // Console / early boot — leave null.
            }
        }
    }

    public function requestId(): ?string
    {
        return $this->requestId;
    }

    /**
     * Temporarily label nested mutators (e.g. remap calling mapPurchaseSell).
     *
     * @template T
     * @param  callable(): T  $callback
     * @return T
     */
    public function withSource(string $source, callable $callback)
    {
        $previous = $this->sourceOverride;
        $this->sourceOverride = $source;
        try {
            return $callback();
        } finally {
            $this->sourceOverride = $previous;
        }
    }

    /**
     * @return array{business_id:int,product_id:int,variation_id:int,location_id:int,vld:float,sellable:float,gap:float}|null
     */
    public function snapshot(int $locationId, int $variationId): ?array
    {
        try {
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

            $sellableMap = app(ProductUtil::class)->sellableQtyByVariation(
                (int) $product->business_id,
                $locationId,
                [$variationId]
            );
            $sellable = (float) ($sellableMap[$variationId] ?? 0);

            return [
                'business_id' => (int) $product->business_id,
                'product_id' => (int) $product->id,
                'variation_id' => $variationId,
                'location_id' => $locationId,
                'vld' => $vld,
                'sellable' => $sellable,
                'gap' => $vld - $sellable,
            ];
        } catch (\Throwable $e) {
            Log::warning('StockLedgerAuditor::snapshot failed: '.$e->getMessage());

            return null;
        }
    }

    /**
     * @param  array{business_id?:int,product_id?:int,variation_id?:int,location_id?:int,vld?:float,sellable?:float,gap?:float}|null  $before
     * @param  array<string, mixed>  $meta
     */
    public function recordAfter(
        int $locationId,
        int $variationId,
        string $source,
        array $meta = [],
        ?array $before = null,
        ?string $eventType = null
    ): void {
        if (! $this->enabled()) {
            return;
        }

        try {
            $after = $this->snapshot($locationId, $variationId);
            if ($after === null) {
                return;
            }

            $gapBefore = $before['gap'] ?? null;
            $gapAfter = $after['gap'];
            $gapChanged = $gapBefore !== null && abs((float) $gapBefore - $gapAfter) > 0.00005;
            $becameNonZero = $gapBefore !== null
                && abs((float) $gapBefore) <= 0.00005
                && abs($gapAfter) > 0.00005;

            $resolvedEvent = $eventType;
            if ($resolvedEvent === null) {
                if ($gapChanged) {
                    $resolvedEvent = $becameNonZero ? 'gap_nonzero' : 'gap_changed';
                } else {
                    // Standing gaps with no delta are not logged (avoids flooding on every sale).
                    return;
                }
            }

            $payload = $this->buildPayload($after, $before, $source, $resolvedEvent, $meta);
            $this->persist($payload);
        } catch (\Throwable $e) {
            Log::warning('StockLedgerAuditor::recordAfter failed: '.$e->getMessage());
        }
    }

    /**
     * Always persist (immediate; used on rollback paths).
     *
     * @param  array{business_id?:int,product_id?:int,variation_id?:int,location_id?:int,vld?:float,sellable?:float,gap?:float}|null  $before
     * @param  array<string, mixed>  $meta
     */
    public function recordMismatch(
        int $locationId,
        int $variationId,
        string $source,
        string $message,
        array $meta = [],
        ?array $before = null
    ): void {
        if (! $this->enabled()) {
            return;
        }

        try {
            $after = $this->snapshot($locationId, $variationId);
            if ($after === null && $before === null) {
                $variation = Variation::query()->select(['id', 'product_id'])->find($variationId);
                $product = $variation
                    ? Product::query()->select(['id', 'business_id'])->find($variation->product_id)
                    : null;
                if (! $product) {
                    return;
                }
                $after = [
                    'business_id' => (int) $product->business_id,
                    'product_id' => (int) $product->id,
                    'variation_id' => $variationId,
                    'location_id' => $locationId,
                    'vld' => 0.0,
                    'sellable' => 0.0,
                    'gap' => 0.0,
                ];
            }

            $snap = $after ?? $before;
            $meta['exception_message'] = $message;
            $payload = $this->buildPayload($snap, $before, $source, 'mismatch_thrown', $meta);
            // Must survive the caller's DB::rollBack() after PurchaseSellMismatch.
            $this->persistSurvivingRollback($payload);
        } catch (\Throwable $e) {
            Log::warning('StockLedgerAuditor::recordMismatch failed: '.$e->getMessage());
        }
    }

    /**
     * @param  array{business_id:int,product_id:int,variation_id:int,location_id:int,vld:float,sellable:float,gap:float}|null  $before
     * @param  array{business_id:int,product_id:int,variation_id:int,location_id:int,vld:float,sellable:float,gap:float}  $after
     * @param  array<string, mixed>  $meta
     */
    public function recordSilentVldRewrite(
        array $after,
        ?array $before,
        string $source,
        array $meta = []
    ): void {
        if (! $this->enabled()) {
            return;
        }

        try {
            $payload = $this->buildPayload($after, $before, $source, 'silent_vld_rewrite', $meta);
            $this->persist($payload);
        } catch (\Throwable $e) {
            Log::warning('StockLedgerAuditor::recordSilentVldRewrite failed: '.$e->getMessage());
        }
    }

    /**
     * @param  array{business_id:int,product_id:int,variation_id:int,location_id:int,vld:float,sellable:float,gap:float}  $after
     * @param  array{business_id?:int,product_id?:int,variation_id?:int,location_id?:int,vld?:float,sellable?:float,gap?:float}|null  $before
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private function buildPayload(array $after, ?array $before, string $source, string $eventType, array $meta): array
    {
        return [
            'business_id' => (int) ($after['business_id'] ?? $before['business_id'] ?? 0),
            'location_id' => (int) ($after['location_id'] ?? $before['location_id'] ?? 0),
            'product_id' => (int) ($after['product_id'] ?? $before['product_id'] ?? 0),
            'variation_id' => (int) ($after['variation_id'] ?? $before['variation_id'] ?? 0),
            'event_type' => $eventType,
            'source' => $this->sourceOverride ?: $source,
            'transaction_id' => isset($meta['transaction_id']) ? (int) $meta['transaction_id'] : null,
            'transaction_type' => isset($meta['transaction_type']) ? (string) $meta['transaction_type'] : null,
            'ref_no' => isset($meta['ref_no']) ? (string) $meta['ref_no'] : null,
            'vld_before' => $before['vld'] ?? null,
            'vld_after' => $after['vld'] ?? null,
            'sellable_before' => $before['sellable'] ?? null,
            'sellable_after' => $after['sellable'] ?? null,
            'gap_before' => $before['gap'] ?? null,
            'gap_after' => $after['gap'] ?? null,
            'request_id' => $this->requestId,
            'user_id' => $this->userId,
            'route' => $this->route,
            'ip' => $this->ip,
            'context' => $meta === [] ? null : $meta,
            'created_at' => now(),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function persist(array $payload): void
    {
        $write = static function () use ($payload): void {
            StockLedgerAuditEvent::query()->create($payload);
        };

        try {
            // PHPUnit DatabaseTransactions never commits; write immediately so assertions see rows.
            if (app()->runningUnitTests() || DB::transactionLevel() === 0) {
                $write();
            } else {
                DB::afterCommit($write);
            }
        } catch (\Throwable $e) {
            try {
                $write();
            } catch (\Throwable $inner) {
                Log::warning('StockLedgerAuditor::persist failed: '.$inner->getMessage());
            }
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function persistSurvivingRollback(array $payload): void
    {
        $write = static function () use ($payload): void {
            StockLedgerAuditEvent::query()->create($payload);
        };

        try {
            if (app()->runningUnitTests() || DB::transactionLevel() === 0) {
                $write();
            } else {
                DB::afterRollback($write);
            }
        } catch (\Throwable $e) {
            Log::warning('StockLedgerAuditor::persistSurvivingRollback failed: '.$e->getMessage(), [
                'payload' => $payload,
            ]);
        }
    }
}
