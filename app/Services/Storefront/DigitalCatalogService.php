<?php

namespace App\Services\Storefront;

use App\Product;
use App\Services\AccountsCatalogService;
use App\Services\Storefront\Accounts\AccountsApiClient;
use App\Variation;
use Illuminate\Support\Facades\Cache;

/**
 * Proxies Accounts digital catalog and maps lines to configured POS product/variation IDs.
 */
class DigitalCatalogService
{
    /** PlayStation offers the storefront sells that Accounts syncs as their own POS product. */
    private const SYNCED_OFFERS = ['primary', 'secondary', 'full'];

    /** Xbox offers. Offline is not sold. */
    private const XBOX_SYNCED_OFFERS = ['signin', 'home', 'full'];

    public function __construct(
        private AccountsApiClient $accounts,
        private StorefrontSettingService $settings,
        private StorefrontHtmlSanitizer $htmlSanitizer
    ) {
    }

    public function isEnabled(int $businessId): bool
    {
        $digital = $this->settings->get($businessId)['digital'] ?? [];

        return ! empty($digital['enabled']);
    }

    /**
     * @return array{primary:?array,secondary:?array,gift_card:?array}
     */
    public function posSkuMap(int $businessId): array
    {
        $digital = $this->settings->get($businessId)['digital'] ?? [];

        return [
            'primary' => $this->resolveSku((int) ($digital['primary_product_id'] ?? 0), $businessId),
            'secondary' => $this->resolveSku((int) ($digital['secondary_product_id'] ?? 0), $businessId),
            'gift_card' => $this->resolveSku((int) ($digital['gift_card_product_id'] ?? 0), $businessId),
        ];
    }

    public function listGames(
        int $businessId,
        string $platform,
        int $page = 1,
        ?string $q = null,
        string $productType = 'game',
        bool $inStockOnly = false
    ): array {
        $productType = $productType === 'subscription' ? 'subscription' : 'game';
        $term = trim((string) $q);
        $path = 'api/games/platform/'.$platform;
        $accountsBase = $this->accounts->baseUrl();
        $requestUrl = ($accountsBase !== '' ? $accountsBase.'/' : '').$path
            .'?page='.$page.'&product_type='.$productType;
        if ($term !== '') {
            $requestUrl .= '&q='.rawurlencode($term);
        }
        if ($inStockOnly) {
            $requestUrl .= '&in_stock_only=1';
        }
        $skus = $this->posSkuMap($businessId);

        $result = $this->accounts->getGamesByPlatform(
            $platform,
            $page,
            $term !== '' ? $term : null,
            $productType,
            $inStockOnly
        );
        $body = is_array($result['body'] ?? null) ? $result['body'] : [];
        $rawGames = $body['data'] ?? [];
        if (! is_array($rawGames)) {
            $rawGames = [];
        }

        $games = $result['success']
            ? $this->withPosOffers(
                $businessId,
                array_map(fn ($game) => $this->normalizeGameListItem($game), $rawGames),
                $platform
            )
            : [];

        // Accounts filters before pagination; this re-check only guards an older Accounts that ignores the param.
        if ($inStockOnly) {
            $games = array_values(array_filter($games, fn ($game) => $this->isListGameSellable($game)));
        }

        $debug = $this->catalogDebugEnabled() ? [
            'accounts_base' => $accountsBase !== '' ? $accountsBase : '(empty — set ACCOUNTS_BASE_URL)',
            'request_method' => 'GET',
            'request_path' => $path,
            'request_url' => $requestUrl,
            'platform' => $platform,
            'product_type' => $productType,
            'page' => $page,
            'in_stock_only' => $inStockOnly,
            'http_status' => (int) ($result['status'] ?? 0),
            'accounts_ok' => (bool) $result['success'],
            'error' => $result['error'] ?? null,
            'body_keys' => array_values(array_map('strval', array_keys($body))),
            'raw_item_count' => count($rawGames),
            'normalized_count' => count($games),
            'paginator_total' => $body['total'] ?? null,
            'skus' => [
                'primary' => $skus['primary']['variation_id'] ?? null,
                'secondary' => $skus['secondary']['variation_id'] ?? null,
            ],
            'reason' => $this->emptyGamesReason(
                $accountsBase,
                $result['success'],
                (int) ($result['status'] ?? 0),
                $result['error'] ?? null,
                count($rawGames),
                $games,
                $skus
            ),
        ] : null;
        $debugPayload = $debug !== null ? ['debug' => $debug] : [];

        if (! $result['success']) {
            return [
                'success' => false,
                'error' => $result['error'] ?? 'Failed to load games',
                'status' => $result['status'] ?: 502,
            ] + $debugPayload;
        }

        return [
            'success' => true,
            'data' => [
                'platform' => $platform,
                'product_type' => $productType,
                'skus' => $skus,
                'games' => $games,
                'meta' => [
                    'current_page' => $body['current_page'] ?? $page,
                    'last_page' => $body['last_page'] ?? 1,
                    'per_page' => $body['per_page'] ?? 20,
                    'total' => $body['total'] ?? count($games),
                ],
            ] + $debugPayload,
        ];
    }

