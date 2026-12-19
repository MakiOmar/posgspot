<?php

namespace Tests\Feature\Storefront;

use App\BusinessLocation;
use App\Product;
use App\PurchaseLine;
use App\Services\Storefront\StorefrontSettingService;
use App\Services\Storefront\ZeroOnlineStorefrontStockService;
use App\Transaction;
use App\Unit;
use App\User;
use App\Utils\ProductUtil;
use App\Variation;
use App\VariationLocationDetails;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ZeroOnlineStorefrontStockTest extends TestCase
{
    use DatabaseTransactions;

    private int $businessId = 1;

    private int $onlineLocationId;

    private int $branchLocationId;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        $online = BusinessLocation::where('business_id', $this->businessId)
            ->whereRaw('LOWER(TRIM(name)) = ?', ['online'])
            ->first();
        if (! $online) {
            $online = BusinessLocation::create([
                'business_id' => $this->businessId,
                'name' => 'Online',
                'is_active' => 1,
            ]);
        }
        $this->onlineLocationId = (int) $online->id;

        $branch = BusinessLocation::create([
            'business_id' => $this->businessId,
            'name' => 'ZZ Branch '.uniqid(),
            'is_active' => 1,
        ]);
        $this->branchLocationId = (int) $branch->id;
    }

    public function test_preview_and_execute_zero_online_stock_for_listed_products_only(): void
    {
        $admin = $this->admin();
        $listed = $this->stockedProduct('listed', [$this->onlineLocationId, $this->branchLocationId], 6, 4);
        $hidden = $this->stockedProduct('hidden', [$this->branchLocationId], 5, 0);

        app(StorefrontSettingService::class)->save($this->businessId, [
            'selling_location_ids' => [$this->onlineLocationId],
            'default_fulfillment_location_id' => $this->onlineLocationId,
        ]);
        Cache::flush();

        $session = $this->sessionFor($admin);

        $preview = $this->actingAs($admin)->withSession($session)
            ->getJson('/storefront/settings/zero-online-stock/preview');
        $preview->assertOk()->assertJsonPath('success', true);
        $this->assertGreaterThanOrEqual(1, (int) $preview->json('data.listed_product_count'));

        $this->actingAs($admin)->withSession($session)
            ->post('/storefront/settings/zero-online-stock', [
                'confirm' => 'WRONG',
                'backup_confirmed' => 1,
            ])
            ->assertSessionHasErrors('confirm');

        $this->actingAs($admin)->withSession($session)
            ->from('/storefront/settings')
            ->post('/storefront/settings/zero-online-stock', [
                'confirm' => ZeroOnlineStorefrontStockService::CONFIRM_PHRASE,
                'backup_confirmed' => 1,
            ])
            ->assertRedirect('/storefront/settings');

        $this->assertEqualsWithDelta(0, $this->vld($listed['variation']->id, $this->onlineLocationId), 0.0001);
        $this->assertEqualsWithDelta(4, $this->vld($listed['variation']->id, $this->branchLocationId), 0.0001);
        $this->assertEqualsWithDelta(5, $this->vld($hidden['variation']->id, $this->branchLocationId), 0.0001);

        $sellable = app(ProductUtil::class)->sellableQtyByVariation(
            $this->businessId,
            $this->onlineLocationId,
            [$listed['variation']->id]
        );
        $this->assertEqualsWithDelta(0, $sellable[$listed['variation']->id], 0.0001);

        $this->getJson('/api/storefront/v1/products/'.$listed['product']->slug)
            ->assertOk()
            ->assertJsonPath('data.variations.0.in_stock', false)
            ->assertJsonPath('data.variations.0.qty_available', 0);
    }

    public function test_execute_aligns_screen_qty_before_adjusting(): void
    {
        $admin = $this->admin();
        $listed = $this->stockedProduct('gap', [$this->onlineLocationId], 3, 0);
        VariationLocationDetails::where('variation_id', $listed['variation']->id)
            ->where('location_id', $this->onlineLocationId)
            ->update(['qty_available' => 9]);

        app(StorefrontSettingService::class)->save($this->businessId, [
            'selling_location_ids' => [$this->onlineLocationId],
        ]);
        Cache::flush();

        app(ZeroOnlineStorefrontStockService::class)->execute($this->businessId, (int) $admin->id);

        $this->assertEqualsWithDelta(0, $this->vld($listed['variation']->id, $this->onlineLocationId), 0.0001);
    }

    public function test_staff_without_purchase_permission_cannot_zero_stock(): void
    {
        $staff = User::forceCreate([
            'user_type' => 'user',
            'surname' => '',
            'first_name' => 'ZZ Zero Stock',
            'username' => 'zz_zero_'.uniqid(),
            'email' => 'zz_zero_'.uniqid().'@example.com',
            'password' => bcrypt('password'),
            'business_id' => $this->businessId,
            'allow_login' => 1,
        ]);

        $this->actingAs($staff)->withSession($this->sessionFor($staff))
            ->getJson('/storefront/settings/zero-online-stock/preview')
            ->assertForbidden();
    }

    /**
     * @param  int[]  $locationIds
     * @return array{product: Product, variation: Variation}
     */
    private function stockedProduct(string $label, array $locationIds, float $onlineOrFirstQty, float $branchQty): array
    {
        $suffix = uniqid();
        $product = Product::create([
            'name' => 'ZZ Zero '.$label.' '.$suffix,
            'slug' => 'zz-zero-'.$label.'-'.$suffix,
            'business_id' => $this->businessId,
            'type' => 'single',
            'unit_id' => Unit::where('business_id', $this->businessId)->value('id'),
            'tax_type' => 'exclusive',
            'enable_stock' => 1,
            'alert_quantity' => 0,
            'sku' => 'ZZZERO-'.$suffix,
            'barcode_type' => 'C128',
            'created_by' => 1,
            'is_inactive' => 0,
            'not_for_selling' => 0,
        ]);
        app(ProductUtil::class)->createSingleProductVariation($product, $product->sku, 10, 10, 0, 20, 20);
        $product->product_locations()->sync($locationIds);
        $variation = Variation::where('product_id', $product->id)->firstOrFail();

        if (in_array($this->onlineLocationId, $locationIds, true) && $onlineOrFirstQty > 0) {
            $this->openingStock($product, $variation, $this->onlineLocationId, $onlineOrFirstQty);
        }
        if (in_array($this->branchLocationId, $locationIds, true)) {
            $branchStartQty = in_array($this->onlineLocationId, $locationIds, true) ? $branchQty : $onlineOrFirstQty;
            if ($branchStartQty > 0) {
                $this->openingStock($product, $variation, $this->branchLocationId, $branchStartQty);
            }
        }

        return ['product' => $product->fresh(), 'variation' => $variation];
    }

    private function openingStock(Product $product, Variation $variation, int $locationId, float $qty): void
    {
        $transaction = Transaction::create([
            'business_id' => $this->businessId,
            'location_id' => $locationId,
            'type' => 'opening_stock',
            'status' => 'received',
            'opening_stock_product_id' => $product->id,
            'transaction_date' => '2000-01-01 00:00:00',
            'total_before_tax' => 0,
            'final_total' => 0,
            'payment_status' => 'paid',
            'created_by' => 1,
        ]);

        PurchaseLine::create([
            'transaction_id' => $transaction->id,
            'product_id' => $product->id,
            'variation_id' => $variation->id,
            'quantity' => $qty,
            'pp_without_discount' => 10,
            'purchase_price' => 10,
            'purchase_price_inc_tax' => 10,
            'item_tax' => 0,
        ]);

        VariationLocationDetails::updateOrCreate(
            [
                'variation_id' => $variation->id,
                'location_id' => $locationId,
            ],
            [
                'product_id' => $product->id,
                'product_variation_id' => $variation->product_variation_id,
                'qty_available' => $qty,
            ]
        );
    }

    private function vld(int $variationId, int $locationId): float
    {
        return (float) (VariationLocationDetails::where('variation_id', $variationId)
            ->where('location_id', $locationId)
            ->value('qty_available') ?? 0);
    }

    private function admin(): User
    {
        $admin = User::where('business_id', $this->businessId)
            ->get()
            ->first(fn (User $user) => $user->hasRole('Admin#'.$this->businessId));
        if (! $admin) {
            $this->markTestSkipped('No admin user for business 1.');
        }

        return $admin;
    }

    /**
     * @return array<string, int>
     */
    private function sessionFor(User $user): array
    {
        return [
            'user.business_id' => $this->businessId,
            'user.id' => $user->id,
        ];
    }
}
