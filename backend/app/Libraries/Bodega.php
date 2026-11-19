<?php

namespace App\Libraries;

/** Bodega (establecimiento) de la que se descuenta el stock, según el modo configurado en Empresa. */
class Bodega
{
    /** @return array{modo: string, central_id: ?int} */
    public static function config(): array
    {
        $e = db_connect()->table('empresa')->select('bodega_modo, bodega_central_id')->where('id', 1)->get()->getRowArray() ?: [];

        return ['modo' => $e['bodega_modo'] ?? 'AGENCIA', 'central_id' => ! empty($e['bodega_central_id']) ? (int) $e['bodega_central_id'] : null];
    }

    public static function activa(int $id): bool
    {
        return $id > 0 && db_connect()->table('establecimientos')->where(['id' => $id, 'activo' => 1])->countAllResults() > 0;
    }

    /** ¿Esta bodega (establecimiento) permite facturar sin existencias? */
    public static function permiteSinStock(int $id): bool
    {
        return $id > 0 && db_connect()->table('establecimientos')->where(['id' => $id, 'permite_venta_sin_stock' => 1])->countAllResults() > 0;
    }

    /**
     * Bodega efectiva: CENTRAL → la bodega única; ELEGIR → la solicitada si es válida; en otro caso la propia (agencia del usuario o caja).
     */
    public static function resolver(?int $solicitada, int $propia): int
    {
        $c = self::config();
        if ($c['modo'] === 'CENTRAL' && $c['central_id'] && self::activa($c['central_id'])) {
            return $c['central_id'];
        }
        if ($c['modo'] === 'ELEGIR' && $solicitada && self::activa($solicitada)) {
            return $solicitada;
        }

        return $propia;
    }
}
