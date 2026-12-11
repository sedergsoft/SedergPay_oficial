<?php

declare(strict_types=1);

namespace tests\Unit;

use app\Infrastructure\Payment\YooKassa\YooKassaConfig;
use DomainException;
use PHPUnit\Framework\TestCase;

final class YooKassaConfigTest extends TestCase
{
    private const MANAGED_ENV = [
        YooKassaConfig::ENV_ENVIRONMENT,
        YooKassaConfig::ENV_SHOP_ID,
        YooKassaConfig::ENV_SECRET_KEY,
        YooKassaConfig::ENV_ALLOW_TEST_KEYS,
    ];

    /** @var array<string, string|false> */
    private array $previous = [];

    protected function setUp(): void
    {
        foreach (self::MANAGED_ENV as $name) {
            $this->previous[$name] = getenv($name);
        }
        putenv(YooKassaConfig::ENV_ENVIRONMENT);
        putenv(YooKassaConfig::ENV_SHOP_ID . '=');
        putenv(YooKassaConfig::ENV_SECRET_KEY . '=');
        putenv(YooKassaConfig::ENV_ALLOW_TEST_KEYS);
    }

    protected function tearDown(): void
    {
        foreach ($this->previous as $name => $value) {
            $this->restore($name, $value);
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

    public function testTestKeyIsAcceptedInSandbox(): void
    {
        putenv(YooKassaConfig::ENV_SHOP_ID . '=1540253');
        putenv(YooKassaConfig::ENV_SECRET_KEY . '=test_abc123');

        $config = YooKassaConfig::fromEnv();

        self::assertFalse($config->isProduction());
        self::assertTrue(YooKassaConfig::usesTestSecretKey());
    }

    public function testTestKeyIsRejectedInProduction(): void
    {
        putenv(YooKassaConfig::ENV_ENVIRONMENT . '=production');
        putenv(YooKassaConfig::ENV_SHOP_ID . '=1540253');
        putenv(YooKassaConfig::ENV_SECRET_KEY . '=test_abc123');

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('YOOKASSA_ALLOW_TEST_KEYS');
        YooKassaConfig::fromEnv();
    }

    public function testTestKeyIsAcceptedInProductionWithExplicitEscape(): void
    {
        putenv(YooKassaConfig::ENV_ENVIRONMENT . '=production');
        putenv(YooKassaConfig::ENV_SHOP_ID . '=1540253');
        putenv(YooKassaConfig::ENV_SECRET_KEY . '=test_abc123');
        putenv(YooKassaConfig::ENV_ALLOW_TEST_KEYS . '=1');

        $config = YooKassaConfig::fromEnv();

        self::assertTrue($config->isProduction());
        self::assertTrue(YooKassaConfig::allowsTestKeysInProduction());
    }

    public function testLiveKeyIsAcceptedInProduction(): void
    {
        putenv(YooKassaConfig::ENV_ENVIRONMENT . '=production');
        putenv(YooKassaConfig::ENV_SHOP_ID . '=1540253');
        putenv(YooKassaConfig::ENV_SECRET_KEY . '=live_abc123');

        self::assertTrue(YooKassaConfig::fromEnv()->isProduction());
        self::assertFalse(YooKassaConfig::usesTestSecretKey());
    }

    public function testConfigurationProblemsListMissingCredentials(): void
    {
        $problems = YooKassaConfig::configurationProblems();

        self::assertContains('falta YOOKASSA_SHOP_ID', $problems);
        self::assertContains('falta YOOKASSA_SECRET_KEY', $problems);
    }

    public function testConfigurationProblemsRejectTestKeyInProductionWithoutEscape(): void
    {
        putenv(YooKassaConfig::ENV_ENVIRONMENT . '=production');
        putenv(YooKassaConfig::ENV_SHOP_ID . '=1540253');
        putenv(YooKassaConfig::ENV_SECRET_KEY . '=test_abc123');

        $problems = YooKassaConfig::configurationProblems();

        self::assertNotEmpty(array_filter(
            $problems,
            static fn (string $problem): bool => str_contains($problem, 'YOOKASSA_ALLOW_TEST_KEYS')
        ));
    }

    public function testConfigurationProblemsAreEmptyForSandboxWithTestKey(): void
    {
        putenv(YooKassaConfig::ENV_SHOP_ID . '=1540253');
        putenv(YooKassaConfig::ENV_SECRET_KEY . '=test_abc123');

        self::assertSame([], YooKassaConfig::configurationProblems());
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
