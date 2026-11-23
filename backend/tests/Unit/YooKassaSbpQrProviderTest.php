<?php

declare(strict_types=1);

namespace tests\Unit;

use app\Infrastructure\Payment\YooKassaSbpQrProvider;
use DomainException;
use PHPUnit\Framework\TestCase;
use tests\Unit\Support\FakeYooKassaGateway;

final class YooKassaSbpQrProviderTest extends TestCase
{
    public function testCreatesSbpQrFromProviderPayload(): void
    {
        $gateway = new FakeYooKassaGateway([
            'id' => 'pay-1',
            'status' => 'pending',
            'confirmation' => ['type' => 'qr', 'confirmation_data' => 'https://qr.nspk.ru/AS1000TEST'],
        ]);
        $provider = new YooKassaSbpQrProvider($gateway, 'sandbox');

        $result = $provider->createDynamicQr('15000.00', 'RUB', 'PAY-ABC123', '2026-11-24 12:00:00', 'SEDERG_PAY');

        self::assertSame('https://qr.nspk.ru/AS1000TEST', $result['payload']);
        self::assertSame('pay-1', $result['provider_payment_id']);
        self::assertSame('sandbox', $result['environment']);
        self::assertSame('2026-11-24 12:00:00', $result['expires_at']);

        $request = $gateway->calls[0];
        self::assertSame('createPayment', $request['method']);
        self::assertSame('PAY-ABC123', $request['key']);
        self::assertSame(['type' => 'sbp'], $request['payload']['payment_method_data']);
        self::assertSame(['type' => 'qr'], $request['payload']['confirmation']);
        self::assertSame('15000.00', $request['payload']['amount']['value']);
        self::assertSame('RUB', $request['payload']['amount']['currency']);
        self::assertSame('PAY-ABC123', $request['payload']['metadata']['payment_reference']);
    }

    public function testRejectsNonRubCurrency(): void
    {
        $this->expectException(DomainException::class);
        (new YooKassaSbpQrProvider(new FakeYooKassaGateway(), 'sandbox'))
            ->createDynamicQr('100.00', 'CUP', 'PAY-1', '2026-11-24 12:00:00', 'SEDERG_PAY');
    }

    public function testRejectsInvalidAmount(): void
    {
        $this->expectException(DomainException::class);
        (new YooKassaSbpQrProvider(new FakeYooKassaGateway(), 'sandbox'))
            ->createDynamicQr('0', 'RUB', 'PAY-1', '2026-11-24 12:00:00', 'SEDERG_PAY');
    }

    public function testRejectsUnknownMerchant(): void
    {
        $this->expectException(DomainException::class);
        (new YooKassaSbpQrProvider(new FakeYooKassaGateway(), 'sandbox'))
            ->createDynamicQr('100.00', 'RUB', 'PAY-1', '2026-11-24 12:00:00', 'OTHER');
    }

    public function testRejectsResponseWithoutQrPayload(): void
    {
        $gateway = new FakeYooKassaGateway(['id' => 'pay-1', 'status' => 'pending']);

        $this->expectException(DomainException::class);
        (new YooKassaSbpQrProvider($gateway, 'sandbox'))
            ->createDynamicQr('100.00', 'RUB', 'PAY-1', '2026-11-24 12:00:00', 'SEDERG_PAY');
    }
}
