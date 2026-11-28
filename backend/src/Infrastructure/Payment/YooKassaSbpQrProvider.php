<?php

declare(strict_types=1);

namespace app\Infrastructure\Payment;

use app\Infrastructure\Payment\YooKassa\YooKassaGateway;
use app\Infrastructure\Payment\YooKassa\YooKassaMoney;
use DomainException;

/**
 * QR dinámico de СБП emitido por YooKassa.
 *
 * El payload se devuelve tal cual lo entrega la API
 * (`confirmation.confirmation_data`); SEDERG_PAY no inventa el formato.
 */
final class YooKassaSbpQrProvider implements SbpC2bQrProvider
{
    public function __construct(
        private readonly YooKassaGateway $gateway,
        private readonly string $environment
    ) {
    }

    public function createDynamicQr(
        string $amount,
        string $currency,
        string $paymentReference,
        string $expiresAt,
        string $merchantReference
    ): array {
        if ($currency !== 'RUB') {
            throw new DomainException('YooKassa SBP accepts RUB only');
        }
        if ($paymentReference === '' || $merchantReference !== 'SEDERG_PAY') {
            throw new DomainException('Invalid YooKassa payment or merchant reference');
        }

        $payment = $this->gateway->createPayment([
            'amount' => ['value' => YooKassaMoney::format($amount), 'currency' => 'RUB'],
            'capture' => true,
            'payment_method_data' => ['type' => 'sbp'],
            'confirmation' => ['type' => 'qr'],
            'description' => 'Remesa SEDERG_PAY ' . $paymentReference,
            'metadata' => [
                'payment_reference' => $paymentReference,
                'merchant' => $merchantReference,
                'rail' => 'sbp_c2b',
            ],
        ], $paymentReference);

        $payload = $payment['confirmation']['confirmation_data'] ?? null;
        $paymentId = $payment['id'] ?? null;
        if (!is_string($payload) || $payload === '') {
            throw new DomainException('YooKassa did not return an SBP QR payload');
        }
        if (!is_string($paymentId) || $paymentId === '') {
            throw new DomainException('YooKassa did not return a payment id');
        }

        return [
            'payload' => $payload,
            'provider_payment_id' => $paymentId,
            'expires_at' => $expiresAt,
            'environment' => $this->environment,
        ];
    }
}
