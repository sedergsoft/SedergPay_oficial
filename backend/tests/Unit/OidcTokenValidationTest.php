<?php

declare(strict_types=1);

namespace tests\Unit;

require_once dirname(__DIR__, 2) . '/vendor/yiisoft/yii2/Yii.php';

use app\Infrastructure\Auth\UserAuthenticator;
use Firebase\JWT\JWT;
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

    public function testContinuesToAcceptValidRs256Tokens(): void
    {
        putenv('SEDERG_OIDC_PUBLIC_KEY=' . self::TEST_RS256_PUBLIC_KEY);
        $claims = $this->authenticator()->verifyToken(self::VALID_RS256_TOKEN);
        self::assertSame('legacy-rsa-user', $claims['sub']);
    }

    public function testVerifiesEs384JwksKeyByKeyId(): void
    {
        $publicKey = openssl_pkey_get_public(self::TEST_ES384_PUBLIC_KEY);
        self::assertNotFalse($publicKey);
        $details = openssl_pkey_get_details($publicKey);
        self::assertIsArray($details['ec'] ?? null);
        $jwks = ['keys' => [[
            'kty' => 'EC',
            'crv' => 'P-384',
            'alg' => 'ES384',
            'use' => 'sig',
            'kid' => 'test-key',
            'x' => $this->base64UrlEncode($details['ec']['x']),
            'y' => $this->base64UrlEncode($details['ec']['y']),
        ]]];
        $resolver = new \ReflectionMethod(UserAuthenticator::class, 'parseJwksKeySet');
        $keySet = $resolver->invoke($this->authenticator(), $jwks, 'ES384');

        $claims = (array) JWT::decode(self::VALID_ES384_TOKEN, $keySet);
        self::assertSame('logto-user-123', $claims['sub']);
    }

    public function testRejectsNonAsymmetricJwksKeyForOidcSignature(): void
    {
        $resolver = new \ReflectionMethod(UserAuthenticator::class, 'parseJwksKeySet');
        $this->expectException(ForbiddenHttpException::class);
        $resolver->invoke($this->authenticator(), ['keys' => [[
            'kty' => 'oct',
            'alg' => 'HS256',
            'kid' => 'shared-secret-key',
            'k' => $this->base64UrlEncode(random_bytes(32)),
        ]]], 'ES384');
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

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private const TEST_RS256_PUBLIC_KEY = <<<'PEM'
-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEApEjWG1OfDWFrhBdR6/hA
I6kikSoFUOUXeL2l+VhiIqNvkA8uTfgxSusAovhZRec92hL74wYKxMrv3Tev58kq
+B8RZK7F3FiJNz2PbRUEOu6Lw12tM63NMWgIis97rHwqXv2/6VhWVIpDWCCWdrt3
4/7ahOM9Zla3JQmawqiiw0YiPmr6jWiK5dMAmvaeIAbbHmFGUumD1QEq1CyJKlqt
LNAGYd+ZT4N5n+/z+iB1JyEkr0+yPeDNnn1/heCI+DI58MtAHlW62cGSFIVKtpX1
DK5WChqI4KcUAmEvuWWApTQ1+UsbfRZ9+7xLlXeudqw1qi4eTeWbD3Ly9+H0OZSm
KwIDAQAB
-----END PUBLIC KEY-----
PEM;

    private const VALID_RS256_TOKEN = 'eyJhbGciOiJSUzI1NiIsImtpZCI6InJzYS10ZXN0LWtleSIsInR5cCI6IkpXVCJ9.eyJzdWIiOiJsZWdhY3ktcnNhLXVzZXIiLCJpc3MiOiJodHRwczpcL1wvdGVuYW50LmV4YW1wbGVcL29pZGMiLCJhdWQiOiJzZWRlcmctd2ViLWNsaWVudCIsImlhdCI6MTc5NjI0MjYxMiwiZXhwIjo0MTAyNDQ0ODAwfQ.blWx0jPR_0PGfDD-n90c-Vr4OumByzBVgLlfy3eZT2ZQsU4N5qUG08DA7STPZrK4qPBmIbdVLlf8gg-guZXMRQM9MItUXCAhGlOfZXCmz9wOQAfOWmRI6K-XSr-IkmJ6CcRXUEqzKEaSd-p522Wx-0uYTF1NKW9DjneocqIaM-hjZC48TIXyqa-brXAMbL8KXO3RWpLvxOUH9CEVUsqM-o9XNOqbHwEXDLHVpVqoqWRp4M3Ws3rm7GMmdSn_5fNr2vNXA8sgF7M-sqizNVo07K1K2mN8XzeCOH4I_dEMCCkVL4zENU0pm9kxzG4Z7fXdOiKhF9XPsQhC1xBryTQkWg';

    private const TEST_ES384_PUBLIC_KEY = <<<'PEM'
-----BEGIN PUBLIC KEY-----
MHYwEAYHKoZIzj0CAQYFK4EEACIDYgAE3Wzzd1whf39amz1ysiHTaX1lvehS5woq
xveMB8QoLOvlbf72Dp60dSrLdm7G00LqDgJJkt0pC+kdwA2yh+q8BMIDefVlGjET
xQ/axID6kQvXSgoqIIUVxQeEJW/dyCRV
-----END PUBLIC KEY-----
PEM;

    private const VALID_ES384_TOKEN = 'eyJhbGciOiJFUzM4NCIsImtpZCI6InRlc3Qta2V5IiwidHlwIjoiSldUIn0.eyJzdWIiOiJsb2d0by11c2VyLTEyMyIsImlzcyI6Imh0dHBzOlwvXC90ZW5hbnQuZXhhbXBsZVwvb2lkYyIsImF1ZCI6InNlZGVyZy13ZWItY2xpZW50IiwiaWF0IjoxNzk2MjQyNDA1LCJleHAiOjQxMDI0NDQ4MDAsImVtYWlsIjoicGVyc29uQGV4YW1wbGUudGVzdCIsImVtYWlsX3ZlcmlmaWVkIjp0cnVlLCJub25jZSI6ImV4cGVjdGVkLW5vbmNlIn0.xSaWXEy9t5HTrT-aiNhgenQrOxh_yz4N7YG3sc9kgiBJvTh8frVAMVchsEIDLHHf82uw-O55HtXrWMl2cn1vFF-1fhUeUZrVtBRZ20Cy5nK_zxoKtxlvelK4c3TZrYjL';
}
