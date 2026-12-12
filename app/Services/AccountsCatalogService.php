<?php

namespace App\Services;

use App\Brands;
use App\Business;
use App\BusinessLocation;
use App\Category;
use App\Product;
use App\Unit;
use App\Utils\ProductUtil;
use App\Variation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Upserts one hidden POS product per Accounts offer (game+platform+offer or card category).
 *
 * Products carry the invoice name only: stock and credentials stay in Accounts, so they are
 * not stock-tracked and are flagged not_for_selling to keep them out of POS search and the shop.
 */
class AccountsCatalogService
{
    public const SKU_PREFIXES = ['ACCOUNTS-GAME-', 'ACCOUNTS-CARD-'];

    private const NAME_MAX = 191;

    public function __construct(private ProductUtil $productUtil)
    {
    }

    /**
     * @param  array<int, array{sku:string,name:string,price:float|int|string,active?:bool}>  $items
     * @param  bool  $onlyExisting  Update matching SKUs only (used to hide a deleted game's offers).
     * @return list<array{sku:string,product_id:int,variation_id:int,active:bool}>
     */
    public function upsert(int $businessId, string $kind, array $items, ?string $code = null, bool $onlyExisting = false): array
    {
        $business = Business::with('owner')->findOrFail($businessId);
        $ownerId = (int) ($business->owner->id ?? 0);
        if ($ownerId <= 0) {
            throw new RuntimeException('Business owner is required to create catalog products.');
        }

        $unitId = $this->resolveUnitId($business);
        $links = [
            'category_id' => $this->resolveCategoryId($businessId, $ownerId, $kind),
            'brand_id' => $this->resolveBrandId($businessId),
        ];
        $locationIds = BusinessLocation::where('business_id', $businessId)->pluck('id')->all();

        $results = [];
        foreach ($items as $item) {
            $sku = (string) $item['sku'];
            if ($onlyExisting && ! Product::where('business_id', $businessId)->where('sku', $sku)->exists()) {
                continue;
            }
            // Serialise per SKU across workers; the row lock below covers the same DB connection.
            $results[] = Cache::lock('accounts-catalog:'.$businessId.':'.$sku, 30)->block(10, function () use (
                $businessId, $item, $sku, $ownerId, $unitId, $links, $locationIds, $code
            ) {
                return DB::transaction(fn () => $this->upsertOne(
                    $businessId, $item, $sku, $ownerId, $unitId, $links, $locationIds, $code
                ));
            });
        }

        return $results;
    }

    /**
     * @param  array{sku:string,name:string,price:float|int|string,active?:bool}  $item
     * @param  array{category_id:int,brand_id:?int}  $links
     * @param  list<int>  $locationIds
     * @return array{sku:string,product_id:int,variation_id:int,active:bool}
     */
    private function upsertOne(
        int $businessId,
        array $item,
        string $sku,
        int $ownerId,
        int $unitId,
        array $links,
        array $locationIds,
        ?string $code
    ): array {
        $price = max(0, round((float) $item['price'], 4));
        $active = ! array_key_exists('active', $item) || (bool) $item['active'];

        $product = Product::where('business_id', $businessId)
            ->where('sku', $sku)
            ->orderBy('id')
            ->lockForUpdate()
            ->first();

        $name = $this->uniqueName($businessId, (string) $item['name'], $sku, $code);
        // A missing brand must not clear one an operator set by hand.
        $linkColumns = array_filter($links, fn ($id) => $id !== null);

        if (! $product) {
            $product = Product::create(array_merge([
                'name' => $name,
                'business_id' => $businessId,
                'type' => 'single',
                'unit_id' => $unitId,
                'tax' => null,
                'tax_type' => 'exclusive',
                'enable_stock' => 0,
                'alert_quantity' => 0,
                'sku' => $sku,
                'barcode_type' => 'C128',
                'created_by' => $ownerId,
                'is_inactive' => $active ? 0 : 1,
                'not_for_selling' => 1,
            ], $linkColumns, $this->wooSyncColumn()));

            $this->productUtil->createSingleProductVariation($product, $sku, $price, $price, 0, $price, $price);
        } else {
            $product->fill(array_merge([
                'name' => $name,
                'enable_stock' => 0,
                'not_for_selling' => 1,
                'is_inactive' => $active ? 0 : 1,
            ], $linkColumns, $this->wooSyncColumn()));
            $product->save();
        }

        $variation = Variation::where('product_id', $product->id)->whereNull('deleted_at')->orderBy('id')->first();
        if (! $variation) {
            $this->productUtil->createSingleProductVariation($product, $sku, $price, $price, 0, $price, $price);
            $variation = Variation::where('product_id', $product->id)->whereNull('deleted_at')->orderBy('id')->firstOrFail();
        } else {
            $variation->update([
                'default_purchase_price' => $price,
                'dpp_inc_tax' => $price,
                'profit_percent' => 0,
                'default_sell_price' => $price,
                'sell_price_inc_tax' => $price,
            ]);
        }

        if ($locationIds !== []) {
            $product->product_locations()->syncWithoutDetaching($locationIds);
        }

        return [
            'sku' => $sku,
            'product_id' => (int) $product->id,
            'variation_id' => (int) $variation->id,
            'active' => $active,
        ];
    }

