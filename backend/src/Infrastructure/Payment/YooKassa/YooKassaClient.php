<?php

declare(strict_types=1);

namespace app\Infrastructure\Payment\YooKassa;

use Closure;
use RuntimeException;

/**
 * Cliente HTTP de la API v3 de YooKassa.
 *
 * Autenticación: HTTP Basic (shopId:secretKey).
 * Idempotencia: cabecera Idempotence-Key obligatoria en POST/DELETE.
 *
 * El transporte es inyectable para poder probar sin red.
 */
final class YooKassaClient implements YooKassaGateway
{
    /** @var Closure(string,string,array<int,string>,?string):array{status:int,body:string} */
    private readonly Closure $transport;

    /**
     * @param null|Closure(string,string,array<int,string>,?string):array{status:int,body:string} $transport
     */
    public function __construct(
        private readonly YooKassaConfig $config,
        ?Closure $transport = null,
        private readonly int $timeoutSeconds = 20,
        private readonly int $maxAttempts = 3
    ) {
        $this->transport = $transport ?? $this->defaultTransport(...);
    }

    public function createPayment(array $payload, string $idempotenceKey): array
    {
        return $this->request('POST', '/payments', $payload, $idempotenceKey);
    }

    public function getPayment(string $paymentId): array
    {
        return $this->request('GET', '/payments/' . rawurlencode($paymentId));
    }

    public function createRefund(array $payload, string $idempotenceKey): array
    {
        return $this->request('POST', '/refunds', $payload, $idempotenceKey);
    }

    public function getRefund(string $refundId): array
    {
        return $this->request('GET', '/refunds/' . rawurlencode($refundId));
    }

    public function createPayout(array $payload, string $idempotenceKey): array
    {
        return $this->request('POST', '/payouts', $payload, $idempotenceKey);
    }

    /** @param array<string,mixed>|null $payload
     *  @return array<string,mixed> */
    private function request(string $method, string $path, ?array $payload = null, ?string $idempotenceKey = null): array
    {
        if ($idempotenceKey !== null && ($idempotenceKey === '' || strlen($idempotenceKey) > 64)) {
            throw new \InvalidArgumentException('Idempotence-Key must contain between 1 and 64 characters');
        }

        $url = $this->config->apiBase . $path;
        $body = $payload === null ? null : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $headers = [
            'Authorization: Basic ' . base64_encode($this->config->shopId . ':' . $this->config->secretKey),
            'Accept: application/json',
            'Content-Type: application/json',
            'User-Agent: SEDERG_PAY/1.0',
        ];
        if ($idempotenceKey !== null) {
            $headers[] = 'Idempotence-Key: ' . $idempotenceKey;
        }

        $attempt = 0;
        while (true) {
            $attempt++;
            try {
                $response = ($this->transport)($method, $url, $headers, $body);
            } catch (YooKassaTransientException $exception) {
                if ($attempt >= $this->maxAttempts) {
                    throw $exception;
                }
                usleep(100_000 * $attempt);
                continue;
            }

            $status = $response['status'];
            if ($status >= 200 && $status < 300) {
                return $this->decode($response['body'], $status);
            }

            if (in_array($status, [429, 500, 502, 503, 504], true)) {
                if ($attempt < $this->maxAttempts) {
                    usleep(100_000 * $attempt);
                    continue;
                }

                throw new YooKassaTransientException(
                    sprintf('YooKassa transient HTTP error %d', $status),
                    $status
                );
            }

            throw $this->apiException($status, $response['body']);
        }
    }

    /** @return array<string,mixed> */
    private function decode(string $body, int $status): array
    {
        $body = trim($body);
        if ($body === '') {
            return [];
        }

        try {
            $decoded = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RuntimeException(
                sprintf('Invalid JSON from YooKassa (HTTP %d)', $status),
                $status,
                $exception
            );
        }

        if (!is_array($decoded)) {
            throw new RuntimeException(sprintf('Unexpected YooKassa response shape (HTTP %d)', $status));
        }

        return $decoded;
    }

    private function apiException(int $status, string $body): YooKassaApiException
    {
        $error = [];
        try {
            $decoded = json_decode(trim($body), true, 16, JSON_THROW_ON_ERROR);
            $error = is_array($decoded) ? $decoded : [];
        } catch (\JsonException) {
            // La API puede devolver HTML o texto plano en errores de proxy.
        }

        $code = (string) ($error['code'] ?? '');
        $description = (string) ($error['description'] ?? '');
        $parameter = (string) ($error['parameter'] ?? '');
        $message = $description !== '' ? $description : sprintf('YooKassa rejected the request (HTTP %d)', $status);

        return new YooKassaApiException($message, $status, $code, $description, $parameter);
    }

    /** @return array{status:int,body:string} */
    private function defaultTransport(string $method, string $url, array $headers, ?string $body): array
    {
        if (function_exists('curl_init')) {
            return $this->curlTransport($method, $url, $headers, $body);
        }

        return $this->streamTransport($method, $url, $headers, $body);
    }

    /** @return array{status:int,body:string} */
    private function curlTransport(string $method, string $url, array $headers, ?string $body): array
    {
        $handle = curl_init($url);
        if ($handle === false) {
            throw new YooKassaTransientException('Unable to initialize the YooKassa HTTP client');
        }

        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }

        $result = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);

        if ($result === false || $status === 0) {
            throw new YooKassaTransientException('YooKassa transport error: ' . ($error !== '' ? $error : 'no response'));
        }

        return ['status' => $status, 'body' => (string) $result];
    }

    /** @return array{status:int,body:string} */
    private function streamTransport(string $method, string $url, array $headers, ?string $body): array
    {
        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'content' => $body ?? '',
                'timeout' => $this->timeoutSeconds,
                'ignore_errors' => true,
                'follow_location' => 0,
            ],
        ]);

        $result = @file_get_contents($url, false, $context);
        if ($result === false) {
            throw new YooKassaTransientException('YooKassa transport error: request failed');
        }

        $status = 0;
        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $matches) === 1) {
                $status = (int) $matches[1];
            }
        }
        if ($status === 0) {
            throw new YooKassaTransientException('YooKassa transport error: missing HTTP status');
        }

        return ['status' => $status, 'body' => $result];
    }
}
