<?php

declare(strict_types=1);

namespace app\Domain\Accounting;

use DomainException;

/**
 * Generación de payloads QR compatibles con la APK oficial de Transfermóvil.
 *
 * Formatos soportados (evidencia APK):
 * - transfermovil_etecsa: TRANSFERMOVIL_ETECSA,TRANSFERENCIA,cuenta[,monto,moneda],movil
 * - tm_json: JSON con id_transaccion, importe, moneda, numero_proveedor, version
 * - tm_plain: texto plano 5 campos: cuenta,importe,moneda,numero_proveedor,version
 */
final class TransfermovilQr
{
    public const PREFIX = 'TRANSFERMOVIL_ETECSA';
    public const OPERATION = 'TRANSFERENCIA';

    public const FORMAT_TRANSFERMOVIL_ETECSA = 'transfermovil_etecsa';
    public const FORMAT_TM_JSON = 'tm_json';
    public const FORMAT_TM_PLAIN = 'tm_plain';

    public const FORMATS = [
        self::FORMAT_TRANSFERMOVIL_ETECSA,
        self::FORMAT_TM_JSON,
        self::FORMAT_TM_PLAIN,
    ];

    public static function build(
        string $cupAccountNumber,
        string $confirmationPhone,
        ?string $amount = null,
        ?string $currency = null,
        string $format = self::FORMAT_TRANSFERMOVIL_ETECSA,
        ?string $providerNumber = null,
        string $version = '1'
    ): string {
        $cupAccountNumber = preg_replace('/\D/', '', $cupAccountNumber) ?? '';
        if (preg_match('/^\d{16}$/', $cupAccountNumber) !== 1) {
            throw new DomainException('La cuenta CUP debe tener exactamente 16 dígitos');
        }

        $confirmationPhone = preg_replace('/\D/', '', $confirmationPhone) ?? '';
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

        $providerNumber = $providerNumber !== null ? preg_replace('/\D/', '', $providerNumber) ?? '' : '';
        if ($providerNumber !== '' && preg_match('/^\d{1,12}$/', $providerNumber) !== 1) {
            throw new DomainException('El número de proveedor Transfermóvil debe ser un entero de 1 a 12 dígitos');
        }
        $providerNumber = $providerNumber !== '' ? (string) ((int) $providerNumber) : '';

        $version = trim($version);
        if ($version === '' || preg_match('/^[A-Za-z0-9_.-]{1,10}$/', $version) !== 1) {
            $version = '1';
        }

        $format = strtolower(trim($format));
        if (!in_array($format, self::FORMATS, true)) {
            $format = self::FORMAT_TRANSFERMOVIL_ETECSA;
        }

        if ($format === self::FORMAT_TM_JSON) {
            return self::buildJson($cupAccountNumber, $amount, $currency, $providerNumber, $version);
        }
        if ($format === self::FORMAT_TM_PLAIN) {
            return self::buildPlain($cupAccountNumber, $amount, $currency, $providerNumber, $version);
        }

        return self::buildTransfermovilEtecsa($cupAccountNumber, $confirmationPhone, $amount, $currency, $hasAmount, $hasCurrency);
    }

    private static function buildTransfermovilEtecsa(
        string $cupAccountNumber,
        string $confirmationPhone,
        ?string $amount,
        ?string $currency,
        bool $hasAmount,
        bool $hasCurrency
    ): string {
        if ($hasAmount || $hasCurrency) {
            return self::PREFIX . ',' . self::OPERATION . ','
                . $cupAccountNumber . ','
                . ($hasAmount ? $amount : '') . ','
                . ($hasCurrency ? $currency : '') . ','
                . $confirmationPhone;
        }

        return self::PREFIX . ',' . self::OPERATION . ',' . $cupAccountNumber . ',' . $confirmationPhone;
    }

    /**
     * JSON reconocido por JSONCompleteFields en la APK:
     * id_transaccion, importe, moneda, numero_proveedor, version.
     */
    private static function buildJson(
        string $cupAccountNumber,
        ?string $amount,
        ?string $currency,
        string $providerNumber,
        string $version
    ): string {
        $payload = [
            'id_transaccion' => $cupAccountNumber,
            'importe' => $amount !== null && $amount !== '' ? (float) $amount : 0,
            'moneda' => $currency !== null && $currency !== '' ? $currency : 'CUP',
        ];
        if ($providerNumber !== '') {
            $payload['numero_proveedor'] = (int) $providerNumber;
        }
        $payload['version'] = $version;

        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * Texto plano 5 campos reconocido por TEXTPLAINCompleteFields en la APK:
     * cuenta,importe,moneda,numero_proveedor,aux(version).
     */
    private static function buildPlain(
        string $cupAccountNumber,
        ?string $amount,
        ?string $currency,
        string $providerNumber,
        string $version
    ): string {
        $amount = $amount !== null && $amount !== '' ? $amount : '0';
        $currency = $currency !== null && $currency !== '' ? $currency : 'CUP';
        return implode(',', [$cupAccountNumber, $amount, $currency, $providerNumber, $version]);
    }
}