    /**
     * Same title on two games gives the same offer name; append the game code only on a clash.
     */
    private function uniqueName(int $businessId, string $name, string $sku, ?string $code): string
    {
        $name = mb_substr(trim($name), 0, self::NAME_MAX);
        $code = trim((string) $code);
        if ($code === '') {
            return $name;
        }

        $clash = Product::where('business_id', $businessId)
            ->where('name', $name)
            ->where('sku', '!=', $sku)
            ->exists();
        if (! $clash) {
            return $name;
        }

        $suffix = ' ('.$code.')';

        return mb_substr($name, 0, self::NAME_MAX - mb_strlen($suffix)).$suffix;
    }

    private function resolveUnitId(Business $business): int
    {
        $unitId = (int) ($business->default_unit ?? 0);
        if ($unitId > 0 && Unit::where('business_id', $business->id)->whereKey($unitId)->exists()) {
            return $unitId;
        }

        $fallback = (int) Unit::where('business_id', $business->id)->orderBy('id')->value('id');
        if ($fallback <= 0) {
            throw new RuntimeException('Business has no unit to assign to catalog products.');
        }

        return $fallback;
    }

    public static function categorySlug(string $kind): string
    {
        $gameSlug = trim((string) config('services.accounts.catalog_category_slug')) ?: 'digital-games';
        if ($kind !== 'card') {
            return $gameSlug;
        }

        return trim((string) config('services.accounts.catalog_card_category_slug')) ?: $gameSlug;
    }

    public static function brandSlug(): ?string
    {
        $slug = trim((string) config('services.accounts.catalog_brand_slug'));

        return $slug !== '' ? $slug : null;
    }

    private function resolveBrandId(int $businessId): ?int
    {
        $slug = self::brandSlug();
        if ($slug === null) {
            return null;
        }

        $brandId = Brands::where('business_id', $businessId)->where('slug', $slug)->value('id');
        if (! $brandId) {
            Log::warning('Accounts catalog brand not found; products synced without a brand.', [
                'business_id' => $businessId,
                'brand_slug' => $slug,
            ]);

            return null;
        }

        return (int) $brandId;
    }

    /**
     * Uses the configured existing category; creates it only when the slug does not exist yet.
     */
    private function resolveCategoryId(int $businessId, int $ownerId, string $kind): int
    {
        $slug = self::categorySlug($kind);
        $existing = Category::where('business_id', $businessId)
            ->where('category_type', 'product')
            ->where('slug', $slug)
            ->value('id');
        if ($existing) {
            return (int) $existing;
        }

        $category = Category::create([
            'name' => $kind === 'card' ? 'Gift Cards' : 'Digital Games',
            'business_id' => $businessId,
            'parent_id' => 0,
            'created_by' => $ownerId,
            'category_type' => 'product',
            'slug' => $slug,
        ]);

        return (int) $category->id;
    }

    /**
     * @return array<string, int>
     */
    private function wooSyncColumn(): array
    {
        static $hasColumn = null;
        $hasColumn ??= Schema::hasColumn('products', 'woocommerce_disable_sync');

        return $hasColumn ? ['woocommerce_disable_sync' => 1] : [];
    }

    public static function isAccountsSku(?string $sku): bool
    {
        $sku = (string) $sku;
        foreach (self::SKU_PREFIXES as $prefix) {
            if (str_starts_with($sku, $prefix)) {
                return true;
            }
        }

        return false;
    }

    public static function isOfflineSku(?string $sku): bool
    {
        // Xbox has no offline offer; only PlayStation offline slots are blocked.
        return (bool) preg_match('/^ACCOUNTS-GAME-\d+-PS[45]-OFFLINE$/', (string) $sku);
    }

    /**
     * Staff-facing offer name. Xbox sign-in / home / full get labels; PlayStation tokens stay as stored.
     */
    public static function offerLabel(?string $type, ?string $platform = null): string
    {
        $type = strtolower(trim((string) $type));
        $xbox = $platform === 'xbox' || in_array($type, ['signin', 'home'], true);
        if ($xbox) {
            return match ($type) {
                'signin' => 'Sign-in',
                'home' => 'Home',
                'full' => 'Full',
                default => $type !== '' ? $type : 'N/A',
            };
        }

        return $type !== '' ? $type : 'N/A';
    }

