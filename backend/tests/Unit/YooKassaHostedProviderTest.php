<?php

declare(strict_types=1);

namespace tests\Unit;

use app\Infrastructure\Payment\YooKassaHostedProvider;
use DomainException;
use PHPUnit\Framework\TestCase;
use tests\Unit\Support\FakeYooKassaGateway;

final class YooKassaHostedProviderTest extends TestCase
{
    public function testCreatesRedirectPayment(): void
    {
        $gateway = new FakeYooKassaGateway([
            'id' => 'pay-2',
            'status' => 'pending',
            'confirmation' => [
                'type' => 'redirect',
                'confirmation_url' => 'https://yoomoney.ru/checkout/payments/v2/contract?orderId=abc',
            ],
        ]);
        $provider = new YooKassaHostedProvider($gateway, 'sandbox', 'https://app.sedergpay.com/pago/retorno');

        $result = $provider->createPayment(
            '2500.00',
            'RUB',
            'PAY-CARD-1',
            'https://app.sedergpay.com/pago/retorno',
            ['deposit_public_id' => 'dep-1']
        );

        self::assertSame('https://yoomoney.ru/checkout/payments/v2/contract?orderId=abc', $result['confirmation_url']);
        self::assertSame('pay-2', $result['provider_payment_id']);
        self::assertSame('sandbox', $result['environment']);
        self::assertSame('bank_card', $result['payment_method']);

        $request = $gateway->calls[0];
        self::assertSame('PAY-CARD-1', $request['key']);
        self::assertSame('redirect', $request['payload']['confirmation']['type']);
        self::assertSame('https://app.sedergpay.com/pago/retorno', $request['payload']['confirmation']['return_url']);
        self::assertSame('dep-1', $request['payload']['metadata']['deposit_public_id']);
        self::assertSame('PAY-CARD-1', $request['payload']['metadata']['payment_reference']);
    }

    public function testUsesDefaultReturnUrlWhenRequestHasNone(): void
    {
        $gateway = new FakeYooKassaGateway([
            'id' => 'pay-3',
            'confirmation' => ['confirmation_url' => 'https://pay.example/redirect'],
        ]);
        $provider = new YooKassaHostedProvider($gateway, 'sandbox', 'https://app.sedergpay.com/back');

        $provider->createPayment('10.00', 'RUB', 'PAY-3', '');

        self::assertSame(
            'https://app.sedergpay.com/back',
            $gateway->calls[0]['payload']['confirmation']['return_url']
        );
    }

    public function testRejectsInsecureReturnUrl(): void
    {
        $this->expectException(DomainException::class);
        (new YooKassaHostedProvider(new FakeYooKassaGateway(), 'sandbox'))
            ->createPayment('10.00', 'RUB', 'PAY-1', 'http://example.com/back');
    }

    public function testRejectsNonRubCurrency(): void
    {
        $this->expectException(DomainException::class);
        (new YooKassaHostedProvider(new FakeYooKassaGateway(), 'sandbox', 'https://app.sedergpay.com/back'))
            ->createPayment('10.00', 'CUP', 'PAY-1', '');
    }

    public function testRejectsResponseWithoutHttpsConfirmationUrl(): void
    {
        $gateway = new FakeYooKassaGateway([
            'id' => 'pay-4',
            'confirmation' => ['confirmation_url' => 'http://insecure.example/pay'],
        ]);

        $this->expectException(DomainException::class);
        (new YooKassaHostedProvider($gateway, 'sandbox', 'https://app.sedergpay.com/back'))
            ->createPayment('10.00', 'RUB', 'PAY-4', '');
    }
}
