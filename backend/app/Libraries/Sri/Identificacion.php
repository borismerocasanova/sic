<?php

namespace App\Libraries\Sri;

/**
 * Validación de cédula y RUC ecuatorianos (módulo 10 y módulo 11).
 * Códigos de tipo de identificación según Ficha Técnica SRI (tabla 6).
 */
class Identificacion
{
    public const RUC             = '04';
    public const CEDULA          = '05';
    public const PASAPORTE       = '06';
    public const CONSUMIDOR_FINAL = '07';
    public const EXTERIOR        = '08';

    public const CONSUMIDOR_FINAL_ID     = '9999999999999';
    public const CONSUMIDOR_FINAL_NOMBRE = 'CONSUMIDOR FINAL';
    /** Monto máximo (USD) de una factura a consumidor final. */
    public const LIMITE_CONSUMIDOR_FINAL = 50.00;

    /** Valida según el tipo SRI; devuelve null si es válida o el mensaje de error. */
    public static function validar(string $tipo, string $id): ?string
    {
        return match ($tipo) {
            self::RUC             => self::rucValido($id) ? null : 'RUC inválido.',
            self::CEDULA          => self::cedula($id) ? null : 'Cédula inválida.',
            self::CONSUMIDOR_FINAL => $id === self::CONSUMIDOR_FINAL_ID ? null : 'El consumidor final debe usar 9999999999999.',
            self::PASAPORTE, self::EXTERIOR => preg_match('/^[A-Za-z0-9\-]{3,20}$/', $id) ? null : 'Identificación inválida.',
            default               => 'Tipo de identificación no soportado.',
        };
    }

    public static function cedula(string $ci): bool
    {
        if (! preg_match('/^\d{10}$/', $ci)) {
            return false;
        }
        $provincia = (int) substr($ci, 0, 2);
        if (($provincia < 1 || $provincia > 24) && $provincia !== 30) {
            return false;
        }
        /*if ((int) $ci[2] > 5) {
            return false;
        }*/

        return self::modulo10(substr($ci, 0, 9)) === (int) $ci[9];
    }

    public static function ruc(string $ruc): bool
    {
        if (! preg_match('/^\d{13}$/', $ruc)) {
            return false;
        }
        $provincia = (int) substr($ruc, 0, 2);
        if (($provincia < 1 || $provincia > 24) && $provincia !== 30) {
            return false;
        }
        $tercero = (int) $ruc[2];

        if ($tercero < 6) { // persona natural: cédula + establecimiento
            return self::cedula(substr($ruc, 0, 10)) && (int) substr($ruc, 10, 3) >= 1;
        }
        if ($tercero === 9) { // sociedad privada: módulo 11, dígito verificador en posición 10
            return self::modulo11(substr($ruc, 0, 9), [4, 3, 2, 7, 6, 5, 4, 3, 2]) === (int) $ruc[9]
                && (int) substr($ruc, 10, 3) >= 1;
        }
        if ($tercero === 6) { // entidad pública: dígito verificador en posición 9
            return self::modulo11(substr($ruc, 0, 8), [3, 2, 7, 6, 5, 4, 3, 2]) === (int) $ruc[8]
                && (int) substr($ruc, 9, 4) >= 1;
        }

        return false;
    }

    /**
     * RUC válido: pasa el dígito verificador, o bien tiene estructura correcta y el SRI lo reconoce.
     * El SRI emitió algunos RUC (sobre todo de sociedades) cuyo dígito verificador no cumple el módulo 11;
     * esos solo se aceptan si la consulta al SRI los confirma. La confirmación se guarda en caché.
     */
    public static function rucValido(string $ruc): bool
    {
        if (self::ruc($ruc)) {
            return true;
        }
        if (! preg_match('/^\d{13}$/', $ruc) || ! in_array((int) $ruc[2], [6, 9], true) || (int) substr($ruc, 10, 3) < 1) {
            return false;
        }
        $provincia = (int) substr($ruc, 0, 2);
        if (($provincia < 1 || $provincia > 24) && $provincia !== 30) {
            return false;
        }
        $clave = 'ruc_sri_' . $ruc;
        try {
            if (cache($clave)) {
                return true;
            }
            if (\App\Libraries\ConsultaSri::ruc($ruc) !== null) {
                cache()->save($clave, 1, 30 * 86400);

                return true;
            }
        } catch (\Throwable $e) {
            log_message('error', 'Validación de RUC en el SRI falló: ' . $e->getMessage());
        }

        return false;
    }

    private static function modulo10(string $digitos): int
    {
        $suma = 0;
        foreach (str_split($digitos) as $i => $d) {
            $v = (int) $d * ($i % 2 === 0 ? 2 : 1);
            $suma += $v > 9 ? $v - 9 : $v;
        }

        return ($suma % 10 === 0) ? 0 : 10 - ($suma % 10);
    }

    /** @param list<int> $coef */
    private static function modulo11(string $digitos, array $coef): int
    {
        $suma = 0;
        foreach (str_split($digitos) as $i => $d) {
            $suma += (int) $d * $coef[$i];
        }
        $r = 11 - ($suma % 11);

        return $r === 11 ? 0 : $r;
    }
}
