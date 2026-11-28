<?php

declare(strict_types=1);

namespace tests\Unit;

use app\Infrastructure\Payment\YooKassa\YooKassaApiException;
use app\Infrastructure\Payment\YooKassa\YooKassaClient;
use app\Infrastructure\Payment\YooKassa\YooKassaConfig;
use app\Infrastructure\Payment\YooKassa\YooKassaTransientException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class YooKassaClientTest extends TestCase
{
    public function testCreatePaymentSendsBasicAuthIdempotenceKeyAndJsonBody(): void
    {
        $captured = [];
        $client = new YooKassaClient(
            $this->config(),
            function (string $method, string $url, array $headers, ?string $body) use (&$captured): array {
                $captured = compact('method', 'url', 'headers', 'body');

                return ['status' => 200, 'body' => '{"id":"pay-1","status":"pending"}'];
            }
        );

        $result = $client->createPayment([
            'amount' => ['value' => '100.00', 'currency' => 'RUB'],
            'confirmation' => ['type' => 'qr'],
        ], 'PAY-123456');

        self::assertSame('pay-1', $result['id']);
        self::assertSame('POST', $captured['method']);
        self::assertSame('https://api.yookassa.ru/v3/payments', $captured['url']);
        self::assertContains('Authorization: Basic ' . base64_encode('shop-1:secret-1'), $captured['headers']);
        self::assertContains('Idempotence-Key: PAY-123456', $captured['headers']);
        self::assertJsonStringEqualsJsonString(
            '{"amount":{"value":"100.00","currency":"RUB"},"confirmation":{"type":"qr"}}',
            (string) $captured['body']
        );
    }

    public function testGetPaymentUsesGetAndEscapesId(): void
    {
        $captured = [];
        $client = new YooKassaClient(
            $this->config(),
            function (string $method, string $url) use (&$captured): array {
                $captured = compact('method', 'url');

                return ['status' => 200, 'body' => '{"id":"pay 1","status":"succeeded"}'];
            }
        );

        $client->getPayment('pay 1');

        self::assertSame('GET', $captured['method']);
        self::assertSame('https://api.yookassa.ru/v3/payments/pay%201', $captured['url']);
    }

    public function testRetriesTransientServerErrors(): void
    {
        $calls = 0;
        $client = new YooKassaClient(
            $this->config(),
            function () use (&$calls): array {
                $calls++;

                return $calls === 1
                    ? ['status' => 503, 'body' => 'upstream unavailable']
                    : ['status' => 200, 'body' => '{"id":"pay-1"}'];
            }
        );

        $result = $client->createPayment(['amount' => ['value' => '1.00', 'currency' => 'RUB']], 'PAY-1');

        self::assertSame('pay-1', $result['id']);
        self::assertSame(2, $calls);
    }

    public function testBusinessErrorBecomesApiException(): void
    {
        $client = new YooKassaClient(
            $this->config(),
            fn (): array => [
                'status' => 400,
                'body' => '{"type":"error","code":"invalid_request","description":"Invalid amount","parameter":"amount"}',
            ]
        );

        try {
            $client->createPayment([], 'PAY-1');
            self::fail('Expected YooKassaApiException');
        } catch (YooKassaApiException $exception) {
            self::assertSame(400, $exception->httpStatus);
            self::assertSame('invalid_request', $exception->errorCode);
            self::assertSame('Invalid amount', $exception->getMessage());
            self::assertSame('amount', $exception->parameter);
        }
    }

    public function testPersistentTransientErrorIsNotSwallowed(): void
    {
        $client = new YooKassaClient(
            $this->config(),
            fn (): array => ['status' => 502, 'body' => 'bad gateway'],
            maxAttempts: 2
        );

        $this->expectException(YooKassaTransientException::class);
        $client->createPayment([], 'PAY-1');
    }

    public function testInvalidJsonResponseIsRejected(): void
    {
        $client = new YooKassaClient(
            $this->config(),
            fn (): array => ['status' => 200, 'body' => '<html>not json</html>']
        );

        $this->expectException(RuntimeException::class);
        $client->createPayment([], 'PAY-1');
    }

    public function testIdempotenceKeyLengthIsEnforced(): void
    {
        $client = new YooKassaClient($this->config());

        $this->expectException(\InvalidArgumentException::class);
        $client->createPayment([], str_repeat('x', 65));
    }

    private function config(): YooKassaConfig
    {
        return new YooKassaConfig('shop-1', 'secret-1', 'sandbox');
    }
}
