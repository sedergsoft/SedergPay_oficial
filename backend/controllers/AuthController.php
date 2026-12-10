<?php

declare(strict_types=1);

namespace app\controllers;

use app\Infrastructure\Auth\UserAuthenticator;
use app\Infrastructure\Configuration\PlatformSettings;
use app\Infrastructure\Identity\VerificationMailer;
use app\Infrastructure\Security\TotpService;
use Yii;
use yii\filters\ContentNegotiator;
use yii\web\BadRequestHttpException;
use yii\web\Controller;
use yii\web\ForbiddenHttpException;
use yii\web\Response;
use yii\web\ServerErrorHttpException;
use yii\web\TooManyRequestsHttpException;
use yii\web\UnprocessableEntityHttpException;

final class AuthController extends Controller
{
    public $enableCsrfValidation = false;

    public function behaviors(): array
    {
        return ['contentNegotiator' => [
            'class' => ContentNegotiator::class,
            'formats' => ['application/json' => Response::FORMAT_JSON],
        ]];
    }

    private function throttle(string $action, int $limit, int $windowSeconds, ?int $userId = null): void
    {
        \app\Infrastructure\Security\RateLimiter::enforce($action, $limit, $windowSeconds, $userId);
    }

    public function actionLogin(): array
    {
        $this->throttle('login', 10, 300);
        $authMode = getenv('SEDERG_AUTH_MODE');
        if (!in_array($authMode, ['development', 'hybrid'], true)) {
            throw new ForbiddenHttpException('Use the configured OIDC provider to sign in');
        }

        $payload = Yii::$app->request->bodyParams;
        if (!is_array($payload) || !is_string($payload['email'] ?? null) || !is_string($payload['password'] ?? null)) {
            throw new UnprocessableEntityHttpException('Email and password are required');
        }

        $email = strtolower(trim($payload['email']));
        $user = Yii::$app->db->createCommand(
            'SELECT u.id, u.public_id, u.email, u.password_hash, u.role, u.status, u.email_verified_at,
                    u.preferred_language, u.two_factor_enabled, u.two_factor_confirmed_at, COALESCE(u.auth_version, 1) AS auth_version,
                    p.first_name, p.last_name
             FROM {{%users}} u
             LEFT JOIN {{%user_profiles}} p ON p.user_id = u.id
             WHERE u.email = :email AND u.deleted_at IS NULL
             LIMIT 1',
            [':email' => $email]
        )->queryOne();

        $valid = $user !== false && Yii::$app->security->validatePassword($payload['password'], $user['password_hash']);
        if (!$valid) {
            throw new ForbiddenHttpException('Invalid email or password');
        }
        if ($user['status'] !== 'active' || $user['email_verified_at'] === null) {
            // Evitar oráculo en entornos expuestos; en desarrollo local se conserva
            // la señal para guiar el reenvío de verificación sin romper la UX.
            if (getenv('SEDERG_EXPOSE_AUTH_STATE') === '1') {
                Yii::$app->response->statusCode = 403;
                return [
                    'email_verification_required' => true,
                    'message' => 'Verify your email before signing in',
                ];
            }
            throw new ForbiddenHttpException('Invalid email or password');
        }

        $twoFactorEnabled = !empty($user['two_factor_enabled']) && $user['two_factor_confirmed_at'] !== null;
        if ($twoFactorEnabled) {
            $challenge = bin2hex(random_bytes(32));
            Yii::$app->db->createCommand()->insert('{{%user_auth_challenges}}', [
                'user_id' => $user['id'],
                'challenge_hash' => hash('sha256', $challenge),
                'type' => '2fa_login',
                'expires_at' => (new \DateTimeImmutable('+10 minutes'))->format('Y-m-d H:i:s'),
            ])->execute();
            return [
                'requires_2fa' => true,
                'challenge' => $challenge,
                'public_id' => $user['public_id'],
            ];
        }

        $this->completeLogin((int) $user['id']);
        $this->setLocalSessionCookie((string) $user['public_id'], (int) ($user['auth_version'] ?? 1), (int) $user['id']);
        return $this->publicUser($user);
    }

