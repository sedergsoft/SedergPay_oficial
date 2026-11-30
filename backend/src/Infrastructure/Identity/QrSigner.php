<?php

declare(strict_types=1);

namespace app\Infrastructure\Identity;

/**
 * Firma y construye las URLs publicas de los QR que viajan por correo.
 *
 * Los clientes de correo (Gmail, Outlook, Apple Mail) bloquean las imagenes
 * `data:` y muchos proveedores las eliminan al sanitarizar el HTML. Por eso el
 * correo referencia un PNG servido por la API con la carga firmada con HMAC:
 * solo los enlaces generados por la plataforma pueden renderizar un QR.
 */
final class QrSigner
{
    public const MAX_PAYLOAD_BYTES = 2048;

    private const MAX_ENCODED_LENGTH = 4096;

    /**
     * Clave compartida entre el endpoint publico y el generador de correos.
     * SEDERG_QR_SIGNING_KEY es opcional; si no existe se usa SEDERG_COOKIE_KEY
     * (obligatoria en despliegue).
     */
    public static function signingKey(): string
    {
        foreach (['SEDERG_QR_SIGNING_KEY', 'SEDERG_COOKIE_KEY'] as $name) {
            $value = (string) getenv($name);
            if (strlen($value) >= 16) {
                return $value;
            }
        }

        return '';
    }

    /**
     * Base publica del backend (sin barra final) o cadena vacia si no esta
     * configurada. Se toma SEDERG_PUBLIC_API_URL y, si falta, API_DOMAIN.
     */
    public static function publicBaseUrl(): string
    {
        $base = rtrim(trim((string) getenv('SEDERG_PUBLIC_API_URL')), '/');
        if ($base !== '') {
            return self::isPublicHttpsUrl($base) ? $base : '';
        }
        $domain = trim((string) getenv('API_DOMAIN'));
        if ($domain === '') {
            return '';
        }
        $candidate = 'https://' . $domain;

        return self::isPublicHttpsUrl($candidate) ? $candidate : '';
    }

    /**
     * URL HTTPS publica y firmada del QR, o null si falta configuracion.
     */
    public static function imageUrl(string $payload): ?string
    {
        $base = self::publicBaseUrl();
        $key = self::signingKey();
        if ($payload === '' || $base === '' || $key === '') {
            return null;
        }

        return $base . '/api/v1/qr?d=' . rawurlencode(self::encode($payload))
            . '&s=' . self::signature($payload);
    }

    public static function signature(string $payload): string
    {
        return hash_hmac('sha256', $payload, self::signingKey());
    }

    /**
     * Codifica la carga en base64url sin relleno (seguro dentro de una URL).
     */
    public static function encode(string $payload): string
    {
        return rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
    }

    /**
     * Decodifica la carga base64url; null si es invalida o demasiado grande.
     */
    public static function decode(string $encoded): ?string
    {
        if ($encoded === '' || strlen($encoded) > self::MAX_ENCODED_LENGTH) {
            return null;
        }
        $base64 = strtr($encoded, '-_', '+/');
        $padding = strlen($base64) % 4;
        if ($padding !== 0) {
            $base64 .= str_repeat('=', 4 - $padding);
        }
        $payload = base64_decode($base64, true);
        if (!is_string($payload) || $payload === '' || strlen($payload) > self::MAX_PAYLOAD_BYTES) {
            return null;
        }

        return $payload;
    }

    public static function isValid(string $payload, string $signature): bool
    {
        $key = self::signingKey();
        if ($key === '' || $signature === '') {
            return false;
        }

        return hash_equals(self::signature($payload), $signature);
    }

    private static function isPublicHttpsUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }

        return ($parts['scheme'] ?? '') === 'https' && (string) ($parts['host'] ?? '') !== '';
    }
}
