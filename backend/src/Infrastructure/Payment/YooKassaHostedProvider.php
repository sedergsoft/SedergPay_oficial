<?php

declare(strict_types=1);

namespace app\Infrastructure\Payment;

use app\Infrastructure\Payment\YooKassa\YooKassaConfig;
use app\Infrastructure\Payment\YooKassa\YooKassaGateway;
use app\Infrastructure\Payment\YooKassa\YooKassaMoney;
use DomainException;

/**
 * Pago alojado (tarjeta, YuMoney, SberPay, T-Pay, Alfa Pay) vía redirect.
 *
 * La pasarela devuelve una `confirmation_url`; el estado final SIEMPRE se
 * confirma por webhook o consultando `GET /v3/payments/{id}`.
 */
final class YooKassaHostedProvider implements HostedPaymentProvider
{
    public function __construct(
        private readonly YooKassaGateway $gateway,
        private readonly string $environment,
        private readonly string $defaultReturnUrl = ''
    ) {
    }

    public function createPayment(
        string $amount,
        string $currency,
        string $paymentReference,
        string $returnUrl,
        array $metadata = []
    ): array {
        if ($currency !== 'RUB') {
            throw new DomainException('YooKassa hosted payments accept RUB only');
        }
        if ($paymentReference === '') {
            throw new DomainException('Invalid YooKassa payment reference');
        }

        $returnUrl = trim($returnUrl) !== '' ? trim($returnUrl) : $this->defaultReturnUrl;
        if ($returnUrl === '' || !YooKassaConfig::isAllowedReturnUrl($returnUrl)) {
            throw new DomainException('A valid HTTPS return_url is required for hosted payments');
        }

        $cleanMetadata = ['payment_reference' => $paymentReference];
        foreach ($metadata as $key => $value) {
            if (is_scalar($value)) {
                $cleanMetadata[(string) $key] = (string) $value;
            }
        }

        $payment = $this->gateway->createPayment([
            'amount' => ['value' => YooKassaMoney::format($amount), 'currency' => 'RUB'],
            'capture' => true,
            'confirmation' => ['type' => 'redirect', 'return_url' => $returnUrl],
            'description' => 'Remesa SEDERG_PAY ' . $paymentReference,
            'metadata' => $cleanMetadata,
        ], $paymentReference);

        $confirmationUrl = $payment['confirmation']['confirmation_url'] ?? null;
        $paymentId = $payment['id'] ?? null;
        if (!is_string($confirmationUrl) || !str_starts_with($confirmationUrl, 'https://')) {
            throw new DomainException('YooKassa did not return a valid confirmation_url');
        }
        if (!is_string($paymentId) || $paymentId === '') {
            throw new DomainException('YooKassa did not return a payment id');
        }

        return [
            'confirmation_url' => $confirmationUrl,
            'provider_payment_id' => $paymentId,
            'expires_at' => (new \DateTimeImmutable('+24 hours'))->format(DATE_ATOM),
            'environment' => $this->environment,
            'payment_method' => 'bank_card',
        ];
    }
}
