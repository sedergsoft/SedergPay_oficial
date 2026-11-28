<?php

declare(strict_types=1);

namespace tests\Unit;

use app\Infrastructure\Identity\VerificationMailer;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class VerificationMailerLogoTest extends TestCase
{
    private const ENV_KEYS = [
        'SEDERG_APP_URL',
        'SEDERG_EMAIL_LOGO_URL',
        'SEDERG_EMAIL_LOGO_INVERTED_URL',
    ];

    private array $originalEnvironment = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::ENV_KEYS as $key) {
            $this->originalEnvironment[$key] = getenv($key);
            putenv($key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->originalEnvironment as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
        parent::tearDown();
    }

    public function testLogoSourceUsesPublicHttpsUrls(): void
    {
        $logo = $this->logoSource();
        $invertedLogo = $this->logoSource(true);

        self::assertStringStartsWith('https://', $logo);
        self::assertStringEndsWith('/assets/sederg-pay/logo-email.png', $logo);
        self::assertStringStartsWith('https://', $invertedLogo);
        self::assertStringEndsWith('/assets/sederg-pay/logo-email-inverted.png', $invertedLogo);
        self::assertStringNotContainsString('data:', $logo . $invertedLogo);
    }

    public function testLogoSourceDerivesUrlFromApplicationUrl(): void
    {
        putenv('SEDERG_APP_URL=https://app.example.invalid');

        self::assertSame(
            'https://app.example.invalid/assets/sederg-pay/logo-email.png',
            $this->logoSource()
        );
    }

    public function testLogoSourceAcceptsOnlySafeOverrides(): void
    {
        putenv('SEDERG_EMAIL_LOGO_URL=https://cdn.example.com/brand/logo.png');
        self::assertSame('https://cdn.example.com/brand/logo.png', $this->logoSource());

        putenv('SEDERG_EMAIL_LOGO_URL=data:image/png;base64,AAAA');
        $logo = $this->logoSource();
        self::assertStringStartsWith('https://', $logo);
        self::assertStringNotContainsString('data:image', $logo);
    }

    public function testMailTemplatesUseOnlyPublicInvertedLogoUrls(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 2) . '/src/Infrastructure/Identity/VerificationMailer.php'
        );

        self::assertStringNotContainsString('data:image', $source);
        self::assertStringNotContainsString('cid:', $source);
        self::assertStringNotContainsString('$logoSrc = $this->logoSource();', $source);
    }

    private function logoSource(bool $inverted = false): string
    {
        $reflection = new ReflectionClass(VerificationMailer::class);
        $mailer = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('logoSource');

        return (string) $method->invoke($mailer, $inverted);
    }
}
