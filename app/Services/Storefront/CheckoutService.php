<?php

namespace App\Services\Storefront;

use App\Business;
use App\Contact;
use App\Exceptions\PurchaseSellMismatch;
use App\Exceptions\StockLedgerImbalance;
use App\Services\AccountsCatalogService;
use App\Services\Stock\StockLedgerGuard;
use App\Transaction;
use App\Services\Storefront\Payment\PaymentGatewayManager;
use App\Coupon;
use App\Utils\ContactUtil;
use App\Utils\ProductUtil;
use App\Utils\TransactionUtil;
use App\VariationLocationDetails;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates POS sell transactions from storefront checkout (no WooCommerce module).
 */
class CheckoutService
{
    /** @var array<int, bool> */
    private array $onlinePaymentsEnabled = [];

    public function __construct(
        private StorefrontSettingService $storefrontSettings,
        private CartValidationService $cartValidation,
        private ContactUtil $contactUtil,
        private TransactionUtil $transactionUtil,
        private ProductUtil $productUtil,
        private RewardPointsService $rewardPointsService,
        private CouponService $couponService,
        private PaymentGatewayManager $paymentGateways,
        private DigitalCatalogService $digitalCatalog,
        private StockLedgerGuard $stockLedgerGuard,
    ) {
    }

