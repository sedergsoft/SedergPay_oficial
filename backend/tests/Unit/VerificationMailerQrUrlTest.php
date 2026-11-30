<?php

declare(strict_types=1);

namespace tests\Unit;

use app\Infrastructure\Identity\VerificationMailer;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class VerificationMailerQrUrlTest extends TestCase
{
    private const ENV_KEYS = [
        'SEDERG_PUBLIC_API_URL',
        'SEDERG_QR_SIGNING_KEY',
        'SEDERG_COOKIE_KEY',
        'API_DOMAIN',
    ];

    private const SIGNING_KEY = '0123456789abcdef0123456789abcdef';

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

    public function testBuildsSignedHttpsQrUrl(): void
    {
        putenv('SEDERG_PUBLIC_API_URL=https://api.example.invalid');
        putenv('SEDERG_QR_SIGNING_KEY=' . self::SIGNING_KEY);
        $payload = 'TRANSFERMOVIL_ETECSA,TRANSFERENCIA,9205959877771234,150,CUP,55820206';

        $url = $this->qrImageUrl($payload);

        self::assertStringStartsWith('https://api.example.invalid/api/v1/qr?d=', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertArrayHasKey('d', $query);
        self::assertArrayHasKey('s', $query);

        $base64 = strtr($query['d'], '-_', '+/');
        $base64 .= str_repeat('=', (4 - strlen($base64) % 4) % 4);
        self::assertSame($payload, base64_decode($base64, true));
        self::assertSame(hash_hmac('sha256', $payload, self::SIGNING_KEY), $query['s']);
    }

    public function testFallsBackToApiDomainWhenNoExplicitPublicUrl(): void
    {
        putenv('API_DOMAIN=api.example.invalid');
        putenv('SEDERG_QR_SIGNING_KEY=' . self::SIGNING_KEY);

        self::assertStringStartsWith(
            'https://api.example.invalid/api/v1/qr?d=',
            $this->qrImageUrl('payload')
        );
    }

    public function testReturnsNullWithoutPublicBaseUrl(): void
    {
        putenv('SEDERG_QR_SIGNING_KEY=' . self::SIGNING_KEY);

        self::assertNull($this->qrImageUrl('payload'));
    }

    public function testReturnsNullWithoutSigningKey(): void
    {
        putenv('SEDERG_PUBLIC_API_URL=https://api.example.invalid');

        self::assertNull($this->qrImageUrl('payload'));
    }

    private function qrImageUrl(string $payload): ?string
    {
        $reflection = new ReflectionClass(VerificationMailer::class);
        $mailer = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('qrImageUrl');

        return $method->invoke($mailer, $payload);
    }
}
