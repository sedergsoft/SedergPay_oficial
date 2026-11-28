<?php

declare(strict_types=1);

if (getenv('SEDERG_DEBUG') === '1' && getenv('SEDERG_AUTH_MODE') === 'development') {
    defined('YII_DEBUG') or define('YII_DEBUG', true);
    defined('YII_ENV') or define('YII_ENV', 'dev');
    error_reporting(E_ALL);
    // Nunca mostrar errores en pantalla: solo loguearlos. La exposición de stack traces
    // a usuarios finales es una fuga de información (H-03).
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/vendor/yiisoft/yii2/Yii.php';

$origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
$allowedOrigins = array_filter(array_map('trim', explode(',', (string) getenv('SEDERG_CORS_ORIGINS'))));
// Nunca aceptar el comodín '*': permitiría cualquier origen (H-06).
$allowedOrigins = array_values(array_filter($allowedOrigins, static fn (string $o): bool => $o !== '*'));
$allowDevHeaderAuth = getenv('SEDERG_AUTH_MODE') === 'development';
$allowHeaders = 'Authorization, Content-Type, Idempotency-Key, X-Standby-Token'
    . ($allowDevHeaderAuth ? ', X-User-Public-Id' : '');
$corsAllowed = $origin !== '' && in_array($origin, $allowedOrigins, true);
if ($corsAllowed) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Credentials: false');
    header('Access-Control-Allow-Headers: ' . $allowHeaders);
    header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
}

// En el standby del plan free, el Worker de Cloudflare es el único cliente
// autorizado. El secreto se valida aquí para que la URL del segundo servidor
// UpCloud no quede expuesta aunque se conozca su hostname.
$standbyToken = (string) getenv('SEDERG_STANDBY_TOKEN');
if ($standbyToken !== '') {
    $requestPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
    $providedToken = (string) ($_SERVER['HTTP_X_STANDBY_TOKEN'] ?? '');
    // /health se deja accesible para monitorización básica sin secretos.
    if ($requestPath !== '/health' && !hash_equals($standbyToken, $providedToken)) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'unauthorized']);
        exit;
    }
}

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
if ((string) ($_SERVER['HTTPS'] ?? '') === 'on' || (string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$config = require dirname(__DIR__) . '/config/web.php';
$config['components']['response']['on beforeSend'] = static function (yii\base\Event $event) use ($origin, $allowedOrigins, $corsAllowed): void {
    $headers = $event->sender->headers;
    $headers->set('Cache-Control', 'no-store');
    $headers->set('Pragma', 'no-cache');
    $headers->set('X-Content-Type-Options', 'nosniff');
    $headers->set('X-Frame-Options', 'DENY');
    $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
    $headers->set('Permissions-Policy', 'geolocation=(), microphone=(), camera=()');
    $headers->set('Content-Security-Policy',
        "default-src 'self'; " .
        "script-src 'self' 'unsafe-inline' 'unsafe-eval'; " .
        "style-src 'self' 'unsafe-inline'; " .
        "img-src 'self' data: https:; " .
        "font-src 'self'; " .
        "connect-src 'self'; " .
        "frame-ancestors 'none';"
    );
    if (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }
    if ($corsAllowed) {
        $headers->set('Access-Control-Allow-Origin', $origin);
        $headers->set('Vary', 'Origin');
        $headers->set('Access-Control-Allow-Credentials', 'false');
    }
};
try {
    (new yii\web\Application($config))->run();
} catch (Throwable $exception) {
    // Registro permanente de errores no controlados para diagnóstico en
    // producción (el handler de Yii puede devolver 500 sin dejar traza).
    $logDir = dirname(__DIR__) . '/runtime/logs';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0775, true);
    }
    @file_put_contents(
        $logDir . '/php-error.log',
        sprintf(
            "[%s] %s: %s en %s:%d\n%s\n",
            date(DATE_ATOM),
            $exception::class,
            $exception->getMessage(),
            $exception->getFile(),
            $exception->getLine(),
            $exception->getTraceAsString()
        ),
        FILE_APPEND
    );
    if (getenv('SEDERG_DEBUG') === '1' && getenv('SEDERG_AUTH_MODE') === 'development') {
        @file_put_contents(
            dirname(__DIR__) . '/runtime/fatal.log',
            $exception::class . ': ' . $exception->getMessage() . PHP_EOL . $exception->getTraceAsString()
        );
    }
    throw $exception;
}


