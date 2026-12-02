<?php

declare(strict_types=1);

namespace tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ProductionConfigGuardTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $originalEnvironment = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            'SEDERG_AUTH_MODE',
            'SEDERG_PUBLIC_DEPLOYMENT',
            'SEDERG_COOKIE_KEY',
            'SEDERG_ALLOW_DEV_HEADER_AUTH',
            'SEDERG_DB_DSN',
            'SEDERG_DB_USER',
            'SEDERG_DB_PASSWORD',
        ] as $key) {
            $this->originalEnvironment[$key] = getenv($key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->originalEnvironment as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
        parent::tearDown();
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testRejectsDevelopmentAuthInPublicDeployment(): void
    {
        putenv('SEDERG_AUTH_MODE=development');
        putenv('SEDERG_PUBLIC_DEPLOYMENT=1');
        putenv('SEDERG_COOKIE_KEY=test-cookie-key-long-enough');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SEDERG_AUTH_MODE=development is not allowed when SEDERG_PUBLIC_DEPLOYMENT=1');
        require dirname(__DIR__, 2) . '/config/web.php';
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testRejectsDevHeaderAuthInPublicHybridDeployment(): void
    {
        putenv('SEDERG_AUTH_MODE=hybrid');
        putenv('SEDERG_PUBLIC_DEPLOYMENT=1');
        putenv('SEDERG_ALLOW_DEV_HEADER_AUTH=1');
        putenv('SEDERG_COOKIE_KEY=test-cookie-key-long-enough');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SEDERG_ALLOW_DEV_HEADER_AUTH=1 is not allowed in public deployments');
        require dirname(__DIR__, 2) . '/config/web.php';
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testRejectsDefaultCookieKeyInProduction(): void
    {
        putenv('SEDERG_AUTH_MODE=production');
        putenv('SEDERG_PUBLIC_DEPLOYMENT=0');
        putenv('SEDERG_COOKIE_KEY=local-development-only');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SEDERG_COOKIE_KEY must be configured with a strong secret when SEDERG_AUTH_MODE=production');
        require dirname(__DIR__, 2) . '/config/web.php';
    }
}
