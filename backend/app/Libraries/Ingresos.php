<?php

namespace App\Libraries;

/**
 * Dinero recibido (ingresos) de las tres fuentes: puntos de venta (pagos de facturas, sin lo vendido a crédito ni lo pagado con abonos de un plan),
 * planes acumulativos (abonos menos devoluciones) y cuentas por cobrar (cobros de crédito). Solo documentos vigentes.
 */
class Ingresos
{
    public const ORIGENES = ['VENTA' => 'Punto de venta', 'PLAN' => 'Planes acumulativos', 'COBRO' => 'Cuentas por cobrar'];

    private static function union(): string
    {
        $venta = "SELECT 'VENTA' AS origen, vp.id AS origen_id, DATE(v.fecha_emision) AS fecha, vp.total AS monto, vp.forma_pago_codigo, v.numero AS referencia, cl.razon_social AS cliente,
                v.usuario_id, pe.establecimiento_id, v.sesion_caja_id, COALESCE(vp.numero_documento, vp.numero_voucher) AS documento
            FROM venta_pagos vp JOIN ventas v ON v.id = vp.venta_id AND v.estado = 'EMITIDA' JOIN clientes cl ON cl.id = v.cliente_id LEFT JOIN puntos_emision pe ON pe.id = v.punto_emision_id
            WHERE vp.credito = 0 AND vp.plan_abono_id IS NULL";
        $plan = "SELECT 'PLAN', pm.id, DATE(pm.fecha), CASE WHEN pm.tipo = 'ABONO' THEN pm.monto ELSE -pm.monto END, pm.forma_pago_codigo,
                CONCAT(p.numero, IF(pm.tipo = 'DEVOLUCION', ' (devolución)', '')), cl.razon_social, pm.usuario_id, COALESCE(p.establecimiento_id, pe.establecimiento_id), pm.sesion_caja_id, COALESCE(pm.numero_documento, pm.numero_voucher)
            FROM plan_movimientos pm JOIN planes_acumulativos p ON p.id = pm.plan_id JOIN clientes cl ON cl.id = p.cliente_id LEFT JOIN sesiones_caja sc ON sc.id = pm.sesion_caja_id LEFT JOIN puntos_emision pe ON pe.id = sc.punto_emision_id
            WHERE pm.estado = 'REGISTRADO'";
        $cobro = "SELECT 'COBRO', cc.id, cc.fecha, cc.monto, cc.forma_pago_codigo, COALESCE(v.numero, c.numero_documento), cl.razon_social, cc.usuario_id, pe.establecimiento_id, cc.sesion_caja_id, COALESCE(cc.numero_documento, cc.numero_voucher)
            FROM cobros_cliente cc JOIN cuentas_por_cobrar c ON c.id = cc.cuenta_id LEFT JOIN ventas v ON v.id = c.venta_id JOIN clientes cl ON cl.id = cc.cliente_id
            LEFT JOIN sesiones_caja sc ON sc.id = cc.sesion_caja_id LEFT JOIN puntos_emision pe ON pe.id = sc.punto_emision_id
            WHERE cc.tipo = 'COBRO' AND cc.estado = 'REGISTRADO'";

        return "SELECT t.*, fp.nombre AS forma_pago, fp.es_efectivo, us.nombre AS cajero, e.nombre AS agencia
            FROM ({$venta} UNION ALL {$plan} UNION ALL {$cobro}) t
            LEFT JOIN formas_pago fp ON fp.codigo = t.forma_pago_codigo LEFT JOIN usuarios us ON us.id = t.usuario_id LEFT JOIN establecimientos e ON e.id = t.establecimiento_id";
    }

    /** Filtros: desde, hasta, origen, forma (código), establecimiento_id, usuario_id. @return array{0: string, 1: array} */
    public static function sql(array $f): array
    {
        $w = ['x.fecha >= ?', 'x.fecha <= ?'];
        $a = [$f['desde'], $f['hasta']];
        if (! empty($f['origen']) && isset(self::ORIGENES[$f['origen']])) {
            $w[] = 'x.origen = ?';
            $a[] = $f['origen'];
        }
        if (! empty($f['forma'])) {
            $w[] = 'x.forma_pago_codigo = ?';
            $a[] = (string) $f['forma'];
        }
        if (! empty($f['establecimiento_id'])) {
            $w[] = 'x.establecimiento_id = ?';
            $a[] = (int) $f['establecimiento_id'];
        }
        if (! empty($f['usuario_id'])) {
            $w[] = 'x.usuario_id = ?';
            $a[] = (int) $f['usuario_id'];
        }

        return ['SELECT x.* FROM (' . self::union() . ') x WHERE ' . implode(' AND ', $w), $a];
    }
}
