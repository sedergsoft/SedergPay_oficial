<?php

declare(strict_types=1);

namespace app\Domain\Accounting;

use DomainException;

/**
 *Payload del QR de TransferMóvil/ETECSA para fondeos Cuba → Rusia.
 *
 * Formato: TRANSFERMOVIL_ETECSA,TRANSFERENCIA,<cuenta CUP>,<teléfono de confirmación>
 * La cuenta son 16 dígitos y el teléfono cubano de la plataforma, 8 dígitos.
 */
final class TransfermovilQr
{
    public const PREFIX = 'TRANSFERMOVIL_ETECSA';
    public const OPERATION = 'TRANSFERENCIA';

    public static function build(string $cupAccountNumber, string $confirmationPhone): string
    {
        if (preg_match('/^\d{16}$/', $cupAccountNumber) !== 1) {
            throw new DomainException('La cuenta CUP debe tener exactamente 16 dígitos');
        }
        if (preg_match('/^\d{8}$/', $confirmationPhone) !== 1) {
            throw new DomainException('El teléfono de confirmación debe tener exactamente 8 dígitos');
        }

        return self::PREFIX . ',' . self::OPERATION . ',' . $cupAccountNumber . ',' . $confirmationPhone;
    }
}
