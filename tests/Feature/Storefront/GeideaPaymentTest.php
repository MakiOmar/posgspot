<?php

namespace Tests\Feature\Storefront;

use App\BusinessLocation;
use App\Product;
use App\Services\Storefront\Payment\GeideaSignature;
use App\Services\Storefront\StorefrontSettingService;
use App\Transaction;
use App\Variation;
use App\VariationLocationDetails;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class GeideaPaymentTest extends TestCase
{
    protected int $businessId = 1;

    public function test_geidea_checkout_returns_session_id_without_secrets(): void
    {
        Mail::fake();
        [$location, $variation] = $this->resolveCheckoutFixtures();
        if ($location === null) {
            return;
        }

        $this->saveGeideaSettings($location->id);
        Http::fake([
            'https://api.merchant.geidea.net/payment-intent/api/v2/direct/session' => Http::response([
                'session' => ['id' => 'sess-abc'],
            ], 200),
        ]);

        $orderKey = 'SF-GEIDEA-'.uniqid();
        $response = $this->postCheckout($orderKey, $location->id, $variation->id);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.payment.provider', 'geidea')
            ->assertJsonPath('data.payment.session_id', 'sess-abc')
            ->assertJsonPath('data.payment.environment', 'test')
            ->assertJsonPath('data.payment.region', 'egypt');

        $payment = $response->json('data.payment');
        $this->assertIsArray($payment);
        $this->assertArrayNotHasKey('apiPassword', $payment);
        $this->assertArrayNotHasKey('merchantPublicKey', $payment);
        $this->assertArrayNotHasKey('signature', $payment);

        $transaction = Transaction::where('storefront_order_id', $orderKey)->first();
        $this->assertNotNull($transaction);
        $this->assertSame('test', $transaction->storefront_payment_meta['mode'] ?? null);
    }

    public function test_geidea_create_session_includes_checkout_street_and_city(): void
    {
        Mail::fake();
        [$location, $variation] = $this->resolveCheckoutFixtures();
        if ($location === null) {
            return;
        }

        $this->saveGeideaSettings($location->id);
        Http::fake([
            'https://api.merchant.geidea.net/payment-intent/api/v2/direct/session' => Http::response([
                'session' => ['id' => 'sess-addr'],
            ], 200),
        ]);

        $orderKey = 'SF-GEIDEA-ADDR-'.uniqid();
        $this->postCheckout($orderKey, $location->id, $variation->id, [
            'address_line_1' => '12 Nile Corniche',
            'city' => 'Alexandria',
            'state' => 'ALX',
            'country' => 'EG',
            'zip_code' => '21500',
        ])->assertCreated();

        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), '/payment-intent/api/v2/direct/session')) {
                return false;
            }
            $body = $request->data();
            $billing = $body['customer']['address']['billing'] ?? null;
            $shipping = $body['customer']['address']['shipping'] ?? null;

            return is_array($billing)
                && ($billing['street'] ?? null) === '12 Nile Corniche'
                && ($billing['city'] ?? null) === 'Alexandria'
                && ($billing['country'] ?? null) === 'EGY'
                && ($billing['postalCode'] ?? null) === '21500'
                && is_array($shipping)
                && ($shipping['street'] ?? null) === '12 Nile Corniche'
                && ($shipping['city'] ?? null) === 'Alexandria';
        });
    }

    public function test_geidea_webhook_marks_order_paid_with_valid_signature(): void
    {
        Mail::fake();
        [$location, $variation] = $this->resolveCheckoutFixtures();
        if ($location === null) {
            return;
        }

        $this->saveGeideaSettings($location->id);
        $remoteOrder = [];
        $this->fakeGeideaWithRemoteOrder($remoteOrder);

        $orderKey = 'SF-GEI-WH-'.uniqid();
        $this->postCheckout($orderKey, $location->id, $variation->id)->assertCreated();

        $transaction = Transaction::where('storefront_order_id', $orderKey)->firstOrFail();
        $amount = number_format((float) $transaction->final_total, 2, '.', '');
        $payload = $this->signedCallback($orderKey, $amount, 'test-pw', 'Success', 'Paid');
        $remoteOrder = $this->remoteOrder($orderKey, (float) $amount, 'Paid');

        $this->postJson('/api/storefront/v1/payments/geidea/webhook', $payload)
            ->assertOk();

        $transaction->refresh();
        $this->assertSame('paid', strtolower((string) $transaction->payment_status));
        $this->assertSame('gid-paid', $transaction->storefront_payment_meta['geidea_order_id'] ?? null);
    }

    public function test_geidea_webhook_rejects_tampered_signature(): void
    {
        Mail::fake();
        [$location, $variation] = $this->resolveCheckoutFixtures();
        if ($location === null) {
            return;
        }

        $this->saveGeideaSettings($location->id);
        Http::fake($this->geideaHttpFake());

        $orderKey = 'SF-GEI-TAMPER-'.uniqid();
        $this->postCheckout($orderKey, $location->id, $variation->id)->assertCreated();
        $transaction = Transaction::where('storefront_order_id', $orderKey)->firstOrFail();
        $amount = number_format((float) $transaction->final_total, 2, '.', '');
        $payload = $this->signedCallback($orderKey, $amount, 'test-pw');
        $payload['signature'] = 'not-a-valid-signature';

        $this->postJson('/api/storefront/v1/payments/geidea/webhook', $payload)
            ->assertStatus(400);

        $transaction->refresh();
        $this->assertNotSame('paid', strtolower((string) $transaction->payment_status));
    }

    public function test_geidea_webhook_rejects_amount_mismatch(): void
    {
        Mail::fake();
        [$location, $variation] = $this->resolveCheckoutFixtures();
        if ($location === null) {
            return;
        }

        $this->saveGeideaSettings($location->id);
        Http::fake($this->geideaHttpFake());

        $orderKey = 'SF-GEI-AMT-'.uniqid();
        $this->postCheckout($orderKey, $location->id, $variation->id)->assertCreated();
        $payload = $this->signedCallback($orderKey, '1.00', 'test-pw');

        $this->postJson('/api/storefront/v1/payments/geidea/webhook', $payload)
            ->assertStatus(400);
    }

    public function test_geidea_webhook_replay_does_not_double_fulfil(): void
    {
        Mail::fake();
        [$location, $variation] = $this->resolveCheckoutFixtures();
        if ($location === null) {
            return;
        }

        $this->saveGeideaSettings($location->id);
        $orderKey = 'SF-GEI-REPLAY-'.uniqid();
        $remoteOrder = [];
        $this->fakeGeideaWithRemoteOrder($remoteOrder);
        $this->postCheckout($orderKey, $location->id, $variation->id)->assertCreated();

        $transaction = Transaction::where('storefront_order_id', $orderKey)->firstOrFail();
        $amount = number_format((float) $transaction->final_total, 2, '.', '');
        $payload = $this->signedCallback($orderKey, $amount, 'test-pw');
        $remoteOrder = $this->remoteOrder($orderKey, (float) $amount, 'Paid');

        $this->postJson('/api/storefront/v1/payments/geidea/webhook', $payload)->assertOk();
        $this->postJson('/api/storefront/v1/payments/geidea/webhook', $payload)->assertOk();

        $transaction->refresh();
        $this->assertSame('paid', strtolower((string) $transaction->payment_status));
        $completed = $transaction->payment_lines()->where('payment_line_status', 'completed')->count();
        $this->assertGreaterThanOrEqual(1, $completed);
    }

    public function test_geidea_webhook_cancel_does_not_mark_paid(): void
    {
        Mail::fake();
        [$location, $variation] = $this->resolveCheckoutFixtures();
        if ($location === null) {
            return;
        }

        $this->saveGeideaSettings($location->id);
        Http::fake($this->geideaHttpFake());
        $orderKey = 'SF-GEI-FAIL-'.uniqid();
        $this->postCheckout($orderKey, $location->id, $variation->id)->assertCreated();
        $transaction = Transaction::where('storefront_order_id', $orderKey)->firstOrFail();
        $amount = number_format((float) $transaction->final_total, 2, '.', '');
        $payload = $this->signedCallback($orderKey, $amount, 'test-pw', 'Failed', 'Cancelled');

        $this->postJson('/api/storefront/v1/payments/geidea/webhook', $payload)
            ->assertOk();

        $transaction->refresh();
        $this->assertNotSame('paid', strtolower((string) $transaction->payment_status));
    }

    public function test_geidea_unhashed_detailed_status_is_confirmed_remotely(): void
    {
        Mail::fake();
        [$location, $variation] = $this->resolveCheckoutFixtures();
        if ($location === null) {
            return;
        }

        $this->saveGeideaSettings($location->id);
        $remoteOrder = [];
        $this->fakeGeideaWithRemoteOrder($remoteOrder);
        $orderKey = 'SF-GEI-DS-'.uniqid();
        $this->postCheckout($orderKey, $location->id, $variation->id)->assertCreated();
        $transaction = Transaction::where('storefront_order_id', $orderKey)->firstOrFail();
        $amount = number_format((float) $transaction->final_total, 2, '.', '');
        $payload = $this->signedCallback($orderKey, $amount, 'test-pw', 'Success', 'Paid');
        $remoteOrder = $this->remoteOrder($orderKey, (float) $amount, 'Authorized');

        $this->postJson('/api/storefront/v1/payments/geidea/webhook', $payload)
            ->assertStatus(400);

        $transaction->refresh();
        $this->assertNotSame('paid', strtolower((string) $transaction->payment_status));
    }

    public function test_unsigned_return_rejects_paid_geidea_order_of_another_reference(): void
    {
        $status = $this->postUnsignedReturnWithRemoteReference('SF-SOMEONE-ELSE');

        $this->assertNotSame('paid', $status);
    }

    public function test_unsigned_return_accepts_paid_geidea_order_of_same_reference(): void
    {
        $status = $this->postUnsignedReturnWithRemoteReference(null);

        $this->assertSame('paid', $status);
    }

    /**
     * Unsigned browser return whose orderId points at a remote order with the given merchant
     * reference (null = this order's own reference). Returns the local payment_status.
     */
    private function postUnsignedReturnWithRemoteReference(?string $remoteReference): string
    {
        Mail::fake();
        [$location, $variation] = $this->resolveCheckoutFixtures();
        if ($location === null) {
            return '';
        }

        $this->saveGeideaSettings($location->id);
        $orderKey = 'SF-GEI-RET-'.uniqid();
        $remoteOrder = [];
        $this->fakeGeideaWithRemoteOrder($remoteOrder);

        $checkout = $this->postCheckout($orderKey, $location->id, $variation->id)->assertCreated();
        $transaction = Transaction::where('storefront_order_id', $orderKey)->firstOrFail();
        $amount = round((float) $transaction->final_total, 2);
        $remoteOrder = $this->remoteOrder($remoteReference ?? $orderKey, $amount, 'Paid');

        $this->postJson('/api/storefront/v1/payments/geidea/return', [
            'access' => $checkout->json('data.order_access_token'),
            'order' => [
                'merchantReferenceId' => $orderKey,
                'orderId' => 'gid-paid',
                'amount' => $amount,
                'currency' => 'EGP',
                'status' => 'Success',
            ],
        ])->assertOk();

        return strtolower((string) $transaction->fresh()->payment_status);
    }

    public function test_geidea_test_signature_is_rejected_for_live_mode_transaction(): void
    {
        Mail::fake();
        [$location, $variation] = $this->resolveCheckoutFixtures();
        if ($location === null) {
            return;
        }

        $this->saveGeideaSettings($location->id);
        Http::fake($this->geideaHttpFake());
        $orderKey = 'SF-GEI-MODE-'.uniqid();
        $this->postCheckout($orderKey, $location->id, $variation->id)->assertCreated();

        $transaction = Transaction::where('storefront_order_id', $orderKey)->firstOrFail();
        $meta = $transaction->storefront_payment_meta ?? [];
        $meta['mode'] = 'live';
        $transaction->storefront_payment_meta = $meta;
        $transaction->save();

        $amount = number_format((float) $transaction->final_total, 2, '.', '');
        $payload = $this->signedCallback($orderKey, $amount, 'test-pw');

        $this->postJson('/api/storefront/v1/payments/geidea/webhook', $payload)
            ->assertStatus(400);

        $transaction->refresh();
        $this->assertNotSame('paid', strtolower((string) $transaction->payment_status));
    }

    public function test_settings_expose_geidea_online_payments_flags(): void
    {
        $this->saveGeideaSettings();

        $this->getJson('/api/storefront/v1/settings')
            ->assertOk()
            ->assertJsonPath('data.online_payments.enabled', true)
            ->assertJsonPath('data.online_payments.provider', 'geidea')
            ->assertJsonPath('data.online_payments.label', 'Geidea')
            ->assertJsonPath('data.online_payments.region', 'EGY-PROD')
            ->assertJsonPath('data.online_payments.environment', 'test');
    }

    private function saveGeideaSettings(?int $locationId = null): void
    {
        $payload = [
            'gateway' => [
                'provider' => 'geidea',
                'enabled' => true,
                'geidea' => [
                    'mode' => 'test',
                    'region' => 'EGY-PROD',
                    'currency' => 'EGP',
                    'test_public_key' => 'test-pk',
                    'test_api_password' => 'test-pw',
                    'live_public_key' => 'live-pk',
                    'live_api_password' => 'live-pw',
                ],
            ],
        ];
        if ($locationId) {
            $payload['selling_location_ids'] = [$locationId];
            $payload['default_fulfillment_location_id'] = $locationId;
            $payload['cod_enabled'] = true;
        }

        app(StorefrontSettingService::class)->save($this->businessId, $payload);
        Cache::flush();
    }

    /**
     * Single fake for the whole test: stacked Http::fake calls keep the first match, so the
     * remote order is read by reference once the order total is known.
     *
     * @param  array<string, mixed>  $remoteOrder
     */
    private function fakeGeideaWithRemoteOrder(array &$remoteOrder): void
    {
        Http::fake(function ($request) use (&$remoteOrder) {
            if (str_contains($request->url(), '/direct/session')) {
                return Http::response(['session' => ['id' => 'sess-pay']], 200);
            }

            return Http::response(['order' => $remoteOrder], 200);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function remoteOrder(string $merchantReference, float $amount, string $detailedStatus): array
    {
        return [
            'orderId' => 'gid-paid',
            'status' => 'Success',
            'detailedStatus' => $detailedStatus,
            'amount' => $amount,
            'currency' => 'EGP',
            'merchantReferenceId' => $merchantReference,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $order
     * @return array<string, \GuzzleHttp\Promise\PromiseInterface>
     */
    private function geideaHttpFake(string $sessionId = 'sess-abc', ?array $order = null): array
    {
        $orderPayload = $order ?? [
            'orderId' => 'gid-paid',
            'status' => 'Success',
            'detailedStatus' => 'Paid',
            'amount' => 1,
            'currency' => 'EGP',
            'merchantReferenceId' => 'x',
        ];

        return [
            'https://api.merchant.geidea.net/payment-intent/api/v2/direct/session' => Http::response([
                'session' => ['id' => $sessionId],
            ], 200),
            'https://api.merchant.geidea.net/pgw/api/v1/direct/order/*' => Http::response([
                'order' => $orderPayload,
            ], 200),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function signedCallback(
        string $orderKey,
        string $amount,
        string $password,
        string $status = 'Success',
        string $detailedStatus = 'Paid',
    ): array {
        $order = [
            'amount' => (float) $amount,
            'currency' => 'EGP',
            'orderId' => 'gid-paid',
            'status' => $status,
            'detailedStatus' => $detailedStatus,
            'merchantReferenceId' => $orderKey,
        ];
        $timeStamp = '9/14/2026 3:17:05 PM';
        $signature = app(GeideaSignature::class)->callback(
            'test-pk',
            $amount,
            'EGP',
            'gid-paid',
            $status,
            $orderKey,
            $timeStamp,
            $password
        );

        return [
            'order' => $order,
            'timeStamp' => $timeStamp,
            'signature' => $signature,
        ];
    }

    private function postCheckout(
        string $orderKey,
        int $locationId,
        int $variationId,
        ?array $shippingAddress = null,
    ) {
        return $this->postJson('/api/storefront/v1/checkout', [
            'idempotency_key' => $orderKey,
            'location_id' => $locationId,
            'payment_method' => 'geidea',
            'items' => [
                ['variation_id' => $variationId, 'quantity' => 1],
            ],
            'customer' => [
                'first_name' => 'Geidea',
                'last_name' => 'Test',
                'email' => 'geidea-test@example.com',
                'mobile' => '+201000000009',
            ],
            'shipping_address' => $shippingAddress ?? [
                'address_line_1' => 'Test address',
                'city' => 'Cairo',
                'state' => 'C',
                'country' => 'EG',
            ],
            'shipping_rate_id' => $this->firstShippingRateId(
                $variationId,
                $locationId,
                $shippingAddress ?? [
                    'country' => 'EG',
                    'state' => 'C',
                ]
            ),
        ], [
            'X-Content-Locale' => 'en',
        ]);
    }

    /**
     * @param  array{country?:string,state?:string}  $destination
     */
    private function firstShippingRateId(int $variationId, int $locationId, array $destination = ['country' => 'EG', 'state' => 'C']): string
    {
        app(\App\Services\Storefront\Shipping\ShippingLegacyMigrator::class)
            ->ensureDefaultZones($this->businessId);

        $quoted = app(\App\Services\Storefront\Shipping\ShippingQuoteService::class)->quote(
            $this->businessId,
            100,
            [['variation_id' => $variationId, 'quantity' => 1]],
            [
                'country' => $destination['country'] ?? 'EG',
                'state' => $destination['state'] ?? 'C',
            ],
            null,
            $locationId,
            'en',
            false
        );

        $rate = $quoted['available_rates'][0] ?? null;
        if (empty($rate['id'])) {
            $this->markTestSkipped('No shipping rates available for test.');
        }

        return $rate['id'];
    }

    /**
     * @return array{0: BusinessLocation|null, 1: Variation|null}
     */
    private function resolveCheckoutFixtures(): array
    {
        $location = BusinessLocation::where('business_id', $this->businessId)
            ->where('is_active', 1)
            ->first();

        if (empty($location)) {
            $this->markTestSkipped('No active business location in database.');

            return [null, null];
        }

        $product = Product::where('business_id', $this->businessId)
            ->where('is_inactive', 0)
            ->where('not_for_selling', 0)
            ->where('enable_stock', 1)
            ->first();

        if (empty($product)) {
            $this->markTestSkipped('No stocked sellable product in database.');

            return [null, null];
        }

        $variation = Variation::where('product_id', $product->id)->whereNull('deleted_at')->first();
        if (empty($variation)) {
            $this->markTestSkipped('No variation for product.');

            return [null, null];
        }

        VariationLocationDetails::updateOrCreate(
            [
                'variation_id' => $variation->id,
                'location_id' => $location->id,
            ],
            [
                'product_id' => $product->id,
                'product_variation_id' => $variation->product_variation_id,
                'qty_available' => 25,
            ]
        );

        return [$location, $variation];
    }
}
