<?php

namespace App\Console\Commands;

use App\Business;
use App\Services\Storefront\ZeroOnlineStorefrontStockService;
use App\User;
use Illuminate\Console\Command;
use RuntimeException;

class ZeroOnlineStorefrontStock extends Command
{
    protected $signature = 'storefront:zero-online-stock
                            {--business= : Business id}
                            {--user= : User id recorded on the stock adjustments}
                            {--dry-run : Preview only}
                            {--confirm= : Must be ZERO ONLINE STOCK to execute}';

    protected $description = 'Set Online-location POS stock to zero for every product currently listed on the storefront';

    public function handle(ZeroOnlineStorefrontStockService $service): int
    {
        $businessId = (int) $this->option('business');
        if ($businessId < 1) {
            $businessId = (int) Business::query()->orderBy('id')->value('id');
        }
        if ($businessId < 1) {
            $this->error('No business found.');

            return self::FAILURE;
        }

        try {
            $preview = $service->preview($businessId);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->printPreview($preview);

        $confirm = (string) $this->option('confirm');
        $dryRun = (bool) $this->option('dry-run') || $confirm !== ZeroOnlineStorefrontStockService::CONFIRM_PHRASE;
        if ($dryRun) {
            $this->warn('Dry run only. Re-run with --confirm="'.ZeroOnlineStorefrontStockService::CONFIRM_PHRASE.'" to write stock adjustments.');

            return self::SUCCESS;
        }

        $userId = (int) $this->option('user');
        if ($userId < 1) {
            $userId = (int) User::query()->where('business_id', $businessId)->orderBy('id')->value('id');
        }
        if ($userId < 1) {
            $this->error('No user found to record on the stock adjustments.');

            return self::FAILURE;
        }

        try {
            $result = $service->execute($businessId, $userId);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Aligned variations: '.$result['aligned_variations']);
        $this->info('Adjusted variations: '.$result['adjusted_variations']);
        $this->info('Stock adjustment ids: '.($result['stock_adjustment_ids'] === [] ? 'none' : implode(', ', $result['stock_adjustment_ids'])));
        $this->printPreview($result['preview_after']);

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $preview
     */
    private function printPreview(array $preview): void
    {
        $this->line('Online location: '.$preview['online_location_name'].' ('.$preview['online_location_id'].')');
        $this->line('Selling locations: '.($preview['selling_location_names'] === [] ? 'none' : implode(', ', $preview['selling_location_names'])));
        $this->line('Listed products: '.$preview['listed_product_count']);
        $this->line('Online screen qty: '.$preview['online_vld_units']);
        $this->line('Online sellable qty: '.$preview['online_sellable_units']);
        $this->line('Variations to adjust: '.$preview['adjust_variation_count']);
        $this->line('Variations to align first: '.$preview['align_variation_count']);
        $this->line('Other selling-location qty still on listed products: '.$preview['other_selling_vld_units']);
        if (! $preview['online_is_selling_location']) {
            $this->warn('Online is not a storefront selling location, so this will not change shop qty.');
        }
        if ($preview['other_selling_location_names'] !== []) {
            $this->warn('Storefront qty also uses: '.implode(', ', $preview['other_selling_location_names']));
        }
        if ((int) $preview['untracked_listed_count'] > 0) {
            $this->warn($preview['untracked_listed_count'].' listed products do not manage stock and stay available online.');
        }
    }
}
