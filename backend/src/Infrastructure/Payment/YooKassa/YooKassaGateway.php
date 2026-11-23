<?php

declare(strict_types=1);

namespace app\Infrastructure\Payment\YooKassa;

/** Contrato mínimo de la API v3 de YooKassa que usa SEDERG_PAY. */
interface YooKassaGateway
{
    /** @param array<string,mixed> $payload
     *  @return array<string,mixed> */
    public function createPayment(array $payload, string $idempotenceKey): array;

    /** @return array<string,mixed> */
    public function getPayment(string $paymentId): array;

    /** @param array<string,mixed> $payload
     *  @return array<string,mixed> */
    public function createRefund(array $payload, string $idempotenceKey): array;

    /** @return array<string,mixed> */
    public function getRefund(string $refundId): array;

    /** @param array<string,mixed> $payload
     *  @return array<string,mixed> */
    public function createPayout(array $payload, string $idempotenceKey): array;
}
