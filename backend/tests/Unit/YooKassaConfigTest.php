<?php

declare(strict_types=1);

namespace tests\Unit;

use app\Infrastructure\Payment\YooKassa\YooKassaConfig;
use DomainException;
use PHPUnit\Framework\TestCase;

final class YooKassaConfigTest extends TestCase
{
    private ?string $previousEnvironment = null;

    protected function setUp(): void
    {
        $this->previousEnvironment = getenv(YooKassaConfig::ENV_ENVIRONMENT) ?: null;
    }

    protected function tearDown(): void
    {
        if ($this->previousEnvironment === null) {
            putenv(YooKassaConfig::ENV_ENVIRONMENT);
        } else {
            putenv(YooKassaConfig::ENV_ENVIRONMENT . '=' . $this->previousEnvironment);
        }
    }

    public function testEnvironmentDefaultsToSandboxWhenUnset(): void
    {
        putenv(YooKassaConfig::ENV_ENVIRONMENT);

        self::assertSame('sandbox', YooKassaConfig::environmentFromEnv());
    }

    public function testEnvironmentIsNormalized(): void
    {
        putenv(YooKassaConfig::ENV_ENVIRONMENT . '=  PRODUCTION ');

        self::assertSame('production', YooKassaConfig::environmentFromEnv());
    }

    public function testInvalidEnvironmentIsRejected(): void
    {
        putenv(YooKassaConfig::ENV_ENVIRONMENT . '=staging');

        $this->expectException(DomainException::class);
        YooKassaConfig::environmentFromEnv();
    }

    public function testFromEnvRejectsMissingCredentials(): void
    {
        $previousShopId = getenv(YooKassaConfig::ENV_SHOP_ID);
        $previousSecret = getenv(YooKassaConfig::ENV_SECRET_KEY);
        putenv(YooKassaConfig::ENV_SHOP_ID . '=');
        putenv(YooKassaConfig::ENV_SECRET_KEY . '=');

        try {
            $this->expectException(DomainException::class);
            YooKassaConfig::fromEnv();
        } finally {
            $this->restore(YooKassaConfig::ENV_SHOP_ID, $previousShopId);
            $this->restore(YooKassaConfig::ENV_SECRET_KEY, $previousSecret);
        }
    }

    private function restore(string $name, string|false $value): void
    {
        if ($value === false) {
            putenv($name);
        } else {
            putenv($name . '=' . $value);
        }
    }
}
