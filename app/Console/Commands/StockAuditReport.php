<?php

namespace App\Console\Commands;

use App\Product;
use App\StockLedgerAuditEvent;
use App\Variation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class StockAuditReport extends Command
{
    protected $signature = 'stock:audit-report
                            {--sku= : Product SKU or variation sub_sku}
                            {--variation= : Variation id}
                            {--location= : Business location id}
                            {--scan : List top current VLD vs sellable gaps}
                            {--limit=40 : Max rows for --scan or event trail}';

    protected $description = 'Report VLD vs sellable purchase-lot gaps and stock ledger audit events';

    public function handle(): int
    {
        $limit = max(1, (int) $this->option('limit'));

        if ($this->option('scan')) {
            return $this->scanGaps($limit);
        }

        $variationId = $this->resolveVariationId();
        if ($variationId === null) {
            $this->error('Provide --sku= or --variation=, or use --scan.');

            return self::FAILURE;
        }

        $locationId = $this->option('location') !== null ? (int) $this->option('location') : null;
        $this->printCurrentGaps($variationId, $locationId);
        $this->printEvents($variationId, $locationId, $limit);

        return self::SUCCESS;
    }

    private function resolveVariationId(): ?int
    {
        if ($this->option('variation') !== null && $this->option('variation') !== '') {
            return (int) $this->option('variation');
        }

        $sku = trim((string) $this->option('sku'));
        if ($sku === '') {
            return null;
        }

        $product = Product::query()->where('sku', $sku)->first();
        if ($product) {
            return (int) Variation::query()->where('product_id', $product->id)->value('id');
        }

        $variation = Variation::query()->where('sub_sku', $sku)->first();

        return $variation ? (int) $variation->id : null;
    }

    private function printCurrentGaps(int $variationId, ?int $locationId): void
    {
        $rows = $this->gapQuery()
            ->where('vld.variation_id', $variationId)
            ->when($locationId, fn ($q) => $q->where('vld.location_id', $locationId))
            ->orderByRaw('ABS(vld.qty_available - COALESCE(pl.rem, 0)) DESC')
            ->get();

        $this->info("Current gaps for variation {$variationId}:");
        if ($rows->isEmpty()) {
            $this->line('  (none — VLD matches sellable at listed locations)');

            return;
        }

        foreach ($rows as $r) {
            $this->line(sprintf(
                '  loc=%s(%d) vld=%s sellable=%s gap=%s | %s [%s]',
                $r->location_name,
                $r->location_id,
                $r->vld_qty,
                $r->purchase_rem,
                $r->gap,
                $r->name,
                $r->sku
            ));
        }
    }

    private function printEvents(int $variationId, ?int $locationId, int $limit): void
    {
        $events = StockLedgerAuditEvent::query()
            ->where('variation_id', $variationId)
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        $this->newLine();
        $this->info("Recent audit events (limit {$limit}):");
        if ($events->isEmpty()) {
            $this->line('  (none — enable STOCK_LEDGER_AUDIT_ENABLED and reproduce the action)');

            return;
        }

        foreach ($events as $e) {
            $this->line(sprintf(
                '  #%d %s %s loc=%d gap %s→%s req=%s src=%s',
                $e->id,
                $e->created_at,
                $e->event_type,
                $e->location_id,
                $e->gap_before ?? 'n/a',
                $e->gap_after ?? 'n/a',
                $e->request_id ?? '-',
                $e->source
            ));
        }
    }

    private function scanGaps(int $limit): int
    {
        $rows = $this->gapQuery()
            ->orderByRaw('ABS(vld.qty_available - COALESCE(pl.rem, 0)) DESC')
            ->limit($limit)
            ->get();

        // Clamped sellable (GREATEST per line) — same pool as mapPurchaseSell / StockLedgerGuard.
        $stats = DB::selectOne("
            SELECT
              COUNT(*) AS gap_rows,
              SUM(CASE WHEN vld.qty_available > COALESCE(pl.rem, 0) THEN 1 ELSE 0 END) AS vld_higher,
              SUM(CASE WHEN vld.qty_available < COALESCE(pl.rem, 0) THEN 1 ELSE 0 END) AS purchase_higher,
              SUM(CASE WHEN vld.qty_available > 0 AND COALESCE(pl.rem, 0) <= 0 THEN 1 ELSE 0 END) AS phantom_only,
              COUNT(DISTINCT vld.product_id) AS products_affected
            FROM variation_location_details vld
            JOIN products p ON p.id = vld.product_id AND p.enable_stock = 1
            LEFT JOIN (
              SELECT pl.variation_id, t.location_id,
                SUM(GREATEST(pl.quantity - pl.quantity_sold - pl.quantity_adjusted - pl.quantity_returned - COALESCE(pl.mfg_quantity_used,0), 0)) AS rem
              FROM purchase_lines pl
              JOIN transactions t ON t.id = pl.transaction_id
              WHERE t.status = 'received'
                AND t.type IN ('purchase','purchase_transfer','opening_stock','production_purchase')
              GROUP BY pl.variation_id, t.location_id
            ) pl ON pl.variation_id = vld.variation_id AND pl.location_id = vld.location_id
            WHERE ABS(vld.qty_available - COALESCE(pl.rem, 0)) > 0.00005
        ");

        $this->info(sprintf(
            'Gap scan: rows=%s products=%s vld_higher=%s purchase_higher=%s phantom_only=%s',
            $stats->gap_rows ?? 0,
            $stats->products_affected ?? 0,
            $stats->vld_higher ?? 0,
            $stats->purchase_higher ?? 0,
            $stats->phantom_only ?? 0
        ));

        foreach ($rows as $r) {
            $this->line(sprintf(
                '  sku=%s loc=%s(%d) vld=%s rem=%s gap=%s | %s',
                $r->sku,
                $r->location_name,
                $r->location_id,
                $r->vld_qty,
                $r->purchase_rem,
                $r->gap,
                $r->name
            ));
        }

        return self::SUCCESS;
    }

    private function gapQuery()
    {
        return DB::table('variation_location_details as vld')
            ->join('variations as v', 'v.id', '=', 'vld.variation_id')
            ->join('products as p', function ($join) {
                $join->on('p.id', '=', 'vld.product_id')->where('p.enable_stock', 1);
            })
            ->join('business_locations as bl', 'bl.id', '=', 'vld.location_id')
            ->leftJoin(DB::raw('(
              SELECT pl.variation_id, t.location_id,
                SUM(GREATEST(pl.quantity - pl.quantity_sold - pl.quantity_adjusted - pl.quantity_returned - COALESCE(pl.mfg_quantity_used,0), 0)) AS rem
              FROM purchase_lines pl
              JOIN transactions t ON t.id = pl.transaction_id
              WHERE t.status = \'received\'
                AND t.type IN (\'purchase\',\'purchase_transfer\',\'opening_stock\',\'production_purchase\')
              GROUP BY pl.variation_id, t.location_id
            ) pl'), function ($join) {
                $join->on('pl.variation_id', '=', 'vld.variation_id')
                    ->on('pl.location_id', '=', 'vld.location_id');
            })
            ->whereRaw('ABS(vld.qty_available - COALESCE(pl.rem, 0)) > 0.00005')
            ->select([
                'p.id as product_id',
                'p.sku',
                'p.name',
                'v.id as variation_id',
                'bl.id as location_id',
                'bl.name as location_name',
                'vld.qty_available as vld_qty',
                DB::raw('COALESCE(pl.rem, 0) as purchase_rem'),
                DB::raw('(vld.qty_available - COALESCE(pl.rem, 0)) as gap'),
            ]);
    }
}
