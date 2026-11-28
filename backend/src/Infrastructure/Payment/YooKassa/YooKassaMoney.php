<?php

declare(strict_types=1);

namespace app\Infrastructure\Payment\YooKassa;

use DomainException;

/** Normaliza importes monetarios al formato que exige la API (dos decimales). */
final class YooKassaMoney
{
    public static function format(string $amount): string
    {
        $amount = trim($amount);
        if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $amount) || bccomp($amount, '0', 2) <= 0) {
            throw new DomainException('YooKassa amount must be a positive number with at most two decimals');
        }

        return bcadd($amount, '0', 2);
    }
}
