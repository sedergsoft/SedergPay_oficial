<?php

declare(strict_types=1);

namespace tests\Unit;

use app\Infrastructure\Payment\FundingPaymentProviderFactory;
use app\Infrastructure\Payment\GenericSandboxQrProvider;
use app\Infrastructure\Payment\SbpPersonalQrProvider;
use app\Infrastructure\Payment\SbpSandboxQrProvider;
use app\Infrastructure\Payment\YooKassa\YooKassaConfig;
use app\Infrastructure\Payment\YooKassaHostedProvider;
use app\Infrastructure\Payment\YooKassaSbpQrProvider;
use DomainException;
use PHPUnit\Framework\TestCase;

final class FundingPaymentProviderFactoryTest extends TestCase
{
    public function testResolvesOnlyKnownSandboxProviders(): void
    {
        $factory = new FundingPaymentProviderFactory();
        self::assertInstanceOf(SbpSandboxQrProvider::class, $factory->create('sbp_c2b_sandbox', 'sandbox'));
        self::assertInstanceOf(GenericSandboxQrProvider::class, $factory->create('sedergpay_sandbox', 'sandbox'));
    }

    public function testResolvesSbpPersonToPersonSandboxProvider(): void
    {
        $factory = new FundingPaymentProviderFactory();
        self::assertInstanceOf(SbpPersonalQrProvider::class, $factory->createPersonalQr('sbp_c2p_sandbox', 'sandbox'));
    }

    public function testRejectsProductionForPersonalProvider(): void
    {
        $this->expectException(DomainException::class);
        (new FundingPaymentProviderFactory())->createPersonalQr('sbp_c2p_sandbox', 'production');
    }

    public function testRejectsUnknownPersonalProvider(): void
    {
        $this->expectException(DomainException::class);
        (new FundingPaymentProviderFactory())->createPersonalQr('unknown', 'sandbox');
    }

    public function testRejectsProductionUntilContractAdapterExists(): void
    {
        $this->expectException(DomainException::class);
        (new FundingPaymentProviderFactory())->create('sbp_c2b_sandbox', 'production');
    }

    public function testRejectsUnknownProvider(): void
    {
        $this->expectException(DomainException::class);
        (new FundingPaymentProviderFactory())->create('unknown', 'sandbox');
    }

    public function testCubaSandboxPayloadRemainsNonRoutable(): void
    {
        $result = (new GenericSandboxQrProvider())->createDynamicQr('2500.00', 'CUP', 'PAY-CU-001', '2026-11-04 12:00:00', 'SEDERG_PAY');
        self::assertStringStartsWith('sedergpay-sandbox://cuba-instant-qr?', $result['payload']);
        self::assertSame('sandbox', $result['environment']);
    }

    public function testResolvesYooKassaProvidersWhenEnvironmentMatches(): void
    {
        $factory = new FundingPaymentProviderFactory(new YooKassaConfig('shop-1', 'secret-1', 'sandbox'));

        self::assertInstanceOf(YooKassaSbpQrProvider::class, $factory->create('yookassa', 'sandbox'));
        self::assertInstanceOf(YooKassaHostedProvider::class, $factory->createHosted('yookassa', 'sandbox'));
    }

    public function testRejectsEnvironmentMismatchForYooKassa(): void
    {
        $factory = new FundingPaymentProviderFactory(new YooKassaConfig('shop-1', 'secret-1', 'sandbox'));

        $this->expectException(DomainException::class);
        $factory->create('yookassa', 'production');
    }

    public function testRejectsUnknownHostedProvider(): void
    {
        $factory = new FundingPaymentProviderFactory(new YooKassaConfig('shop-1', 'secret-1', 'sandbox'));

        $this->expectException(DomainException::class);
        $factory->createHosted('sbp_c2b_sandbox', 'sandbox');
    }
}
