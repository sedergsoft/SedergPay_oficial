<?php

declare(strict_types=1);

namespace app\Infrastructure\Payment;

/**
 * Contrato para pagos alojados (redirect) en la pasarela.
 *
 * A diferencia de un QR, el pagador sale de SEDERG_PAY hacia la pasarela y
 * vuelve a `return_url`; la confirmación real llega por webhook o polling.
 */
interface HostedPaymentProvider
{
    /**
     * @param array<string,string|int|float|bool> $metadata
     * @return array{confirmation_url:string,provider_payment_id:string,expires_at:string,environment:string,payment_method:string}
     */
    public function createPayment(
        string $amount,
        string $currency,
        string $paymentReference,
        string $returnUrl,
        array $metadata = []
    ): array;
}
