<?php

namespace Tests\Unit\Storefront;

use App\Services\Storefront\Payment\GeideaPaymentGateway;
use App\Services\Storefront\StorefrontSettingService;
use Illuminate\Support\Facades\Crypt;
use Tests\TestCase;

class GeideaSecretUnwrapTest extends TestCase
{
    public function test_resolve_credentials_unwraps_triple_encrypted_api_password(): void
    {
        $plain = '8ee52098-432c-4900-a000-geidea-test-pass';
        $nested = Crypt::encryptString(Crypt::encryptString(Crypt::encryptString($plain)));

        $gateway = app(GeideaPaymentGateway::class);
        $resolved = $gateway->resolveCredentials([
            'geidea' => [
                'mode' => 'live',
                'region' => 'EGY-PROD',
                'currency' => 'EGP',
                'live_public_key' => '19ae993c-7aaa-4bbb-8ccc-dddddddddddd',
                'live_api_password' => $nested,
            ],
        ]);

        $this->assertSame($plain, $resolved['api_password']);
    }

    public function test_save_stores_a_single_encryption_layer_for_geidea_passwords(): void
    {
        $plain = '5def2907-f9a5-4500-b000-geidea-test-pass';
        $service = app(StorefrontSettingService::class);
        $businessId = 1;

        $service->save($businessId, [
            'gateway' => [
                'provider' => 'geidea',
                'geidea' => [
                    'mode' => 'live',
                    'live_api_password' => Crypt::encryptString(Crypt::encryptString($plain)),
                ],
            ],
        ]);

        $raw = (new \ReflectionMethod($service, 'getRaw'))->invoke($service, $businessId);
        $stored = (string) ($raw['gateway']['geidea']['live_api_password'] ?? '');
        $this->assertTrue(str_starts_with($stored, 'eyJpdiI'));
        $this->assertSame($plain, Crypt::decryptString($stored));
    }
}
