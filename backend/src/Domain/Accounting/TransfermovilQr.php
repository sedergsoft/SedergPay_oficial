<?php

declare(strict_types=1);

namespace app\Domain\Accounting;

use DomainException;

/**
 * Payload del QR de TransferMóvil/ETECSA para fondeos Cuba → Rusia.
 *
 * Formato base: TRANSFERMOVIL_ETECSA,TRANSFERENCIA,<cuenta CUP>,<teléfono de confirmación>
 * Formato extendido (prueba): TRANSFERMOVIL_ETECSA,TRANSFERENCIA,<cuenta>,<monto>,<moneda>,<móvil>
 * Cuenta y teléfono se toman de la configuración de la plataforma; monto/moneda de la remesa.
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

        $amount = $amount !== null ? trim($amount) : null;
        $currency = $currency !== null ? strtoupper(trim($currency)) : null;
        $hasAmount = $amount !== null && $amount !== '';
        $hasCurrency = $currency !== null && $currency !== '';

        if ($hasAmount) {
            if (preg_match('/^\d{1,12}(?:\.\d{1,2})?$/', $amount) !== 1 || (float) $amount <= 0) {
                throw new DomainException('El monto del QR debe ser un número positivo con hasta 2 decimales');
            }
        }
        if ($hasCurrency) {
            if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
                throw new DomainException('La moneda del QR debe ser un código ISO de 3 letras');
            }
        }

        // Formato base observado: cuenta,movil
        // Formato prueba solicitado: cuenta,monto,moneda,movil
        if ($hasAmount || $hasCurrency) {
            return self::PREFIX . ',' . self::OPERATION . ','
                . $cupAccountNumber . ','
                . ($hasAmount ? $amount : '') . ','
                . ($hasCurrency ? $currency : '') . ','
                . $confirmationPhone;
        }

        return self::PREFIX . ',' . self::OPERATION . ',' . $cupAccountNumber . ',' . $confirmationPhone;
    }
}
