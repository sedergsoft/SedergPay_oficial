<?php

declare(strict_types=1);

namespace app\Infrastructure\Security;

use Yii;
use yii\web\TooManyRequestsHttpException;

/**
 * Limítador de intentos unificado.
 *
 * `enforce()` usa la caché de Yii cuando está disponible (API usada por el
 * backend consolidado) y `check()` usa archivos bajo runtime/rate_limits como
 * respaldo sin dependencias externas (C-02). Así el límite sigue activo aunque
 * la aplicación no tenga un componente de caché configurado.
 */
final class RateLimiter
{
    private const MAX_ATTEMPTS = 5;
    private const WINDOW_SECONDS = 900; // 15 minutos

    private string $storagePath;

    public function __construct(string $storagePath = '@runtime/rate_limits')
    {
        $this->storagePath = Yii::getAlias($storagePath);
        if (!is_dir($this->storagePath)) {
            @mkdir($this->storagePath, 0770, true);
        }
    }

    /**
     * Registra un intento y devuelve 429 si se supera el límite.
     *
     * @param string $endpoint identificador del endpoint (ej. 'auth:login')
     * @param string $ip dirección IP del cliente
     * @param int $maxAttempts máximo de intentos permitidos en la ventana
     * @param int $windowSeconds duración de la ventana en segundos
     */
    public function check(string $endpoint, string $ip, int $maxAttempts = self::MAX_ATTEMPTS, int $windowSeconds = self::WINDOW_SECONDS): void
    {
        $key = $this->sanitizeKey($endpoint . ':' . $ip);
        $file = $this->storagePath . DIRECTORY_SEPARATOR . $key . '.json';
        $now = time();
        $windowStart = $now - $windowSeconds;

        $attempts = $this->loadAttempts($file, $windowStart);

        if (count($attempts) >= $maxAttempts) {
            $retryAfter = $windowSeconds - ($now - min($attempts));
            $response = Yii::$app->getResponse();
            $response->setStatusCode(429, 'Demasiados intentos. Inténtelo de nuevo más tarde.');
            $response->getHeaders()->set('Retry-After', (string) max($retryAfter, 1));
            $response->getHeaders()->set('Content-Type', 'application/json');
            $response->content = json_encode([
                'name' => 'Too Many Requests',
                'message' => 'Demasiados intentos. Inténtelo de nuevo más tarde.',
                'code' => 0,
                'status' => 429,
            ]);
            $response->send();
            exit;
        }

        $attempts[] = $now;
        $this->saveAttempts($file, $attempts);
    }

    public static function enforce(string $action, int $defaultLimit, int $defaultWindowSeconds): void
    {
        $enabled = getenv('SEDERG_THROTTLE_ENABLED');
        if ($enabled === '0' || $enabled === 'false') {
            return;
        }
        $limit = self::envInt('SEDERG_THROTTLE_' . strtoupper(str_replace(['-', ':', '.'], '_', $action)) . '_LIMIT', $defaultLimit);
        $windowSeconds = self::envInt('SEDERG_THROTTLE_' . strtoupper(str_replace(['-', ':', '.'], '_', $action)) . '_WINDOW', $defaultWindowSeconds);
        $ip = (string) (Yii::$app->request->userIP ?? 'unknown');
        $cache = Yii::$app->has('cache') ? Yii::$app->cache : null;
        if ($cache === null) {
            // Sin caché se mantiene la protección con el almacenamiento en archivos.
            (new self())->check('throttle:' . $action, $ip, $limit, $windowSeconds);
            return;
        }
        $key = 'throttle:' . $action . ':' . hash('sha256', $ip);
        $entry = $cache->get($key);
        $count = 1;
        if (is_array($entry) && isset($entry['count'], $entry['reset']) && (int) $entry['reset'] > time()) {
            $count = (int) $entry['count'] + 1;
            $windowSeconds = max(1, (int) $entry['reset'] - time());
        }
        $cache->set($key, ['count' => $count, 'reset' => time() + $windowSeconds], $windowSeconds);
        if ($count > $limit) {
            Yii::warning(['throttle_exceeded' => $action, 'ip' => $ip], 'security');
            $retryAfter = min(300, $windowSeconds);
            if (Yii::$app->has('response')) {
                Yii::$app->response->headers->set('Retry-After', (string) $retryAfter);
            }
            throw new TooManyRequestsHttpException('Too many attempts. Please try again later.');
        }
    }

    private static function envInt(string $name, int $default): int
    {
        $value = getenv($name);
        if ($value === false || $value === '') {
            return $default;
        }
        $int = (int) $value;
        return $int > 0 ? $int : $default;
    }

    private function sanitizeKey(string $key): string
    {
        return preg_replace('/[^A-Za-z0-9._:-]/', '_', $key);
    }

    /**
     * @return int[]
     */
    private function loadAttempts(string $file, int $windowStart): array
    {
        if (!is_file($file)) {
            return [];
        }
        $content = (string) @file_get_contents($file);
        $data = json_decode($content, true);
        if (!is_array($data)) {
            return [];
        }
        $attempts = [];
        foreach ($data as $ts) {
            if (is_int($ts) && $ts >= $windowStart) {
                $attempts[] = $ts;
            }
        }
        return $attempts;
    }

    private function saveAttempts(string $file, array $attempts): void
    {
        $tmp = $file . '.tmp';
        @file_put_contents($tmp, json_encode($attempts));
        @rename($tmp, $file);
        @chmod($file, 0660);
    }
}
