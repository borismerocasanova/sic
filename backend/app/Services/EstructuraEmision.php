<?php

namespace App\Services;

/** Altas de la estructura de emisión compartidas por varios controladores. */
class EstructuraEmision
{
    public const TIPO_FACTURA = '01';

    /** Crea un punto de emisión con su secuencial de facturas (el primero a emitir será $secuencialInicial). */
    public static function crearPunto(int $establecimientoId, string $codigo, string $descripcion, int $secuencialInicial = 1): int
    {
        $db    = db_connect();
        $ahora = date('Y-m-d H:i:s');
        $db->table('puntos_emision')->insert([
            'establecimiento_id' => $establecimientoId, 'codigo' => $codigo, 'descripcion' => $descripcion,
            'activo' => 1, 'created_at' => $ahora, 'updated_at' => $ahora,
        ]);
        $id = (int) $db->insertID();
        $db->table('secuenciales')->insert(['punto_emision_id' => $id, 'tipo_comprobante' => self::TIPO_FACTURA, 'ultimo' => max(0, $secuencialInicial - 1)]);

        return $id;
    }
}