    public function checkout(int $businessId, array $payload, ?Contact $authContact = null): array
    {
        if ($authContact && ! $authContact->isVerifiedForCheckout()) {
            throw ValidationException::withMessages([
                'verification' => ['Verify your email before placing an order.'],
            ]);
        }

        $orderId = $payload['storefront_order_id'] ?? $payload['idempotency_key'] ?? null;
        if (empty($orderId)) {
            throw ValidationException::withMessages(['idempotency_key' => ['Idempotency key is required.']]);
        }

        $existing = Transaction::where('business_id', $businessId)
            ->where('storefront_order_id', $orderId)
            ->first();

        if ($existing) {
            $this->assertOrderAccess($existing, isset($payload['order_access_token']) ? (string) $payload['order_access_token'] : null);
            $response = $this->appendPaymentSession($businessId, $existing, $payload);
            $response['order_access_token'] = (string) $payload['order_access_token'];

            return $response;
        }

        $locationIds = $this->storefrontSettings->getSellingLocationIds($businessId);
        $locationId = (int) ($payload['location_id'] ?? $this->storefrontSettings->get($businessId)['default_fulfillment_location_id'] ?? 0);

        if (empty($locationIds) || ! in_array($locationId, $locationIds, true)) {
            throw ValidationException::withMessages(['location_id' => ['Invalid or unconfigured fulfillment location.']]);
        }

        $couponCode = isset($payload['coupon_code']) ? trim((string) $payload['coupon_code']) : null;
        if ($couponCode === '') {
            $couponCode = null;
        }

        $couponCodes = $this->couponService->normalizeCodes($couponCode, $payload['coupon_codes'] ?? null);

        if ($couponCodes !== [] && empty($authContact)) {
            throw ValidationException::withMessages(['coupon_code' => ['Sign in to apply a promo code.']]);
        }

        $validated = $this->cartValidation->validate(
            $businessId,
            $payload['items'] ?? [],
            $locationId,
            $couponCode,
            $authContact,
            $payload['coupon_codes'] ?? null,
            $payload['shipping_address'] ?? [],
            $payload['shipping_rate_id'] ?? null,
            (string) ($payload['locale'] ?? 'en'),
            true
        );
        // Prefer validator-enriched items (Accounts catalog price backfilled like send-to-POS).
        $checkoutItems = is_array($validated['items'] ?? null) && $validated['items'] !== []
            ? $validated['items']
            : ($payload['items'] ?? []);
        $validated = $this->forceDigitalPricesOnValidated($businessId, $validated, $checkoutItems);
        $settings = $this->storefrontSettings->get($businessId);
        $paymentMethod = $this->normalizePaymentMethod($payload['payment_method'] ?? 'cod', $settings);

        if ($paymentMethod === 'cod' && ! CodEligibility::isAvailable($settings, $authContact)) {
            throw ValidationException::withMessages(['payment_method' => ['Cash on delivery is not available.']]);
        }

        if ($paymentMethod !== 'cod') {
            $this->assertOnlinePaymentsEnabled($settings, $paymentMethod);
        }

        $contact = $authContact ?? $this->resolveGuestContact($businessId, $payload['customer'] ?? []);

        $couponDiscount = (float) ($validated['coupon_discount'] ?? 0);
        $couponId = $validated['coupon_id'] ?? null;
        $stackWithRewardPoints = (bool) ($validated['stack_with_reward_points'] ?? true);

        $requestedRewardPoints = (int) ($payload['reward_points'] ?? 0);
        $rpRedeemed = 0;
        $rpRedeemedAmount = 0.0;
        $orderTotalBeforeRedeem = (float) $validated['total'];

        if ($requestedRewardPoints > 0) {
            if (empty($authContact)) {
                throw ValidationException::withMessages(['reward_points' => ['Sign in to redeem reward points.']]);
            }

            if (! empty($validated['applied_coupons']) && ! $stackWithRewardPoints) {
                throw ValidationException::withMessages([
                    'reward_points' => ['Reward points cannot be combined with this promo code.'],
                ]);
            }

            $redemption = $this->rewardPointsService->resolveCheckoutRedemption(
                $businessId,
                $authContact,
                $requestedRewardPoints,
                $orderTotalBeforeRedeem
            );
            $rpRedeemed = $redemption['points'];
            $rpRedeemedAmount = $redemption['amount'];
        }

        DB::beginTransaction();

        try {
            // Lock order is fixed (contact, stock rows, coupons) so concurrent checkouts cannot deadlock.
            if ($rpRedeemed > 0 || ($authContact && ! empty($validated['applied_coupons']))) {
                $contact = Contact::where('business_id', $businessId)
                    ->where('id', $contact->id)
                    ->lockForUpdate()
                    ->firstOrFail();
            }

            if ($rpRedeemed > 0) {
                $redemption = $this->rewardPointsService->resolveCheckoutRedemption(
                    $businessId,
                    $contact,
                    $requestedRewardPoints,
                    $orderTotalBeforeRedeem
                );
                $rpRedeemed = $redemption['points'];
                $rpRedeemedAmount = $redemption['amount'];
            }

            $shipping = (float) $validated['shipping'];
            $subtotal = (float) $validated['subtotal'];
            $finalTotal = max(0, round($orderTotalBeforeRedeem - $rpRedeemedAmount, 4));

            $invoiceTotal = [
                'total_before_tax' => $subtotal,
                'tax' => 0,
            ];

            $shippingAddress = $this->formatAddressString($payload['shipping_address'] ?? []);
            $orderAddresses = json_encode([
                'shipping_address' => $payload['shipping_address'] ?? [],
                'billing_address' => $payload['billing_address'] ?? $payload['shipping_address'] ?? [],
                'customer' => $this->checkoutCustomerSnapshot($payload['customer'] ?? []),
            ]);

            // Optional: create POS quotation (draft) instead of final sell — Storefront Settings → Digital.
            $asQuotation = (($settings['digital']['pos_document_type'] ?? 'sell') === 'quotation');

            $input = [
                'location_id' => $locationId,
                'contact_id' => $contact->id,
                'status' => $asQuotation ? 'draft' : 'final',
                'is_quotation' => $asQuotation ? 1 : 0,
                'sub_status' => $asQuotation ? 'quotation' : null,
                'transaction_date' => now()->format('Y-m-d H:i:s'),
                'final_total' => $finalTotal,
                'discount_type' => 'fixed',
                'discount_amount' => $couponDiscount,
                'tax_rate_id' => null,
                'products' => $validated['products_payload'],
                'source' => 'storefront',
                'sale_note' => $payload['order_note'] ?? null,
                // Same pattern as AccountsApi::formatOrderToSale (game details on staff_note).
                'staff_note' => $this->digitalStaffNote($checkoutItems),
                'shipping_details' => $validated['shipping_rate']['title']
                    ?? ($payload['shipping_method'] ?? 'Delivery'),
                'shipping_charges' => $shipping,
                'shipping_address' => $shippingAddress,
                'shipping_status' => 'ordered',
                'storefront_shipping_meta' => [
                    'rate_id' => $payload['shipping_rate_id'] ?? null,
                    'rate' => $validated['shipping_rate'] ?? null,
                    'matched_zone_id' => $validated['matched_zone_id'] ?? null,
                ],
                'order_addresses' => $orderAddresses,
                'is_created_from_api' => 1,
                'rp_redeemed' => $rpRedeemed,
                'rp_redeemed_amount' => $rpRedeemedAmount,
            ];

            if ($paymentMethod === 'cod') {
                $input['payment'] = [];
            } else {
                $input['payment'] = [
                    [
                        'amount' => $finalTotal,
                        'method' => 'card',
                        'payment_line_status' => 'pending',
                    ],
                ];
            }

            $userId = 1;
            $transaction = $this->transactionUtil->createSellTransaction($businessId, $input, $invoiceTotal, $userId, false);
            $transaction->storefront_order_id = $orderId;
            if (! empty($validated['coupon_ids'])) {
                $transaction->storefront_coupon_id = (int) $validated['coupon_ids'][0];
                $codes = $validated['coupon_codes'] ?? [];
                if ($codes === [] && ! empty($validated['coupon']['code'])) {
                    $codes = [$validated['coupon']['code']];
                }
                $transaction->storefront_coupon_code = implode(', ', $codes);
            }
            $transaction->save();

            $this->transactionUtil->createOrUpdateSellLines($transaction, $input['products'], $locationId, false, null, [], false);

            $this->syncDigitalSellLinePrices($transaction, $checkoutItems, $input['products'], $couponDiscount, $rpRedeemedAmount);

            $this->queueDigitalFulfillments($transaction, $checkoutItems);

            if ($paymentMethod !== 'cod') {
                $this->transactionUtil->createOrUpdatePaymentLines($transaction, $input['payment'], $businessId, $userId, false);
            }

            // Quotations do not decrease stock until staff converts to a final sale (Accounts pattern).
            if (! $asQuotation) {
                $this->lockAndAssertStock($businessId, $input['products'], $checkoutItems, $locationId);
                $gapBefore = [];
                foreach ($input['products'] as $product) {
                    $decreaseQty = (float) $product['quantity'];
                    if ($product['enable_stock']) {
                        $vid = (int) $product['variation_id'];
                        if (! isset($gapBefore[$vid])) {
                            $gapBefore[$vid] = $this->stockLedgerGuard->snapshot($businessId, $locationId, $vid);
                        }
                        $this->productUtil->decreaseProductQuantity(
                            $product['product_id'],
                            $product['variation_id'],
                            $locationId,
                            $decreaseQty
                        );
                    }
                    if (($product['product_type'] ?? '') === 'combo') {
                        $comboDetails = $this->productUtil->resolveComboDetailsForStockAdjustment($product, false);
                        $this->productUtil->decreaseProductQuantityCombo($comboDetails, $locationId);
                    }
                }

                $stockLines = $transaction->sell_lines()
                    ->whereHas('product', fn ($q) => $q->where('enable_stock', 1))
                    ->get();
                if ($stockLines->isNotEmpty()) {
                    $business = Business::query()->findOrFail($businessId);
                    $posSettings = $business->pos_settings;
                    if (is_string($posSettings)) {
                        $posSettings = json_decode($posSettings, true) ?: [];
                    }
                    $mapBusiness = [
                        'id' => $businessId,
                        'accounting_method' => $business->accounting_method,
                        'location_id' => $locationId,
                        'pos_settings' => is_array($posSettings) ? $posSettings : [],
                    ];
                    try {
                        $this->transactionUtil->mapPurchaseSell($mapBusiness, $stockLines, 'purchase');
                    } catch (PurchaseSellMismatch $e) {
                        throw ValidationException::withMessages([
                            'items' => ['Some items just went out of stock. Please review your cart.'],
                        ]);
                    }
                    foreach ($gapBefore as $vid => $before) {
                        try {
                            $this->stockLedgerGuard->assertNoNewDrift(
                                $businessId,
                                $locationId,
                                (int) $vid,
                                $before,
                                'storefront_checkout'
                            );
                        } catch (StockLedgerImbalance $e) {
                            throw ValidationException::withMessages([
                                'items' => ['Some items just went out of stock. Please review your cart.'],
                            ]);
                        }
                    }
                }
            }

            $transaction->payment_status = $paymentMethod === 'cod' ? 'due' : 'due';
            $transaction->save();

            if ($rpRedeemed > 0 && $this->rewardPointsService->isEnabled($businessId)) {
                $this->transactionUtil->updateCustomerRewardPoints(
                    $contact->id,
                    $transaction->rp_earned,
                    0,
                    $rpRedeemed
                );
            }

            if (! empty($validated['applied_coupons']) && $authContact) {
                $this->persistCouponRedemptions(
                    $businessId,
                    $transaction,
                    $authContact,
                    $validated,
                    $settings
                );
            }

            DB::commit();

            $transaction = $transaction->fresh(['sell_lines', 'contact']);
            $accessToken = $this->issueOrderAccessToken($transaction);
            $response = $this->appendPaymentSession($businessId, $transaction, array_merge($payload, [
                'order_access_token' => $accessToken,
            ]));
            $response['order_access_token'] = $accessToken;

            return $response;
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }

    /**
     * Re-check physical stock under row locks just before deduction; cart validation read it
     * without a lock, so two checkouts could otherwise both take the last unit.
     * Rows are locked in variation order to keep concurrent checkouts deadlock-free.
     *
     * @param  list<array<string, mixed>>  $products
     * @param  list<array<string, mixed>>  $checkoutItems
     */
    private function lockAndAssertStock(int $businessId, array $products, array $checkoutItems, int $locationId): void
    {
        $required = [];
        foreach ($products as $index => $product) {
            $isDigital = ! empty($checkoutItems[$index]['digital']['kind']);
            if ($isDigital || empty($product['enable_stock'])) {
                continue;
            }
            $key = (int) $product['variation_id'];
            $required[$key] = [
                'product_id' => (int) $product['product_id'],
                'quantity' => ($required[$key]['quantity'] ?? 0) + (float) $product['quantity'],
            ];
        }
        ksort($required);

        foreach ($required as $variationId => $need) {
            // Lock the VLD row so concurrent checkouts serialize; quantity comes from sellable lots.
            VariationLocationDetails::where('variation_id', $variationId)
                ->where('product_id', $need['product_id'])
                ->where('location_id', $locationId)
                ->lockForUpdate()
                ->first();

            $available = $this->stockLedgerGuard->clampedSellable($businessId, $locationId, $variationId);
            if ($available < $need['quantity']) {
                throw ValidationException::withMessages([
                    'items' => ['Some items just went out of stock. Please review your cart.'],
                ]);
            }
        }
    }

    private function resolveGuestContact(int $businessId, array $customer): Contact
    {
        $email = $customer['email'] ?? null;
        $mobile = $customer['mobile'] ?? $customer['phone'] ?? null;
        $name = trim(($customer['first_name'] ?? '').' '.($customer['last_name'] ?? ''));
        if ($name === '') {
            $name = $customer['name'] ?? 'Guest';
        }

        $query = Contact::where('business_id', $businessId)->whereIn('type', ['customer', 'both']);
        if ($email) {
            $existing = (clone $query)->where('email', $email)->first();
            if ($existing) {
                return $existing;
            }
        }
        if ($mobile) {
            $existing = (clone $query)->where('mobile', $mobile)->first();
            if ($existing) {
                return $existing;
            }
        }

        return $this->contactUtil->createNewContact([
            'business_id' => $businessId,
            'type' => 'customer',
            'contact_status' => 'active',
            'name' => $name,
            'first_name' => $customer['first_name'] ?? null,
            'last_name' => $customer['last_name'] ?? null,
            'email' => $email,
            'mobile' => $mobile ?? '',
            'created_by' => 1,
        ])['data'];
    }

    /**
     * Contact details exactly as typed at checkout (payment gateways prefer these over the stored contact).
     *
     * @param  array<string, mixed>  $customer
     * @return array<string, string>
     */
    private function checkoutCustomerSnapshot(array $customer): array
    {
        $snapshot = [];
        foreach (['first_name', 'last_name', 'email', 'mobile'] as $key) {
            $value = trim((string) ($customer[$key] ?? ''));
            if ($value !== '') {
                $snapshot[$key] = mb_substr($value, 0, 191);
            }
        }

        return $snapshot;
    }

    private function formatAddressString(array $address): string
    {
        return implode(', ', array_filter([
            $address['address_line_1'] ?? null,
            $address['address_line_2'] ?? null,
            $address['city'] ?? null,
            $address['state'] ?? null,
            $address['country'] ?? null,
            $address['zip_code'] ?? null,
        ]));
    }

    public function formatOrderResponse(Transaction $transaction, bool $includeInvoice = false): array
    {
        $invoiceUrl = null;
        if ($includeInvoice) {
            $paymentStatus = (string) ($transaction->payment_status ?? '');
            if (strtolower(trim($paymentStatus)) === 'paid') {
                try {
                    $invoiceUrl = $this->invoicePrintUrl((int) $transaction->business_id, $transaction);
                } catch (\Throwable $e) {
                    $invoiceUrl = null;
                }
            }
        }

        return [
            'id' => $transaction->id,
            'storefront_order_id' => $transaction->storefront_order_id,
            'invoice_no' => $transaction->invoice_no,
            'status' => $transaction->status,
            'is_quotation' => (bool) ($transaction->is_quotation ?? false),
            'payment_status' => $transaction->payment_status,
            'final_total' => (float) $transaction->final_total,
            'transaction_date' => $transaction->transaction_date,
            'shipping_status' => $transaction->shipping_status,
            'invoice_print_url' => $invoiceUrl,
            'can_pay_online' => $this->canPayOnline($transaction),
        ];
    }

    /**
     * Storefront orders that still owe the full total can be (re)paid via the configured gateway.
     * Partial payments are excluded because gateway sessions always charge final_total.
     */
    public function canPayOnline(Transaction $transaction): bool
    {
        if (trim((string) $transaction->storefront_order_id) === '') {
            return false;
        }
        if (! in_array(strtolower(trim((string) $transaction->payment_status)), ['due', 'failed'], true)) {
            return false;
        }
        $isOpenOrder = $transaction->status === 'final'
            || ($transaction->status === 'draft' && (bool) $transaction->is_quotation);
        if (! $isOpenOrder) {
            return false;
        }

        $businessId = (int) $transaction->business_id;

        return $this->onlinePaymentsEnabled[$businessId]
            ??= $this->paymentGateways->isOnlinePaymentsEnabled($businessId);
    }

    /**
     * Issue a fresh order access token so a signed-in customer can pay their own unpaid order.
     * Rotating the token invalidates any older guest link for the same order.
     *
     * @return array{storefront_order_id: string, order_access_token: string}|null null when the order is not the contact's
     *
     * @throws ValidationException
     */
    public function issuePaymentAccessForContact(int $businessId, int $contactId, int $orderId): ?array
    {
        $transaction = $this->contactOrdersQuery($businessId, $contactId)
            ->where('id', $orderId)
            ->first();

        if (empty($transaction)) {
            return null;
        }

        if (! $this->canPayOnline($transaction)) {
            throw ValidationException::withMessages([
                'order' => ['This order cannot be paid online.'],
            ]);
        }

        return [
            'storefront_order_id' => (string) $transaction->storefront_order_id,
            'order_access_token' => $this->issueOrderAccessToken($transaction),
        ];
    }

    /**
     * Issue a one-time-readable order access token (plaintext returned once; hash stored).
     */
    public function issueOrderAccessToken(Transaction $transaction): string
    {
        $plain = bin2hex(random_bytes(32));
        $meta = $this->paymentMetaArray($transaction);
        $meta['order_access_token_hash'] = hash('sha256', $plain);
        $transaction->storefront_payment_meta = $meta;
        $transaction->save();

        return $plain;
    }

    /**
     * @throws ValidationException
     */
    public function assertOrderAccess(Transaction $transaction, ?string $plainToken): void
    {
        $meta = $this->paymentMetaArray($transaction);
        $hash = $meta['order_access_token_hash'] ?? null;
        if (! is_string($hash) || $hash === '') {
            throw ValidationException::withMessages([
                'order_access_token' => ['Order access token is required.'],
            ]);
        }
        if (! is_string($plainToken) || $plainToken === '' || ! hash_equals($hash, hash('sha256', $plainToken))) {
            throw ValidationException::withMessages([
                'order_access_token' => ['Invalid order access token.'],
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function paymentMetaArray(Transaction $transaction): array
    {
        $meta = $transaction->storefront_payment_meta ?? [];
        if (is_string($meta)) {
            $meta = json_decode($meta, true);
        }

        return is_array($meta) ? $meta : [];
    }

    /**
     * Structured shipping address for account order detail (storefront + legacy POS keys).
     */
    public function shippingAddressPayload(Transaction $transaction): ?array
    {
        $addresses = ! empty($transaction->order_addresses)
            ? json_decode($transaction->order_addresses, true)
            : [];

        $raw = is_array($addresses) ? ($addresses['shipping_address'] ?? []) : [];

        if (empty($raw) && ! empty($transaction->shipping_address)) {
            return [
                'address_line_1' => null,
                'address_line_2' => null,
                'city' => null,
                'state' => null,
                'country' => null,
                'zip_code' => null,
                'formatted' => trim((string) $transaction->shipping_address),
            ];
        }

        if (empty($raw)) {
            return null;
        }

        $normalized = [
            'address_line_1' => $raw['address_line_1'] ?? $raw['shipping_address_line_1'] ?? null,
            'address_line_2' => $raw['address_line_2'] ?? $raw['shipping_address_line_2'] ?? null,
            'city' => $raw['city'] ?? $raw['shipping_city'] ?? null,
            'state' => $raw['state'] ?? $raw['shipping_state'] ?? null,
            'country' => $raw['country'] ?? $raw['shipping_country'] ?? null,
            'zip_code' => $raw['zip_code'] ?? $raw['shipping_zip_code'] ?? null,
            'district_id' => $raw['district_id'] ?? $raw['districtId'] ?? null,
            'district_label' => $raw['district_label'] ?? null,
        ];

        $formatted = $this->formatAddressString($normalized);
        if ($formatted === '') {
            return null;
        }

        $normalized['formatted'] = $formatted;

        return $normalized;
    }

    public function listOrdersForContact(
        int $businessId,
        int $contactId,
        int $page = 1,
        int $perPage = 20,
        ?string $paymentStatus = null
    ): array {
        $perPage = max(1, min(50, $perPage));
        $page = max(1, $page);

        $query = $this->contactOrdersQuery($businessId, $contactId);
        if ($paymentStatus !== null && $paymentStatus !== '') {
            $query->whereRaw('LOWER(payment_status) = ?', [strtolower($paymentStatus)]);
        }

        $paginator = $query
            ->orderByDesc('transaction_date')
            ->paginate($perPage, ['*'], 'page', $page);

        $items = $paginator->getCollection()
            ->map(fn ($t) => $this->formatOrderResponse($t, true))
            ->values()
            ->all();

        return [
            'orders' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }

    public function getOrderForContact(int $businessId, int $contactId, int|string $orderId): ?array
    {
        $ref = trim((string) $orderId);
        if ($ref === '') {
            return null;
        }

        $base = $this->contactOrdersQuery($businessId, $contactId)
            ->with(['sell_lines']);

        // Prefer internal id (account URLs). Customers usually quote invoice_no from the UI.
        $transaction = null;
        if (ctype_digit($ref)) {
            $transaction = (clone $base)->where('id', (int) $ref)->first();
        }
        if (empty($transaction)) {
            $transaction = (clone $base)
                ->where(function ($q) use ($ref) {
                    $q->where('invoice_no', $ref)
                        ->orWhere('storefront_order_id', $ref);
                })
                ->orderByDesc('id')
                ->first();
        }

        if (empty($transaction)) {
            return null;
        }

        $transaction->load(['sell_lines.product', 'sell_lines.variations']);

        $data = $this->formatOrderResponse($transaction);
        $data['shipping_address'] = $this->shippingAddressPayload($transaction);
        $data['subtotal'] = (float) $transaction->total_before_tax;
        $data['discount_amount'] = (float) $transaction->discount_amount;
        $data['discount_type'] = $transaction->discount_type;
        $data['shipping_charges'] = (float) $transaction->shipping_charges;
        $data['coupon_code'] = $transaction->storefront_coupon_code;
        $data['shipping_method'] = $transaction->shipping_details;
        $data['shipping_carrier'] = $transaction->shipping_carrier;
        $data['shipping_tracking_number'] = $transaction->shipping_tracking_number;
        $data['shipping_tracking_url'] = $transaction->shipping_tracking_url;
        $meta = $transaction->storefront_shipping_meta;
        if (is_string($meta)) {
            $meta = json_decode($meta, true);
        }
        $data['shipping_meta'] = is_array($meta) ? $meta : null;
        $data['lines'] = $transaction->sell_lines->map(function ($line) {
            $product = $line->product;
            $variation = $line->variations;

            return [
                'product_id' => (int) $line->product_id,
                'variation_id' => (int) $line->variation_id,
                'product_name' => $product?->name,
                'variation_name' => $variation?->name,
                'slug' => $product?->slug,
                'image_url' => $product?->image_url,
                'quantity' => (float) $line->quantity,
                'unit_price_inc_tax' => (float) $line->unit_price_inc_tax,
                'line_total' => (float) $line->quantity * (float) $line->unit_price_inc_tax,
                'digital' => AccountsCatalogService::digitalFromSku(
                    $product?->sku,
                    $line->sell_line_note ?: $product?->name,
                    (float) $line->unit_price_inc_tax
                ),
            ];
        })->values()->all();
        try {
            $data['invoice_print_url'] = $this->invoicePrintUrl($businessId, $transaction);
        } catch (\Throwable $e) {
            $data['invoice_print_url'] = null;
        }
        try {
            $data['digital_deliveries'] = app(DigitalFulfillmentService::class)
                ->customerDeliveriesForTransaction($transaction);
        } catch (\Throwable $e) {
            // Missing ledger table or decrypt issues must not blank the whole order page.
            $data['digital_deliveries'] = [];
        }

        return $data;
    }

    public function invoicePrintUrlForContact(int $businessId, int $contactId, int $orderId): ?string
    {
        $transaction = $this->contactOrdersQuery($businessId, $contactId)
            ->where('id', $orderId)
            ->first();

        if (empty($transaction)) {
            return null;
        }

        return $this->invoicePrintUrl($businessId, $transaction);
    }

    /**
     * Final sells for this contact, plus storefront quotations (when checkout creates drafts).
     */
    private function contactOrdersQuery(int $businessId, int $contactId)
    {
        return Transaction::where('business_id', $businessId)
            ->where('contact_id', $contactId)
            ->where('type', 'sell')
            ->where(function ($q) {
                $q->where('status', 'final')
                    ->orWhere(function ($q2) {
                        $q2->where('source', 'storefront')
                            ->where('is_quotation', 1);
                    });
            });
    }

    /**
     * Same receipt page as POS invoice print ({@see SellPosController::showInvoice}).
     */
    private function invoicePrintUrl(int $businessId, Transaction $transaction): ?string
    {
        if (strtolower(trim((string) $transaction->payment_status)) !== 'paid') {
            return null;
        }

        $url = $this->transactionUtil->getInvoiceUrl($transaction->id, $businessId);

        return $url.'?print_on_load=true';
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function normalizePaymentMethod(string $method, array $settings): string
    {
        $method = strtolower(trim($method));
        if ($method === 'cod') {
            return 'cod';
        }

        $drivers = array_keys(config('storefront-payments.drivers') ?? []);
        if (in_array($method, $drivers, true)) {
            return $method;
        }

        if (in_array($method, ['card', 'online'], true)) {
            $provider = strtolower(trim((string) ($settings['gateway']['provider'] ?? '')));
            if (in_array($provider, $drivers, true)) {
                return $provider;
            }
        }

        throw ValidationException::withMessages(['payment_method' => ['Online payments are not available.']]);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function assertOnlinePaymentsEnabled(array $settings, string $provider): void
    {
        $gateway = $settings['gateway'] ?? [];
        if (empty($gateway['enabled']) || ($gateway['provider'] ?? '') !== $provider) {
            throw ValidationException::withMessages(['payment_method' => ['Online payments are not available.']]);
        }

        $driver = $this->paymentGateways->driver($provider);
        if (! $driver->isConfigured($gateway)) {
            throw ValidationException::withMessages(['payment_method' => [ucfirst($provider).' is not configured.']]);
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function persistCouponRedemptions(
        int $businessId,
        Transaction $transaction,
        Contact $contact,
        array $validated,
        array $settings
    ): void {
        $appliedCoupons = $validated['applied_coupons'] ?? [];
        if ($appliedCoupons === []) {
            return;
        }

        $couponLines = array_map(fn ($line) => [
            'variation_id' => (int) $line['variation_id'],
            'product_id' => (int) ($line['product_id'] ?? 0),
            'category_id' => $line['category_id'] ?? null,
            'line_total' => (float) $line['line_total'],
            'on_sale' => (bool) ($line['on_sale'] ?? false),
        ], $validated['lines']);

        $codes = array_map(
            fn (array $applied) => (string) ($applied['code'] ?? ''),
            $appliedCoupons
        );
        $reapplied = $this->couponService->applyMultipleToCart(
            $businessId,
            $codes,
            $couponLines,
            (float) $validated['subtotal'],
            $settings,
            $contact,
            Coupon::CHANNEL_STOREFRONT
        );

        $totalDiscount = 0.0;
        foreach ($reapplied['applied_coupons'] ?? [] as $applied) {
            $couponId = (int) ($applied['coupon_id'] ?? 0);
            if ($couponId <= 0) {
                continue;
            }

            if ($this->couponService->hasExistingRedemption($couponId, $transaction->id)) {
                $totalDiscount += (float) ($applied['coupon_discount'] ?? 0);

                continue;
            }

            $coupon = $this->couponService->lockForCheckout($couponId);
            $this->couponService->assertUsageLimitsUnderLock($coupon, $contact, (int) $transaction->id);
            $discountAmount = (float) ($applied['coupon_discount'] ?? 0);

            $this->couponService->recordRedemption(
                $coupon,
                $transaction,
                $contact,
                $discountAmount,
                Coupon::CHANNEL_STOREFRONT
            );

            $totalDiscount += $discountAmount;
        }

        $transaction->discount_amount = round($totalDiscount, 4);
        $transaction->storefront_coupon_id = $reapplied['coupon_id'] ?? null;
        $transaction->storefront_coupon_code = implode(', ', $reapplied['coupon_codes'] ?? []);
        $transaction->save();
    }

    private function appendPaymentSession(int $businessId, Transaction $transaction, array $payload): array
    {
        $response = $this->formatOrderResponse($transaction, false);
        $paymentMethod = $this->normalizePaymentMethod($payload['payment_method'] ?? 'cod', $this->storefrontSettings->get($businessId));

        $drivers = array_keys(config('storefront-payments.drivers') ?? []);
        if (! in_array($paymentMethod, $drivers, true)) {
            return $response;
        }

        if (strtolower(trim((string) $transaction->payment_status)) === 'paid') {
            return $response;
        }

        $config = $this->paymentGateways->gatewayConfig($businessId);
        $driver = $this->paymentGateways->driver($paymentMethod);
        $locale = in_array($payload['locale'] ?? 'en', ['en', 'ar'], true) ? $payload['locale'] : 'en';
        $access = isset($payload['order_access_token']) ? (string) $payload['order_access_token'] : '';
        $returnUrl = $this->buildPaymentReturnUrl($locale, (string) $transaction->storefront_order_id, $access);
        $response['payment'] = $driver->buildChargeSession($transaction, $config, $returnUrl, $locale);

        return $response;
    }

    private function buildPaymentReturnUrl(string $locale, string $storefrontOrderId, string $orderAccessToken = ''): string
    {
        $base = rtrim((string) config('storefront.url'), '/');
        $lang = $locale === 'ar' ? 'ar' : 'en';
        $url = $base.'/'.$lang.'/checkout/payment/return/?order='.urlencode($storefrontOrderId);
        if ($orderAccessToken !== '') {
            $url .= '&access='.urlencode($orderAccessToken);
        }

        return $url;
    }

    /**
     * Ensure products_payload / totals use Accounts catalog prices for digital lines
     * (same idea as AccountsApi: unit_price = line_total / quantity).
     *
     * @param  array<string, mixed>  $validated
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function forceDigitalPricesOnValidated(int $businessId, array $validated, array $items): array
    {
        $hasDigital = false;
        $subtotal = 0.0;

        foreach ($validated['products_payload'] as $i => $product) {
            $item = is_array($items[$i] ?? null) ? $items[$i] : [];
            $digital = is_array($item['digital'] ?? null) ? $item['digital'] : null;
            $qty = (float) ($product['quantity'] ?? 0);

            if ($digital && ! empty($digital['kind'])) {
                $hasDigital = true;
                // Prefer prices already set by CartValidationService (catalog), then live catalog lookup.
                $price = null;
                foreach ([$product['unit_price_inc_tax'] ?? null, $product['unit_price'] ?? null] as $candidate) {
                    if ($candidate !== null && $candidate !== '' && is_numeric($candidate) && (float) $candidate > 0) {
                        $price = (float) $candidate;
                        break;
                    }
                }
                if ($price === null) {
                    $catalogPrice = $this->digitalCatalog->resolveOfferPrice($businessId, $digital);
                    if ($catalogPrice !== null && $catalogPrice > 0) {
                        $price = $catalogPrice;
                    }
                }
                if ($price === null) {
                    throw ValidationException::withMessages([
                        "items.$i.digital.price" => ['Digital item price is required.'],
                    ]);
                }
                // AccountsApi: $unit_price = $product_line->total / $product_line->quantity
                $lineTotal = $price * max($qty, 1);
                $unitPrice = $qty > 0 ? ($lineTotal / $qty) : $price;
                $validated['products_payload'][$i]['unit_price'] = $unitPrice;
                $validated['products_payload'][$i]['unit_price_inc_tax'] = $unitPrice;
                $validated['products_payload'][$i]['item_tax'] = 0;
                $validated['products_payload'][$i]['tax_id'] = null;
                if (! empty($digital['title']) && empty($validated['products_payload'][$i]['sell_line_note'])) {
                    $validated['products_payload'][$i]['sell_line_note'] = (string) $digital['title'];
                }
                $subtotal += $unitPrice * $qty;
            } else {
                $subtotal += (float) ($product['unit_price_inc_tax'] ?? 0) * $qty;
            }
        }

        if (! $hasDigital) {
            return $validated;
        }

        foreach ($validated['lines'] as $i => $line) {
            $item = is_array($items[$i] ?? null) ? $items[$i] : [];
            $digital = is_array($item['digital'] ?? null) ? $item['digital'] : null;
            if (! $digital || empty($digital['kind'])) {
                continue;
            }
            $price = (float) ($validated['products_payload'][$i]['unit_price_inc_tax'] ?? 0);
            $qty = (float) ($line['quantity'] ?? 0);
            $validated['lines'][$i]['unit_price'] = $price;
            $validated['lines'][$i]['line_total'] = $price * $qty;
        }

        $shipping = (float) ($validated['shipping'] ?? 0);
        $couponDiscount = (float) ($validated['coupon_discount'] ?? 0);
        $validated['subtotal'] = round($subtotal, 4);
        $validated['total'] = round(max(0, $subtotal + $shipping - $couponDiscount), 4);

        if ($validated['subtotal'] <= 0) {
            throw ValidationException::withMessages([
                'items' => ['Digital order total cannot be zero. Catalog price is missing.'],
            ]);
        }

        return $validated;
    }

    /**
     * Patch sell lines + transaction totals using checkout item index
     * (Accounts send-to-POS style — never trust POS placeholder SKU price).
     *
     * @param  list<array<string, mixed>>  $items
     * @param  list<array<string, mixed>>  $products
     */
    private function syncDigitalSellLinePrices(
        Transaction $transaction,
        array $items,
        array $products,
        float $couponDiscount,
        float $rpRedeemedAmount
    ): void {
        $sellLines = $transaction->sell_lines()
            ->whereNull('parent_sell_line_id')
            ->orderBy('id')
            ->get()
            ->values();

        $changed = false;
        $hasDigital = false;

        foreach ($products as $i => $product) {
            $item = is_array($items[$i] ?? null) ? $items[$i] : [];
            $digital = is_array($item['digital'] ?? null) ? $item['digital'] : null;
            if (! $digital || empty($digital['kind'])) {
                continue;
            }
            $hasDigital = true;
            // Only trust server-validated product payload prices (never client digital.price).
            $price = (float) ($product['unit_price_inc_tax'] ?? $product['unit_price'] ?? 0);
            if ($price <= 0) {
                continue;
            }

            $line = $sellLines->get($i);
            if (! $line) {
                continue;
            }

            DB::table('transaction_sell_lines')->where('id', $line->id)->update([
                'unit_price_before_discount' => $price,
                'unit_price' => $price,
                'unit_price_inc_tax' => $price,
                'item_tax' => 0,
                'tax_id' => null,
                'sell_line_note' => ! empty($digital['title'])
                    ? (string) $digital['title']
                    : (string) ($line->sell_line_note ?? ''),
            ]);
            $changed = true;
        }

        if (! $hasDigital) {
            return;
        }

        if (! $changed && (float) $transaction->final_total > 0) {
            return;
        }

        $transaction->load('sell_lines');
        $subtotal = 0.0;
        foreach ($transaction->sell_lines as $line) {
            if (! empty($line->parent_sell_line_id)) {
                continue;
            }
            $subtotal += (float) $line->unit_price_inc_tax * (float) $line->quantity;
        }
        $shipping = (float) $transaction->shipping_charges;
        $finalTotal = max(0, round($subtotal + $shipping - $couponDiscount - $rpRedeemedAmount, 4));
        $transaction->total_before_tax = round($subtotal, 4);
        $transaction->final_total = $finalTotal;
        $transaction->save();

        if ($finalTotal <= 0) {
            throw ValidationException::withMessages([
                'items' => ['Digital order total cannot be zero after POS insert.'],
            ]);
        }
    }

    /**
     * Staff note block matching AccountsApi game meta summary.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function digitalStaffNote(array $items): ?string
    {
        $blocks = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $digital = is_array($item['digital'] ?? null) ? $item['digital'] : null;
            if (! $digital || empty($digital['kind'])) {
                continue;
            }
            $title = (string) ($digital['title'] ?? 'N/A');
            $type = (string) ($digital['type'] ?? ($digital['kind'] === 'card' ? 'card' : 'N/A'));
            $typeLabel = $digital['kind'] === 'card'
                ? $type
                : AccountsCatalogService::offerLabel($type, (string) ($digital['platform'] ?? ''));
            $blocks[] = 'Game Title: '.$title."\nType: ".$typeLabel."\nAccount: N/A\nPassword: N/A<br>----------------------<br>";
        }

        if ($blocks === []) {
            return null;
        }

        return implode("\n", $blocks);
    }

    /**
     * Queue digital game/card allocation rows (secrets allocated only after paid).
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function queueDigitalFulfillments(Transaction $transaction, array $items): void
    {
        $digitalItems = [];
        $sellLines = $transaction->sell_lines()
            ->whereNull('parent_sell_line_id')
            ->orderBy('id')
            ->get()
            ->values();

        foreach ($items as $index => $item) {
            if (! is_array($item)) {
                continue;
            }
            $digital = $item['digital'] ?? null;
            if (! is_array($digital) || empty($digital['kind'])) {
                continue;
            }
            $kind = ($digital['kind'] ?? '') === 'card' ? 'card' : 'game';
            $variationId = (int) ($item['variation_id'] ?? 0);
            $sellLine = $sellLines->get($index);
            $lineKey = (string) ($digital['line_key'] ?? '');
            if ($lineKey === '') {
                $lineKey = $kind === 'card'
                    ? 'card|category:'.($digital['card_category_id'] ?? '0')
                    : AccountsCatalogService::lineKey(
                        (string) ($digital['platform'] ?? '4'),
                        (string) ($digital['type'] ?? 'primary'),
                        (int) ($digital['game_id'] ?? 0)
                    );
            }
            $digitalItems[] = array_merge($digital, [
                'kind' => $kind,
                'line_key' => $lineKey,
                'sell_line_id' => $sellLine?->id,
                'variation_id' => $variationId,
                'price' => $digital['price'] ?? null,
                'title' => $digital['title'] ?? null,
            ]);
        }

        if ($digitalItems === []) {
            return;
        }

        app(DigitalFulfillmentService::class)->queuePending($transaction, $digitalItems);
    }
}
