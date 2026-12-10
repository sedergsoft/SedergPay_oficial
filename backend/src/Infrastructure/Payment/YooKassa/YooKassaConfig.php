<?php

declare(strict_types=1);

namespace app\Infrastructure\Payment\YooKassa;

use DomainException;

/**
 * Configuración de YooKassa leída del entorno.
 *
 * El secretKey NUNCA se persiste en la base de datos: `bank_connections`
 * solo guarda referencias al gestor de secretos (ver
 * backend/docs/payment-provider-integration-readiness.md).
 */
final class YooKassaConfig
{
    public const ENV_SHOP_ID = 'YOOKASSA_SHOP_ID';
    public const ENV_SECRET_KEY = 'YOOKASSA_SECRET_KEY';
    public const ENV_ENVIRONMENT = 'YOOKASSA_ENVIRONMENT';
    public const ENV_API_BASE = 'YOOKASSA_API_BASE';
    public const ENV_RETURN_URL = 'YOOKASSA_RETURN_URL';
    public const ENV_WEBHOOK_IP_CHECK = 'YOOKASSA_WEBHOOK_IP_CHECK';

    public function __construct(
        public readonly string $shopId,
        public readonly string $secretKey,
        public readonly string $environment = 'sandbox',
        public readonly string $apiBase = 'https://api.yookassa.ru/v3',
        public readonly string $returnUrl = ''
    ) {
        if (!in_array($this->environment, ['sandbox', 'production'], true)) {
            throw new DomainException('YOOKASSA_ENVIRONMENT must be "sandbox" or "production"');
        }
        if (!str_starts_with($this->apiBase, 'https://')) {
            throw new DomainException('YOOKASSA_API_BASE must use HTTPS');
        }
        if ($this->shopId === '' || $this->secretKey === '') {
            throw new DomainException('YooKassa credentials are not configured');
        }
        if ($this->returnUrl !== '' && !self::isAllowedReturnUrl($this->returnUrl)) {
            throw new DomainException('YOOKASSA_RETURN_URL must be an absolute HTTPS URL');
        }
    }

    public static function fromEnv(): self
    {
        return new self(
            trim((string) getenv(self::ENV_SHOP_ID)),
            trim((string) getenv(self::ENV_SECRET_KEY)),
            self::environmentFromEnv(),
            rtrim(trim((string) (getenv(self::ENV_API_BASE) ?: 'https://api.yookassa.ru/v3')), '/'),
            trim((string) getenv(self::ENV_RETURN_URL))
        );
    }

    /**
     * Entorno operativo del proceso, independiente de que existan credenciales.
     *
     * Se usa también para decidir qué cuentas/conexiones son visibles antes de
     * construir el cliente HTTP. Debe coincidir con el entorno que usará el
     * proveedor; de lo contrario el catálogo y la creación del pago discrepan.
     */
    public static function environmentFromEnv(): string
    {
        $environment = strtolower(trim((string) (getenv(self::ENV_ENVIRONMENT) ?: 'sandbox')));
        if (!in_array($environment, ['sandbox', 'production'], true)) {
            throw new DomainException('YOOKASSA_ENVIRONMENT must be "sandbox" or "production"');
        }

        return $environment;
    }

    public function isProduction(): bool
    {
        return $this->environment === 'production';
    }

    /**
     * En desarrollo se permite localhost para probar el retorno; en cualquier
     * otro caso solo HTTPS, porque YooKassa redirige al pagador a esa URL.
     */
    public static function isAllowedReturnUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        if (strtolower($parts['scheme']) === 'https') {
            return true;
        }

        return strtolower($parts['scheme']) === 'http'
            && in_array(strtolower($parts['host']), ['localhost', '127.0.0.1', '[::1]'], true);
    }
}
