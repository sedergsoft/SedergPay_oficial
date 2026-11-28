<?php

declare(strict_types=1);

namespace app\Infrastructure\Payment\YooKassa;

use DomainException;

/**
 * Última barrera antes de cobrar en producción.
 *
 * `YOOKASSA_ENVIRONMENT=production` y unas credenciales válidas no bastan:
 * el método de fondeo debe llevar `production_enabled=true` en su
 * configuración. Ese flag solo lo pone el back-office de forma explícita.
 */
final class YooKassaProductionGate
{
    public const CONFIG_FLAG = 'production_enabled';

    /** @param mixed $configuration JSON, array o null */
    public static function assertMethodAllowed(string $environment, mixed $configuration): void
    {
        if ($environment !== 'production') {
            return;
        }

        if (self::flag($configuration) !== true) {
            throw new DomainException(
                'YooKassa production is not enabled for this payment method; set configuration.production_enabled=true explicitly'
            );
        }
    }

    /** @param mixed $configuration JSON, array o null */
    public static function flag(mixed $configuration): bool
    {
        if (is_string($configuration) && $configuration !== '') {
            $decoded = json_decode($configuration, true);
            if (is_string($decoded)) {
                $decoded = json_decode($decoded, true);
            }
            $configuration = is_array($decoded) ? $decoded : [];
        }

        return is_array($configuration)
            && ($configuration[self::CONFIG_FLAG] ?? false) === true;
    }

    /**
     * Decodifica `funding_payment_methods.configuration` sin importar si Yii
     * devolvió array, JSON o un JSON doblemente codificado.
     *
     * @return array<string,mixed>
     */
    public static function decode(mixed $configuration): array
    {
        if (is_array($configuration)) {
            return $configuration;
        }
        if (!is_string($configuration) || $configuration === '') {
            return [];
        }

        $decoded = json_decode($configuration, true);
        if (is_string($decoded)) {
            $decoded = json_decode($decoded, true);
        }

        return is_array($decoded) ? $decoded : [];
    }
}
