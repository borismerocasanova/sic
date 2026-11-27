<?php

namespace App\Services;

/**
 * Inventario por establecimiento. `productos.stock` es el total (suma de establecimientos) y se mantiene aquí.
 * Todos los métodos deben llamarse dentro de una transacción con la fila del producto bloqueada (FOR UPDATE).
 */
class InventarioService
{
    /** Existencia de un producto en un establecimiento. */
    public static function disponible(int $productoId, int $establecimientoId): float
    {
        $r = db_connect()->table('stock_establecimiento')->select('stock')->where(['producto_id' => $productoId, 'establecimiento_id' => $establecimientoId])->get()->getRowArray();

        return (float) ($r['stock'] ?? 0);
    }

    /** Existencias por producto en un establecimiento: [producto_id => stock]. */
    public static function disponibles(array $productoIds, int $establecimientoId): array
    {
        if (! $productoIds) {
            return [];
        }
        $out = [];
        foreach (db_connect()->table('stock_establecimiento')->select('producto_id, stock')->where('establecimiento_id', $establecimientoId)->whereIn('producto_id', $productoIds)->get()->getResultArray() as $r) {
            $out[(int) $r['producto_id']] = (float) $r['stock'];
        }

        return $out;
    }

    /** Fija la existencia de un establecimiento a un valor absoluto y deja el movimiento en el kardex. */
    public static function ajustar(int $productoId, int $establecimientoId, float $nuevo, string $referencia, ?int $usuarioId = null): void
    {
        $antes = self::disponible($productoId, $establecimientoId);
        self::fijar($productoId, $establecimientoId, $nuevo);
        self::kardex($productoId, $establecimientoId, 'AJUSTE', abs($nuevo - $antes), $nuevo, $referencia, null, $usuarioId);
    }

    /** Salida por venta. */
    public static function descontar(int $productoId, int $establecimientoId, float $cantidad, int $ventaId, ?int $usuarioId): void
    {
        $nuevo = round(self::disponible($productoId, $establecimientoId) - $cantidad, 4);
        self::fijar($productoId, $establecimientoId, $nuevo);
        self::kardex($productoId, $establecimientoId, 'SALIDA', $cantidad, $nuevo, 'VENTA', $ventaId, $usuarioId);
    }

    /** Entrada por devolución de un cliente (nota de crédito). */
    public static function ingresar(int $productoId, int $establecimientoId, float $cantidad, string $referencia, ?int $referenciaId, ?int $usuarioId): void
    {
        $nuevo = round(self::disponible($productoId, $establecimientoId) + $cantidad, 4);
        self::fijar($productoId, $establecimientoId, $nuevo);
        self::kardex($productoId, $establecimientoId, 'ENTRADA', $cantidad, $nuevo, $referencia, $referenciaId, $usuarioId);
    }

    /** Salida por anulación o corrección de una compra. Falla si ya no hay existencias para revertir. */
    public static function egresar(int $productoId, int $establecimientoId, float $cantidad, string $referencia, ?int $referenciaId, ?int $usuarioId, string $nombre = ''): void
    {
        $actual = self::disponible($productoId, $establecimientoId);
        if ($cantidad > $actual + 0.00005) {
            throw new \DomainException("No se puede revertir el ingreso de «{$nombre}»: en la agencia quedan {$actual} y se debe retirar {$cantidad} (parte ya se vendió o se ajustó). Corrija el stock e intente de nuevo.", 409);
        }
        $nuevo = round($actual - $cantidad, 4);
        self::fijar($productoId, $establecimientoId, $nuevo);
        self::kardex($productoId, $establecimientoId, 'SALIDA', $cantidad, $nuevo, $referencia, $referenciaId, $usuarioId);
    }

    /** Salida de un establecimiento por una transferencia (hacia la bodega en tránsito). */
    public static function salidaTransferencia(int $productoId, int $establecimientoId, float $cantidad, int $transferenciaId, ?int $usuarioId): void
    {
        $nuevo = round(self::disponible($productoId, $establecimientoId) - $cantidad, 4);
        self::fijar($productoId, $establecimientoId, $nuevo);
        self::kardex($productoId, $establecimientoId, 'SALIDA', $cantidad, $nuevo, 'TRANSFERENCIA', $transferenciaId, $usuarioId);
    }

