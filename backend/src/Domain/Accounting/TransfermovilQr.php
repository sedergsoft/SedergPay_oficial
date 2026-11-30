<?php

declare(strict_types=1);

namespace app\Domain\Accounting;

use DomainException;

/**
 * Payload del QR de TransferMóvil/ETECSA para fondeos Cuba → Rusia.
 *
 * Formato base: TRANSFERMOVIL_ETECSA,TRANSFERENCIA,<cuenta CUP>,<teléfono de confirmación>
 * Formato extendido (prueba): agrega monto y moneda de la remesa.
 * Cuenta y teléfono se toman de la configuración de la plataforma.
 */
final class TransfermovilQr
{
    public const PREFIX = 'TRANSFERMOVIL_ETECSA';
    public const OPERATION = 'TRANSFERENCIA';

    public static function build(
        string $cupAccountNumber,
        string $confirmationPhone,
        ?string $amount = null,
        ?string $currency = null
    ): string {
        if (preg_match('/^\d{16}$/', $cupAccountNumber) !== 1) {
            throw new DomainException('La cuenta CUP debe tener exactamente 16 dígitos');
        }
        if (preg_match('/^\d{8}$/', $confirmationPhone) !== 1) {
            throw new DomainException('El teléfono de confirmación debe tener exactamente 8 dígitos');
        }

        $payload = self::PREFIX . ',' . self::OPERATION . ',' . $cupAccountNumber . ',' . $confirmationPhone;

        $amount = $amount !== null ? trim($amount) : null;
        $currency = $currency !== null ? strtoupper(trim($currency)) : null;

        if ($amount !== null && $amount !== '') {
            if (preg_match('/^\d{1,12}(?:\.\d{1,2})?$/', $amount) !== 1 || (float) $amount <= 0) {
                throw new DomainException('El monto del QR debe ser un número positivo con hasta 2 decimales');
            }
            $payload .= ',' . $amount;
        }

        if ($currency !== null && $currency !== '') {
            if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
                throw new DomainException('La moneda del QR debe ser un código ISO de 3 letras');
            }
            $payload .= ',' . $currency;
        }

        return $payload;
    }
}
