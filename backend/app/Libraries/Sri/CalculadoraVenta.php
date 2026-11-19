<?php

namespace App\Libraries\Sri;

/**
 * Calcula líneas y totales de una factura con los redondeos que exige el SRI:
 * cada línea se redondea a 2 decimales y los totales son la suma de las líneas.
 */
class CalculadoraVenta
{
    /**
     * @param list<array{producto: array, cantidad: float, precio_unitario: float, descuento: float, descuento_pct?: float}> $items
     *        `producto` trae codigo, nombre, codigo_impuesto, codigo_porcentaje, tarifa, id.
     *
     * @return array{lineas: list<array>, impuestos: list<array>, total_sin_impuestos: float, total_descuento: float, total_iva: float, importe_total: float}
     */
    public static function calcular(array $items): array
    {
        $lineas = [];
        $grupos = [];
        $totalDescuento = 0.0;

        foreach ($items as $it) {
            $p        = $it['producto'];
            $tarifa   = (float) $p['tarifa'];
            $bruto    = self::r2($it['cantidad'] * $it['precio_unitario']);
            // Con precio final (PVP con IVA por unidad) el total de la línea es cantidad × PVP, tal como lo ve el cliente:
            // la base es ese total sin IVA y el IVA es la diferencia, de modo que nunca se factura un centavo de más.
            // Sin PVP ni descuento en dólares se factura al precio de lista con IVA.
            $pvp = $it['pvp'] ?? (((float) ($it['descuento'] ?? 0)) <= 0 && ! isset($it['descuento_pct']) ? self::r2($it['precio_unitario'] * (1 + $tarifa / 100)) : null);
            if ($pvp !== null) {
                $totalLinea = self::r2($it['cantidad'] * $pvp);
                $base       = self::r2($totalLinea / (1 + $tarifa / 100));
                $descuento  = max(0.0, self::r2($bruto - $base));
                $base       = self::r2($bruto - $descuento); // base = bruto − descuento (coherente en el XML)
                $iva        = self::r2($totalLinea - $base);
                $it['descuento_pct'] = $bruto > 0 ? round($descuento / $bruto * 100, 4) : 0;
            } else {
                $descuento = self::r2($it['descuento']);
                $base      = self::r2($bruto - $descuento);
                $iva       = self::r2($base * $tarifa / 100);
            }

            $lineas[] = [
                'producto_id'       => (int) $p['id'],
                'codigo'            => $p['codigo'],
                'descripcion'       => $p['nombre'],
                'cantidad'          => $it['cantidad'],
                'precio_unitario'   => $it['precio_unitario'],
                'descuento'         => $descuento,
                'descuento_pct'     => (float) ($it['descuento_pct'] ?? ($bruto > 0 ? round($descuento / $bruto * 100, 4) : 0)),
                'base_imponible'    => $base,
                'codigo_impuesto'   => $p['codigo_impuesto'],
                'codigo_porcentaje' => $p['codigo_porcentaje'],
                'tarifa'            => $tarifa,
                'valor_iva'         => $iva,
            ] + (array_key_exists('marca_nombre', $p) ? ['marca' => self::texto($p['marca_nombre']), 'modelo' => self::texto($p['modelo'] ?? null)] : []); // solo ventas: se guardan y van en el XML

            $key = $p['codigo_impuesto'] . '|' . $p['codigo_porcentaje'];
            $grupos[$key] ??= [
                'codigo' => $p['codigo_impuesto'], 'codigo_porcentaje' => $p['codigo_porcentaje'],
                'tarifa' => $tarifa, 'base_imponible' => 0.0, 'valor' => 0.0,
            ];
            $grupos[$key]['base_imponible'] = self::r2($grupos[$key]['base_imponible'] + $base);
            $grupos[$key]['valor']          = self::r2($grupos[$key]['valor'] + $iva);
            $totalDescuento                 = self::r2($totalDescuento + $descuento);
        }

        $sinImpuestos = self::r2(array_sum(array_column($lineas, 'base_imponible')));
        $totalIva     = self::r2(array_sum(array_column($lineas, 'valor_iva')));

        return [
            'lineas'              => $lineas,
            'impuestos'           => array_values($grupos),
            'total_sin_impuestos' => $sinImpuestos,
            'total_descuento'     => $totalDescuento,
            'total_iva'           => $totalIva,
            'importe_total'       => self::r2($sinImpuestos + $totalIva),
        ];
    }

    /** Texto opcional recortado; null si queda vacío. */
    private static function texto($v): ?string
    {
        $t = trim((string) $v);

        return $t === '' ? null : mb_substr($t, 0, 100);
    }

    public static function r2(float|int|string $v): float
    {
        return round((float) $v + (((float) $v) >= 0 ? 1e-9 : -1e-9), 2);
    }
}
