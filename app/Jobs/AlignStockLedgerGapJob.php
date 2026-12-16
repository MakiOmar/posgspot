<?php

namespace App\Jobs;

use App\Exceptions\StockLedgerImbalance;
use App\Services\Stock\StockLedgerGuard;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Aligns one variation/location screen stock (VLD) to clamped sellable lots.
 */
class AlignStockLedgerGapJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(
        public int $businessId,
        public int $locationId,
        public int $variationId,
        public ?int $userId = null,
        public string $source = 'AlignStockLedgerGapJob'
    ) {
        $this->afterCommit();
    }

    public function handle(StockLedgerGuard $guard): void
    {
        $snap = $guard->snapshot($this->businessId, $this->locationId, $this->variationId);
        if ($snap === null) {
            return;
        }

        if ($guard->classify($snap) === 'poisoned_lots') {
            Log::warning('Skipped stock ledger align: poisoned lots', [
                'business_id' => $this->businessId,
                'location_id' => $this->locationId,
                'variation_id' => $this->variationId,
            ]);

            return;
        }

        if (abs($snap['gap']) <= StockLedgerGuard::EPSILON) {
            return;
        }

        try {
            $guard->alignScreenStockToSellable(
                $this->businessId,
                $this->locationId,
                $this->variationId,
                $this->source,
                $this->userId
            );
        } catch (StockLedgerImbalance $e) {
            Log::warning('Stock ledger align failed: '.$e->getMessage(), [
                'business_id' => $this->businessId,
                'location_id' => $this->locationId,
                'variation_id' => $this->variationId,
            ]);
            throw $e;
        }
    }
}
