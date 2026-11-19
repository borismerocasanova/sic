<?php

namespace App\Libraries;

/**
 * Autorización de un supervisor para vender a crédito a un cliente que excede su cupo, está bloqueado o tiene facturas vencidas.
 * Token firmado (HMAC), ligado al cliente y al cajero, de corta duración. No sirve como sesión: no es un JWT de acceso.
 */
class AutorizacionCredito
{
    private const TTL = 600; // 10 minutos

    private static function clave(): string
    {
        return hash('sha256', (string) env('jwt.secret', '') . '|autorizacion-credito');
    }

    public static function emitir(int $clienteId, int $cajeroId, int $autorizadorId): array
    {
        $p = rtrim(strtr(base64_encode(json_encode(['c' => $clienteId, 'u' => $cajeroId, 'a' => $autorizadorId, 'e' => time() + self::TTL])), '+/', '-_'), '=');

        return ['token' => $p . '.' . hash_hmac('sha256', $p, self::clave()), 'expira_en' => self::TTL];
    }

    /** @return int|null id del supervisor que autorizó, o null si no es válida para ese cliente y cajero */
    public static function validar(?string $token, int $clienteId, int $cajeroId): ?int
    {
        if (! $token || ! str_contains($token, '.')) {
            return null;
        }
        [$p, $firma] = explode('.', $token, 2);
        if (! hash_equals(hash_hmac('sha256', $p, self::clave()), $firma)) {
            return null;
        }
        $d = json_decode((string) base64_decode(strtr($p, '-_', '+/')), true);

        return is_array($d) && ($d['c'] ?? 0) === $clienteId && ($d['u'] ?? 0) === $cajeroId && ($d['e'] ?? 0) >= time() ? (int) $d['a'] : null;
    }
}
