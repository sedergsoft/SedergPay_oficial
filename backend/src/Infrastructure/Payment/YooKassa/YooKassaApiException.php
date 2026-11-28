<?php

declare(strict_types=1);

namespace app\Infrastructure\Payment\YooKassa;

use RuntimeException;

/**
 * Error de negocio devuelto por la API de YooKassa (HTTP 4xx).
 *
 * No se reintenta: el pago fue rechazado o la petición es inválida.
 */
final class YooKassaApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $httpStatus = 0,
        public readonly string $errorCode = '',
        public readonly string $errorDescription = '',
        public readonly string $parameter = ''
    ) {
        parent::__construct($message, $httpStatus);
    }
}
