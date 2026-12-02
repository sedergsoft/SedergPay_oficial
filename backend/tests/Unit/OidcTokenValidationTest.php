<?php

declare(strict_types=1);

namespace tests\Unit;

require_once dirname(__DIR__, 2) . '/vendor/yiisoft/yii2/Yii.php';

use app\Infrastructure\Auth\UserAuthenticator;
use PHPUnit\Framework\TestCase;
use yii\db\Connection;
use yii\web\ForbiddenHttpException;

final class OidcTokenValidationTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $originalEnvironment = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['SEDERG_OIDC_ISSUER', 'SEDERG_OIDC_AUDIENCE', 'SEDERG_OIDC_PUBLIC_KEY', 'SEDERG_OIDC_JWKS_URI'] as $name) {
            $this->originalEnvironment[$name] = getenv($name);
        }
        putenv('SEDERG_OIDC_ISSUER=https://tenant.example/oidc');
        putenv('SEDERG_OIDC_AUDIENCE=sederg-web-client');
        putenv('SEDERG_OIDC_PUBLIC_KEY=' . self::TEST_ES384_PUBLIC_KEY);
        putenv('SEDERG_OIDC_JWKS_URI=');
    }

    protected function tearDown(): void
    {
        foreach ($this->originalEnvironment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        parent::tearDown();
    }

    public function testAcceptsValidLogtoEs384IdToken(): void
    {
        $claims = $this->authenticator()->verifyToken(self::VALID_ES384_TOKEN);

        self::assertSame('logto-user-123', $claims['sub']);
        self::assertSame('expected-nonce', $claims['nonce']);
        self::assertTrue($claims['email_verified']);
    }

    public function testRejectsTamperedEs384Signature(): void
    {
        $parts = explode('.', self::VALID_ES384_TOKEN);
        $parts[2] = rtrim(strtr(base64_encode(random_bytes(96)), '+/', '-_'), '=');

        $this->expectException(ForbiddenHttpException::class);
        $this->authenticator()->verifyToken(implode('.', $parts));
    }

    private function authenticator(): UserAuthenticator
    {
        return new UserAuthenticator(new Connection(['dsn' => 'pgsql:host=127.0.0.1;dbname=unused']));
    }

    private const TEST_ES384_PUBLIC_KEY = <<<'PEM'
-----BEGIN PUBLIC KEY-----
MHYwEAYHKoZIzj0CAQYFK4EEACIDYgAE3Wzzd1whf39amz1ysiHTaX1lvehS5woq
xveMB8QoLOvlbf72Dp60dSrLdm7G00LqDgJJkt0pC+kdwA2yh+q8BMIDefVlGjET
xQ/axID6kQvXSgoqIIUVxQeEJW/dyCRV
-----END PUBLIC KEY-----
PEM;

    private const VALID_ES384_TOKEN = 'eyJhbGciOiJFUzM4NCIsImtpZCI6InRlc3Qta2V5IiwidHlwIjoiSldUIn0.eyJzdWIiOiJsb2d0by11c2VyLTEyMyIsImlzcyI6Imh0dHBzOlwvXC90ZW5hbnQuZXhhbXBsZVwvb2lkYyIsImF1ZCI6InNlZGVyZy13ZWItY2xpZW50IiwiaWF0IjoxNzk2MjQxOTk4LCJleHAiOjQxMDI0NDQ4MDAsImVtYWlsIjoicGVyc29uQGV4YW1wbGUudGVzdCIsImVtYWlsX3ZlcmlmaWVkIjp0cnVlLCJub25jZSI6ImV4cGVjdGVkLW5vbmNlIn0.MGQCMH7rs54g55Uog5bJcAaxdRUCHcQigrie0knwsAoehwtrUS4HstVZzHPwpHJPaaDtogIwJ7R6GBu3v349yRZqVype8Ygxq_Q3AOuZKnRhrkxlz_84pkczsVzMjU-LvRaz05RF';
}
