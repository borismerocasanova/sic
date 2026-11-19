<?php

namespace App\Libraries;

/**
 * Bandeja única de pagos con comprobante bancario: transferencias, depósitos, cheques y vouchers de tarjeta de las tres fuentes
 * (ventas, abonos de planes acumulativos y cobros de crédito). No duplica datos: es una consulta sobre los pagos registrados.
 */
class PagosBancarios
{
    public const ORIGENES = ['VENTA', 'PLAN', 'COBRO'];

    /** SELECT común (una fila por pago). */
    private static function union(): string
    {
        $col = static fn (string $a) => "{$a}.tipo_documento, {$a}.numero_documento, {$a}.fecha_documento, {$a}.anio, {$a}.doc_banco_ref, {$a}.entidad_origen_id, {$a}.cuenta_empresa_id, {$a}.tarjeta_tipo, {$a}.numero_voucher, {$a}.tarjeta_lote, {$a}.banco_tarjeta_id, {$a}.comprobante, {$a}.forma_pago_codigo";
        $venta = "SELECT 'VENTA' AS origen, vp.id AS origen_id, v.fecha_emision AS fecha, " . $col('vp') . ", vp.total AS monto, cl.razon_social AS cliente, v.numero AS referencia,
                IF(v.estado = 'EMITIDA', 'REGISTRADO', 'ANULADO') AS estado, v.usuario_id, pe.establecimiento_id
            FROM venta_pagos vp JOIN ventas v ON v.id = vp.venta_id JOIN clientes cl ON cl.id = v.cliente_id LEFT JOIN puntos_emision pe ON pe.id = v.punto_emision_id
            WHERE vp.plan_abono_id IS NULL AND vp.credito = 0 AND (vp.numero_documento IS NOT NULL OR vp.tarjeta_tipo IS NOT NULL)";
        $plan = "SELECT 'PLAN', pm.id, pm.fecha, " . $col('pm') . ", pm.monto, cl.razon_social, p.numero, pm.estado, pm.usuario_id, p.establecimiento_id
            FROM plan_movimientos pm JOIN planes_acumulativos p ON p.id = pm.plan_id JOIN clientes cl ON cl.id = p.cliente_id
            WHERE pm.tipo = 'ABONO' AND (pm.numero_documento IS NOT NULL OR pm.tarjeta_tipo IS NOT NULL)";
        $cobro = "SELECT 'COBRO', cc.id, cc.created_at, " . $col('cc') . ", (SELECT SUM(x.monto) FROM cobros_cliente x WHERE x.lote = cc.lote), cl.razon_social,
                (SELECT GROUP_CONCAT(COALESCE(v2.numero, c2.numero_documento) SEPARATOR ', ') FROM cobros_cliente x2 JOIN cuentas_por_cobrar c2 ON c2.id = x2.cuenta_id LEFT JOIN ventas v2 ON v2.id = c2.venta_id WHERE x2.lote = cc.lote),
                cc.estado, cc.usuario_id, pe.establecimiento_id
            FROM cobros_cliente cc JOIN clientes cl ON cl.id = cc.cliente_id LEFT JOIN sesiones_caja sc ON sc.id = cc.sesion_caja_id LEFT JOIN puntos_emision pe ON pe.id = sc.punto_emision_id
            WHERE cc.tipo = 'COBRO' AND cc.lote IS NOT NULL AND (cc.numero_documento IS NOT NULL OR cc.tarjeta_tipo IS NOT NULL)
              AND cc.id = (SELECT MIN(y.id) FROM cobros_cliente y WHERE y.lote = cc.lote)";

        return "SELECT u.*, CASE WHEN u.estado = 'ANULADO' THEN CONCAT('X|', u.origen, '|', u.origen_id)
                    WHEN u.numero_documento IS NOT NULL THEN CONCAT('D|', u.anio, '|', u.numero_documento, '|', u.doc_banco_ref)
                    WHEN COALESCE(u.numero_voucher, '') <> '' AND COALESCE(u.tarjeta_lote, '') <> '' THEN CONCAT('T|', u.tarjeta_tipo, '|', u.numero_voucher, '|', u.tarjeta_lote, '|', COALESCE(u.banco_tarjeta_id, 0))
                    ELSE CONCAT('X|', u.origen, '|', u.origen_id) END AS clave,
                IF(u.numero_documento IS NOT NULL, 'DOCUMENTO', 'TARJETA') AS clase
            FROM ({$venta} UNION ALL {$plan} UNION ALL {$cobro}) u";
    }