    public function actionTwoFactorLoginVerify(): array
    {
        $this->throttle('2fa', 10, 300);
        $authMode = getenv('SEDERG_AUTH_MODE');
        if (!in_array($authMode, ['development', 'hybrid'], true)) {
            throw new ForbiddenHttpException('Use the configured OIDC provider to sign in');
        }
        $payload = Yii::$app->request->bodyParams;
        if (!is_array($payload)
            || !is_string($payload['challenge'] ?? null)
            || !is_string($payload['code'] ?? null)
            || !preg_match('/^[a-f0-9]{64}$/i', $payload['challenge'])) {
            throw new UnprocessableEntityHttpException('Challenge and code are required');
        }

        $row = Yii::$app->db->createCommand(
            "SELECT c.id, c.user_id, u.public_id, u.email, u.role, u.status, u.preferred_language, u.two_factor_secret, u.two_factor_recovery_codes,
                    u.email_verified_at, COALESCE(u.auth_version, 1) AS auth_version, p.first_name, p.last_name
             FROM {{%user_auth_challenges}} c
             INNER JOIN {{%users}} u ON u.id = c.user_id
             LEFT JOIN {{%user_profiles}} p ON p.user_id = u.id
             WHERE c.challenge_hash = :hash AND c.type = '2fa_login'
               AND c.consumed_at IS NULL AND c.expires_at > CURRENT_TIMESTAMP
               AND u.deleted_at IS NULL
             ORDER BY c.created_at DESC LIMIT 1",
            [':hash' => hash('sha256', strtolower($payload['challenge']))]
        )->queryOne();
        if ($row === false || $row['status'] !== 'active' || $row['email_verified_at'] === null) {
            throw new ForbiddenHttpException('2FA challenge is invalid or expired');
        }

        $code = (string) $payload['code'];
        $totp = new TotpService();
        $usedRecoveryCode = false;
        if (is_string($row['two_factor_secret']) && $row['two_factor_secret'] !== '' && $totp->verify($row['two_factor_secret'], $code)) {
            // TOTP verified
        } else {
            $recoveryCodes = $this->decodeRecoveryCodes($row['two_factor_recovery_codes'] ?? null);
            $remaining = $recoveryCodes !== [] ? $totp->consumeRecoveryCode($code, $recoveryCodes) : null;
            if ($remaining === null) {
                throw new ForbiddenHttpException('Invalid 2FA code');
            }
            $usedRecoveryCode = true;
        }

        $now = gmdate('Y-m-d H:i:s');
        $transaction = Yii::$app->db->beginTransaction();
        try {
            $consumeCount = Yii::$app->db->createCommand()->update(
                '{{%user_auth_challenges}}',
                ['consumed_at' => $now],
                ['id' => $row['id'], 'consumed_at' => null]
            )->execute();
            if ($consumeCount !== 1) {
                throw new ForbiddenHttpException('2FA challenge was already consumed');
            }
            $userUpdates = ['last_login_at' => $now];
            if ($usedRecoveryCode) {
                // Lock user row and re-consume against fresh state to prevent concurrent reuse.
                $fresh = Yii::$app->db->createCommand(
                    'SELECT two_factor_recovery_codes FROM {{%users}} WHERE id = :id FOR UPDATE',
                    [':id' => $row['user_id']]
                )->queryOne();
                $freshCodes = $this->decodeRecoveryCodes(is_array($fresh) ? ($fresh['two_factor_recovery_codes'] ?? null) : null);
                $freshRemaining = $totp->consumeRecoveryCode($code, $freshCodes);
                if ($freshRemaining === null) {
                    throw new ForbiddenHttpException('Invalid 2FA code');
                }
                $userUpdates['two_factor_recovery_codes'] = json_encode(array_values($freshRemaining), JSON_UNESCAPED_UNICODE);
            }
            Yii::$app->db->createCommand()->update('{{%users}}', $userUpdates, ['id' => $row['user_id']])->execute();
            $transaction->commit();
        } catch (\Throwable $e) {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            }
            throw $e;
        }

