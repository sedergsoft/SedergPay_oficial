<?php

declare(strict_types=1);

namespace tests\Unit;

use app\Infrastructure\Security\RateLimiter;
use PHPUnit\Framework\TestCase;
use yii\caching\FileCache;
use yii\web\TooManyRequestsHttpException;

final class RateLimiterTest extends TestCase
{
    private string $cachePath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cachePath = sys_get_temp_dir() . '/sederg-rate-limit-' . bin2hex(random_bytes(4));
        mkdir($this->cachePath, 0777, true);

        if (!class_exists(\Yii::class, false)) {
            require dirname(__DIR__, 2) . '/vendor/yiisoft/yii2/Yii.php';
        }
        new \yii\web\Application([
            'id' => 'rate-limiter-test',
            'basePath' => dirname(__DIR__, 2),
            'components' => [
                'cache' => [
                    'class' => FileCache::class,
                    'cachePath' => $this->cachePath,
                ],
                'request' => [
                    'cookieValidationKey' => 'test-cookie-key-long-enough-for-tests',
                    'scriptFile' => __FILE__,
                    'scriptUrl' => '/index.php',
                ],
            ],
        ]);
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }

    protected function tearDown(): void
    {
        if (class_exists(\Yii::class, false)) {
            \Yii::$app = null;
        }
        if (is_dir($this->cachePath)) {
            $files = glob($this->cachePath . '/*');
            if (is_array($files)) {
                foreach ($files as $file) {
                    @unlink($file);
                }
            }
            @rmdir($this->cachePath);
        }
        parent::tearDown();
    }

    public function testEnforcesLimitAfterConfiguredAttempts(): void
    {
        putenv('SEDERG_THROTTLE_ENABLED=1');
        putenv('SEDERG_THROTTLE_TEST_ACTION_LIMIT=2');
        putenv('SEDERG_THROTTLE_TEST_ACTION_WINDOW=60');

        try {
            RateLimiter::enforce('test-action', 2, 60);
            RateLimiter::enforce('test-action', 2, 60);
            $this->expectException(TooManyRequestsHttpException::class);
            RateLimiter::enforce('test-action', 2, 60);
        } finally {
            putenv('SEDERG_THROTTLE_ENABLED');
            putenv('SEDERG_THROTTLE_TEST_ACTION_LIMIT');
            putenv('SEDERG_THROTTLE_TEST_ACTION_WINDOW');
        }
    }
}
