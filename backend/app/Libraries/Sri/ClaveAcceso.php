<?php

namespace App\Libraries\Sri;

/**
 * Clave de acceso de 49 dígitos (Ficha Técnica SRI):
 * fecha(8) + tipoComprobante(2) + RUC(13) + ambiente(1) + serie(6) + secuencial(9)
 * + código numérico(8) + tipoEmisión(1) + dígito verificador módulo 11(1)
 */
class ClaveAcceso
{
    public static function generar(
        \DateTimeInterface $fecha,
        string $tipoComprobante,
        string $ruc,
        int $ambiente,
        string $establecimiento,
        string $puntoEmision,
        string $secuencial,
        int $tipoEmision = 1,
        ?string $codigoNumerico = null,
    ): string {
        $codigoNumerico ??= str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);

        $base = $fecha->format('dmY')
            . $tipoComprobante
            . $ruc
            . $ambiente
            . $establecimiento . $puntoEmision
            . str_pad($secuencial, 9, '0', STR_PAD_LEFT)
            . $codigoNumerico
            . $tipoEmision;

        return $base . self::digitoVerificador($base);
    }

    public static function digitoVerificador(string $cuarentaYOcho): int
    {
        $suma = 0;
        $factor = 2;
        for ($i = strlen($cuarentaYOcho) - 1; $i >= 0; $i--) {
            $suma += (int) $cuarentaYOcho[$i] * $factor;
            $factor = $factor === 7 ? 2 : $factor + 1;
        }
        $dv = 11 - ($suma % 11);

        return match ($dv) {
            11      => 0,
            10      => 1,
            default => $dv,
        };
    }

    public static function esValida(string $clave): bool
    {
        return preg_match('/^\d{49}$/', $clave) === 1
            && self::digitoVerificador(substr($clave, 0, 48)) === (int) $clave[48];
    }
}
