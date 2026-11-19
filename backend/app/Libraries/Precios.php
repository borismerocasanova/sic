<?php

namespace App\Libraries;

/**
 * Política de precios mínimos. Todos los valores son SIN IVA.
 *  - Precio mínimo por costo = costo de compra × (1 + margen mínimo %).
 *  - Precio mínimo efectivo = el precio mínimo definido en el producto; si no hay, el calculado por costo;
 *    si tampoco hay costo, el precio de lista (sin margen de negociación). Nunca supera el precio de lista.
 */
class Precios
{
    /** Margen del producto si lo tiene; si no, el general de la empresa. */
    public static function margenDe(array $p, float $margenGeneral): float
    {
        return isset($p['margen_minimo_pct']) && $p['margen_minimo_pct'] !== '' ? (float) $p['margen_minimo_pct'] : $margenGeneral;
    }

    public static function porCosto(array $p, float $margenPct): ?float
    {
        $margenPct = self::margenDe($p, $margenPct);
        $costo     = (float) ($p['costo'] ?? 0);

        return $costo > 0 ? round($costo * (1 + $margenPct / 100), 6) : null;
    }

    public static function minimoEfectivo(array $p, float $margenPct): float
    {
        $lista     = (float) $p['precio'];
        $explicito = isset($p['precio_minimo']) && (float) $p['precio_minimo'] > 0 ? (float) $p['precio_minimo'] : null;

        return min($lista, $explicito ?? self::porCosto($p, $margenPct) ?? $lista);
    }

    /** Valor con IVA redondeado a centavos. */
    public static function conIva(float $sinIva, float $tarifaPct): float
    {
        return round($sinIva * (1 + $tarifaPct / 100) + 1e-9, 2);
    }

    /** ¿Se exige el precio mínimo (descuento máximo)? Parámetro de la empresa; si está desactivado decide el vendedor/cajero. */
    public static function controlaMinimo(): bool
    {
        return (int) (db_connect()->table('empresa')->select('controlar_descuento_maximo')->where('id', 1)->get()->getRow()->controlar_descuento_maximo ?? 1) === 1;
    }

    public static function margenMinimo(): float
    {
        return (float) (db_connect()->table('empresa')->select('margen_minimo_pct')->where('id', 1)->get()->getRow()->margen_minimo_pct ?? 10);
    }
}
