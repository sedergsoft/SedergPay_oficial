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
    /** Escape explícito para fases de prueba con una tienda `test_` en producción. */
    public const ENV_ALLOW_TEST_KEYS = 'YOOKASSA_ALLOW_TEST_KEYS';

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
        // Una clave `test_` pertenece a una tienda de prueba: con
        // YOOKASSA_ENVIRONMENT=production el catálogo se anuncia como real pero
        // el dinero no se mueve. Fallar aquí evita un "funciona en pruebas" que
        // en producción deja pagos sin cobrar. El escape existe solo para la
        // fase de validación documentada en docs/yookassa-integration.md §12.6.
        if (
            $this->environment === 'production'
            && self::isTestSecretKey($this->secretKey)
            && !self::allowsTestKeysInProduction()
        ) {
            throw new DomainException(
                'YOOKASSA_SECRET_KEY is a test key but YOOKASSA_ENVIRONMENT=production; '
                . 'use the live key or set YOOKASSA_ALLOW_TEST_KEYS=1 for a controlled test phase'
            );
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

    /**
     * Motivos por los que `fromEnv()` fallaría, sin exponer ningún valor.
     *
     * Permite que el 503 y el diagnóstico digan qué variable falta en lugar de
     * un "no está configurado" genérico que obliga a bucear en los logs.
     *
     * @return list<string>
     */
    public static function configurationProblems(): array
    {
        $problems = [];
        if (trim((string) getenv(self::ENV_SHOP_ID)) === '') {
            $problems[] = 'falta YOOKASSA_SHOP_ID';
        }
        if (trim((string) getenv(self::ENV_SECRET_KEY)) === '') {
            $problems[] = 'falta YOOKASSA_SECRET_KEY';
        }
        $apiBase = trim((string) (getenv(self::ENV_API_BASE) ?: 'https://api.yookassa.ru/v3'));
        if (!str_starts_with($apiBase, 'https://')) {
            $problems[] = 'YOOKASSA_API_BASE debe usar HTTPS';
        }
        try {
            $environment = self::environmentFromEnv();
        } catch (DomainException) {
            $problems[] = 'YOOKASSA_ENVIRONMENT debe ser "sandbox" o "production"';
            $environment = null;
        }
        if (
            $environment === 'production'
            && self::usesTestSecretKey()
            && !self::allowsTestKeysInProduction()
        ) {
            $problems[] = 'YOOKASSA_SECRET_KEY es una clave test_ con YOOKASSA_ENVIRONMENT=production; '
                . 'usa la clave real o define YOOKASSA_ALLOW_TEST_KEYS=1 para una fase de prueba controlada';
        }

        return $problems;
    }

    /**
     * Una clave que empieza por `test_` pertenece a una tienda de prueba:
     * la API responde, pero no se mueve dinero real.
     */
    public static function usesTestSecretKey(): bool
    {
        return self::isTestSecretKey(trim((string) getenv(self::ENV_SECRET_KEY)));
    }

    public static function isTestSecretKey(string $secretKey): bool
    {
        return str_starts_with(trim($secretKey), 'test_');
    }

    /**
     * Escape explícito para validar la integración con una tienda `test_`
     * mientras no exista la clave real. Sin él, producción exige clave live.
     */
    public static function allowsTestKeysInProduction(): bool
    {
        $value = strtolower(trim((string) getenv(self::ENV_ALLOW_TEST_KEYS)));

        return in_array($value, ['1', 'true', 'yes', 'on'], true);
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
