<?php

declare(strict_types=1);

namespace app\Infrastructure\Payment\YooKassa;

use RuntimeException;

/**
 * Fallo transitorio (red, timeout, HTTP 429 o 5xx).
 *
 * El llamador puede reintentar con la misma Idempotence-Key.
 */
final class YooKassaTransientException extends RuntimeException
{
}
