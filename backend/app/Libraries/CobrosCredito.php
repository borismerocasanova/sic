<?php

namespace App\Libraries;

/** Consulta de los pagos recibidos sobre cuentas por cobrar (cobros, retenciones y notas de crédito aplicadas). */
class CobrosCredito
{
    private const SELECT = "m.id, m.lote, m.tipo, m.fecha, m.monto, m.estado, m.forma_pago_codigo, fp.nombre AS forma_pago, m.referencia, m.observaciones, m.ret_numero, m.ret_autorizacion, m.ret_renta, m.ret_iva,
        m.sesion_caja_id, m.created_at, m.updated_at, us.nombre AS usuario, m.usuario_id, v.vendedor_empleado_id AS vendedor_id, COALESCE(m.establecimiento_id, (SELECT pe.establecimiento_id FROM sesiones_caja sc JOIN puntos_emision pe ON pe.id = sc.punto_emision_id WHERE sc.id = m.sesion_caja_id), (SELECT ev.id FROM establecimientos ev WHERE ev.codigo = v.establecimiento)) AS establecimiento_id, cl.identificacion, cl.razon_social AS cliente, m.cuenta_id,
        COALESCE(v.numero, c.numero_documento) AS factura, v.tipo_comprobante AS venta_tipo, c.vencimiento, c.origen AS origen_cuenta, ce.clave_acceso,
        c.total AS cuenta_total, c.cobrado AS cuenta_cobrado, c.estado AS cuenta_estado, COALESCE(v.importe_total, c.total_original, c.total) AS total_factura,
        m.tipo_documento, m.numero_documento, m.fecha_documento, m.entidad_origen_id, eo.nombre AS entidad_origen, m.cuenta_empresa_id, cb.numero AS cuenta_destino,
        m.tarjeta_tipo, m.numero_voucher, m.tarjeta_lote, m.banco_tarjeta_id, bt.nombre AS banco_tarjeta, tt.id AS tarjeta_id, (m.comprobante IS NOT NULL) AS tiene_comprobante,
        m.nota_credito_id, nc.numero AS nota_credito, fp.codigo_sri";

    /**
     * Builder base con los joins. Filtros: desde/hasta (fecha del pago), cambios_desde (updated_at), sesion_id, cliente_id, tipo, estado, agencia_sql (condición extra).
     */
    public static function consulta(array $f = [])
    {
        $b = db_connect()->table('cobros_cliente m')->select(self::SELECT)
            ->join('cuentas_por_cobrar c', 'c.id = m.cuenta_id')->join('ventas v', 'v.id = c.venta_id', 'left')
            ->join('comprobantes_electronicos ce', 'ce.venta_id = v.id', 'left')->join('clientes cl', 'cl.id = m.cliente_id')
            ->join('formas_pago fp', 'fp.codigo = m.forma_pago_codigo', 'left')->join('usuarios us', 'us.id = m.usuario_id')
            ->join('entidades_financieras eo', 'eo.id = m.entidad_origen_id', 'left')->join('entidades_financieras bt', 'bt.id = m.banco_tarjeta_id', 'left')->join('cuentas_bancarias cb', 'cb.id = m.cuenta_empresa_id', 'left')
            ->join('tipos_tarjeta tt', 'tt.nombre = m.tarjeta_tipo', 'left')->join('notas_credito nc', 'nc.id = m.nota_credito_id', 'left');
        if (! empty($f['desde'])) {
            $b->where('m.fecha >=', $f['desde']);
        }
        if (! empty($f['hasta'])) {
            $b->where('m.fecha <=', $f['hasta']);
        }
        if (! empty($f['cambios_desde'])) {
            $b->where('m.updated_at >=', $f['cambios_desde']);
        }
        if (! empty($f['sesion_id'])) {
            $b->where('m.sesion_caja_id', (int) $f['sesion_id']);
        }
        if (! empty($f['cliente_id'])) {
            $b->where('m.cliente_id', (int) $f['cliente_id']);
        }
        if (! empty($f['tipo']) && in_array($f['tipo'], ['COBRO', 'RETENCION', 'NOTA_CREDITO'], true)) {
            $b->where('m.tipo', $f['tipo']);
        }
        if (! empty($f['estado']) && in_array($f['estado'], ['REGISTRADO', 'ANULADO'], true)) {
            $b->where('m.estado', $f['estado']);
        }
        if (! empty($f['agencia_sql'])) {
            $b->where($f['agencia_sql'], null, false);
        }

        return $b;
    }

    /** Pagos de crédito recibidos en una sesión de caja (para el cuadre). */
    public static function deSesion(int $sesionId): array
    {
        return array_map(static fn ($r) => [
            'id' => (int) $r['id'], 'tipo' => $r['tipo'], 'fecha' => $r['fecha'], 'monto' => round((float) $r['monto'], 2), 'estado' => $r['estado'],
            'establecimiento_id' => $r['establecimiento_id'] !== null ? (int) $r['establecimiento_id'] : null, 'usuario_id' => (int) $r['usuario_id'], 'vendedor_id' => $r['vendedor_id'] !== null ? (int) $r['vendedor_id'] : null,
            'forma_pago' => $r['forma_pago'], 'referencia' => $r['referencia'], 'cliente' => $r['cliente'], 'identificacion' => $r['identificacion'], 'factura' => $r['factura'],
        ], self::consulta(['sesion_id' => $sesionId])->orderBy('m.id')->get()->getResultArray());
    }
}
