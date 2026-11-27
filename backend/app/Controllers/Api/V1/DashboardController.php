<?php

namespace App\Controllers\Api\V1;

class DashboardController extends BaseApi
{
    public function resumen()
    {
        $db  = db_connect();
        $hoy = date('Y-m-d');
        $u   = $this->usuario();
        $filtroUsuario = \App\Libraries\Auth::limitadoAPropias($u, 'cajero') ? ' AND usuario_id = ' . (int) $u['id'] : '';
        $alcance = \App\Libraries\Auth::alcance($u); // supervisor local: todo el panel se limita a su agencia
        if ($alcance !== null) {
            $filtroUsuario .= ' AND punto_emision_id IN (SELECT id FROM puntos_emision WHERE establecimiento_id = ' . $alcance . ')';
        }

        $dia = $db->query(
            "SELECT COUNT(*) n, COALESCE(SUM(importe_total),0) total, COALESCE(SUM(total_iva),0) iva
               FROM ventas WHERE estado='EMITIDA' AND DATE(fecha_emision) = ?$filtroUsuario",
            [$hoy]
        )->getRowArray();
        $mes = $db->query(
            "SELECT COALESCE(SUM(importe_total),0) total FROM ventas
              WHERE estado='EMITIDA' AND fecha_emision >= ?$filtroUsuario",
            [date('Y-m-01 00:00:00')]
        )->getRowArray();
        $serie = $db->query(
            "SELECT DATE(fecha_emision) AS dia, SUM(importe_total) AS total FROM ventas
              WHERE estado='EMITIDA' AND fecha_emision >= ?$filtroUsuario GROUP BY DATE(fecha_emision) ORDER BY dia",
            [date('Y-m-d 00:00:00', strtotime('-13 days'))]
        )->getResultArray();
        $top = $db->query(
            "SELECT vd.descripcion, SUM(vd.cantidad) AS cantidad, SUM(vd.base_imponible) AS total
               FROM venta_detalles vd JOIN ventas v ON v.id = vd.venta_id AND v.estado='EMITIDA'
              WHERE v.fecha_emision >= ?$filtroUsuario GROUP BY vd.descripcion ORDER BY total DESC LIMIT 5",
            [date('Y-m-01 00:00:00')]
        )->getResultArray();
        $pendientes = $db->table('comprobantes_electronicos ce')->join('ventas v', 'v.id = ce.venta_id', 'left')->join('notas_credito nc', 'nc.id = ce.nota_credito_id', 'left')->join('retenciones r', 'r.id = ce.retencion_id', 'left')->join('guias_remision gr', 'gr.id = ce.guia_remision_id', 'left')
            // mismo criterio que la lista «pendientes» de Comprobantes: no autorizados y de documentos vigentes (los anulados no se envían)
            ->where('ce.estado !=', 'AUTORIZADO')->where("COALESCE(v.estado, r.estado, gr.estado, 'EMITIDA') = 'EMITIDA'", null, false);
        if ($c = \App\Libraries\Auth::condicionPunto($u, 'COALESCE(v.punto_emision_id, nc.punto_emision_id, r.punto_emision_id, gr.punto_emision_id)')) {
            $pendientes->where($c, null, false);
        }
        $pendientes = $pendientes->countAllResults();
        $bajoMinimo = $alcance === null
            ? $db->table('productos')->where(['activo' => 1, 'controla_stock' => 1])->where('stock <= stock_minimo', null, false)->countAllResults()
            : (int) $db->query('SELECT COUNT(*) n FROM productos p LEFT JOIN stock_establecimiento se ON se.producto_id = p.id AND se.establecimiento_id = ? WHERE p.activo = 1 AND p.controla_stock = 1 AND COALESCE(se.stock, 0) <= p.stock_minimo', [$alcance])->getRowArray()['n'];

        $cxp = null;
        if (\App\Libraries\Auth::tiene($u, 'admin', 'supervisor', 'gerencia')) {
            $cxp = $db->query("SELECT COALESCE(SUM(importe_total - pagado - retenido),0) total,
                    COALESCE(SUM(CASE WHEN COALESCE(vencimiento, fecha) < ? THEN importe_total - pagado - retenido ELSE 0 END),0) vencido
                 FROM transacciones_proveedor WHERE estado = 'REGISTRADA' AND (importe_total - pagado - retenido) > 0.004" . ($alcance !== null ? " AND establecimiento_id = {$alcance}" : '') . '', [$hoy])->getRowArray();
            $cxp = ['total' => (float) $cxp['total'], 'vencido' => (float) $cxp['vencido']];
        }

        $cxc = null;
        if (\App\Libraries\Auth::tiene($u, 'admin', 'supervisor', 'gerencia')) {
            $r = $db->query("SELECT COALESCE(SUM(total - cobrado),0) total, COALESCE(SUM(CASE WHEN vencimiento < ? THEN total - cobrado ELSE 0 END),0) vencido
                FROM cuentas_por_cobrar WHERE estado = 'PENDIENTE'" . ($alcance !== null ? " AND COALESCE((SELECT pe.establecimiento_id FROM ventas v JOIN puntos_emision pe ON pe.id = v.punto_emision_id WHERE v.id = cuentas_por_cobrar.venta_id), establecimiento_id) = {$alcance}" : ''), [$hoy])->getRowArray();
            $cxc = ['total' => (float) $r['total'], 'vencido' => (float) $r['vencido']];
        }

        return $this->respond([
            'hoy' => ['ventas' => (int) $dia['n'], 'total' => (float) $dia['total'], 'iva' => (float) $dia['iva']],
            'mes_total' => (float) $mes['total'], 'serie' => $serie, 'top_productos' => $top,
            'firma' => \App\Libraries\Auth::tiene($u, 'admin') ? \App\Libraries\FirmaElectronica::estado() : null,
            'cuentas_por_pagar' => $cxp, 'cuentas_por_cobrar' => $cxc, 'comprobantes_pendientes' => $pendientes, 'productos_bajo_minimo' => $bajoMinimo,
        ]);
    }
}
