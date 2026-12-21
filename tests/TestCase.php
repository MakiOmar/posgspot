<?php

namespace Tests;

use App\Services\Storefront\TurnstileService;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Feature\Storefront\ApiSecurityHardeningTest;
use Tests\Feature\Storefront\TurnstileTest;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->keepsLiveStorefrontTurnstile()) {
            return;
        }

        $this->partialMock(TurnstileService::class, function ($mock) {
            $mock->shouldReceive('validate')->andReturn(null);
        });
    }

    private function keepsLiveStorefrontTurnstile(): bool
    {
        return $this instanceof TurnstileTest
            || $this instanceof ApiSecurityHardeningTest;
    }
}
