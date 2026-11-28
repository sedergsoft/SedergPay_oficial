<?php

declare(strict_types=1);

namespace tests\Unit\Support;

use app\Infrastructure\Payment\YooKassa\YooKassaGateway;

/** Doble de prueba sin red para la API de YooKassa. */
final class FakeYooKassaGateway implements YooKassaGateway
{
    /** @var list<array{method:string,payload:array<string,mixed>,key:?string}> */
    public array $calls = [];

    /**
     * @param array<string,mixed> $paymentResponse
     * @param array<string,mixed> $refundResponse
     */
    public function __construct(
        private array $paymentResponse = [],
        private array $refundResponse = []
    ) {
    }

    public function createPayment(array $payload, string $idempotenceKey): array
    {
        $this->calls[] = ['method' => 'createPayment', 'payload' => $payload, 'key' => $idempotenceKey];

        return $this->paymentResponse;
    }

    public function getPayment(string $paymentId): array
    {
        $this->calls[] = ['method' => 'getPayment', 'payload' => ['id' => $paymentId], 'key' => null];

        return $this->paymentResponse;
    }

    public function createRefund(array $payload, string $idempotenceKey): array
    {
        $this->calls[] = ['method' => 'createRefund', 'payload' => $payload, 'key' => $idempotenceKey];

        return $this->refundResponse;
    }

    public function getRefund(string $refundId): array
    {
        $this->calls[] = ['method' => 'getRefund', 'payload' => ['id' => $refundId], 'key' => null];

        return $this->refundResponse;
    }

    public function createPayout(array $payload, string $idempotenceKey): array
    {
        $this->calls[] = ['method' => 'createPayout', 'payload' => $payload, 'key' => $idempotenceKey];

        return [];
    }
}