    public static function lineKey(string $platform, string $offer, int $gameId): string
    {
        if ($platform === 'xbox') {
            return 'xbox_'.$offer.'_stock|game:'.$gameId;
        }

        return 'ps'.$platform.'_'.$offer.'_stock|game:'.$gameId;
    }

    /**
     * Accounts offers staff may add to a sales order: every synced SKU except offline slots,
     * which Accounts cannot allocate through the API.
     */
    public static function isSellableAccountsSku(?string $sku): bool
    {
        return self::isAccountsSku($sku) && ! self::isOfflineSku($sku);
    }

    /** POS / direct sells may also sell synced Accounts offers (sales orders always can). */
    public static function posSellEnabled(): bool
    {
        return (bool) config('services.accounts.pos_sell', true);
    }

    /**
     * Product search on a sell form: include Accounts offers on sales orders, and on
     * POS / direct sells when that is enabled.
     */
    public static function includeInSellSearch(\Illuminate\Http\Request $request): bool
    {
        return $request->boolean('include_accounts')
            && ($request->boolean('accounts_for_sales_order') || self::posSellEnabled());
    }

    /**
     * Widens a `not_for_selling = 0` product filter so sell forms can also find synced
     * Accounts offers (still hidden from the storefront).
     *
     * @param  \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder  $query
     */
    public static function whereSellableOrAccounts($query, string $column = 'products'): void
    {
        $query->where(function ($q) use ($column) {
            $q->where($column.'.not_for_selling', 0)
                ->orWhere($column.'.sku', 'like', 'ACCOUNTS-CARD-%')
                ->orWhere(function ($g) use ($column) {
                    $g->where($column.'.sku', 'like', 'ACCOUNTS-GAME-%')
                        ->where($column.'.sku', 'not like', '%-OFFLINE');
                });
        });
    }

    /**
     * Synced SKU a storefront digital line maps to (same format Accounts pushes), or null when incomplete.
     *
     * @param  array<string, mixed>  $digital
     */
    public static function skuForDigital(array $digital): ?string
    {
        $kind = (string) ($digital['kind'] ?? '');
        if ($kind === 'card') {
            $categoryId = (int) ($digital['card_category_id'] ?? 0);

            return $categoryId > 0 ? 'ACCOUNTS-CARD-'.$categoryId : null;
        }

        $gameId = (int) ($digital['game_id'] ?? 0);
        $platform = (string) ($digital['platform'] ?? '');
        $offer = strtolower((string) ($digital['type'] ?? ''));
        if ($kind !== 'game' || $gameId <= 0) {
            return null;
        }

        if ($platform === 'xbox') {
            if (! in_array($offer, ['signin', 'home', 'full'], true)) {
                return null;
            }

            return 'ACCOUNTS-GAME-'.$gameId.'-XBOX-'.strtoupper($offer);
        }

        if (! in_array($platform, ['4', '5'], true)
            || ! in_array($offer, ['primary', 'secondary', 'offline', 'full'], true)) {
            return null;
        }

        return 'ACCOUNTS-GAME-'.$gameId.'-PS'.$platform.'-'.strtoupper($offer);
    }

    /**
     * Storefront digital line (same shape the PDP / gift-card page add to cart) for a synced SKU,
     * so past orders can be re-added; null for non-Accounts SKUs and offline (not sold online).
     *
     * @return array<string, mixed>|null
     */
    public static function digitalFromSku(?string $sku, ?string $title, float $price): ?array
    {
        $sku = (string) $sku;
        if (preg_match('/^ACCOUNTS-GAME-(\d+)-XBOX-(SIGNIN|HOME|FULL)$/', $sku, $m)) {
            $offer = strtolower($m[2]);

            return [
                'kind' => 'game',
                'game_id' => (int) $m[1],
                'type' => $offer,
                'platform' => 'xbox',
                'line_key' => self::lineKey('xbox', $offer, (int) $m[1]),
                'title' => $title,
                'price' => $price,
            ];
        }

        if (preg_match('/^ACCOUNTS-GAME-(\d+)-PS([45])-(PRIMARY|SECONDARY|FULL)$/', $sku, $m)) {
            $offer = strtolower($m[3]);

            return [
                'kind' => 'game',
                'game_id' => (int) $m[1],
                'type' => $offer,
                'platform' => $m[2],
                'line_key' => self::lineKey($m[2], $offer, (int) $m[1]),
                'title' => $title,
                'price' => $price,
            ];
        }

        if (preg_match('/^ACCOUNTS-CARD-(\d+)$/', $sku, $m)) {
            return [
                'kind' => 'card',
                'card_category_id' => (int) $m[1],
                'line_key' => 'card|category:'.$m[1],
                'title' => $title,
                'price' => $price,
            ];
        }

        return null;
    }
}
