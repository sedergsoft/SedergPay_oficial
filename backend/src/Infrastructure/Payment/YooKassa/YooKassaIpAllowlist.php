<?php

declare(strict_types=1);

namespace app\Infrastructure\Payment\YooKassa;

use DomainException;

/**
 * Rangos publicados por YooKassa para sus notificaciones.
 *
 * Los webhooks NO llevan firma criptográfica: la allowlist de IP es la primera
 * barrera y la re-consulta del pago por API es la segunda.
 *
 * @see https://yookassa.ru/developers/using-api/webhooks
 */
final class YooKassaIpAllowlist
{
    /** @var list<string> */
    private const CIDRS = [
        '185.71.76.0/27',
        '185.71.77.0/27',
        '77.75.153.0/25',
        '77.75.156.11/32',
        '77.75.156.35/32',
        '77.75.154.128/25',
        '2a02:5180::/32',
    ];

    public static function contains(string $ip): bool
    {
        $ip = self::normalize($ip);
        $binary = @inet_pton($ip);
        if ($binary === false) {
            return false;
        }

        foreach (self::CIDRS as $cidr) {
            if (self::matches($binary, $cidr)) {
                return true;
            }
        }

        return false;
    }

    public static function assertAllowed(string $ip): void
    {
        if (!self::contains($ip)) {
            throw new DomainException('Webhook source IP is not allowed');
        }
    }

    /** @return list<string> */
    public static function ranges(): array
    {
        return self::CIDRS;
    }

    private static function normalize(string $ip): string
    {
        $ip = trim($ip);
        if (str_starts_with($ip, '[') && str_ends_with($ip, ']')) {
            $ip = substr($ip, 1, -1);
        }
        // IPv4 mapeada en IPv6 (::ffff:185.71.76.1).
        if (preg_match('/^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/i', $ip, $matches) === 1) {
            return $matches[1];
        }

        return $ip;
    }

    private static function matches(string $binaryIp, string $cidr): bool
    {
        [$network, $bits] = explode('/', $cidr, 2);
        $binaryNetwork = @inet_pton($network);
        if ($binaryNetwork === false || strlen($binaryNetwork) !== strlen($binaryIp)) {
            return false;
        }

        $bits = (int) $bits;
        $wholeBytes = intdiv($bits, 8);
        $remainingBits = $bits % 8;

        if ($wholeBytes > 0 && substr($binaryIp, 0, $wholeBytes) !== substr($binaryNetwork, 0, $wholeBytes)) {
            return false;
        }
        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;

        return (ord($binaryIp[$wholeBytes]) & $mask) === (ord($binaryNetwork[$wholeBytes]) & $mask);
    }
}
