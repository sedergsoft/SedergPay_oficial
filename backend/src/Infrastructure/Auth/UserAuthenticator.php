<?php

declare(strict_types=1);

namespace app\Infrastructure\Auth;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Yii;
use yii\base\InvalidConfigException;
use yii\db\Connection;
use yii\web\ForbiddenHttpException;

final class UserAuthenticator
{
    public function __construct(private readonly Connection $db)
    {
    }

    public function userId(): int
    {
        $authMode = getenv('SEDERG_AUTH_MODE');
        if ($authMode === 'development') {
            if (getenv('SEDERG_PUBLIC_DEPLOYMENT') === '1') {
                throw new ForbiddenHttpException('Development authentication is not allowed in public deployments');
            }
            $allowHeaderAuth = getenv('SEDERG_ALLOW_DEV_HEADER_AUTH');
            if ($allowHeaderAuth !== '1') {
                throw new ForbiddenHttpException('Development header authentication is disabled');
            }
            $publicId = trim((string) Yii::$app->request->headers->get('X-User-Public-Id', ''));
            if ($publicId === '') {
                throw new ForbiddenHttpException('Development identity is required');
            }
            $id = $this->findByPublicId($publicId);
            if ($id === null) {
                throw new ForbiddenHttpException('Authenticated user was not found');
            }
            return $id;
        }

        if ($authMode === 'hybrid') {
            $localSession = $this->localSessionPublicId();
            if ($localSession !== null) {
                $id = $this->findByPublicId($localSession['public_id'], $localSession['av'], $localSession['sid'] ?? null);
                if ($id === null) {
                    throw new ForbiddenHttpException('Authenticated local user was not found');
                }
                $this->enforceLocalSessionCsrfProtection();
                return $id;
            }
        }

        // Fail closed: outside development, only production/hybrid OIDC cookie/bearer auth is accepted.
        if (!in_array($authMode, ['production', 'hybrid'], true)) {
            throw new ForbiddenHttpException('Unsupported authentication mode');
        }

        $claims = $this->verifyBearerToken();
        $id = $this->db->createCommand(
            'SELECT id FROM {{%users}}
             WHERE oidc_subject = :subject AND status = :status
               AND email_verified_at IS NOT NULL AND deleted_at IS NULL LIMIT 1',
            [':subject' => $claims['sub'], ':status' => 'active']
        )->queryScalar();
        if ($id === false) {
            throw new ForbiddenHttpException('OIDC subject is not provisioned');
        }
        return (int) $id;
    }

    public function role(): string
    {
        $userId = $this->userId();
        $role = $this->db->createCommand(
            'SELECT role FROM {{%users}} WHERE id = :id AND deleted_at IS NULL LIMIT 1',
            [':id' => $userId]
        )->queryScalar();

        return is_string($role) ? $role : 'customer';
    }

    public function requireRole(string $requiredRole): void
    {
        $this->requireAnyRole([$requiredRole]);
    }

    /**
     * @param list<string> $roles
     */
    public function requireAnyRole(array $roles, string $denyMessage = 'Access denied for this role'): string
    {
        $userId = $this->userId();
        $user = $this->db->createCommand(
            'SELECT role, two_factor_enabled, two_factor_confirmed_at
             FROM {{%users}} WHERE id = :id AND deleted_at IS NULL LIMIT 1',
            [':id' => $userId]
        )->queryOne();
        $role = is_array($user) && is_string($user['role'] ?? null) ? $user['role'] : 'customer';
        if (!in_array($role, $roles, true)) {
            throw new ForbiddenHttpException($denyMessage);
        }
        $this->enforcePrivilegedMfa($role, $user);
        return $role;
    }

    /** @param array<string,mixed>|false $user */
    private function enforcePrivilegedMfa(string $role, array|false $user): void
    {
        if (getenv('SEDERG_REQUIRE_ADMIN_MFA') !== '1') {
            return;
        }
        if (!in_array($role, ['admin', 'remittance_manager'], true)) {
            return;
        }
        $enabled = is_array($user)
            && !empty($user['two_factor_enabled'])
            && ($user['two_factor_confirmed_at'] ?? null) !== null;
        if (!$enabled) {
            throw new ForbiddenHttpException('Two-factor authentication is required for privileged accounts');
        }
    }

