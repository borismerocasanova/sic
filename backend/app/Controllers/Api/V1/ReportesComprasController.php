<?php

namespace App\Controllers\Api\V1;

use App\Services\CompraService;

/** Reportes de compras, gastos y cuentas por pagar (administración y supervisión). */
class ReportesComprasController extends BaseApi
{
    private function csv(string $nombre, array $cabecera, array $filas)
    {
        $f = fopen('php://temp', 'w+');
        fwrite($f, "\xEF\xBB\xBF");
        fputcsv($f, $cabecera, ';');
        foreach ($filas as $r) {
            fputcsv($f, array_values($r), ';');
        }
        rewind($f);
        $out = stream_get_contents($f);
        fclose($f);

        return $this->response->setContentType('text/csv; charset=utf-8')->setHeader('Content-Disposition', "attachment; filename=\"{$nombre}.csv\"")->setBody($out);
    }

    private static function fecha(?string $f, ?string $def): ?string
    {
        return $f && preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) && strtotime($f) ? $f : $def;
    }

    /** Cuentas por pagar con su antigüedad: ?proveedor_id= &al=AAAA-MM-DD &formato=csv */
    public function cuentasPorPagar()
    {
        $db = db_connect();
        $al = self::fecha($this->request->getGet('al'), date('Y-m-d'));
        $b  = $db->table('transacciones_proveedor t')
            ->select('t.id, t.numero, t.tipo, t.fecha, t.vencimiento, t.importe_total, t.pagado, t.retenido, t.proveedor_id, p.razon_social AS proveedor, p.identificacion, d.numero AS factura', false)
            ->select('ROUND(t.importe_total - t.pagado - t.retenido, 2) AS saldo', false)
            ->join('proveedores p', 'p.id = t.proveedor_id')->join('documentos_proveedor d', 'd.id = t.documento_id', 'left')
            ->where('t.estado', 'REGISTRADA')->where('(t.importe_total - t.pagado - t.retenido) > 0.004', null, false);
        if ($pv = (int) $this->request->getGet('proveedor_id')) {
            $b->where('t.proveedor_id', $pv);
        }
        \App\Libraries\Auth::acotar($b, $this->usuario(), 't.establecimiento_id'); // supervisor local: solo su agencia
        $filas = $b->orderBy('p.razon_social')->orderBy('t.vencimiento')->get()->getResultArray();

        $buckets = ['por_vencer' => 0.0, 'd1_30' => 0.0, 'd31_60' => 0.0, 'd61_90' => 0.0, 'd91_mas' => 0.0];
        $porProv = [];
        foreach ($filas as &$f) {
            $venc = $f['vencimiento'] ?: $f['fecha'];
            $dias = (int) floor((strtotime($al) - strtotime($venc)) / 86400);
            $f['dias_vencido'] = max(0, $dias);
            $k = $dias <= 0 ? 'por_vencer' : ($dias <= 30 ? 'd1_30' : ($dias <= 60 ? 'd31_60' : ($dias <= 90 ? 'd61_90' : 'd91_mas')));
            $f['rango'] = $k;
            $s = (float) $f['saldo'];
            $buckets[$k] = round($buckets[$k] + $s, 2);
            $porProv[$f['proveedor_id']] ??= ['proveedor_id' => (int) $f['proveedor_id'], 'proveedor' => $f['proveedor'], 'identificacion' => $f['identificacion'], 'saldo' => 0.0, 'vencido' => 0.0];
            $porProv[$f['proveedor_id']]['saldo'] = round($porProv[$f['proveedor_id']]['saldo'] + $s, 2);
            if ($dias > 0) {
                $porProv[$f['proveedor_id']]['vencido'] = round($porProv[$f['proveedor_id']]['vencido'] + $s, 2);
            }
        }
        unset($f);

        if ($this->request->getGet('formato') === 'csv') {
            return $this->csv("cuentas-por-pagar-{$al}", ['Proveedor', 'RUC', 'Transaccion', 'Factura', 'Fecha', 'Vencimiento', 'Dias vencido', 'Total', 'Pagado', 'Retenido', 'Saldo'],
                array_map(fn ($f) => [$f['proveedor'], $f['identificacion'], $f['numero'], $f['factura'], $f['fecha'], $f['vencimiento'], $f['dias_vencido'], $f['importe_total'], $f['pagado'], $f['retenido'], $f['saldo']], $filas));
        }

        return $this->respond([
            'al' => $al, 'rangos' => $buckets, 'total' => round(array_sum($buckets), 2), 'vencido' => round($buckets['d1_30'] + $buckets['d31_60'] + $buckets['d61_90'] + $buckets['d91_mas'], 2),
            'proveedores' => array_values($porProv), 'items' => $filas,
        ]);
    }

    /** Movimientos de un proveedor con saldo corrido: ?desde= &hasta= &formato=csv */
    public function estadoCuenta($proveedorId = null)
    {
        $db   = db_connect();
        $prov = $db->table('proveedores')->where('id', (int) $proveedorId)->get()->getRowArray();
        if (! $prov) {
            return $this->failNotFound('Proveedor no encontrado.');
        }
        $desde = self::fecha($this->request->getGet('desde'), date('Y-m-01'));
        $hasta = self::fecha($this->request->getGet('hasta'), date('Y-m-d'));

        $mov = [];
        $a   = \App\Libraries\Auth::alcance($this->usuario());
        $cond = $a === null ? '' : " AND t.establecimiento_id = {$a}";
        foreach ($db->query("SELECT t.numero, t.fecha, t.importe_total, t.tipo, d.numero AS factura FROM transacciones_proveedor t LEFT JOIN documentos_proveedor d ON d.id = t.documento_id WHERE t.proveedor_id = ?{$cond} AND t.estado = 'REGISTRADA'", [$prov['id']])->getResultArray() as $r) {
            $mov[] = ['fecha' => $r['fecha'], 'orden' => 1, 'tipo' => $r['tipo'] === 'COMPRA' ? 'Compra' : 'Gasto', 'detalle' => "Factura {$r['factura']} ({$r['numero']})", 'cargo' => (float) $r['importe_total'], 'abono' => 0.0];
        }
        foreach ($db->query("SELECT pg.fecha, pg.monto, pg.referencia, fp.nombre, t.numero FROM pagos_proveedor pg JOIN transacciones_proveedor t ON t.id = pg.transaccion_id JOIN formas_pago fp ON fp.codigo = pg.forma_pago_codigo WHERE t.proveedor_id = ?{$cond} AND pg.estado = 'REGISTRADO' AND t.estado = 'REGISTRADA'", [$prov['id']])->getResultArray() as $r) {
            $mov[] = ['fecha' => $r['fecha'], 'orden' => 2, 'tipo' => 'Pago', 'detalle' => "{$r['nombre']}" . ($r['referencia'] ? " · {$r['referencia']}" : '') . " ({$r['numero']})", 'cargo' => 0.0, 'abono' => (float) $r['monto']];
        }
        foreach ($db->query("SELECT DATE(r.fecha_emision) AS fecha, r.total_retenido, r.numero FROM retenciones r JOIN transacciones_proveedor t ON t.id = r.transaccion_id WHERE t.proveedor_id = ?{$cond} AND r.estado = 'EMITIDA' AND t.estado = 'REGISTRADA'", [$prov['id']])->getResultArray() as $r) {
            $mov[] = ['fecha' => $r['fecha'], 'orden' => 3, 'tipo' => 'Retención', 'detalle' => "Retención {$r['numero']}", 'cargo' => 0.0, 'abono' => (float) $r['total_retenido']];
        }
        usort($mov, fn ($a, $b) => [$a['fecha'], $a['orden']] <=> [$b['fecha'], $b['orden']]);

        $inicial = 0.0;
        $filas = [];
        $saldo = 0.0;
        foreach ($mov as $m) {
            $saldo = round($saldo + $m['cargo'] - $m['abono'], 2);
            if ($m['fecha'] < $desde) {
                $inicial = $saldo;
            } elseif ($m['fecha'] <= $hasta) {
                $filas[] = $m + ['saldo' => $saldo];
            }
        }
        $cargos = round(array_sum(array_column($filas, 'cargo')), 2);
        $abonos = round(array_sum(array_column($filas, 'abono')), 2);

        if ($this->request->getGet('formato') === 'csv') {
            return $this->csv("estado-cuenta-{$prov['identificacion']}", ['Fecha', 'Tipo', 'Detalle', 'Cargo', 'Abono', 'Saldo'],
                array_merge([[$desde, 'Saldo inicial', '', '', '', $inicial]], array_map(fn ($m) => [$m['fecha'], $m['tipo'], $m['detalle'], $m['cargo'], $m['abono'], $m['saldo']], $filas)));
        }

        return $this->respond([
            'proveedor' => ['id' => (int) $prov['id'], 'razon_social' => $prov['razon_social'], 'identificacion' => $prov['identificacion']],
            'desde' => $desde, 'hasta' => $hasta, 'saldo_inicial' => $inicial, 'cargos' => $cargos, 'abonos' => $abonos,
            'saldo_final' => round($inicial + $cargos - $abonos, 2), 'movimientos' => $filas,
        ]);
    }

    /** Totales de compras y gastos: ?desde= &hasta= &agrupar=proveedor|categoria|mes|tipo &tipo= &formato=csv */
    public function resumen()
    {
        $db    = db_connect();
        $desde = self::fecha($this->request->getGet('desde'), date('Y-m-01'));
        $hasta = self::fecha($this->request->getGet('hasta'), date('Y-m-d'));
        $agr   = $this->request->getGet('agrupar') ?: 'proveedor';
        $expr  = match ($agr) {
            'categoria' => "COALESCE(cg.nombre, IF(t.tipo = 'COMPRA', 'Ingreso de mercadería', 'Sin categoría'))",
            'mes'       => "DATE_FORMAT(t.fecha, '%Y-%m')",
            'tipo'      => "IF(t.tipo = 'COMPRA', 'Ingreso de mercadería', 'Gasto')",
            default     => 'p.razon_social',
        };
        $b = $db->table('transacciones_proveedor t')
            ->select("{$expr} AS grupo, COUNT(*) AS n, SUM(t.total_sin_impuestos) AS sin_impuestos, SUM(t.total_iva) AS iva, SUM(t.importe_total) AS total, SUM(t.retenido) AS retenido, SUM(t.pagado) AS pagado, SUM(t.importe_total - t.pagado - t.retenido) AS saldo", false)
            ->join('proveedores p', 'p.id = t.proveedor_id')->join('categorias_gasto cg', 'cg.id = t.categoria_gasto_id', 'left')
            ->where('t.estado', 'REGISTRADA')->where('t.fecha >=', $desde)->where('t.fecha <=', $hasta);
        if (in_array($t = $this->request->getGet('tipo'), ['COMPRA', 'GASTO'], true)) {
            $b->where('t.tipo', $t);
        }
        \App\Libraries\Auth::acotar($b, $this->usuario(), 't.establecimiento_id');
        $filas = $b->groupBy($expr, false)->orderBy($agr === 'mes' ? 'grupo' : 'total', $agr === 'mes' ? 'ASC' : 'DESC')->get()->getResultArray();
        $tot = ['n' => 0, 'sin_impuestos' => 0.0, 'iva' => 0.0, 'total' => 0.0, 'retenido' => 0.0, 'pagado' => 0.0, 'saldo' => 0.0];
        foreach ($filas as &$f) {
            foreach ($tot as $k => $_) {
                $f[$k] = $k === 'n' ? (int) $f[$k] : round((float) $f[$k], 2);
                $tot[$k] = round($tot[$k] + $f[$k], 2);
            }
        }
        unset($f);

        if ($this->request->getGet('formato') === 'csv') {
            return $this->csv("compras-gastos-{$desde}-{$hasta}", ['Grupo', 'Transacciones', 'Subtotal', 'IVA', 'Total', 'Retenido', 'Pagado', 'Saldo'],
                array_map(fn ($f) => [$f['grupo'], $f['n'], $f['sin_impuestos'], $f['iva'], $f['total'], $f['retenido'], $f['pagado'], $f['saldo']], $filas));
        }

        return $this->respond(['desde' => $desde, 'hasta' => $hasta, 'agrupar' => $agr, 'items' => $filas, 'totales' => $tot]);
    }

    /** Pago único a un proveedor repartido entre sus cuentas pendientes. */
    public function pagarProveedor($proveedorId = null)
    {
        try {
            return $this->respond((new CompraService())->pagarProveedor((int) $proveedorId, $this->datos(), $this->usuario()));
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], $e->getCode() ?: 422);
        }
    }
}