    /**
     * Diagnostics expose internal hosts and request URLs, so they are only returned when APP_DEBUG is on.
     */
    public function catalogDebugEnabled(): bool
    {
        return (bool) config('app.debug');
    }

    /**
     * Featured digital games for both platforms (Accounts GET /api/games/featured).
     *
     * @return array{
     *   success: bool,
     *   error?: string,
     *   status?: int,
     *   data?: array{
     *     count: int,
     *     product_type: string,
     *     games: array{4: list<array<string, mixed>>, 5: list<array<string, mixed>>},
     *     tiles: list<array<string, mixed>>,
     *     skus: array
     *   }
     * }
     */
    public function getFeaturedGames(int $businessId, int $count = 4, string $productType = 'game'): array
    {
        $productType = $productType === 'subscription' ? 'subscription' : 'game';
        $count = max(1, min(50, $count));
        $skus = $this->posSkuMap($businessId);

        if (! $this->isEnabled($businessId)) {
            return [
                'success' => true,
                'data' => [
                    'count' => $count,
                    'product_type' => $productType,
                    'games' => ['4' => [], '5' => []],
                    'tiles' => [],
                    'skus' => $skus,
                ],
            ];
        }

        $result = $this->accounts->getFeaturedGames($count, $productType);
        if (! $result['success']) {
            return [
                'success' => false,
                'error' => $result['error'] ?? 'Failed to load featured games',
                'status' => $result['status'] ?: 502,
            ];
        }

        $body = is_array($result['body'] ?? null) ? $result['body'] : [];
        $ps4 = $this->withPosOffers($businessId, $this->normalizeFeaturedPlatformList($body['4'] ?? []), '4');
        $ps5 = $this->withPosOffers($businessId, $this->normalizeFeaturedPlatformList($body['5'] ?? []), '5');

        return [
            'success' => true,
            'data' => [
                'count' => $count,
                'product_type' => $productType,
                'games' => [
                    '4' => $ps4,
                    '5' => $ps5,
                ],
                'tiles' => $this->featuredGamesToPromoTiles($ps5, $ps4, $count),
                'skus' => $skus,
            ],
        ];
    }

    /**
     * Homepage promo tiles from featured lists (PS5 first, then PS4).
     * `$count` is the total number of unique tiles (by game id), not per platform.
     *
     * @return list<array{id: string, image_url: string, href: string, label: string, game_id: int, platform: string}>
     */
    public function featuredPromoTiles(int $businessId, int $count = 4): array
    {
        $count = max(1, min(50, $count));
        // Ask Accounts for enough candidates per platform, then take `$count` unique tiles.
        $result = $this->getFeaturedGames($businessId, $count, 'game');
        if (empty($result['success'])) {
            return [];
        }

        $tiles = $result['data']['tiles'] ?? [];

        return is_array($tiles) ? array_values($tiles) : [];
    }

    /**
     * @param  mixed  $raw
     * @return list<array<string, mixed>>
     */
    private function normalizeFeaturedPlatformList($raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $game) {
            if (! is_array($game) && ! is_object($game)) {
                continue;
            }
            $normalized = $this->normalizeGameListItem($game);
            if ((int) ($normalized['id'] ?? 0) < 1) {
                continue;
            }
            $out[] = $normalized;
        }

