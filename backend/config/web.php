<?php

declare(strict_types=1);

// Detrás de Caddy/load balancer, Yii debe tomar la IP real del cliente de los
// headers reenviados; si no, el allowlist del webhook vería la IP del proxy.
$trustedProxies = array_values(array_filter(
    array_map('trim', explode(',', (string) getenv('SEDERG_TRUSTED_PROXIES'))),
    static fn (string $value): bool => $value !== ''
));
$trustedHosts = [];
foreach ($trustedProxies as $cidr) {
    $trustedHosts[$cidr] = ['X-Forwarded-For', 'X-Forwarded-Host', 'X-Forwarded-Proto', 'Forwarded'];
}

$authMode = getenv('SEDERG_AUTH_MODE') ?: 'development';
if (!in_array($authMode, ['development', 'hybrid', 'production'], true)) {
    throw new \RuntimeException('SEDERG_AUTH_MODE must be development, hybrid or production');
}
if ($authMode === 'development' && getenv('SEDERG_PUBLIC_DEPLOYMENT') === '1') {
    throw new \RuntimeException('SEDERG_AUTH_MODE=development is not allowed when SEDERG_PUBLIC_DEPLOYMENT=1');
}
if (getenv('SEDERG_PUBLIC_DEPLOYMENT') === '1' && getenv('SEDERG_ALLOW_DEV_HEADER_AUTH') === '1') {
    throw new \RuntimeException('SEDERG_ALLOW_DEV_HEADER_AUTH=1 is not allowed in public deployments');
}
$cookieKey = trim((string) (getenv('SEDERG_COOKIE_KEY') ?: ''));
if (in_array($authMode, ['hybrid', 'production'], true) && ($cookieKey === '' || $cookieKey === 'local-development-only')) {
    throw new \RuntimeException('SEDERG_COOKIE_KEY must be configured with a strong secret when SEDERG_AUTH_MODE=production');
}
if ($trustedProxies === [] && (string) getenv('SEDERG_PUBLIC_DEPLOYMENT') === '1') {
    error_log('[SEDERG_PAY] WARNING: SEDERG_TRUSTED_PROXIES is empty in public deployment; reverse-proxy client IP headers will not be trusted.');
}

$redisHost = trim((string) (getenv('SEDERG_REDIS_HOST') ?: ''));
$cacheConfig = [
    'class' => yii\caching\FileCache::class,
    'cachePath' => '@runtime/cache',
];
if ($redisHost !== '' && class_exists('\\yii\\redis\\Cache')) {
    $cacheConfig = [
        'class' => 'yii\\redis\\Cache',
        'redis' => [
            'class' => 'yii\\redis\\Connection',
            'hostname' => $redisHost,
            'port' => (int) (getenv('SEDERG_REDIS_PORT') ?: 6379),
            'database' => (int) (getenv('SEDERG_REDIS_DB') ?: 0),
            'password' => getenv('SEDERG_REDIS_PASSWORD') ?: null,
        ],
    ];
}

