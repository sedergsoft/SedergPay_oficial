<?php

declare(strict_types=1);

namespace app\Infrastructure\Security;

use Yii;
use yii\web\TooManyRequestsHttpException;

final class RateLimiter
{
    public static function enforce(string $action, int $defaultLimit, int $defaultWindowSeconds): void
    {
        $enabled = getenv('SEDERG_THROTTLE_ENABLED');
        if ($enabled === '0' || $enabled === 'false') {
            return;
        }
        $limit = self::envInt('SEDERG_THROTTLE_' . strtoupper(str_replace(['-', ':', '.'], '_', $action)) . '_LIMIT', $defaultLimit);
        $windowSeconds = self::envInt('SEDERG_THROTTLE_' . strtoupper(str_replace(['-', ':', '.'], '_', $action)) . '_WINDOW', $defaultWindowSeconds);
        $ip = (string) (Yii::$app->request->userIP ?? 'unknown');
        $key = 'throttle:' . $action . ':' . hash('sha256', $ip);
        $cache = Yii::$app->has('cache') ? Yii::$app->cache : null;
        if ($cache === null) {
            return;
        }
        [$count, $ttl] = self::increment($cache, $key, $windowSeconds);
        if ($count > $limit) {
            Yii::warning(['throttle_exceeded' => $action, 'ip' => $ip], 'security');
            $retryAfter = min(300, max(1, $ttl));
            if (Yii::$app->has('response')) {
                Yii::$app->response->headers->set('Retry-After', (string) $retryAfter);
            }
            throw new TooManyRequestsHttpException('Too many attempts. Please try again later.');
        }
    }

    /**
     * @return array{0:int,1:int} [count, ttlSeconds]
     */
    private static function increment(\yii\caching\CacheInterface $cache, string $key, int $windowSeconds): array
    {
        $windowSeconds = max(1, $windowSeconds);

        if (class_exists('\\yii\\redis\\Cache') && $cache instanceof \yii\redis\Cache) {
            $redisKey = $cache->buildKey($key);
            try {
                $count = (int) $cache->redis->executeCommand('INCR', [$redisKey]);
                if ($count === 1) {
                    $cache->redis->executeCommand('EXPIRE', [$redisKey, $windowSeconds]);
                }
                $ttl = (int) $cache->redis->executeCommand('TTL', [$redisKey]);
                if ($ttl < 0) {
                    $ttl = $windowSeconds;
                }
                return [$count, $ttl];
            } catch (\Throwable $e) {
                Yii::warning(['throttle_redis_fallback' => $e->getMessage()], 'security');
                // Fall through to non-atomic fallback.
            }
        }

        $entry = $cache->get($key);
        $count = 1;
        $resetAt = time() + $windowSeconds;
        if (is_array($entry) && isset($entry['count'], $entry['reset']) && (int) $entry['reset'] > time()) {
            $count = (int) $entry['count'] + 1;
            $resetAt = (int) $entry['reset'];
        }
        $ttl = max(1, $resetAt - time());
        $cache->set($key, ['count' => $count, 'reset' => $resetAt], $ttl);
        return [$count, $ttl];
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
}