        return $out;
    }

    /**
     * Build promo tiles: PS5 first, then PS4; one tile per game id; hard-cap to `$limit`.
     *
     * @param  list<array<string, mixed>>  $ps5
     * @param  list<array<string, mixed>>  $ps4
     * @return list<array{id: string, image_url: string, href: string, label: string, game_id: int, platform: string}>
     */
    private function featuredGamesToPromoTiles(array $ps5, array $ps4, int $limit = 4): array
    {
        $limit = max(1, min(50, $limit));
        $tiles = [];
        $seen = [];

        foreach ([['5', $ps5], ['4', $ps4]] as [$platform, $games]) {
            foreach ($games as $game) {
                if (! is_array($game)) {
                    continue;
                }
                $id = (int) ($game['id'] ?? 0);
                if ($id < 1 || isset($seen[$id])) {
                    continue;
                }
                $image = trim((string) ($game['image_url'] ?? ''));
                if ($image === '') {
                    continue;
                }
                $seen[$id] = true;
                $tiles[] = [
                    'id' => 'ps'.$platform.'-'.$id,
                    'image_url' => $image,
                    'href' => '/games/'.$id.'?platform='.$platform,
                    'label' => (string) ($game['title'] ?? ''),
                    'game_id' => $id,
                    'platform' => (string) $platform,
                ];
                if (count($tiles) >= $limit) {
                    return $tiles;
                }
            }
        }

        return $tiles;
    }

    /**
     * Autocomplete / search hits for PS4, PS5, and Xbox digital games.
     *
     * @return list<array<string, mixed>>
     */
    public function searchGames(int $businessId, string $q, int $limit = 8, int $maxPages = 1): array
    {
        $term = trim($q);
        if ($term === '' || ! $this->isEnabled($businessId)) {
            return [];
        }

        $limit = max(1, $limit);
        $maxPages = max(1, $maxPages);
        $hits = [];

        foreach (['4', '5', 'xbox'] as $platform) {
            for ($page = 1; $page <= $maxPages; $page++) {
                $result = $this->listGames($businessId, $platform, $page, $term);
                if (empty($result['success'])) {
                    break;
                }

                $games = is_array($result['data']['games'] ?? null) ? $result['data']['games'] : [];
                foreach ($games as $game) {
                    if (! is_array($game)) {
                        continue;
                    }
                    $hits[] = $this->formatGameSearchHit($game, $platform);
                    if (count($hits) >= $limit) {
                        return $hits;
                    }
                }

                $lastPage = (int) ($result['data']['meta']['last_page'] ?? 1);
                if ($page >= $lastPage) {
                    break;
                }
            }
        }

        return $hits;
    }

    /**
     * Autocomplete / search hits for gift card categories.
     *
     * @return list<array<string, mixed>>
     */
    public function searchGiftCards(int $businessId, string $q, int $limit = 8): array
    {
        $term = trim($q);
        if ($term === '' || ! $this->isEnabled($businessId)) {
            return [];
        }

        $result = $this->listCardCategories($businessId);
        if (empty($result['success'])) {
            return [];
        }

        $categories = is_array($result['data']['categories'] ?? null) ? $result['data']['categories'] : [];
        $hits = [];
        foreach ($categories as $category) {
            if (! is_array($category)) {
                continue;
            }
            $name = (string) ($category['name'] ?? '');
            if (! $this->matchesSearchTerm([$name], $term)) {
                continue;
            }
            $hits[] = $this->formatGiftCardSearchHit($category);
            if (count($hits) >= $limit) {
                break;
            }
        }

        return $hits;
    }

    /**
     * @param  array{primary:?array,secondary:?array,gift_card:?array}  $skus
     */
    private function emptyGamesReason(
        string $accountsBase,
        bool $ok,
        int $httpStatus,
        ?string $error,
        int $rawCount,
        array $games,
        array $skus
    ): string {
        if ($accountsBase === '') {
            return 'ACCOUNTS_BASE_URL is empty — POS cannot reach the Accounts API.';
        }
        if (! $ok) {
            return 'Accounts request failed (HTTP '.$httpStatus.'): '.($error ?: 'unknown error');
        }
        if ($rawCount === 0) {
            return 'Accounts returned an empty list for this platform/page (no stocked games, or wrong Accounts base URL).';
        }
        if ($games === []) {
            return 'Accounts returned items but none could be normalized for the storefront.';
        }
        if (empty($skus['primary']) && empty($skus['secondary'])) {
            $unsynced = count(array_filter($games, fn (array $game) => (array) ($game['pos_offers'] ?? []) === []));
            if ($unsynced > 0) {
                return $unsynced.' of '.count($games).' listed games have no synced POS product and no shared SKU is configured (add-to-cart fails for them; run pos:sync-catalog in Accounts).';
            }
        }

        return 'ok';
    }

    public function getGame(int $businessId, int $gameId): array
    {
        $cacheKey = 'storefront.digital.game.'.$gameId;
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && ! empty($cached['success'])) {
            $result = $cached;
        } else {
            $result = $this->accounts->getGame($gameId);
            if (! empty($result['success'])) {
                Cache::put($cacheKey, $result, now()->addSeconds(20));
            }
        }

        if (! $result['success']) {
            return ['success' => false, 'error' => $result['error'] ?? 'Game not found', 'status' => $result['status'] ?: 404];
        }

        $body = $result['body'] ?? [];
        $game = $body['data'] ?? $body;
        if (is_object($game)) {
            $game = (array) $game;
        }
        if (! is_array($game)) {
            $game = [];
        }

        $game = DigitalGameOffer::normalizeDetail($game);
        foreach (['image_url', 'ps4_image_url', 'ps5_image_url', 'xbox_image_url'] as $imageKey) {
            if (! empty($game[$imageKey])) {
                $game[$imageKey] = $this->absoluteAccountsUrl((string) $game[$imageKey]);
            }
        }

        // Pass through Accounts description when present; sanitize like physical PDP HTML.
        $description = $game['description'] ?? null;
        if (is_string($description) && trim($description) !== '') {
            $game['description'] = $this->htmlSanitizer->sanitize($description);
        } else {
            $game['description'] = null;
        }

        $excerpt = $game['excerpt'] ?? null;
        if (is_string($excerpt) && trim($excerpt) !== '') {
            $game['excerpt'] = trim($excerpt);
        } else {
            $game['excerpt'] = null;
        }

        $productType = ($game['product_type'] ?? '') === 'subscription' ? 'subscription' : 'game';
        $game['product_type'] = $productType;
        $game['gallery'] = $this->normalizeGallery($game['gallery'] ?? null);
        $game['reviews'] = $this->normalizeReviews($game['reviews'] ?? null);
        $game['pos_offers'] = $this->gamePosOffers($businessId, [$gameId])[$gameId] ?? (object) [];

        return [
            'success' => true,
            'data' => [
                'game' => $game,
                'skus' => $this->posSkuMap($businessId),
            ],
        ];
    }

    /**
     * Proxy Accounts public review submit.
     *
     * @param  array{phone: string, stars: int, comment?: string, game_id?: int, card_category_id?: int}  $payload
     * @return array{success: bool, status: int, body?: mixed, error?: string}
     */
    public function submitReview(array $payload): array
    {
        $result = $this->accounts->submitReview($payload);
        if (! $result['success']) {
            return [
                'success' => false,
                'error' => $result['error'] ?? 'Failed to submit review',
                'status' => (int) ($result['status'] ?: 422),
                'body' => $result['body'] ?? null,
            ];
        }

        return [
            'success' => true,
            'status' => (int) ($result['status'] ?: 201),
            'body' => $result['body'] ?? null,
        ];
    }

    /**
     * Resolve Accounts catalog unit price for a digital cart line (same source as send-to-POS order.price).
     *
     * @param  array<string, mixed>  $digital
     */
    public function resolveOfferPrice(int $businessId, array $digital): ?float
    {
        $kind = (string) ($digital['kind'] ?? '');
        if ($kind === 'game') {
            $gameId = (int) ($digital['game_id'] ?? 0);
            if ($gameId <= 0) {
                return null;
            }
            $platform = (string) ($digital['platform'] ?? '4');
            if (! in_array($platform, DigitalGameOffer::PLATFORMS, true)) {
                $platform = '4';
            }
            $rawType = strtolower((string) ($digital['type'] ?? ''));
            if (! in_array($rawType, DigitalGameOffer::offersFor($platform), true)) {
                return null;
            }
            $type = DigitalGameOffer::normalizeType($rawType, $platform);

            $result = $this->getGame($businessId, $gameId);
            if (! $result['success']) {
                return null;
            }
            $game = is_array($result['data']['game'] ?? null) ? $result['data']['game'] : [];
            $price = DigitalGameOffer::price($game, $platform, $type);

            return $price > 0 ? $price : null;
        }

        if ($kind === 'card') {
            $categoryId = (int) ($digital['card_category_id'] ?? 0);
            if ($categoryId <= 0) {
                return null;
            }
            $result = $this->listCardCategories($businessId);
            if (! $result['success']) {
                return null;
            }
            $categories = is_array($result['data']['categories'] ?? null) ? $result['data']['categories'] : [];
            foreach ($categories as $category) {
                if (! is_array($category)) {
                    continue;
                }
                if ((int) ($category['id'] ?? 0) !== $categoryId) {
                    continue;
                }
                $price = $category['price'] ?? null;
                if ($price !== null && $price !== '' && is_numeric($price) && (float) $price > 0) {
                    return (float) $price;
                }
            }
        }

        return null;
    }

    public function listCardCategories(int $businessId): array
    {
        $result = $this->accounts->getCardCategories();
        if (! $result['success']) {
            return ['success' => false, 'error' => $result['error'] ?? 'Failed to load gift cards', 'status' => $result['status']];
        }

        $body = $result['body'] ?? [];
        $categories = $body['data'] ?? $body;
        if (! is_array($categories)) {
            $categories = [];
        }

        // Public payload: omit nested card stock rows (browser never needs them).
        $normalized = [];
        foreach ($categories as $category) {
            if (is_object($category)) {
                $category = (array) $category;
            }
            if (! is_array($category)) {
                continue;
            }
            $normalized[] = [
                'id' => (int) ($category['id'] ?? 0),
                'name' => (string) ($category['name'] ?? ''),
                'price' => $category['price'] ?? 0,
                'poster_image' => $this->absoluteAccountsUrl(
                    isset($category['poster_image']) ? (string) $category['poster_image'] : null
                ),
                'card_art' => $this->normalizeCardArt($category['card_art'] ?? null),
                'classification' => $this->normalizeClassification($category['classification'] ?? null),
            ];
        }

        $posSkus = $this->cardPosSkus($businessId, array_column($normalized, 'id'));
        foreach ($normalized as &$row) {
            $row['pos_sku'] = $posSkus[$row['id']] ?? null;
        }
        unset($row);

        return [
            'success' => true,
            'data' => [
                'categories' => $normalized,
                'skus' => $this->posSkuMap($businessId),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function checkGameStock(array $payload): array
    {
        return $this->accounts->checkStock($payload);
    }

    /**
     * Proxy Accounts card stock check.
     *
     * Storefront clients send `card_category_id`; Accounts `POST /orders/check_card_stock`
     * validates `category_id` only — remap here so the public shape stays consistent with
     * receive/reviews (`card_category_id`).
     *
     * @param  array<string, mixed>  $payload
     */
    public function checkCardStock(array $payload): array
    {
        $categoryId = (int) ($payload['category_id'] ?? $payload['card_category_id'] ?? 0);
        if ($categoryId <= 0) {
            return [
                'success' => false,
                'status' => 422,
                'body' => null,
                'error' => 'card_category_id is required',
            ];
        }

        return $this->accounts->checkCardStock([
            'category_id' => $categoryId,
        ]);
    }

    /**
     * @return array{product_id:int,variation_id:int,name:string,image_url:?string}|null
     */
    private function resolveSku(int $productId, int $businessId): ?array
    {
        if ($productId <= 0) {
            return null;
        }

        $product = Product::where('business_id', $businessId)
            ->where('id', $productId)
            ->where('is_inactive', 0)
            ->first();
        if (! $product) {
            return null;
        }

        $variation = Variation::where('product_id', $product->id)->whereNull('deleted_at')->first();
        if (! $variation) {
            return null;
        }

        return [
            'product_id' => (int) $product->id,
            'variation_id' => (int) $variation->id,
            'name' => (string) $product->name,
            'image_url' => $product->image_url ?? null,
        ];
    }

    /**
     * Active synced POS products per offer, read from POS by SKU so clients never add a
     * product Accounts linked but POS has since deactivated.
     *
     * @param  list<int>  $gameIds
     * @return array<int, array<string, array<string, array{product_id:int,variation_id:int,name:string,image_url:?string}>>>
     */
    public function gamePosOffers(int $businessId, array $gameIds, ?string $platform = null): array
    {
        $platforms = $platform !== null ? [$platform] : ['4', '5', 'xbox'];
        $keys = [];
        foreach (array_unique(array_filter($gameIds, fn ($id) => $id > 0)) as $gameId) {
            foreach ($platforms as $plat) {
                $offers = $plat === 'xbox' ? self::XBOX_SYNCED_OFFERS : self::SYNCED_OFFERS;
                foreach ($offers as $offer) {
                    $sku = AccountsCatalogService::skuForDigital([
                        'kind' => 'game', 'game_id' => $gameId, 'platform' => $plat, 'type' => $offer,
                    ]);
                    $keys[$sku] = [$gameId, $plat, $offer];
                }
            }
        }

        $out = [];
        foreach ($this->activeProductsBySku($businessId, array_keys($keys)) as $sku => $row) {
            [$gameId, $plat, $offer] = $keys[$sku];
            $out[$gameId][$plat][$offer] = $row;
        }

        return $out;
    }

    /**
     * @param  list<int>  $categoryIds
     * @return array<int, array{product_id:int,variation_id:int,name:string,image_url:?string}>
     */
    public function cardPosSkus(int $businessId, array $categoryIds): array
    {
        $keys = [];
        foreach (array_unique(array_filter($categoryIds, fn ($id) => $id > 0)) as $categoryId) {
            $keys[AccountsCatalogService::skuForDigital(['kind' => 'card', 'card_category_id' => $categoryId])] = $categoryId;
        }

        $out = [];
        foreach ($this->activeProductsBySku($businessId, array_keys($keys)) as $sku => $row) {
            $out[$keys[$sku]] = $row;
        }

        return $out;
    }

    /**
     * @param  list<string>  $skus
     * @return array<string, array{product_id:int,variation_id:int,name:string,image_url:?string}>
     */
    private function activeProductsBySku(int $businessId, array $skus): array
    {
        if ($skus === []) {
            return [];
        }

        $out = [];
        Product::where('business_id', $businessId)
            ->whereIn('sku', $skus)
            ->where('is_inactive', 0)
            ->with(['variations' => fn ($q) => $q->orderBy('id')])
            ->get()
            ->each(function (Product $product) use (&$out) {
                $variation = $product->variations->first();
                if (! $variation || isset($out[$product->sku])) {
                    return;
                }
                $out[$product->sku] = [
                    'product_id' => (int) $product->id,
                    'variation_id' => (int) $variation->id,
                    'name' => (string) $product->name,
                    'image_url' => $product->image_url ?? null,
                ];
            });

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $games
     * @return list<array<string, mixed>>
     */
    private function withPosOffers(int $businessId, array $games, ?string $platform = null): array
    {
        $offers = $this->gamePosOffers($businessId, array_map(fn ($g) => (int) ($g['id'] ?? 0), $games), $platform);

        return array_map(function (array $game) use ($offers) {
            $game['pos_offers'] = $offers[(int) ($game['id'] ?? 0)] ?? (object) [];

            return $game;
        }, $games);
    }

    /**
     * Normalize Accounts list item (`types.primary|secondary|full`) for the storefront.
     *
     * @param  mixed  $game
     * @return array<string, mixed>
     */
    private function normalizeGameListItem($game): array
    {
        if (! is_array($game)) {
            $game = (array) $game;
        }

        $types = $game['types'] ?? [];
        $primary = is_array($types['primary'] ?? null) ? $types['primary'] : [];
        $secondary = is_array($types['secondary'] ?? null) ? $types['secondary'] : [];
        $full = is_array($types['full'] ?? null) ? $types['full'] : [];
        $signin = is_array($types['signin'] ?? null) ? $types['signin'] : [];
        $home = is_array($types['home'] ?? null) ? $types['home'] : [];
        $isXbox = ($game['console_family'] ?? '') === 'xbox'
            || array_key_exists('signin', $types)
            || array_key_exists('home', $types);
        [$primaryInStock, $primaryStock] = $this->listOfferAvailability(
            $primary,
            $game['primary_status'] ?? false,
            $game['total_primary_stock'] ?? 0
        );
        [$secondaryInStock, $secondaryStock] = $this->listOfferAvailability(
            $secondary,
            $game['secondary_status'] ?? false,
            $game['total_secondary_stock'] ?? 0
        );
        [$fullInStock, $fullStock] = $this->listOfferAvailability(
            $full,
            $game['full_status'] ?? false,
            $game['total_full_stock'] ?? ($full['stock'] ?? 0)
        );
        [$signinInStock, $signinStock] = $this->listOfferAvailability(
            $signin,
            $game['signin_status'] ?? false,
            $game['total_signin_stock'] ?? 0
        );
        [$homeInStock, $homeStock] = $this->listOfferAvailability(
            $home,
            $game['home_status'] ?? false,
            $game['total_home_stock'] ?? 0
        );

        $productType = ($game['product_type'] ?? '') === 'subscription' ? 'subscription' : 'game';
        $excerpt = is_string($game['excerpt'] ?? null) ? trim((string) $game['excerpt']) : '';

        return [
            'id' => (int) ($game['id'] ?? 0),
            'title' => (string) ($game['title'] ?? ''),
            'code' => $game['code'] ?? null,
            'product_type' => $productType,
            'excerpt' => $excerpt !== '' ? $excerpt : null,
            'image_url' => $this->absoluteAccountsUrl(
                isset($game['image_url']) ? (string) $game['image_url'] : null
            ),
            'primary_price' => $primary['price'] ?? ($game['primary_price'] ?? null),
            'secondary_price' => $secondary['price'] ?? ($game['secondary_price'] ?? null),
            'full_price' => $full['price'] ?? ($game['full_price'] ?? null),
            'signin_price' => $isXbox ? ($signin['price'] ?? ($game['signin_price'] ?? null)) : null,
            'home_price' => $isXbox ? ($home['price'] ?? ($game['home_price'] ?? null)) : null,
            'primary_status' => $primaryInStock,
            'secondary_status' => $secondaryInStock,
            'full_status' => $fullInStock,
            'signin_status' => $isXbox ? $signinInStock : false,
            'home_status' => $isXbox ? $homeInStock : false,
            'total_primary_stock' => $primaryStock,
            'total_secondary_stock' => $secondaryStock,
            'total_full_stock' => $fullStock,
            'total_signin_stock' => $isXbox ? $signinStock : 0,
            'total_home_stock' => $isXbox ? $homeStock : 0,
            'console_family' => $isXbox ? 'xbox' : (string) ($game['console_family'] ?? 'playstation'),
            'rating_average' => isset($game['rating_average']) && is_numeric($game['rating_average'])
                ? round((float) $game['rating_average'], 2)
                : 0.0,
            'rating_count' => max(0, (int) ($game['rating_count'] ?? 0)),
            'types' => $types,
        ];
    }

    /**
     * @param  mixed  $gallery
     * @return list<array{id: int, url: string, sort_order: int}>
     */
    private function normalizeGallery($gallery): array
    {
        if (! is_array($gallery)) {
            return [];
        }
        $out = [];
        foreach ($gallery as $row) {
            if (! is_array($row)) {
                continue;
            }
            $url = $this->absoluteAccountsUrl(
                isset($row['url']) ? (string) $row['url'] : (isset($row['path']) ? (string) $row['path'] : null)
            );
            if ($url === null || $url === '') {
                continue;
            }
            $out[] = [
                'id' => (int) ($row['id'] ?? 0),
                'url' => $url,
                'sort_order' => (int) ($row['sort_order'] ?? count($out)),
            ];
        }
        usort($out, fn ($a, $b) => $a['sort_order'] <=> $b['sort_order']);

        return array_values($out);
    }

    /**
     * @param  mixed  $reviews
     * @return array{average: float, count: int, items: list<array<string, mixed>>}
     */
    private function normalizeReviews($reviews): array
    {
        if (! is_array($reviews)) {
            return ['average' => 0.0, 'count' => 0, 'items' => []];
        }
        $items = [];
        $rawItems = $reviews['items'] ?? [];
        if (is_array($rawItems)) {
            foreach ($rawItems as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $items[] = [
                    'id' => (int) ($item['id'] ?? 0),
                    'stars' => max(1, min(5, (int) ($item['stars'] ?? 0))),
                    'comment' => trim(strip_tags((string) ($item['comment'] ?? ''))),
                    'reviewer_name' => trim(strip_tags((string) ($item['reviewer_name'] ?? 'Customer'))),
                    'avatar_url' => $this->absoluteAccountsUrl(
                        isset($item['avatar_url'])
                            ? (string) $item['avatar_url']
                            : (isset($item['reviewer_avatar_url']) ? (string) $item['reviewer_avatar_url'] : null)
                    ),
                    'created_at' => isset($item['created_at']) ? (string) $item['created_at'] : null,
                ];
            }
        }
        $count = (int) ($reviews['count'] ?? count($items));
        $average = isset($reviews['average']) && is_numeric($reviews['average'])
            ? round((float) $reviews['average'], 2)
            : 0.0;

        return [
            'average' => $average,
            'count' => max(0, $count),
            'items' => $items,
        ];
    }

    /**
     * @param  array<string, mixed>  $typeRow
     * @return array{0: bool, 1: int}
     */
    private function listOfferAvailability(array $typeRow, mixed $fallbackStatus, mixed $fallbackStock): array
    {
        $stock = DigitalGameOffer::intish($typeRow['stock'] ?? $fallbackStock);
        $available = array_key_exists('available', $typeRow)
            ? ! empty($typeRow['available'])
            : (bool) $fallbackStatus;

        return [$available && $stock > 0, $stock];
    }

    /**
     * Same rule as the Qwik `digitalListGameInStock()` badge: any offer available with stock.
     *
     * @param  array<string, mixed>  $game
     */
    private function isListGameSellable(array $game): bool
    {
        return ! empty($game['primary_status'])
            || ! empty($game['secondary_status'])
            || ! empty($game['full_status'])
            || ! empty($game['signin_status'])
            || ! empty($game['home_status']);
    }

    /**
     * @param  array<string, mixed>  $game
     * @return array<string, mixed>
     */
    private function formatGameSearchHit(array $game, string $platform): array
    {
        $price = 0.0;
        foreach ([
            $game['primary_price'] ?? null,
            $game['secondary_price'] ?? null,
            $game['signin_price'] ?? null,
            $game['home_price'] ?? null,
            $game['full_price'] ?? null,
        ] as $candidate) {
            if ($candidate !== null && $candidate !== '' && is_numeric($candidate) && (float) $candidate > 0) {
                $price = (float) $candidate;
                break;
            }
        }

        $id = (int) ($game['id'] ?? 0);

        return [
            'id' => $id,
            'name' => (string) ($game['title'] ?? ''),
            'slug' => null,
            'sku' => (string) ($game['code'] ?? ''),
            'type' => 'digital_game',
            'image_url' => $game['image_url'] ?? null,
            'variation_id' => null,
            'variation_name' => $platform === 'xbox' ? 'Xbox' : 'PS'.$platform,
            'has_options' => false,
            'price' => $price,
            'compare_at_price' => null,
            'on_sale' => false,
            'sale_percent' => 0,
            'in_stock' => ! empty($game['primary_status'])
                || ! empty($game['secondary_status'])
                || ! empty($game['signin_status'])
                || ! empty($game['home_status'])
                || ! empty($game['full_status']),
            'kind' => 'game',
            'href' => '/games/'.$id.'?platform='.$platform,
            'platform' => $platform,
        ];
    }

    /**
     * @param  array<string, mixed>  $category
     * @return array<string, mixed>
     */
    private function formatGiftCardSearchHit(array $category): array
    {
        $id = (int) ($category['id'] ?? 0);
        $name = (string) ($category['name'] ?? '');

        return [
            'id' => $id,
            'name' => $name,
            'slug' => null,
            'sku' => '',
            'type' => 'gift_card',
            'image_url' => $category['poster_image'] ?? null,
            'variation_id' => null,
            'variation_name' => null,
            'has_options' => false,
            'price' => is_numeric($category['price'] ?? null) ? (float) $category['price'] : 0,
            'compare_at_price' => null,
            'on_sale' => false,
            'sale_percent' => 0,
            'in_stock' => true,
            'kind' => 'gift_card',
            'href' => '/gift-cards?q='.rawurlencode($name),
        ];
    }

    /**
     * @param  list<string>  $fields
     */
    private function matchesSearchTerm(array $fields, string $term): bool
    {
        foreach ($fields as $field) {
            if ($field !== '' && mb_stripos($field, $term) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Generated gift card artwork from Accounts (only for categories without a poster).
     * Whitelists keys; color is rendered into a style attribute, so it must be a hex value.
     *
     * @return array{brand: string, brand_label: string, value: string, country_code: ?string, flag_url: ?string, logo_url: ?string, color: string}|null
     */
    private function normalizeCardArt(mixed $art): ?array
    {
        if (is_object($art)) {
            $art = (array) $art;
        }
        $value = is_array($art) ? trim((string) ($art['value'] ?? '')) : '';
        if ($value === '') {
            return null;
        }

        $country = strtolower((string) ($art['country_code'] ?? ''));
        $color = (string) ($art['color'] ?? '');

        return [
            'brand' => preg_match('/^[a-z0-9_-]{1,30}$/', (string) ($art['brand'] ?? '')) === 1 ? (string) $art['brand'] : 'generic',
            'brand_label' => mb_substr(trim((string) ($art['brand_label'] ?? '')), 0, 60),
            'value' => mb_substr($value, 0, 20),
            'country_code' => preg_match('/^[a-z]{2}$/', $country) === 1 ? $country : null,
            'flag_url' => $this->absoluteAccountsUrl(isset($art['flag_url']) ? (string) $art['flag_url'] : null),
            'logo_url' => $this->absoluteAccountsUrl(isset($art['logo_url']) ? (string) $art['logo_url'] : null),
            'color' => preg_match('/^#[0-9a-f]{3,8}$/i', $color) === 1 ? $color : '#4b5563',
        ];
    }

    /**
     * Brand/country grouping from Accounts, used by the gift card brand -> country browsing.
     * `country` is an ISO-2 code, "global" or "other"; unknown values fall back to "other".
     *
     * @return array{brand: string, brand_label: string, logo_url: ?string, color: string, country: string, country_label: string, flag_url: ?string}|null
     */
    private function normalizeClassification(mixed $classification): ?array
    {
        if (is_object($classification)) {
            $classification = (array) $classification;
        }
        if (! is_array($classification)) {
            return null;
        }

        $brand = (string) ($classification['brand'] ?? '');
        $brandOk = preg_match('/^[a-z0-9_-]{1,30}$/', $brand) === 1;
        $country = strtolower((string) ($classification['country'] ?? ''));
        $countryOk = preg_match('/^([a-z]{2}|global|other)$/', $country) === 1;
        $color = (string) ($classification['color'] ?? '');

        return [
            'brand' => $brandOk ? $brand : 'other',
            'brand_label' => $brandOk ? (mb_substr(trim((string) ($classification['brand_label'] ?? '')), 0, 60) ?: 'Other') : 'Other',
            'logo_url' => $brandOk ? $this->absoluteAccountsUrl(isset($classification['logo_url']) ? (string) $classification['logo_url'] : null) : null,
            'color' => preg_match('/^#[0-9a-f]{3,8}$/i', $color) === 1 ? $color : '#4b5563',
            'country' => $countryOk ? $country : 'other',
            'country_label' => $countryOk ? (mb_substr(trim((string) ($classification['country_label'] ?? '')), 0, 60) ?: 'Other') : 'Other',
            'flag_url' => $countryOk ? $this->absoluteAccountsUrl(isset($classification['flag_url']) ? (string) $classification['flag_url'] : null) : null,
        ];
    }

    /**
     * Turn Accounts-relative asset paths into absolute URLs for the browser.
     * Uses ACCOUNTS_PUBLIC_URL when set so Docker-internal bases never leak into <img> src.
     */
    private function absoluteAccountsUrl(?string $path): ?string
    {
        if ($path === null) {
            return null;
        }
        $path = trim($path);
        if ($path === '') {
            return null;
        }

        $public = $this->accounts->publicBaseUrl();
        $internal = $this->accounts->baseUrl();

        if (preg_match('#^https?://#i', $path) === 1) {
            // Rewrite absolute URLs that still point at the internal API host.
            if ($internal !== '' && $public !== '' && $internal !== $public
                && str_starts_with($path, $internal.'/')) {
                return $public.substr($path, strlen($internal));
            }
            if ($internal !== '' && $public !== '' && $internal !== $public && $path === $internal) {
                return $public;
            }

            return $path;
        }

        if ($public === '') {
            return $path;
        }

        // Encode path segments (Accounts paths often include spaces).
        $trimmed = ltrim(str_replace('\\', '/', $path), '/');
        $encoded = implode('/', array_map('rawurlencode', explode('/', $trimmed)));

        return $public.'/'.$encoded;
    }
}