    /** Consulta con revisión, entidades y filtros: desde/hasta, origen, clase, revision, cuenta_empresa_id, q, establecimiento_id (alcance), usuario_id. @return array{0: string, 1: array} */
    public static function sql(array $f): array
    {
        $db  = db_connect();
        $w   = ['1 = 1'];
        $arg = [];
        if (! empty($f['desde'])) {
            $w[] = 't.fecha >= ?';
            $arg[] = $f['desde'] . ' 00:00:00';
        }
        if (! empty($f['hasta'])) {
            $w[] = 't.fecha <= ?';
            $arg[] = $f['hasta'] . ' 23:59:59';
        }
        foreach (['origen' => self::ORIGENES, 'clase' => ['DOCUMENTO', 'TARJETA']] as $k => $ok) {
            if (! empty($f[$k]) && in_array($f[$k], $ok, true)) {
                $w[] = "t.{$k} = ?";
                $arg[] = $f[$k];
            }
        }
        if (! empty($f['revision']) && in_array($f['revision'], ['PENDIENTE', 'REVISADO', 'OBSERVADO'], true)) {
            $w[] = "COALESCE(r.estado, 'PENDIENTE') = ?";
            $arg[] = $f['revision'];
        }
        if (! empty($f['estado']) && in_array($f['estado'], ['REGISTRADO', 'ANULADO'], true)) {
            $w[] = 't.estado = ?';
            $arg[] = $f['estado'];
        }
        if (($f['conciliado'] ?? '') === '1') {
            $w[] = 'r.conciliado_at IS NOT NULL';
        } elseif (($f['conciliado'] ?? '') === '0') {
            $w[] = 'r.conciliado_at IS NULL';
        }
        if (! empty($f['cuenta_empresa_id'])) {
            $w[] = 't.cuenta_empresa_id = ?';
            $arg[] = (int) $f['cuenta_empresa_id'];
        }
        if (! empty($f['establecimiento_id'])) {
            $w[] = 't.establecimiento_id = ?';
            $arg[] = (int) $f['establecimiento_id'];
        }
        if (! empty($f['usuario_id'])) {
            $w[] = 't.usuario_id = ?';
            $arg[] = (int) $f['usuario_id'];
        }
        if (($q = trim((string) ($f['q'] ?? ''))) !== '') {
            $w[] = '(t.numero_documento LIKE ? OR t.numero_voucher LIKE ? OR t.cliente LIKE ? OR t.referencia LIKE ?)';
            array_push($arg, "%{$q}%", "%{$q}%", "%{$q}%", "%{$q}%");
        }
        $sql = "SELECT t.origen, t.origen_id, t.clave, t.clase, t.fecha, t.tipo_documento, t.numero_documento, t.fecha_documento, t.monto, t.cliente, t.referencia, t.estado, t.forma_pago_codigo,
                    t.tarjeta_tipo, t.numero_voucher, t.tarjeta_lote, t.cuenta_empresa_id, t.usuario_id, (t.comprobante IS NOT NULL) AS tiene_comprobante,
                    fp.nombre AS forma_pago, eo.nombre AS entidad_origen, cb.numero AS cuenta_numero, cb.alias AS cuenta_alias, us.nombre AS usuario,
                    COALESCE(r.estado, 'PENDIENTE') AS revision, r.nota, r.revisado_at, ur.nombre AS revisado_por, r.conciliado_at, r.conciliacion_ref, t.fecha_documento AS fecha_doc
                FROM (" . self::union() . ') t
                LEFT JOIN pagos_bancarios_rev r ON r.clave = t.clave LEFT JOIN usuarios ur ON ur.id = r.revisado_por
                LEFT JOIN formas_pago fp ON fp.codigo = t.forma_pago_codigo LEFT JOIN entidades_financieras eo ON eo.id = t.entidad_origen_id
                LEFT JOIN cuentas_bancarias cb ON cb.id = t.cuenta_empresa_id LEFT JOIN usuarios us ON us.id = t.usuario_id
                WHERE ' . implode(' AND ', $w);

        return [$sql, $arg];
    }

    /** Un pago por su origen e id, con el comprobante y el responsable (para validar permisos). */
    public static function pago(string $origen, int $id): ?array
    {
        $db = db_connect();
        [$tabla, $extra] = match ($origen) {
            'VENTA' => ['venta_pagos', null], 'PLAN' => ['plan_movimientos', null], 'COBRO' => ['cobros_cliente', null], default => [null, null],
        };
        if (! $tabla) {
            return null;
        }
        $r = $db->table($tabla)->where('id', $id)->get()->getRowArray();
        if (! $r || ($r['numero_documento'] ?? null) === null) {
            return null;
        }
        $r['_tabla'] = $tabla;
        if ($origen === 'VENTA') {
            $v = $db->table('ventas v')->select('v.usuario_id, pe.establecimiento_id')->join('puntos_emision pe', 'pe.id = v.punto_emision_id', 'left')->where('v.id', $r['venta_id'])->get()->getRowArray() ?: [];
            $r['usuario_id'] = $v['usuario_id'] ?? null;
            $r['establecimiento_id'] = $v['establecimiento_id'] ?? null;
        } elseif ($origen === 'PLAN') {
            $r['establecimiento_id'] = $db->table('planes_acumulativos')->select('establecimiento_id')->where('id', $r['plan_id'])->get()->getRowArray()['establecimiento_id'] ?? null;
        } else {
            $r['establecimiento_id'] = $db->table('sesiones_caja sc')->select('pe.establecimiento_id')->join('puntos_emision pe', 'pe.id = sc.punto_emision_id')->where('sc.id', $r['sesion_caja_id'])->get()->getRowArray()['establecimiento_id'] ?? null;
        }

        return $r;
    }
}