    /** Total en tránsito de un producto (todas las transferencias y destinos). */
    public static function enTransito(int $productoId): float
    {
        return (float) (db_connect()->query('SELECT COALESCE(SUM(cantidad), 0) AS c FROM stock_transito WHERE producto_id = ?', [$productoId])->getRow()->c ?? 0);
    }

    /**
     * Bodega en tránsito («establecimiento 0», siempre con el destino de la transferencia): entra mercadería al despachar.
     */
    public static function entradaTransito(int $productoId, int $destinoId, float $cantidad, int $transferenciaId, ?int $usuarioId): void
    {
        db_connect()->table('stock_transito')->insert(['transferencia_id' => $transferenciaId, 'producto_id' => $productoId, 'destino_id' => $destinoId, 'cantidad' => $cantidad]);
        self::kardex($productoId, 0, 'ENTRADA', $cantidad, self::enTransito($productoId), 'TRANSFERENCIA', $transferenciaId, $usuarioId);
    }

    /** Sale de la bodega en tránsito (por recepción o por anulación de la transferencia). */
    public static function salidaTransito(int $productoId, float $cantidad, int $transferenciaId, ?int $usuarioId): void
    {
        db_connect()->table('stock_transito')->where(['transferencia_id' => $transferenciaId, 'producto_id' => $productoId])->delete();
        self::kardex($productoId, 0, 'SALIDA', $cantidad, self::enTransito($productoId), 'TRANSFERENCIA', $transferenciaId, $usuarioId);
    }

    private static function fijar(int $productoId, int $establecimientoId, float $nuevo): void
    {
        $db    = db_connect();
        $ahora = date('Y-m-d H:i:s');
        $db->query(
            'INSERT INTO stock_establecimiento (producto_id, establecimiento_id, stock, updated_at) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE stock = VALUES(stock), updated_at = VALUES(updated_at)',
            [$productoId, $establecimientoId, $nuevo, $ahora]
        );
        $db->query('UPDATE productos SET stock = (SELECT COALESCE(SUM(stock), 0) FROM stock_establecimiento WHERE producto_id = ?), updated_at = ? WHERE id = ?', [$productoId, $ahora, $productoId]);
    }

    private static function kardex(int $productoId, int $establecimientoId, string $tipo, float $cantidad, float $resultante, string $referencia, ?int $referenciaId, ?int $usuarioId): void
    {
        db_connect()->table('movimientos_inventario')->insert([
            'producto_id' => $productoId, 'establecimiento_id' => $establecimientoId, 'tipo' => $tipo, 'cantidad' => $cantidad, 'stock_resultante' => $resultante,
            'referencia_tipo' => mb_substr($referencia, 0, 30), 'referencia_id' => $referenciaId, 'usuario_id' => $usuarioId, 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** Agencia de una sesión de caja (donde se recibe un pago); sin sesión, la agencia donde opera el usuario. */
    public static function establecimientoDeSesion(?array $sesion, array $usuario): int
    {
        if ($sesion && ! empty($sesion['punto_emision_id'])) {
            $r = db_connect()->table('puntos_emision')->select('establecimiento_id')->where('id', (int) $sesion['punto_emision_id'])->get()->getRowArray();
            if ($r) {
                return (int) $r['establecimiento_id'];
            }
        }

        return self::establecimientoDe($usuario);
    }

    /**
     * Establecimiento donde opera el usuario: el de la caja que tiene abierta (puede cambiar de agencia al abrir otra caja);
     * si no hay caja abierta (p. ej. vendedores), el de su punto de emisión asignado; si no, el primer establecimiento activo.
     */
    public static function establecimientoDe(array $usuario): int
    {
        $db = db_connect();
        if (! empty($usuario['id'])) {
            $r = $db->table('sesiones_caja sc')->select('pe.establecimiento_id')->join('puntos_emision pe', 'pe.id = sc.punto_emision_id')
                ->where(['sc.usuario_id' => $usuario['id'], 'sc.estado' => 'ABIERTA'])->orderBy('sc.id', 'DESC')->get()->getRowArray();
            if ($r) {
                return (int) $r['establecimiento_id'];
            }
        }
        if (! empty($usuario['punto_emision_id'])) {
            $r = $db->table('puntos_emision')->select('establecimiento_id')->where('id', $usuario['punto_emision_id'])->get()->getRowArray();
            if ($r) {
                return (int) $r['establecimiento_id'];
            }
        }
        $r = $db->table('establecimientos')->select('id')->where('activo', 1)->orderBy('codigo')->get()->getRowArray();

        return (int) ($r['id'] ?? 0);
    }
}