        $this->setLocalSessionCookie((string) $row['public_id'], (int) ($row['auth_version'] ?? 1), (int) $row['user_id']);
        return $this->publicUser($row);
    }

    public function actionVerifyEmail(): array
    {
        $this->throttle('verify-email', 20, 600);
        $payload = Yii::$app->request->bodyParams;
        if (!is_array($payload)
            || !is_string($payload['email'] ?? null)
            || !is_string($payload['token'] ?? null)
            || filter_var($payload['email'], FILTER_VALIDATE_EMAIL) === false
            || !preg_match('/^[a-f0-9]{64}$/i', $payload['token'])) {
            throw new UnprocessableEntityHttpException('Email and verification token are required');
        }

        $user = Yii::$app->db->createCommand(
            'SELECT id, public_id FROM {{%users}} WHERE email = :email AND deleted_at IS NULL LIMIT 1',
            [':email' => strtolower(trim($payload['email']))]
        )->queryOne();
        if ($user === false) {
            throw new ForbiddenHttpException('Invalid verification request');
        }

        $token = Yii::$app->db->createCommand(
            'SELECT id FROM {{%email_verification_tokens}}
             WHERE user_id = :user_id AND token_hash = :token_hash
               AND consumed_at IS NULL AND expires_at > CURRENT_TIMESTAMP
             ORDER BY created_at DESC LIMIT 1',
            [':user_id' => $user['id'], ':token_hash' => hash('sha256', strtolower($payload['token']))]
        )->queryOne();
        if ($token === false) {
            throw new ForbiddenHttpException('Verification token is invalid or expired');
        }

        $transaction = Yii::$app->db->beginTransaction();
        try {
            $now = gmdate('Y-m-d H:i:s');
            Yii::$app->db->createCommand()->update('{{%email_verification_tokens}}', ['consumed_at' => $now], ['id' => $token['id']])->execute();
            Yii::$app->db->createCommand()->update('{{%users}}', [
                'status' => 'active',
                'email_verified_at' => $now,
            ], ['id' => $user['id']])->execute();
            $transaction->commit();
        } catch (\Throwable $exception) {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            }
            throw $exception;
        }

        return ['public_id' => $user['public_id'], 'status' => 'active'];
    }

    public function actionResendVerification(): array
    {
        $this->throttle('resend-verification', 5, 600);
        $payload = Yii::$app->request->bodyParams;
        if (!is_array($payload)
            || !is_string($payload['email'] ?? null)
            || filter_var($payload['email'], FILTER_VALIDATE_EMAIL) === false) {
            throw new UnprocessableEntityHttpException('A valid email is required');
        }

        $user = Yii::$app->db->createCommand(
            'SELECT u.id, u.email, u.status, p.first_name
             FROM {{%users}} u
             LEFT JOIN {{%user_profiles}} p ON p.user_id = u.id
             WHERE u.email = :email AND u.deleted_at IS NULL LIMIT 1',
            [':email' => strtolower(trim($payload['email']))]
        )->queryOne();
        $result = ['verification_sent' => true];
        if ($user !== false && $user['status'] !== 'active') {
            $token = bin2hex(random_bytes(32));
            $ttlMinutes = (int) PlatformSettings::get(Yii::$app->db, 'security.verification_token_ttl_minutes');
            Yii::$app->db->createCommand()->insert('{{%email_verification_tokens}}', [
                'user_id' => $user['id'],
                'token_hash' => hash('sha256', $token),
                'expires_at' => (new \DateTimeImmutable('+' . $ttlMinutes . ' minutes'))->format('Y-m-d H:i:s'),
            ])->execute();
            try {
                $mailLogged = (new VerificationMailer())->send($user['email'], (string) $user['first_name'], $token, $ttlMinutes);
                if (getenv('SEDERG_AUTH_MODE') === 'development' && $mailLogged) {
                    $result['dev_verification_token'] = $token;
                    $result['dev_verification_url'] = rtrim((string) (getenv('SEDERG_APP_URL') ?: 'http://localhost:5173'), '/') . '/?verify_email=' . rawurlencode((string) $user['email']) . '&token=' . rawurlencode($token);
                }
            } catch (\Throwable $exception) {
                Yii::error('Resend verification mail failed: ' . $exception->getMessage(), __METHOD__);
                if (getenv('SEDERG_AUTH_MODE') === 'development') {
                    $result['dev_verification_token'] = $token;
                    $result['dev_verification_url'] = rtrim((string) (getenv('SEDERG_APP_URL') ?: 'http://localhost:5173'), '/') . '/?verify_email=' . rawurlencode((string) $user['email']) . '&token=' . rawurlencode($token);
                    $result['mail_warning'] = 'No se pudo enviar el correo; se generó un enlace de verificación de desarrollo.';
                }
            }
        }

        return $result;
    }

    public function actionForgotPassword(): array
    {
        $this->throttle('forgot-password', 5, 600);
        $payload = Yii::$app->request->bodyParams;
        $result = ['sent' => true];
        if (!is_array($payload) || !is_string($payload['email'] ?? null) || filter_var($payload['email'], FILTER_VALIDATE_EMAIL) === false) {
            return $result;
        }
        $user = Yii::$app->db->createCommand(
            'SELECT u.id, u.email, u.status, p.first_name
             FROM {{%users}} u LEFT JOIN {{%user_profiles}} p ON p.user_id = u.id
             WHERE u.email = :email AND u.deleted_at IS NULL LIMIT 1',
            [':email' => strtolower(trim($payload['email']))]
        )->queryOne();
        if ($user === false) {
            return $result;
        }
        $token = bin2hex(random_bytes(32));
        $ttlMinutes = (int) PlatformSettings::get(Yii::$app->db, 'security.verification_token_ttl_minutes');
        Yii::$app->db->createCommand()->insert('{{%password_reset_tokens}}', [
            'user_id' => $user['id'],
            'token_hash' => hash('sha256', $token),
            'expires_at' => (new \DateTimeImmutable('+' . $ttlMinutes . ' minutes'))->format('Y-m-d H:i:s'),
        ])->execute();
        try {
            $mailLogged = (new VerificationMailer())->sendPasswordReset($user['email'], (string) ($user['first_name'] ?: 'usuario'), $token, $ttlMinutes);
            if (getenv('SEDERG_AUTH_MODE') === 'development' && $mailLogged) {
                $result['dev_reset_token'] = $token;
                $result['dev_reset_url'] = rtrim((string) (getenv('SEDERG_APP_URL') ?: 'http://localhost:5173'), '/') . '/?reset_password=1&email=' . rawurlencode((string) $user['email']) . '&token=' . rawurlencode($token);
            }
        } catch (\Throwable $e) {
            Yii::error('Forgot password mail failed: ' . $e->getMessage(), __METHOD__);
            if (getenv('SEDERG_AUTH_MODE') === 'development') {
                $result['dev_reset_token'] = $token;
                $result['dev_reset_url'] = rtrim((string) (getenv('SEDERG_APP_URL') ?: 'http://localhost:5173'), '/') . '/?reset_password=1&email=' . rawurlencode((string) $user['email']) . '&token=' . rawurlencode($token);
                $result['mail_warning'] = 'No se pudo enviar el correo; se generó un enlace de restablecimiento de desarrollo.';
            }
        }
        return $result;
    }

    public function actionResetPassword(): array
    {
        $this->throttle('reset-password', 10, 600);
        $payload = Yii::$app->request->bodyParams;
        if (!is_array($payload)
            || !is_string($payload['email'] ?? null)
            || !is_string($payload['token'] ?? null)
            || !is_string($payload['password'] ?? null)
            || filter_var($payload['email'], FILTER_VALIDATE_EMAIL) === false
            || !preg_match('/^[a-f0-9]{64}$/i', $payload['token'])) {
            throw new UnprocessableEntityHttpException('Datos de restablecimiento inválidos');
        }
        if (strlen($payload['password']) < 12 || strlen($payload['password']) > 255) {
            throw new UnprocessableEntityHttpException('La contraseña debe tener entre 12 y 255 caracteres');
        }

        $email = strtolower(trim($payload['email']));
        $user = Yii::$app->db->createCommand(
            'SELECT id, public_id, status FROM {{%users}} WHERE email = :email AND deleted_at IS NULL LIMIT 1',
            [':email' => $email]
        )->queryOne();
        if ($user === false) {
            throw new ForbiddenHttpException('El enlace de restablecimiento no es válido o ha expirado');
        }

        $token = Yii::$app->db->createCommand(
            'SELECT id FROM {{%password_reset_tokens}}
             WHERE user_id = :user_id AND token_hash = :token_hash
               AND consumed_at IS NULL AND expires_at > CURRENT_TIMESTAMP
             ORDER BY created_at DESC LIMIT 1',
            [':user_id' => $user['id'], ':token_hash' => hash('sha256', strtolower($payload['token']))]
        )->queryOne();
        if ($token === false) {
            throw new ForbiddenHttpException('El enlace de restablecimiento no es válido o ha expirado');
        }

        $transaction = Yii::$app->db->beginTransaction();
        try {
            $now = gmdate('Y-m-d H:i:s');
            Yii::$app->db->createCommand()->update('{{%password_reset_tokens}}', ['consumed_at' => $now], ['id' => $token['id']])->execute();
            Yii::$app->db->createCommand()->update('{{%users}}', [
                'password_hash' => Yii::$app->security->generatePasswordHash($payload['password']),
                'auth_version' => new \yii\db\Expression('COALESCE(auth_version, 1) + 1'),
            ], ['id' => $user['id']])->execute();
            $transaction->commit();
        } catch (\Throwable $e) {
            if ($transaction->getIsActive()) {
                $transaction->rollBack();
            }
            throw $e;
        }

        return ['reset' => true];
    }

    public function actionSession(): array
    {
        $this->throttle('auth-session', 20, 300);
        if (!in_array(getenv('SEDERG_AUTH_MODE'), ['production', 'hybrid'], true)) {
            throw new ForbiddenHttpException('Session exchange is only available in production or hybrid mode');
        }

        $header = trim((string) Yii::$app->request->headers->get('Authorization', ''));
        if (!preg_match('/^Bearer\s+([A-Za-z0-9._-]+)$/', $header, $matches)) {
            throw new UnprocessableEntityHttpException('A valid OIDC bearer token is required');
        }
        $token = $matches[1];

        $auth = new UserAuthenticator(Yii::$app->db);
        $userId = $auth->userId();

        $this->setSessionCookie($token);

        $user = Yii::$app->db->createCommand(
            'SELECT u.id, u.public_id, u.email, u.role, u.status, u.preferred_language, u.two_factor_enabled, u.two_factor_confirmed_at,
                    p.first_name, p.last_name
             FROM {{%users}} u
             LEFT JOIN {{%user_profiles}} p ON p.user_id = u.id
             WHERE u.id = :id AND u.status = :status
               AND u.email_verified_at IS NOT NULL AND u.deleted_at IS NULL
             LIMIT 1',
            [':id' => $userId, ':status' => 'active']
        )->queryOne();
        if ($user === false) {
            throw new ForbiddenHttpException('Authenticated user was not found');
        }

        return ['session' => 'created'] + $this->publicUser($user);
    }

    public function actionLogout(): array
    {
        $authMode = (string) getenv('SEDERG_AUTH_MODE');
        if (in_array($authMode, ['development', 'hybrid', 'production'], true)) {
            (new UserAuthenticator(Yii::$app->db))->enforceLocalSessionCsrfProtection();
        }
        $localSession = $this->localSessionPublicId();
        if ($localSession !== null && $localSession['sid'] !== null) {
            try {
                Yii::$app->db->createCommand()->update('{{%user_sessions}}', [
                    'revoked_at' => gmdate('Y-m-d H:i:s'),
                ], ['session_hash' => hash('sha256', $localSession['sid']), 'revoked_at' => null])->execute();
            } catch (\Throwable $e) {
                Yii::warning('Could not revoke user session: ' . $e->getMessage(), __METHOD__);
            }
        }
        $this->clearSessionCookie();
        $secure = $this->isSecureRequest() || (string) getenv('SEDERG_PUBLIC_DEPLOYMENT') === '1';
        $sameSite = $this->crossSiteCookieSameSite();
        $expire = time() - 3600;
        Yii::$app->response->cookies->add(new \yii\web\Cookie([
            'name' => 'sederg_local_session',
            'value' => '',
            'httpOnly' => true,
            'secure' => $secure,
            'sameSite' => $sameSite,
            'path' => '/',
            'expire' => $expire,
        ]));
        $this->applyCrossSiteCookieWorkaround('sederg_local_session', '', true, $secure, $sameSite, $expire);
        return ['logged_out' => true];
    }

    public function actionCsrf(): array
    {
        $token = $this->ensureCsrfCookie();
        return ['csrf_token' => $token];
    }

    public function actionSessions(): array
    {
        $auth = new UserAuthenticator(Yii::$app->db);
        $userId = $auth->userId();
        $current = $this->localSessionPublicId();
        $currentHash = ($current !== null && $current['sid'] !== null) ? hash('sha256', $current['sid']) : null;
        try {
            $rows = Yii::$app->db->createCommand(
                'SELECT id, ip_address, user_agent, created_at, expires_at, revoked_at, last_seen_at, session_hash
                 FROM {{%user_sessions}}
                 WHERE user_id = :uid
                 ORDER BY created_at DESC
                 LIMIT 50',
                [':uid' => $userId]
            )->queryAll();
        } catch (\Throwable $e) {
            return ['sessions' => []];
        }
        $sessions = [];
        foreach ($rows as $row) {
            $sessions[] = [
                'id' => (int) $row['id'],
                'ip_address' => $row['ip_address'],
                'user_agent' => $row['user_agent'],
                'created_at' => $row['created_at'],
                'expires_at' => $row['expires_at'],
                'revoked_at' => $row['revoked_at'],
                'last_seen_at' => $row['last_seen_at'],
                'current' => $currentHash !== null && hash_equals($currentHash, (string) $row['session_hash']),
            ];
        }
        return ['sessions' => $sessions];
    }

    public function actionRevokeSession(string $id): array
    {
        $auth = new UserAuthenticator(Yii::$app->db);
        $userId = $auth->userId();
        $auth->enforceLocalSessionCsrfProtection();
        if (!preg_match('/^[0-9]+$/', $id)) {
            throw new BadRequestHttpException('Invalid session id');
        }
        try {
            $count = Yii::$app->db->createCommand()->update('{{%user_sessions}}', [
                'revoked_at' => gmdate('Y-m-d H:i:s'),
            ], ['id' => (int) $id, 'user_id' => $userId, 'revoked_at' => null])->execute();
        } catch (\Throwable $e) {
            throw new ServerErrorHttpException('Could not revoke session');
        }
        return ['revoked' => $count === 1];
    }

    private function setSessionCookie(string $token): void
    {
        $secure = $this->isSecureRequest() || (string) getenv('SEDERG_PUBLIC_DEPLOYMENT') === '1';
        $sameSite = $this->crossSiteCookieSameSite();
        Yii::$app->response->cookies->add(new \yii\web\Cookie([
            'name' => 'sederg_access_token',
            'value' => $token,
            'httpOnly' => true,
            'secure' => $secure,
            'sameSite' => $sameSite,
            'path' => '/',
        ]));
        $this->applyCrossSiteCookieWorkaround('sederg_access_token', $token, true, $secure, $sameSite);
        $this->ensureCsrfCookie($secure);
    }

    private function clearSessionCookie(): void
    {
        $secure = $this->isSecureRequest() || (string) getenv('SEDERG_PUBLIC_DEPLOYMENT') === '1';
        $sameSite = $this->crossSiteCookieSameSite();
        $expire = time() - 3600;
        foreach (['sederg_access_token', 'sederg_csrf'] as $name) {
            $httpOnly = $name === 'sederg_access_token';
            Yii::$app->response->cookies->add(new \yii\web\Cookie([
                'name' => $name,
                'value' => '',
                'httpOnly' => $httpOnly,
                'secure' => $secure,
                'sameSite' => $sameSite,
                'path' => '/',
                'expire' => $expire,
            ]));
            $this->applyCrossSiteCookieWorkaround($name, '', $httpOnly, $secure, $sameSite, $expire);
        }
    }

    private function ensureCsrfCookie(?bool $secure = null): string
    {
        $secure = ($secure ?? $this->isSecureRequest()) || (string) getenv('SEDERG_PUBLIC_DEPLOYMENT') === '1';
        $sameSite = $this->crossSiteCookieSameSite();
        $existing = Yii::$app->request->cookies->getValue('sederg_csrf');
        $token = is_string($existing) && preg_match('/^[a-f0-9]{64}$/', $existing) ? $existing : bin2hex(random_bytes(32));
        Yii::$app->response->cookies->add(new \yii\web\Cookie([
            'name' => 'sederg_csrf',
            'value' => $token,
            'httpOnly' => false,
            'secure' => $secure,
            'sameSite' => $sameSite,
            'path' => '/',
        ]));
        $this->applyCrossSiteCookieWorkaround('sederg_csrf', $token, false, $secure, $sameSite);
        return $token;
    }

    private function isSecureRequest(): bool
    {
        return Yii::$app->request->isSecureConnection
            || (string) Yii::$app->request->headers->get('X-Forwarded-Proto', '') === 'https';
    }

    private function crossSiteCookieSameSite(): string
    {
        // En despliegues públicos el SPA y la API viven en sitios distintos.
        // El callback OIDC llega como navegación GET sin cabecera Origin, así que
        // no sirve para detectar el cross-site: si se emitiera SameSite=Lax el
        // navegador no enviaría la cookie en el posterior fetch a /auth/me y el
        // usuario volvería a la landing como si no hubiera iniciado sesión.
        $publicDeployment = (string) getenv('SEDERG_PUBLIC_DEPLOYMENT') === '1';
        if ($publicDeployment) {
            return \yii\web\Cookie::SAME_SITE_NONE;
        }
        $crossOrigin = trim((string) Yii::$app->request->headers->get('Origin', '')) !== ''
            && trim((string) Yii::$app->request->headers->get('Origin', '')) !== (string) (getenv('SEDERG_APP_URL') ?: '');
        return $crossOrigin
            ? \yii\web\Cookie::SAME_SITE_NONE
            : \yii\web\Cookie::SAME_SITE_LAX;
    }

    /**
     * Yii 2 may omit the Secure attribute on cross-site cookies in some configurations.
     * Add an explicit Set-Cookie header when SameSite=None is required for cross-site SPA auth.
     */
    private function applyCrossSiteCookieWorkaround(string $name, string $value, bool $httpOnly, bool $secure, string $sameSite, int $expire = 0): void
    {
        if ($sameSite !== \yii\web\Cookie::SAME_SITE_NONE || !$secure) {
            return;
        }
        $parts = [$name . '=' . rawurlencode($value), 'Path=/'];
        if ($httpOnly) {
            $parts[] = 'HttpOnly';
        }
        $parts[] = 'Secure';
        $parts[] = 'SameSite=None';
        if ($expire > 0) {
            $parts[] = 'Expires=' . gmdate('D, d M Y H:i:s T', $expire);
            $parts[] = 'Max-Age=' . max(0, $expire - time());
        } elseif ($expire < 0) {
            $parts[] = 'Expires=Thu, 01 Jan 1970 00:00:00 GMT';
            $parts[] = 'Max-Age=0';
        }
        Yii::$app->response->headers->add('Set-Cookie', implode('; ', $parts));
    }

    private function setLocalSessionCookie(string $publicId, ?int $authVersion = null, ?int $userId = null): void
    {
        $mode = (string) getenv('SEDERG_AUTH_MODE');
        if (!in_array($mode, ['development', 'hybrid'], true)) {
            return;
        }
        if ($authVersion === null || $userId === null) {
            $row = Yii::$app->db->createCommand(
                'SELECT id, COALESCE(auth_version, 1) AS auth_version FROM {{%users}} WHERE public_id = :pid AND deleted_at IS NULL LIMIT 1',
                [':pid' => $publicId]
            )->queryOne();
            if (is_array($row)) {
                $userId ??= (int) $row['id'];
                $authVersion ??= (int) $row['auth_version'];
            }
        }
        $authVersion ??= 1;
        $sid = null;
        if ($userId !== null) {
            $sid = bin2hex(random_bytes(32));
            $now = gmdate('Y-m-d H:i:s');
            $expires = gmdate('Y-m-d H:i:s', time() + 7 * 24 * 3600);
            try {
                Yii::$app->db->createCommand()->insert('{{%user_sessions}}', [
                    'user_id' => $userId,
                    'session_hash' => hash('sha256', $sid),
                    'ip_address' => substr((string) (Yii::$app->request->userIP ?? ''), 0, 45) ?: null,
                    'user_agent' => substr((string) (Yii::$app->request->userAgent ?? ''), 0, 500) ?: null,
                    'created_at' => $now,
                    'expires_at' => $expires,
                    'last_seen_at' => $now,
                ])->execute();
            } catch (\Throwable $e) {
                Yii::warning('Could not create user session row: ' . $e->getMessage(), __METHOD__);
                $sid = null; // backward compat if table missing
            }
        }
        $payloadData = ['public_id' => $publicId, 'iat' => time(), 'av' => $authVersion];
        if ($sid !== null) {
            $payloadData['sid'] = $sid;
        }
        $payload = json_encode($payloadData, JSON_UNESCAPED_SLASHES);
        $payload = is_string($payload) ? $payload : '{}';
        $signature = hash_hmac('sha256', $payload, (string) (getenv('SEDERG_COOKIE_KEY') ?: 'local-development-only'));
        $value = rtrim(strtr(base64_encode($payload . '.' . $signature), '+/', '-_'), '=');
        $secure = $this->isSecureRequest() || (string) getenv('SEDERG_PUBLIC_DEPLOYMENT') === '1';
        $sameSite = $this->crossSiteCookieSameSite();
        Yii::$app->response->cookies->add(new \yii\web\Cookie([
            'name' => 'sederg_local_session',
            'value' => $value,
            'httpOnly' => true,
            'secure' => $secure,
            'sameSite' => $sameSite,
            'path' => '/',
        ]));
        $this->applyCrossSiteCookieWorkaround('sederg_local_session', $value, true, $secure, $sameSite);
        $this->ensureCsrfCookie($secure);
    }

    /** @return array{public_id:string,av:int,sid:?string}|null */
    private function localSessionPublicId(): ?array
    {
        $mode = (string) getenv('SEDERG_AUTH_MODE');
        if (!in_array($mode, ['development', 'hybrid'], true)) {
            return null;
        }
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

    public function actionOidcStart(): void
    {
        $this->throttle('oidc_start', 30, 60);
        if (!in_array(getenv('SEDERG_AUTH_MODE'), ['production', 'hybrid'], true)) {
            throw new ForbiddenHttpException('OIDC BFF flow is only available in production or hybrid mode');
        }
        $issuer = rtrim(trim((string) getenv('SEDERG_OIDC_ISSUER')), '/');
        $clientId = trim((string) getenv('SEDERG_OIDC_CLIENT_ID'));
        $redirectUri = trim((string) getenv('SEDERG_OIDC_REDIRECT_URI'));
        $scopes = trim((string) (getenv('SEDERG_OIDC_SCOPES') ?: 'openid profile email'));
        if ($issuer === '' || $clientId === '' || $redirectUri === '') {
            throw new ForbiddenHttpException('OIDC BFF is not configured');
        }

        $state = bin2hex(random_bytes(16));
        $nonce = bin2hex(random_bytes(16));
        $verifier = rtrim(strtr(base64_encode(random_bytes(64)), '+/', '-_'), '=');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        $cache = Yii::$app->has('cache') ? Yii::$app->cache : null;
        if ($cache === null) {
            throw new ForbiddenHttpException('Cache is required for OIDC BFF flow');
        }
        $cache->set('oidc_bff:' . $state, [
            'nonce' => $nonce,
            'verifier' => $verifier,
            'created_at' => time(),
        ], 600);

        $authUrl = $this->oidcEndpoint('authorization_endpoint');
        $query = http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'scope' => $scopes,
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ]);

        Yii::$app->response->format = Response::FORMAT_RAW;
        Yii::$app->response->redirect($authUrl . (str_contains($authUrl, '?') ? '&' : '?') . $query);
    }

    public function actionOidcCallback(): void
    {
        $this->throttle('oidc_callback', 30, 60);
        if (!in_array(getenv('SEDERG_AUTH_MODE'), ['production', 'hybrid'], true)) {
            throw new ForbiddenHttpException('OIDC BFF flow is only available in production or hybrid mode');
        }
        $state = trim((string) Yii::$app->request->get('state', ''));
        $code = trim((string) Yii::$app->request->get('code', ''));
        $error = trim((string) Yii::$app->request->get('error', ''));
        $appUrl = rtrim((string) (getenv('SEDERG_APP_URL') ?: 'http://localhost:5173'), '/');
        if ($error !== '' || $state === '' || $code === '') {
            Yii::$app->response->format = Response::FORMAT_RAW;
            Yii::$app->response->redirect($appUrl . '/?auth_error=oidc_callback');
            return;
        }

        $cache = Yii::$app->has('cache') ? Yii::$app->cache : null;
        $data = false;
        if ($cache !== null) {
            // Atomic single-use guard: only the first callback for a state may
            // proceed, even under concurrent replay attempts.
            $fresh = $cache->add('oidc_bff_used:' . $state, 1, 600);
            $data = $fresh ? $cache->get('oidc_bff:' . $state) : false;
            $cache->delete('oidc_bff:' . $state);
        }
        if (!is_array($data) || !isset($data['nonce'], $data['verifier'])) {
            Yii::$app->response->format = Response::FORMAT_RAW;
            Yii::$app->response->redirect($appUrl . '/?auth_error=oidc_state');
            return;
        }

        $clientId = trim((string) getenv('SEDERG_OIDC_CLIENT_ID'));
        $clientSecret = trim((string) getenv('SEDERG_OIDC_CLIENT_SECRET'));
        $redirectUri = trim((string) getenv('SEDERG_OIDC_REDIRECT_URI'));
        $tokenUrl = $this->oidcEndpoint('token_endpoint');

        $post = [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'code_verifier' => (string) $data['verifier'],
        ];
        if ($clientSecret !== '') {
            $post['client_secret'] = $clientSecret;
        }

        $response = $this->httpPostForm($tokenUrl, $post);
        $accessToken = is_string($response['access_token'] ?? null) ? $response['access_token'] : '';
        $idToken = is_string($response['id_token'] ?? null) ? $response['id_token'] : '';
        if ($accessToken === '' && $idToken === '') {
            Yii::$app->response->format = Response::FORMAT_RAW;
            Yii::$app->response->redirect($appUrl . '/?auth_error=oidc_token');
            return;
        }

        $auth = new UserAuthenticator(Yii::$app->db);
        try {
            $claims = $auth->verifyToken($idToken !== '' ? $idToken : $accessToken);
        } catch (ForbiddenHttpException $e) {
            Yii::warning([
                'event' => 'oidc_callback_token_rejected',
                'reason' => $e->getMessage(),
            ], __METHOD__);
            Yii::$app->response->format = Response::FORMAT_RAW;
            Yii::$app->response->redirect($appUrl . '/?auth_error=oidc_token');
            return;
        }
        if (($claims['nonce'] ?? null) !== $data['nonce']) {
            Yii::$app->response->format = Response::FORMAT_RAW;
            Yii::$app->response->redirect($appUrl . '/?auth_error=oidc_nonce');
            return;
        }

        try {
            $userId = $this->dbUserIdByOidcSubject((string) $claims['sub'], $claims);
        } catch (ForbiddenHttpException $e) {
            Yii::$app->response->format = Response::FORMAT_RAW;
            Yii::$app->response->redirect($appUrl . '/?auth_error=oidc_not_provisioned');
            return;
        }
        $this->completeLogin($userId);
        $mode = (string) getenv('SEDERG_AUTH_MODE');
        if (in_array($mode, ['development', 'hybrid'], true)) {
            // Hybrid/development keep a signed local session cookie for the SPA.
            $row = Yii::$app->db->createCommand(
                'SELECT public_id, COALESCE(auth_version, 1) AS auth_version FROM {{%users}} WHERE id = :id AND deleted_at IS NULL LIMIT 1',
                [':id' => $userId]
            )->queryOne();
            if (is_array($row)) {
                $this->setLocalSessionCookie((string) $row['public_id'], (int) $row['auth_version'], $userId);
            } else {
                $this->setSessionCookie($idToken !== '' ? $idToken : $accessToken);
            }
        } else {
            // Production (pure OIDC): the OIDC token is the BFF session cookie.
            $this->setSessionCookie($idToken !== '' ? $idToken : $accessToken);
        }

        Yii::$app->response->format = Response::FORMAT_RAW;
        Yii::$app->response->redirect($appUrl . '/?auth=ok');
    }

    private function oidcEndpoint(string $key): string
    {
        $issuer = rtrim(trim((string) getenv('SEDERG_OIDC_ISSUER')), '/');
        $discoveryUrl = $issuer . '/.well-known/openid-configuration';
        $cache = Yii::$app->has('cache') ? Yii::$app->cache : null;
        $cacheKey = 'oidc_discovery:' . hash('sha256', $discoveryUrl);
        $doc = $cache ? $cache->get($cacheKey) : false;
        if (!is_array($doc)) {
            $doc = $this->httpGetJson($discoveryUrl);
            if ($cache && is_array($doc) && isset($doc['authorization_endpoint'], $doc['token_endpoint'])) {
                $cache->set($cacheKey, $doc, 3600);
            }
        }
        $value = is_array($doc) ? ($doc[$key] ?? null) : null;
        if (is_string($value) && $value !== '') {
            return $value;
        }
        // Fallback for Keycloak-style issuers.
        $fallbacks = [
            'authorization_endpoint' => $issuer . '/protocol/openid-connect/auth',
            'token_endpoint' => $issuer . '/protocol/openid-connect/token',
        ];
        if (isset($fallbacks[$key])) {
            return $fallbacks[$key];
        }
        throw new ForbiddenHttpException('OIDC discovery endpoint is missing: ' . $key);
    }

    private function httpGetJson(string $url): array
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 10,
                'ignore_errors' => true,
                'header' => "Accept: application/json\r\n",
            ],
        ]);
        $body = @file_get_contents($url, false, $context);
        if (!is_string($body) || $body === '') {
            return [];
        }
        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function httpPostForm(string $url, array $post): array
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'timeout' => 10,
                'ignore_errors' => true,
                'header' => "Content-Type: application/x-www-form-urlencoded\r\nAccept: application/json\r\n",
                'content' => http_build_query($post),
            ],
        ]);
        $body = @file_get_contents($url, false, $context);
        if (!is_string($body) || $body === '') {
            return [];
        }
        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function dbUserIdByOidcSubject(string $subject, array $claims = []): int
    {
        $id = Yii::$app->db->createCommand(
            'SELECT id FROM {{%users}} WHERE oidc_subject = :subject AND status = :status
               AND email_verified_at IS NOT NULL AND deleted_at IS NULL LIMIT 1',
            [':subject' => $subject, ':status' => 'active']
        )->queryScalar();
        if ($id !== false) {
            return (int) $id;
        }

        // Safe JIT provisioning: only link a verified OIDC email to an existing
        // active user whose email is already verified in SEDERG_PAY.
        $email = trim((string) ($claims['email'] ?? ''));
        $emailVerified = ($claims['email_verified'] ?? false) === true
            || (($claims['email_verified'] ?? null) === 1);
        if ($email !== '' && $emailVerified) {
            $transaction = Yii::$app->db->beginTransaction();
            try {
                $row = Yii::$app->db->createCommand(
                    'SELECT id FROM {{%users}} WHERE LOWER(email) = LOWER(:email) AND status = :status
                       AND email_verified_at IS NOT NULL AND deleted_at IS NULL LIMIT 1',
                    [':email' => $email, ':status' => 'active']
                )->queryOne();
                if ($row !== false) {
                    Yii::$app->db->createCommand()
                        ->update('{{%users}}', ['oidc_subject' => $subject], ['id' => (int) $row['id']])
                        ->execute();
                    $transaction->commit();
                    Yii::info(['event' => 'oidc_subject_linked', 'subject' => $subject, 'email' => $email], __METHOD__);
                    return (int) $row['id'];
                }
                $transaction->rollBack();
            } catch (\Throwable $e) {
                if ($transaction->getIsActive()) {
                    $transaction->rollBack();
                }
                throw $e;
            }
        }
        Yii::warning(['event' => 'oidc_subject_not_provisioned', 'subject' => $subject, 'email' => $email], __METHOD__);
        throw new ForbiddenHttpException('OIDC subject is not provisioned');
    }

    public function actionMe(): array
    {
        $localSession = $this->localSessionPublicId();
        $userId = $localSession !== null
            ? $this->findLocalUserIdByPublicId($localSession['public_id'], $localSession['av'], $localSession['sid'] ?? null)
            : (new UserAuthenticator(Yii::$app->db))->userId();

        $user = Yii::$app->db->createCommand(
            'SELECT u.id, u.public_id, u.email, u.role, u.status, u.preferred_language, u.two_factor_enabled, u.two_factor_confirmed_at,
                    p.first_name, p.last_name
             FROM {{%users}} u
             LEFT JOIN {{%user_profiles}} p ON p.user_id = u.id
             WHERE u.id = :id AND u.status = :status
               AND u.email_verified_at IS NOT NULL AND u.deleted_at IS NULL
             LIMIT 1',
            [':id' => $userId, ':status' => 'active']
        )->queryOne();
        if ($user === false) {
            throw new ForbiddenHttpException('Authenticated user was not found');
        }

        return $this->publicUser($user);
    }

    private function findLocalUserIdByPublicId(string $publicId, int $expectedAuthVersion, ?string $sid = null): int
    {
        $row = Yii::$app->db->createCommand(
            'SELECT id, COALESCE(auth_version, 1) AS auth_version FROM {{%users}} WHERE public_id = :public_id AND status = :status
               AND email_verified_at IS NOT NULL AND deleted_at IS NULL LIMIT 1',
            [':public_id' => $publicId, ':status' => 'active']
        )->queryOne();
        if ($row === false || (int) ($row['auth_version'] ?? 1) !== $expectedAuthVersion) {
            throw new ForbiddenHttpException('Authenticated local user was not found');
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
            $session = Yii::$app->db->createCommand(
                'SELECT id, revoked_at, expires_at FROM {{%user_sessions}}
                 WHERE user_id = :uid AND session_hash = :hash LIMIT 1',
                [':uid' => $userId, ':hash' => hash('sha256', $sid)]
            )->queryOne();
        } catch (\Throwable $e) {
            // Backward compat if table missing during rollout.
            return;
        }
        if ($session === false || $session['revoked_at'] !== null) {
            throw new ForbiddenHttpException('Session has been revoked');
        }
        $expiresAt = strtotime((string) $session['expires_at']);
        if ($expiresAt !== false && $expiresAt < time()) {
            throw new ForbiddenHttpException('Session has expired');
        }
        Yii::$app->db->createCommand()->update('{{%user_sessions}}', ['last_seen_at' => gmdate('Y-m-d H:i:s')], ['id' => $session['id']])->execute();
    }

    private function completeLogin(int $userId): void
    {
        Yii::$app->db->createCommand()->update(
            '{{%users}}',
            ['last_login_at' => gmdate('Y-m-d H:i:s')],
            ['id' => $userId]
        )->execute();
    }

    private function publicUser(array $user): array
    {
        return [
            'public_id' => $user['public_id'],
            'email' => $user['email'],
            'first_name' => $user['first_name'] ?? null,
            'last_name' => $user['last_name'] ?? null,
            'role' => $user['role'],
            'status' => $user['status'],
            'preferred_language' => in_array(($user['preferred_language'] ?? 'es'), ['es', 'ru', 'en'], true) ? $user['preferred_language'] : 'es',
            'two_factor_enabled' => !empty($user['two_factor_enabled']) && ($user['two_factor_confirmed_at'] ?? null) !== null,
        ];
    }

    /** @return list<string> */
    private function decodeRecoveryCodes(mixed $value): array
    {
        if (!is_string($value) || $value === '') {
            return [];
        }
        $decoded = json_decode($value, true);
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $item) {
            if (is_string($item) && $item !== '') {
                $out[] = $item;
            }
        }
        return $out;
    }
}