    /** @return array{public_id:string,av:int,sid:?string}|null */
    private function localSessionPublicId(): ?array
    {
        $encoded = trim((string) Yii::$app->request->cookies->getValue('sederg_local_session'));
        if ($encoded === '') {
            return null;
        }
        $raw = base64_decode(strtr($encoded, '-_', '+/'));
        if (!is_string($raw) || !str_contains($raw, '.')) {
            return null;
        }
        $separator = strrpos($raw, '.');
        if ($separator === false) {
            return null;
        }
        $payload = substr($raw, 0, $separator);
        $signature = substr($raw, $separator + 1);
        $key = (string) (getenv('SEDERG_COOKIE_KEY') ?: 'local-development-only');
        $expected = hash_hmac('sha256', $payload, $key);
        if (!hash_equals($expected, $signature)) {
            return null;
        }
        $data = json_decode($payload, true);
        if (!is_array($data) || !is_string($data['public_id'] ?? null)) {
            return null;
        }
        $iat = is_int($data['iat'] ?? null) ? $data['iat'] : 0;
        if ($iat < time() - 7 * 24 * 3600) {
            return null;
        }
        $av = is_int($data['av'] ?? null) ? $data['av'] : 1;
        $sid = is_string($data['sid'] ?? null) && preg_match('/^[a-f0-9]{64}$/', $data['sid']) ? $data['sid'] : null;
        return ['public_id' => $data['public_id'], 'av' => $av, 'sid' => $sid];
    }

    public function enforceLocalSessionCsrfProtection(): void
    {
        $method = strtoupper((string) Yii::$app->request->method);
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return;
        }
        $origin = trim((string) Yii::$app->request->headers->get('Origin', ''));
        $referer = trim((string) Yii::$app->request->headers->get('Referer', ''));
        $candidate = $origin !== '' ? $origin : $referer;
        $allowedOrigins = array_values(array_filter(array_map('trim', explode(',', (string) getenv('SEDERG_CORS_ORIGINS')))));

