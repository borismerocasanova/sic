<?php

namespace App\Libraries;

/** Registra en `producto_cambios` quién cambió precios, costos, mínimos y otros datos del producto. */
class HistorialProductos
{
    /** Campos auditados. */
    public const CAMPOS = ['nombre', 'codigo_barras', 'precio', 'precio_minimo', 'margen_minimo_pct', 'costo', 'impuesto_id', 'categoria_id', 'marca_id', 'activo'];

    /**
     * @param array  $antes  fila anterior (puede estar vacía en una creación)
     * @param array  $despues valores nuevos (solo se comparan los campos presentes)
     *
     * @return list<string> campos que cambiaron
     */
    public static function registrar(int $productoId, array $antes, array $despues, string $origen): array
    {
        $db       = db_connect();
        $ahora    = date('Y-m-d H:i:s');
        $cambiados = [];
        foreach (self::CAMPOS as $c) {
            if (! array_key_exists($c, $despues)) {
                continue;
            }
            $a = $antes[$c] ?? null;
            $n = $despues[$c];
            if (self::igual($a, $n)) {
                continue;
            }
            $cambiados[] = $c;
            $db->table('producto_cambios')->insert([
                'producto_id' => $productoId, 'campo' => $c, 'anterior' => self::texto($a), 'nuevo' => self::texto($n),
                'origen' => mb_substr($origen, 0, 80), 'created_at' => $ahora,
            ]);
        }

        return $cambiados;
    }

    /** Una sola entrada para el alta de un producto (evita una fila por campo). */
    public static function alta(int $productoId, string $origen, string $detalle): void
    {
        db_connect()->table('producto_cambios')->insert([
            'producto_id' => $productoId, 'campo' => 'alta', 'anterior' => null, 'nuevo' => mb_substr($detalle, 0, 120),
            'origen' => mb_substr($origen, 0, 80), 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private static function igual($a, $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        return is_numeric($a) && is_numeric($b) ? abs((float) $a - (float) $b) < 0.0000005 : (string) $a === (string) $b;
    }

    private static function texto($v): ?string
    {
        return $v === null ? null : mb_substr((string) $v, 0, 120);
    }
}
