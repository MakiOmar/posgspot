<?php

namespace App\Services\Storefront\Accounts;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * HTTP client for the Games Spot Accounts API (digital inventory).
 */
class AccountsApiClient
{
    /** Listing freshness window; checkout re-checks stock live via checkStock/checkCardStock. */
    private const LISTING_TTL_SECONDS = 30;

    public function baseUrl(): string
    {
        return rtrim((string) config('services.accounts.base'), '/');
    }

    /**
     * Browser-reachable Accounts origin for media URLs.
     * Falls back to {@see baseUrl()} when ACCOUNTS_PUBLIC_URL is unset (local/dev).
     */
    public function publicBaseUrl(): string
    {
        $public = rtrim((string) config('services.accounts.public'), '/');

        return $public !== '' ? $public : $this->baseUrl();
    }

    private function http(int $timeout): \Illuminate\Http\Client\PendingRequest
    {
        $pending = Http::timeout($timeout)->acceptJson();
        $secret = trim((string) config('services.accounts.caller_secret', ''));
        if ($secret !== '') {
            $pending = $pending->withHeaders(['X-Accounts-Caller' => $secret]);
        }

        return $pending;
    }

    public function token(bool $forceRefresh = false): ?string
    {
        if (! $forceRefresh) {
            $cached = Cache::get('accounts_auth_token');
            if (is_string($cached) && $cached !== '') {
                return $cached;
            }
        }

        try {
            $response = $this->http(20)->post($this->baseUrl().'/api/login', [
                'phone' => config('services.accounts.phone'),
                'password' => config('services.accounts.password'),
            ]);
            if ($response->successful() && ! empty($response->json('token'))) {
                $token = (string) $response->json('token');
                Cache::put('accounts_auth_token', $token, now()->addDays(7));

                return $token;
            }
            Log::warning('Accounts API login failed', ['body' => $response->body()]);
        } catch (\Throwable $e) {
            Log::warning('Accounts API login exception: '.$e->getMessage());
        }

        return null;
    }

    /**
     * @return array{success:bool,status:int,body:?array,error:?string}
     */
    public function request(string $method, string $path, ?array $body = null, bool $auth = true): array
    {
        $url = $this->baseUrl().'/'.ltrim($path, '/');
        $headers = [];
        if ($auth) {
            $token = $this->token();
            if (! $token) {
                return ['success' => false, 'status' => 0, 'body' => null, 'error' => 'Accounts auth failed'];
            }
            $headers['Authorization'] = 'Bearer '.$token;
        }

        try {
            $pending = $this->http(30)->withHeaders($headers);
            $response = match (strtoupper($method)) {
                'GET' => $pending->get($url, $body ?? []),
                'POST' => $pending->asJson()->post($url, $body ?? []),
                default => throw new \InvalidArgumentException('Unsupported method '.$method),
            };

            if ($response->status() === 401 && $auth) {
                $token = $this->token(true);
                if ($token) {
                    $headers['Authorization'] = 'Bearer '.$token;
                    $pending = $this->http(30)->withHeaders($headers);
                    $response = strtoupper($method) === 'GET'
                        ? $pending->get($url, $body ?? [])
                        : $pending->asJson()->post($url, $body ?? []);
                }
            }

            $json = $response->json();

            return [
                'success' => $response->successful(),
                'status' => $response->status(),
                'body' => is_array($json) ? $json : null,
                'error' => $response->successful()
                    ? null
                    : (string) (is_array($json) ? ($json['message'] ?? $response->body()) : $response->body()),
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'status' => 0, 'body' => null, 'error' => $e->getMessage()];
        }
    }

    /**
     * Public device/console service lookup by customer phone (no auth).
     *
     * @return array{success:bool,status:int,body:?array,error:?string}
     */
    public function trackDevices(string $phoneNumber): array
    {
        return $this->request('POST', 'api/device/track', [
            'phone_number' => $phoneNumber,
        ], false);
    }

