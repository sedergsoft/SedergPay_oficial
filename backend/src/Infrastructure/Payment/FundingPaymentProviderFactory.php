<?php

declare(strict_types=1);

namespace app\Infrastructure\Payment;

use app\Infrastructure\Payment\YooKassa\YooKassaClient;
use app\Infrastructure\Payment\YooKassa\YooKassaConfig;
use DomainException;

/**
 * Selects a payment provider explicitly by code and environment.
 *
 * Los providers de sandbox siguen bloqueados en producción hasta que exista
 * contrato. YooKassa se habilita solo si el entorno solicitado coincide con la
 * configuración del proceso (`YOOKASSA_ENVIRONMENT`), de modo que unas
 * credenciales de prueba nunca puedan usarse contra producción.
 */
final class FundingPaymentProviderFactory
{
    public function __construct(private readonly ?YooKassaConfig $yooKassaConfig = null)
    {
    }

    public function create(string $providerCode, string $environment): DynamicQrProvider
    {
        if ($providerCode === 'yookassa') {
            $config = $this->yooKassaConfig($environment);

            return new YooKassaSbpQrProvider(new YooKassaClient($config), $config->environment);
        }

        if ($environment !== 'sandbox') {
            throw new DomainException('Production payment providers are not configured until the bank contract is validated');
        }

        return match ($providerCode) {
            'sbp_c2b_sandbox' => new SbpSandboxQrProvider(),
            'sedergpay_sandbox' => new GenericSandboxQrProvider(),
            default => throw new DomainException('Unsupported or unconfigured funding provider'),
        };
    }

    public function createHosted(string $providerCode, string $environment): HostedPaymentProvider
    {
        if ($providerCode !== 'yookassa') {
            throw new DomainException('Unsupported or unconfigured hosted funding provider');
        }

        $config = $this->yooKassaConfig($environment);

        return new YooKassaHostedProvider(
            new YooKassaClient($config),
            $config->environment,
            $config->returnUrl
        );
    }

    public function createPersonalQr(string $providerCode, string $environment): PersonalQrProvider
    {
        if ($environment !== 'sandbox') {
            throw new DomainException('Production payment providers are not configured until the bank contract is validated');
        }

        return match ($providerCode) {
            'sbp_c2p_sandbox' => new SbpPersonalQrProvider(),
            default => throw new DomainException('Unsupported or unconfigured funding provider'),
        };
    }

    private function yooKassaConfig(string $environment): YooKassaConfig
    {
        $config = $this->yooKassaConfig ?? YooKassaConfig::fromEnv();
        if ($environment !== $config->environment) {
            throw new DomainException(sprintf(
                'YooKassa is configured for "%s" but the requested environment is "%s"',
                $config->environment,
                $environment
            ));
        }

        return $config;
    }
}