return [
    'id' => 'sederg-pay-web',
    'basePath' => dirname(__DIR__),
    'components' => [
        'request' => [
            'cookieValidationKey' => $cookieKey !== '' ? $cookieKey : 'local-development-only',
            'parsers' => ['application/json' => 'yii\web\JsonParser'],
        ] + ($trustedHosts !== [] ? ['trustedHosts' => $trustedHosts] : []),
        'response' => ['format' => yii\web\Response::FORMAT_JSON],
        'db' => [
            'class' => yii\db\Connection::class,
            'schemaMap' => ['pgsql' => app\components\TidbPgSchema::class],
            'dsn' => getenv('SEDERG_DB_DSN') ?: 'pgsql:host=127.0.0.1;port=5432;dbname=sederg_pay',
            'username' => getenv('SEDERG_DB_USER') ?: 'sederg_app',
            'password' => getenv('SEDERG_DB_PASSWORD') ?: '',
            'charset' => 'utf8',
        ],
        'security' => ['class' => yii\base\Security::class],
        'cache' => $cacheConfig,
        'log' => [
            'class' => yii\log\Dispatcher::class,
            'targets' => [
                [
                    'class' => yii\log\FileTarget::class,
                    'levels' => ['error', 'warning'],
                    'logFile' => '@runtime/logs/web.log',
                ],
            ],
        ],
        'urlManager' => [
            'enablePrettyUrl' => true,
            'showScriptName' => false,
            'rules' => [
                'GET health' => 'health/index',
                'GET api/v1/qr' => 'qr/image',
                'api/v1/auth/login' => 'auth/login',
                'api/v1/auth/verify-email' => 'auth/verify-email',
                'api/v1/auth/resend-verification' => 'auth/resend-verification',
                'api/v1/auth/forgot-password' => 'auth/forgot-password',
                'api/v1/auth/reset-password' => 'auth/reset-password',
                'api/v1/auth/2fa/login-verify' => 'auth/two-factor-login-verify',
                'POST api/v1/auth/session' => 'auth/session',
                'POST api/v1/auth/logout' => 'auth/logout',
                'GET api/v1/auth/sessions' => 'auth/sessions',
                'DELETE api/v1/auth/sessions/<id:\d+>' => 'auth/revoke-session',
                'GET api/v1/auth/csrf' => 'auth/csrf',
                'GET api/v1/auth/oidc/start' => 'auth/oidc-start',
                'GET api/v1/auth/oidc/callback' => 'auth/oidc-callback',
                'api/v1/auth/me' => 'auth/me',
                'GET api/v1/account/security' => 'security/index',
                'POST api/v1/account/security/change-password' => 'security/change-password',
                'POST api/v1/account/security/2fa/setup' => 'security/two-factor-setup',
                'POST api/v1/account/security/2fa/confirm' => 'security/two-factor-confirm',
                'POST api/v1/account/security/2fa/disable' => 'security/two-factor-disable',
                'GET api/v1/admin/operations' => 'admin/operations',
                'GET api/v1/funding-methods/<countryCode:[A-Za-z]{2}>' => 'funding/methods',
                'GET api/v1/admin/funding-methods' => 'funding/admin-methods',
                'PUT api/v1/admin/funding-methods/<code:[a-z0-9_]{2,40}>' => 'funding/admin-update-method',
                'GET api/v1/admin/funding-accounts' => 'funding/admin-accounts',
                'POST api/v1/admin/funding-accounts' => 'funding/admin-create-account',
                'PUT api/v1/admin/funding-accounts/<publicId:[0-9a-fA-F-]{36}>' => 'funding/admin-update-account',
                'GET api/v1/admin/bank-connections' => 'funding/admin-connections',
                'PUT api/v1/admin/bank-connections/<id:\d+>' => 'funding/admin-update-connection',
                'GET api/v1/admin/users' => 'admin/users',
                'PUT api/v1/admin/users/<publicId:[0-9a-fA-F-]{36}>/toggle' => 'admin/user-toggle',
                'PUT api/v1/admin/users/<publicId:[0-9a-fA-F-]{36}>/role' => 'admin/user-role',
                'GET api/v1/accounting/overview' => 'accounting/overview',
                'POST api/v1/accounting/deposits' => 'accounting/deposit',
                'GET api/v1/accounting/movements' => 'accounting/movements',
                'GET api/v1/accounting/audit' => 'accounting/audit',
                'POST api/v1/accounting/audit/notes' => 'accounting/add-note',
                'POST api/v1/accounting/audit/flag' => 'accounting/flag',
                'POST api/v1/accounting/audit/unflag' => 'accounting/unflag',
                'GET api/v1/accounting/transfers' => 'accounting/transfers',
                'POST api/v1/accounting/transfers/<publicId:[0-9a-fA-F-]{36}>/received' => 'accounting/report-transfer-received',
                'GET api/v1/accounting/compliance-queue' => 'accounting/compliance-queue',
                'GET api/v1/accounting/liquidity-queue' => 'accounting/liquidity-queue',
                'POST api/v1/accounting/remittances/<publicId:[0-9a-fA-F-]{36}>/liquidity-review' => 'accounting/liquidity-review',
                'GET api/v1/accounting/pending-deliveries' => 'accounting/pending-deliveries',
                'POST api/v1/accounting/remittances/<publicId:[0-9a-fA-F-]{36}>/compliance-review' => 'accounting/compliance-review',
                'GET api/v1/admin/rates/history' => 'admin/rate-history',
                'GET api/v1/admin/dashboard' => 'admin/dashboard',
                'GET api/v1/admin/summary' => 'admin/summary',
                'GET api/v1/admin/settings' => 'admin/settings',
                'PUT api/v1/admin/settings' => 'admin/update-settings',
                'POST api/v1/admin/exchange-rate' => 'admin/set-exchange-rate',
                'PUT api/v1/admin/exchange-rate/source' => 'admin/set-exchange-rate-source',
                'GET api/v1/exchange-rates/current' => 'exchange-rate/current',
                'GET api/v1/exchange-rates/history' => 'exchange-rate/history',
                'GET api/v1/platform/appearance' => 'appearance/index',
                'GET api/v1/platform/chart' => 'appearance/chart',
                'GET api/v1/notifications' => 'notification/index',
                'GET api/v1/notifications/unread-count' => 'notification/unread-count',
                'POST api/v1/notifications/read-all' => 'notification/read-all',
                'POST api/v1/notifications/<publicId:[0-9a-fA-F-]{36}>/read' => 'notification/read',
                'POST api/v1/registrations' => 'registration/create',
                'POST api/v1/beneficiaries' => 'beneficiary/create',
                'GET api/v1/beneficiaries' => 'beneficiary/index',
                'GET api/v1/beneficiaries/<publicId:[0-9a-fA-F-]{36}>' => 'beneficiary/view',
                'PUT api/v1/beneficiaries/<publicId:[0-9a-fA-F-]{36}>' => 'beneficiary/update',
'DELETE api/v1/beneficiaries/<publicId:[0-9a-fA-F-]{36}>' => 'beneficiary/delete',
                'GET api/v1/profile' => 'profile/view',
                'PUT api/v1/profile' => 'profile/update',
                'GET api/v1/kyc' => 'kyc/view',
                'POST api/v1/kyc/submit' => 'kyc/submit',
                'api/v1/kyc/documents' => 'kyc/upload-document',
                'GET api/v1/admin/kyc' => 'admin/kyc-index',
                'GET api/v1/admin/kyc/<publicId:[0-9a-fA-F-]{36}>/documents' => 'admin/kyc-documents',
                'GET api/v1/admin/kyc/documents/<publicId:[0-9a-fA-F-]{36}>' => 'admin/kyc-document',
                'POST api/v1/admin/kyc/<publicId:[0-9a-fA-F-]{36}>/review' => 'admin/kyc-review',
                'POST api/v1/remittances' => 'remittance/create',
                'GET api/v1/remittances' => 'remittance/index',
                'GET api/v1/remittances/<publicId:[0-9a-fA-F-]{36}>' => 'remittance/view',
                'POST api/v1/remittances/<publicId:[0-9a-fA-F-]{36}>/deposit' => 'funding/create-deposit',
                // Cualquier otro método responde 405 (JSON) en vez de 404.
                'api/v1/remittances/<publicId:[0-9a-fA-F-]{36}>/deposit' => 'funding/deposit-method-not-allowed',
                'POST api/v1/deposits/<publicId:[0-9a-fA-F-]{36}>/simulate-confirmation' => 'payment/simulate-confirm',
                'POST api/v1/deposits/<publicId:[0-9a-fA-F-]{36}>/report' => 'funding/report-deposit',
                // Retorno del pagador: re-consulta la API antes de registrarlo.
                'GET api/v1/payments/yookassa/return/<publicId:[0-9a-fA-F-]{36}>' => 'payment-return/yookassa',
                // Webhook público de la pasarela: autenticado por IP allowlist + re-consulta API.
                'POST api/v1/webhooks/yookassa' => 'webhook/yookassa',
                'POST api/v1/remittances/<publicId:[0-9a-fA-F-]{36}>/compliance-review' => 'compliance/review',
                'POST api/v1/remittances/<publicId:[0-9a-fA-F-]{36}>/payout' => 'payout/create',
                'POST api/v1/payouts/<publicId:[0-9a-fA-F-]{36}>/simulate-completion' => 'payout/simulate-complete',
                'POST api/v1/payouts/<publicId:[0-9a-fA-F-]{36}>/confirm-delivery' => 'payout/confirm-delivery',
                'POST api/v1/remittances/<publicId:[0-9a-fA-F-]{36}>/reconcile' => 'reconciliation/complete',
                'POST api/v1/quotes' => 'quote/create',
                'GET api/v1/quotes/<publicId:[0-9a-fA-F-]{36}>' => 'quote/view',
            ],
        ],
    ],
    'controllerNamespace' => 'app\\controllers',
];