    public function getGamesByPlatform(
        string $platform,
        int $page = 1,
        ?string $q = null,
        string $productType = 'game',
        bool $inStockOnly = false
    ): array {
        $query = ['page' => $page];
        $productType = $productType === 'subscription' ? 'subscription' : 'game';
        $query['product_type'] = $productType;
        if ($inStockOnly) {
            $query['in_stock_only'] = 1;
        }
        $term = trim((string) $q);
        if ($term !== '') {
            // Accounts may honor either key; ignored params are harmless.
            $query['q'] = $term;
            $query['search'] = $term;
        }

        return $this->rememberSuccessful(
            'storefront.accounts.platform.'.md5($platform.'|'.http_build_query($query)),
            self::LISTING_TTL_SECONDS,
            fn () => $this->request('GET', 'api/games/platform/'.$platform, $query, false),
        );
    }

    /**
     * Short shared cache for public catalog reads hit on every storefront render.
     * Failures are never cached so the next request retries; stock checks and orders stay live.
     *
     * @param  callable(): array{success:bool,status:int,body:?array,error:?string}  $load
     * @return array{success:bool,status:int,body:?array,error:?string}
     */
    private function rememberSuccessful(string $cacheKey, int $ttlSeconds, callable $load): array
    {
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && ! empty($cached['success'])) {
            return $cached;
        }

        $result = $load();
        if (! empty($result['success'])) {
            Cache::put($cacheKey, $result, now()->addSeconds($ttlSeconds));
        }

        return $result;
    }

    /**
     * Featured games for both platforms (PS4 + PS5).
     *
     * @return array{success:bool,status:int,body:?array,error:?string}
     */
    public function getFeaturedGames(int $count = 10, string $productType = 'game'): array
    {
        $count = max(1, min(50, $count));
        $productType = $productType === 'subscription' ? 'subscription' : 'game';

        return $this->rememberSuccessful(
            'storefront.accounts.featured.'.$productType.'.'.$count,
            self::LISTING_TTL_SECONDS,
            fn () => $this->request('GET', 'api/games/featured', [
                'count' => $count,
                'product_type' => $productType,
            ], false),
        );
    }

    public function getGame(int $id): array
    {
        return $this->request('GET', 'api/games/'.$id, null, false);
    }

    /**
     * Public Accounts review submit (pending until Accounts admin approves).
     *
     * @param  array<string, mixed>  $payload
     * @return array{success: bool, status: int, body: mixed, error: ?string}
     */
    public function submitReview(array $payload): array
    {
        return $this->request('POST', 'api/reviews', $payload, false);
    }

    /**
     * Find-or-create an Accounts customer by phone (200 = existing, 201 = created).
     * Existing Accounts users are left unchanged (`update_existing=false`).
     *
     * @return array{success:bool,status:int,body:?array,error:?string}
     */
    public function createCustomer(string $name, string $email, string $phone): array
    {
        return $this->request('POST', 'api/customers', [
            'name' => mb_substr($name, 0, 255),
            'email' => $email,
            'phone' => $phone,
            'update_existing' => false,
        ], true);
    }

    public function getCardCategories(): array
    {
        return $this->rememberSuccessful(
            'storefront.accounts.card-categories',
            self::LISTING_TTL_SECONDS,
            fn () => $this->request('GET', 'api/card-ctegories/list', null, false),
        );
    }

    public function checkStock(array $payload): array
    {
        return $this->request('POST', 'api/orders/check_stock', $payload, true);
    }

    public function checkCardStock(array $payload): array
    {
        return $this->request('POST', 'api/orders/check_card_stock', $payload, true);
    }

    public function receiveOrder(array $payload): array
    {
        return $this->request('POST', 'api/orders/receive', $payload, true);
    }

    public function stampPosOrder(string $storefrontOrderId, int $posTransactionId, ?int $accountsOrderId = null): array
    {
        $payload = [
            'woocommerce_order_id' => $posTransactionId,
            'created' => $posTransactionId,
        ];
        $storefrontOrderId = trim($storefrontOrderId);
        if ($storefrontOrderId !== '') {
            $payload['storefront_order_id'] = $storefrontOrderId;
        }
        if ($accountsOrderId !== null && $accountsOrderId > 0) {
            $payload['order_id'] = $accountsOrderId;
        }

        return $this->request('POST', 'api/pos/receive-order', $payload, true);
    }
}