        $ok = false;
        foreach ($allowedOrigins as $allowed) {
            if ($allowed !== '*' && ($candidate === $allowed || str_starts_with($candidate, rtrim($allowed, '/') . '/'))) {
                $ok = true;
                break;
            }
        }
        if (!$ok) {
            throw new ForbiddenHttpException('Cookie-authenticated request origin is not allowed');
        }
        $csrfCookie = Yii::$app->request->cookies->getValue('sederg_csrf');
        $csrfHeader = trim((string) Yii::$app->request->headers->get('X-CSRF-Token', ''));
        if (!is_string($csrfCookie) || !preg_match('/^[a-f0-9]{64}$/', $csrfCookie) || $csrfHeader === '' || !hash_equals($csrfCookie, $csrfHeader)) {
            throw new ForbiddenHttpException('CSRF token is required for cookie-authenticated requests');
        }
    }

    private function findByPublicId(string $publicId, ?int $expectedAuthVersion = null, ?string $sid = null): ?int
    {
        $row = $this->db->createCommand(
            'SELECT id, COALESCE(auth_version, 1) AS auth_version FROM {{%users}}
             WHERE public_id = :public_id AND status = :status
               AND email_verified_at IS NOT NULL AND deleted_at IS NULL LIMIT 1',
            [':public_id' => $publicId, ':status' => 'active']
        )->queryOne();
        if ($row === false) {
            return null;
        }
        if ($expectedAuthVersion !== null && (int) ($row['auth_version'] ?? 1) !== $expectedAuthVersion) {
            return null;
        }
        $userId = (int) $row['id'];
        if ($sid !== null) {
            $this->assertLocalSessionActive($userId, $sid);
        }
        return $userId;
    }

    private function assertLocalSessionActive(int $userId, string $sid): void
    {
        try {
            $session = $this->db->createCommand(
                'SELECT id, revoked_at, expires_at FROM {{%user_sessions}}
                 WHERE user_id = :uid AND session_hash = :hash LIMIT 1',
                [':uid' => $userId, ':hash' => hash('sha256', $sid)]
            )->queryOne();
        } catch (\Throwable $e) {
            return; // backward compat during rollout
        }
        if ($session === false || $session['revoked_at'] !== null) {
            throw new ForbiddenHttpException('Session has been revoked');
        }
        $expiresAt = strtotime((string) $session['expires_at']);
        if ($expiresAt !== false && $expiresAt < time()) {
            throw new ForbiddenHttpException('Session has expired');
        }
        $this->db->createCommand()->update('{{%user_sessions}}', ['last_seen_at' => gmdate('Y-m-d H:i:s')], ['id' => $session['id']])->execute();
    }

    /**
     * @return array{sub: string, iss: string, aud: string|list<string>, exp: int}
     */
    private function verifyBearerToken(): array
    {
        $header = trim((string) Yii::$app->request->headers->get('Authorization', ''));
        $token = '';
        $fromCookie = false;
        if (preg_match('/^Bearer\s+([A-Za-z0-9._-]+)$/', $header, $matches)) {
            $token = $matches[1];
        } else {
            $cookieToken = Yii::$app->request->cookies->getValue('sederg_access_token');
            if (is_string($cookieToken) && preg_match('/^[A-Za-z0-9._-]+$/', $cookieToken)) {
                $token = $cookieToken;
                $fromCookie = true;
            }
        }
        if ($token === '') {
            throw new ForbiddenHttpException('A valid OIDC bearer token is required');
        }
        if ($fromCookie) {
            $this->enforceCookieAuthCsrfProtection();
        }
        return $this->verifyToken($token);
    }

    /**
     * @return array{sub: string, iss: string, aud: string|list<string>, exp: int, iat: int}
     */
    public function verifyToken(string $token): array
    {
        $issuer = trim((string) getenv('SEDERG_OIDC_ISSUER'));
        $audience = trim((string) getenv('SEDERG_OIDC_AUDIENCE'));
        $publicKey = trim((string) getenv('SEDERG_OIDC_PUBLIC_KEY'));
        $jwksUri = trim((string) getenv('SEDERG_OIDC_JWKS_URI'));
        if ($issuer === '' || $audience === '' || ($publicKey === '' && $jwksUri === '')) {
            throw new InvalidConfigException('OIDC issuer, audience and a public key or JWKS URI are required outside development mode');
        }

        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new ForbiddenHttpException('OIDC token encoding is invalid');
        }
        $header = $this->decodeJson($parts[0]);
        $algorithm = $header['alg'] ?? null;
        if (!in_array($algorithm, ['RS256', 'ES384'], true)) {
            throw new ForbiddenHttpException('OIDC signing algorithm is not allowed');
        }

        try {
            // Small tolerance for clock skew between this server and the IdP.
            JWT::$leeway = 60;
            if ($jwksUri !== '') {
                $keySet = $this->resolveJwksKeySet($jwksUri, $algorithm, false);
                $kid = $header['kid'] ?? null;
                if (!is_string($kid) || $kid === '') {
                    throw new ForbiddenHttpException('OIDC token key identifier is missing');
                }
                if (!isset($keySet[$kid])) {
                    // Refresh only for an unknown key id. Never amplify invalid
                    // signatures into an outbound JWKS fetch on every request.
                    $keySet = $this->resolveJwksKeySet($jwksUri, $algorithm, true);
                }
                if (!isset($keySet[$kid])) {
                    throw new ForbiddenHttpException('OIDC signing key not found');
                }
                $decoded = JWT::decode($token, $keySet);
            } else {
                $decoded = JWT::decode($token, new Key($publicKey, $algorithm));
            }
        } catch (ForbiddenHttpException $exception) {
            // Preserve specific diagnostics (missing kid, unknown key, JWKS fetch/parse).
            throw $exception;
        } catch (\Throwable $exception) {
            Yii::warning([
                'event' => 'oidc_token_validation_failed',
                'exception' => get_class($exception),
                'detail' => $exception->getMessage(),
            ], __METHOD__);
            throw new ForbiddenHttpException('OIDC token signature or time validation failed', 0, $exception);
        }

        $claims = (array) $decoded;
        if (!isset($claims['sub'], $claims['iss'], $claims['aud'], $claims['exp'], $claims['iat'])
            || !is_string($claims['sub']) || $claims['sub'] === ''
            || !is_string($claims['iss'])
            || !is_int($claims['exp'])
            || !is_int($claims['iat'])) {
            throw new ForbiddenHttpException('OIDC token claims are invalid');
        }
        if (!hash_equals($issuer, $claims['iss']) || !$this->audienceMatches($claims['aud'])) {
            throw new ForbiddenHttpException('OIDC token validation failed');
        }
        if (is_array($claims['aud']) && count($claims['aud']) > 1
            && (!is_string($claims['azp'] ?? null) || !hash_equals($audience, $claims['azp']))) {
            throw new ForbiddenHttpException('OIDC authorized-party claim is invalid');
        }
        if (isset($claims['azp']) && (!is_string($claims['azp']) || !hash_equals($audience, $claims['azp']))) {
            throw new ForbiddenHttpException('OIDC authorized-party claim is invalid');
        }

        return $claims;
    }

    /** @return array<string, Key> */
    private function resolveJwksKeySet(string $jwksUri, string $algorithm, bool $forceRefresh): array
    {
        $cacheKey = 'oidc:jwks:' . hash('sha256', $jwksUri);
        $jwks = null;
        if ($forceRefresh && Yii::$app->has('cache')) {
            $refreshGuardKey = $cacheKey . ':refresh-guard';
            if (!Yii::$app->cache->add($refreshGuardKey, time(), 10)) {
                $cached = Yii::$app->cache->get($cacheKey);
                if (is_array($cached)) {
                    return $this->parseJwksKeySet($cached, $algorithm);
                }
                throw new ForbiddenHttpException('OIDC signing key refresh is rate limited');
            }
        }
        if (!$forceRefresh && Yii::$app->has('cache')) {
            $cached = Yii::$app->cache->get($cacheKey);
            if (is_array($cached)) {
                $jwks = $cached;
            }
        }
        if ($jwks === null) {
            $jwks = $this->fetchJwks($jwksUri);
            if (Yii::$app->has('cache')) {
                Yii::$app->cache->set($cacheKey, $jwks, 300);
            }
        }

        return $this->parseJwksKeySet($jwks, $algorithm);
    }

    /** @return array<string, Key> */
    private function parseJwksKeySet(array $jwks, string $algorithm): array
    {
        $expectedKeyType = $algorithm === 'ES384' ? 'EC' : 'RSA';
        $keys = array_values(array_filter(
            $jwks['keys'] ?? [],
            static function (mixed $key) use ($algorithm, $expectedKeyType): bool {
                if (!is_array($key) || ($key['kty'] ?? null) !== $expectedKeyType) {
                    return false;
                }
                if (isset($key['alg']) && $key['alg'] !== $algorithm) {
                    return false;
                }
                if (isset($key['use']) && $key['use'] !== 'sig') {
                    return false;
                }
                if (isset($key['key_ops']) && (!is_array($key['key_ops']) || !in_array('verify', $key['key_ops'], true))) {
                    return false;
                }
                return true;
            }
        ));
        if ($keys === []) {
            throw new ForbiddenHttpException('OIDC JWKS has no key for the allowed signing algorithm');
        }
        try {
            return JWK::parseKeySet(['keys' => $keys], $algorithm);
        } catch (\Throwable $exception) {
            throw new ForbiddenHttpException('OIDC JWKS key set is invalid', 0, $exception);
        }
    }

    /**
     * @return array<string,mixed>
     */
    private function fetchJwks(string $jwksUri): array
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 5,
                'ignore_errors' => true,
                'header' => "Accept: application/json\r\n",
            ],
            'https' => [
                'method' => 'GET',
                'timeout' => 5,
                'ignore_errors' => true,
            ],
        ]);
        $body = @file_get_contents($jwksUri, false, $context);
        if (!is_string($body) || $body === '') {
            throw new ForbiddenHttpException('Unable to fetch OIDC JWKS');
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new ForbiddenHttpException('OIDC JWKS is invalid');
        }
        return $decoded;
    }

    private function enforceCookieAuthCsrfProtection(): void
    {
        $method = strtoupper((string) Yii::$app->request->method);
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return;
        }
        $origin = trim((string) Yii::$app->request->headers->get('Origin', ''));
        $referer = trim((string) Yii::$app->request->headers->get('Referer', ''));
        $candidate = $origin !== '' ? $origin : $referer;
        if ($candidate === '') {
            throw new ForbiddenHttpException('Origin header is required for cookie-authenticated requests');
        }
        $allowedOrigins = array_values(array_filter(array_map('trim', explode(',', (string) getenv('SEDERG_CORS_ORIGINS')))));
        $allowedOrigins = array_values(array_filter($allowedOrigins, static fn (string $o): bool => $o !== '*'));
        $ok = false;
        foreach ($allowedOrigins as $allowed) {
            if ($candidate === $allowed || str_starts_with($candidate, rtrim($allowed, '/') . '/')) {
                $ok = true;
                break;
            }
        }
        if (!$ok) {
            throw new ForbiddenHttpException('Cookie-authenticated request origin is not allowed');
        }

        $csrfCookie = Yii::$app->request->cookies->getValue('sederg_csrf');
        $csrfHeader = trim((string) Yii::$app->request->headers->get('X-CSRF-Token', ''));
        if (!is_string($csrfCookie) || !preg_match('/^[a-f0-9]{64}$/', $csrfCookie) || $csrfHeader === '' || !hash_equals($csrfCookie, $csrfHeader)) {
            throw new ForbiddenHttpException('CSRF token is required for cookie-authenticated requests');
        }
    }

    private function audienceMatches(mixed $audience): bool
    {
        $expected = trim((string) getenv('SEDERG_OIDC_AUDIENCE'));
        return is_string($audience)
            ? hash_equals($expected, $audience)
            : is_array($audience) && in_array($expected, $audience, true);
    }

    private function decodeJson(string $value): array
    {
        $decoded = json_decode($this->base64UrlDecode($value), true);
        if (!is_array($decoded)) {
            throw new ForbiddenHttpException('OIDC token encoding is invalid');
        }
        return $decoded;
    }

    private function base64UrlDecode(string $value): string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);
        if ($decoded === false) {
            throw new ForbiddenHttpException('OIDC token encoding is invalid');
        }
        return $decoded;
    }
}
