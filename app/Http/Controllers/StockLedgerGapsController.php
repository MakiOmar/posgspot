<?php

namespace App\Http\Controllers;

use App\BusinessLocation;
use App\Jobs\AlignStockLedgerGapJob;
use App\Services\Stock\StockLedgerGuard;
use App\StockLedgerAuditEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StockLedgerGapsController extends Controller
{
    public function __construct(private StockLedgerGuard $guard)
    {
    }

    /**
     * Reports → Stock ledger gaps
     */
    public function index(Request $request)
    {
        if (! auth()->user()->can('stock_report.view')) {
            abort(403, 'Unauthorized action.');
        }

        $businessId = (int) $request->session()->get('user.business_id');
        $locationId = $request->filled('location_id') ? (int) $request->input('location_id') : null;
        $variationId = $request->filled('variation_id') ? (int) $request->input('variation_id') : null;
        $sku = trim((string) $request->input('sku', ''));

        $businessLocations = BusinessLocation::forDropdown($businessId);

        $gaps = $this->gapRows($businessId, $locationId, $variationId, $sku);
        $alignableCount = collect($gaps)->where('gap_class', '!=', 'poisoned_lots')->count();
        $poisonedCount = collect($gaps)->where('gap_class', 'poisoned_lots')->count();

        return view('report.stock_ledger_gaps')->with([
            'gaps' => $gaps,
            'business_locations' => $businessLocations,
            'location_id' => $locationId,
            'variation_id' => $variationId,
            'sku' => $sku,
            'alignable_count' => $alignableCount,
            'poisoned_count' => $poisonedCount,
        ]);
    }

    /**
     * One-click: set screen stock (VLD) = clamped sellable lots.
     */
    public function align(Request $request)
    {
        if (! auth()->user()->can('stock_report.view')) {
            abort(403, 'Unauthorized action.');
        }

        $request->validate([
            'variation_id' => 'required|integer',
            'location_id' => 'required|integer',
            'confirm' => 'accepted',
        ]);

        $businessId = (int) $request->session()->get('user.business_id');
        $locationId = (int) $request->input('location_id');
        $variationId = (int) $request->input('variation_id');

        $snap = $this->guard->snapshot($businessId, $locationId, $variationId);
        if ($snap === null) {
            return redirect()->back()->with(['status' => [
                'success' => 0,
                'msg' => __('messages.something_went_wrong'),
            ]]);
        }

        if ($this->guard->classify($snap) === 'poisoned_lots') {
            return redirect()->back()->with(['status' => [
                'success' => 0,
                'msg' => __('report.stock_ledger_align_poisoned_blocked'),
            ]]);
        }

        try {
            $this->guard->alignScreenStockToSellable(
                $businessId,
                $locationId,
                $variationId,
                'StockLedgerGapsController::align'
            );
        } catch (\Throwable $e) {
            return redirect()->back()->with(['status' => [
                'success' => 0,
                'msg' => $e->getMessage(),
            ]]);
        }

        return redirect()->back()->with(['status' => [
            'success' => 1,
            'msg' => __('report.stock_ledger_aligned'),
        ]]);
    }

    /**
     * Queue align for every alignable gap matching current filters (skips poisoned lots).
     */
    public function bulkAlign(Request $request)
    {
        if (! auth()->user()->can('stock_report.view')) {
            abort(403, 'Unauthorized action.');
        }

        $request->validate([
            'confirm' => 'accepted',
        ]);

        $businessId = (int) $request->session()->get('user.business_id');
        $locationId = $request->filled('location_id') ? (int) $request->input('location_id') : null;
        $variationId = $request->filled('variation_id') ? (int) $request->input('variation_id') : null;
        $sku = trim((string) $request->input('sku', ''));
        $userId = auth()->id() ? (int) auth()->id() : null;

        $gaps = $this->gapRows($businessId, $locationId, $variationId, $sku);
        $queued = 0;
        $skippedPoisoned = 0;

        foreach ($gaps as $row) {
            if ($row->gap_class === 'poisoned_lots') {
                $skippedPoisoned++;
                continue;
            }

            AlignStockLedgerGapJob::dispatch(
                $businessId,
                (int) $row->location_id,
                (int) $row->variation_id,
                $userId,
                'StockLedgerGapsController::bulkAlign'
            );
            $queued++;
        }

        if ($queued === 0) {
            return redirect()->back()->with(['status' => [
                'success' => 0,
                'msg' => $skippedPoisoned > 0
                    ? __('report.stock_ledger_bulk_none_alignable', ['poisoned' => $skippedPoisoned])
                    : __('report.stock_ledger_no_gaps'),
            ]]);
        }

        return redirect()->back()->with(['status' => [
            'success' => 1,
            'msg' => __('report.stock_ledger_bulk_queued', [
                'queued' => $queued,
                'poisoned' => $skippedPoisoned,
            ]),
        ]]);
    }

    /**
     * @return list<object>
     */
    private function gapRows(int $businessId, ?int $locationId, ?int $variationId, string $sku): array
    {
        $query = DB::table('variation_location_details as vld')
            ->join('variations as v', 'v.id', '=', 'vld.variation_id')
            ->join('products as p', function ($join) use ($businessId) {
                $join->on('p.id', '=', 'vld.product_id')
                    ->where('p.enable_stock', 1)
                    ->where('p.business_id', $businessId);
            })
            ->join('business_locations as bl', function ($join) use ($businessId) {
                $join->on('bl.id', '=', 'vld.location_id')
                    ->where('bl.business_id', $businessId);
            })
            ->leftJoin(DB::raw('(
              SELECT pl.variation_id, t.location_id,
                SUM(GREATEST(pl.quantity - pl.quantity_sold - pl.quantity_adjusted - pl.quantity_returned - COALESCE(pl.mfg_quantity_used,0), 0)) AS rem,
                SUM(pl.quantity - pl.quantity_sold - pl.quantity_adjusted - pl.quantity_returned - COALESCE(pl.mfg_quantity_used,0)) AS raw_rem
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
            ->when($locationId, fn ($q) => $q->where('vld.location_id', $locationId))
            ->when($variationId, fn ($q) => $q->where('vld.variation_id', $variationId))
            ->when($sku !== '', function ($q) use ($sku) {
                $q->where(function ($inner) use ($sku) {
                    $inner->where('p.sku', $sku)->orWhere('v.sub_sku', $sku);
                });
            })
            ->orderByRaw('ABS(vld.qty_available - COALESCE(pl.rem, 0)) DESC')
            ->limit(500)
            ->select([
                'p.id as product_id',
                'p.sku',
                'p.name',
                'v.id as variation_id',
                'v.sub_sku',
                'bl.id as location_id',
                'bl.name as location_name',
                'vld.qty_available as vld',
                DB::raw('COALESCE(pl.rem, 0) as sellable'),
                DB::raw('(vld.qty_available - COALESCE(pl.rem, 0)) as gap'),
                DB::raw('COALESCE(pl.raw_rem, 0) as raw_rem'),
            ]);

        $rows = $query->get();
        $out = [];
        foreach ($rows as $row) {
            $snap = [
                'vld' => (float) $row->vld,
                'sellable' => (float) $row->sellable,
                'gap' => (float) $row->gap,
                'raw_rem' => (float) $row->raw_rem,
                'poisoned' => (float) $row->raw_rem < -StockLedgerGuard::EPSILON,
            ];
            $row->gap_class = $this->guard->classify($snap);
            $row->last_audit = StockLedgerAuditEvent::query()
                ->where('variation_id', $row->variation_id)
                ->where('location_id', $row->location_id)
                ->orderByDesc('id')
                ->first(['source', 'event_type', 'created_at']);
            $row->stock_history_url = action([ProductController::class, 'productStockHistory'], [$row->product_id]);
            $row->purchase_create_url = action([PurchaseController::class, 'create']);
            $row->transfer_list_url = action([StockTransferController::class, 'index']);
            $out[] = $row;
        }

        return $out;
    }
}
