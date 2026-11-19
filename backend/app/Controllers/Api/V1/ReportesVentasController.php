<?php

namespace App\Controllers\Api\V1;

use App\Libraries\Auth;

/**
 * Revisión gerencial de ventas (solo lectura): descuentos aplicados y facturas anuladas o editadas.
 * Solo administración, supervisión general y gerencia (un supervisor de una sola agencia queda fuera).
 */
class ReportesVentasController extends BaseApi
{
    private function permitido(): bool
    {
        $u = $this->usuario();

        return Auth::tiene($u, 'admin', 'supervisor', 'gerencia') && Auth::alcance($u) === null;
    }

    private function fecha(string $k, string $def): string
    {
        $v = (string) ($this->request->getGet($k) ?? '');

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : $def;
    }

    private function csv(string $nombre, array $cab, array $filas)
    {
        $h = fopen('php://temp', 'w+');
        fwrite($h, "\xEF\xBB\xBF");
        fputcsv($h, $cab, ';');
        foreach ($filas as $f) {
            fputcsv($h, $f, ';');
        }
        rewind($h);
        $out = stream_get_contents($h);
        fclose($h);

        return $this->response->setContentType('text/csv; charset=utf-8')->setHeader('Content-Disposition', "attachment; filename=\"{$nombre}.csv\"")->setBody($out);
    }

    /**
     * Descuentos por línea de factura emitida: ?desde= &hasta= &establecimiento_id= &usuario_id= &pct_min= &alerta=minimo|costo &q= (factura, cliente o producto) &formato=csv &page= &limit=
     * «Bajo mínimo»: el precio neto quedó por debajo del precio mínimo actual del producto; «bajo costo»: por debajo de su costo actual.
     */
    public function descuentos()
    {
        if (! $this->permitido()) {
            return $this->respond(['mensaje' => 'La revisión de descuentos está disponible para gerencia y supervisión general.'], 403);
        }
        $g     = $this->request->getGet();
        $desde = $this->fecha('desde', date('Y-m-01'));
        $hasta = $this->fecha('hasta', date('Y-m-d'));
        $db    = db_connect();

        $from = "FROM venta_detalles d JOIN ventas v ON v.id = d.venta_id AND v.estado = 'EMITIDA'
                 JOIN usuarios us ON us.id = v.usuario_id JOIN puntos_emision pe ON pe.id = v.punto_emision_id JOIN establecimientos e ON e.id = pe.establecimiento_id
                 JOIN clientes c ON c.id = v.cliente_id JOIN productos p ON p.id = d.producto_id";
        $w   = ' WHERE v.fecha_emision >= ? AND v.fecha_emision <= ?';
        $arg = [$desde . ' 00:00:00', $hasta . ' 23:59:59'];
        if ($est = (int) ($g['establecimiento_id'] ?? 0)) {
            $w .= ' AND e.id = ?';
            $arg[] = $est;
        }
        if ($uid = (int) ($g['usuario_id'] ?? 0)) {
            $w .= ' AND v.usuario_id = ?';
            $arg[] = $uid;
        }
        $bruto  = '(d.cantidad * d.precio_unitario)';
        $neto   = '(d.base_imponible / NULLIF(d.cantidad, 0))';
        $vend   = "COALESCE(NULLIF(v.vendedor_nombre, ''), us.nombre)";
        $bajoMin = "(p.precio_minimo > 0 AND {$neto} < p.precio_minimo - 0.005)";
        $bajoCosto = "(p.costo > 0 AND {$neto} < p.costo - 0.005)";

        // Filas con descuento (con los filtros finos)
        $wd   = $w . ' AND d.descuento > 0.004';
        $argd = $arg;
        if ($pm = (float) ($g['pct_min'] ?? 0)) {
            $wd .= " AND (d.descuento * 100 / NULLIF({$bruto}, 0)) >= ?";
            $argd[] = $pm;
        }
        if (($g['alerta'] ?? '') === 'minimo') {
            $wd .= " AND {$bajoMin}";
        } elseif (($g['alerta'] ?? '') === 'costo') {
            $wd .= " AND {$bajoCosto}";
        }
        if ($q = trim((string) ($g['q'] ?? ''))) {
            $wd .= ' AND (v.numero LIKE ? OR c.razon_social LIKE ? OR d.descripcion LIKE ? OR d.codigo LIKE ?)';
            array_push($argd, "%{$q}%", "%{$q}%", "%{$q}%", "%{$q}%");
        }
        $cols = "v.id AS venta_id, v.numero, v.fecha_emision, c.razon_social AS cliente, us.nombre AS cajero, {$vend} AS vendedor, e.nombre AS agencia,
                 d.codigo, d.descripcion AS producto, d.cantidad, ROUND(d.precio_unitario, 2) AS precio_lista, d.descuento, ROUND(d.descuento * 100 / NULLIF({$bruto}, 0), 2) AS pct,
                 ROUND({$neto}, 2) AS precio_neto, p.precio_minimo, p.costo, {$bajoMin} AS bajo_minimo, {$bajoCosto} AS bajo_costo";

        if (($g['formato'] ?? '') === 'csv') {
            $filas = $db->query("SELECT {$cols} {$from}{$wd} ORDER BY v.fecha_emision DESC, v.id DESC, d.id", $argd)->getResultArray();

            return $this->csv("descuentos-{$desde}-{$hasta}", ['Fecha', 'Factura', 'Cliente', 'Agencia', 'Cajero', 'Vendedor', 'Código', 'Producto', 'Cantidad', 'Precio lista', 'Descuento %', 'Descuento $', 'Precio neto', 'Precio mínimo', 'Costo', 'Bajo mínimo', 'Bajo costo'],
                array_map(static fn ($r) => [$r['fecha_emision'], $r['numero'], $r['cliente'], $r['agencia'], $r['cajero'], $r['vendedor'], $r['codigo'], $r['producto'], $r['cantidad'], $r['precio_lista'], $r['pct'], $r['descuento'], $r['precio_neto'], $r['precio_minimo'], $r['costo'], $r['bajo_minimo'] ? 'SI' : '', $r['bajo_costo'] ? 'SI' : ''], $filas));
        }

        // Resúmenes: contra el total vendido del mismo grupo (sin los filtros finos) para ver quién descuenta más en proporción
        $agr = static fn (string $clave, string $extra = '') => "SELECT {$clave} AS clave{$extra}, COUNT(DISTINCT CASE WHEN d.descuento > 0.004 THEN v.id END) AS facturas,
                SUM(d.descuento > 0.004) AS lineas, ROUND(SUM(d.descuento), 2) AS descuento, ROUND(SUM({$bruto}), 2) AS bruto,
                ROUND(SUM(d.descuento) * 100 / NULLIF(SUM({$bruto}), 0), 2) AS pct FROM venta_detalles d JOIN ventas v ON v.id = d.venta_id AND v.estado = 'EMITIDA'
                 JOIN usuarios us ON us.id = v.usuario_id JOIN puntos_emision pe ON pe.id = v.punto_emision_id JOIN establecimientos e ON e.id = pe.establecimiento_id
                 JOIN clientes c ON c.id = v.cliente_id JOIN productos p ON p.id = d.producto_id{$w} GROUP BY {$clave}{$extra}";
        $por = [
            'cajero'   => $db->query($agr('v.usuario_id', ', us.nombre') . ' HAVING descuento > 0 ORDER BY descuento DESC', $arg)->getResultArray(),
            'vendedor' => $db->query($agr($vend, '') . ' HAVING descuento > 0 ORDER BY descuento DESC', $arg)->getResultArray(),
            'agencia'  => $db->query($agr('e.id', ', e.nombre') . ' HAVING descuento > 0 ORDER BY descuento DESC', $arg)->getResultArray(),
            'producto' => $db->query($agr('d.producto_id', ', d.descripcion') . ' HAVING descuento > 0 ORDER BY descuento DESC LIMIT 10', $arg)->getResultArray(),
        ];
        $rangos = $db->query("SELECT CASE WHEN x.pct < 5 THEN '0-5' WHEN x.pct < 10 THEN '5-10' WHEN x.pct < 20 THEN '10-20' WHEN x.pct < 30 THEN '20-30' ELSE '30+' END AS rango, COUNT(*) AS lineas, ROUND(SUM(x.descuento), 2) AS descuento
            FROM (SELECT d.descuento, d.descuento * 100 / NULLIF({$bruto}, 0) AS pct {$from}{$w} AND d.descuento > 0.004) x GROUP BY rango", $arg)->getResultArray();
        $t = $db->query("SELECT COUNT(DISTINCT v.id) AS facturas, COUNT(DISTINCT CASE WHEN d.descuento > 0.004 THEN v.id END) AS facturas_desc, SUM(d.descuento > 0.004) AS lineas,
                ROUND(COALESCE(SUM(d.descuento), 0), 2) AS descuento, ROUND(COALESCE(SUM({$bruto}), 0), 2) AS bruto,
                COALESCE(SUM(d.descuento > 0.004 AND {$bajoMin}), 0) AS bajo_minimo, COALESCE(SUM(d.descuento > 0.004 AND {$bajoCosto}), 0) AS bajo_costo {$from}{$w}", $arg)->getRowArray();
        $tot = [
            'facturas' => (int) $t['facturas'], 'facturas_con_descuento' => (int) $t['facturas_desc'], 'lineas' => (int) $t['lineas'], 'descuento' => (float) $t['descuento'], 'bruto' => (float) $t['bruto'],
            'pct' => (float) $t['bruto'] > 0 ? round((float) $t['descuento'] * 100 / (float) $t['bruto'], 2) : 0.0, 'bajo_minimo' => (int) $t['bajo_minimo'], 'bajo_costo' => (int) $t['bajo_costo'],
        ];
        $n = (int) $db->query("SELECT COUNT(*) n {$from}{$wd}", $argd)->getRowArray()['n'];
        [$limit, $offset, $pagina] = $this->paginar(200);
        $items = $db->query("SELECT {$cols} {$from}{$wd} ORDER BY pct DESC, v.fecha_emision DESC LIMIT ? OFFSET ?", array_merge($argd, [$limit, $offset]))->getResultArray();

        return $this->respond(['desde' => $desde, 'hasta' => $hasta, 'totales' => $tot, 'por' => $por + ['rango' => $rangos], 'items' => $items, 'total' => $n, 'page' => $pagina, 'limit' => $limit]);
    }

    /** Facturas anuladas o editadas después de emitirse: ?desde= &hasta= &tipo=anuladas|editadas &establecimiento_id= &formato=csv */
    public function anulaciones()
    {
        if (! $this->permitido()) {
            return $this->respond(['mensaje' => 'Este reporte está disponible para gerencia y supervisión general.'], 403);
        }
        $g     = $this->request->getGet();
        $desde = $this->fecha('desde', date('Y-m-01'));
        $hasta = $this->fecha('hasta', date('Y-m-d'));
        $b = db_connect()->table('ventas v')
            ->select("v.id, v.numero, v.fecha_emision, v.estado, v.importe_total, v.motivo_anulacion, v.anulada_at, v.editada_at, v.ediciones, c.razon_social AS cliente, us.nombre AS cajero,
                ua.nombre AS anulada_por, ue.nombre AS editada_por, e.nombre AS agencia")
            ->join('clientes c', 'c.id = v.cliente_id')->join('usuarios us', 'us.id = v.usuario_id')->join('puntos_emision pe', 'pe.id = v.punto_emision_id')->join('establecimientos e', 'e.id = pe.establecimiento_id')
            ->join('usuarios ua', 'ua.id = v.anulada_por', 'left')->join('usuarios ue', 'ue.id = v.editada_por', 'left');
        $tipo = $g['tipo'] ?? '';
        if ($tipo === 'anuladas') {
            $b->where('v.estado', 'ANULADA')->where('COALESCE(v.anulada_at, v.fecha_emision) >=', $desde . ' 00:00:00')->where('COALESCE(v.anulada_at, v.fecha_emision) <=', $hasta . ' 23:59:59');
        } elseif ($tipo === 'editadas') {
            $b->where('v.ediciones >', 0)->where('v.editada_at >=', $desde . ' 00:00:00')->where('v.editada_at <=', $hasta . ' 23:59:59');
        } else {
            $b->groupStart()
                ->groupStart()->where('v.estado', 'ANULADA')->where('COALESCE(v.anulada_at, v.fecha_emision) >=', $desde . ' 00:00:00')->where('COALESCE(v.anulada_at, v.fecha_emision) <=', $hasta . ' 23:59:59')->groupEnd()
                ->orGroupStart()->where('v.ediciones >', 0)->where('v.editada_at >=', $desde . ' 00:00:00')->where('v.editada_at <=', $hasta . ' 23:59:59')->groupEnd()
                ->groupEnd();
        }
        if ($est = (int) ($g['establecimiento_id'] ?? 0)) {
            $b->where('e.id', $est);
        }
        $items = $b->orderBy('COALESCE(v.anulada_at, v.editada_at, v.fecha_emision)', 'DESC', false)->limit(1000)->get()->getResultArray();
        $tot = ['anuladas' => 0, 'monto_anulado' => 0.0, 'editadas' => 0];
        foreach ($items as $i) {
            if ($i['estado'] === 'ANULADA') {
                $tot['anuladas']++;
                $tot['monto_anulado'] += (float) $i['importe_total'];
            } else {
                $tot['editadas']++;
            }
        }
        $tot['monto_anulado'] = round($tot['monto_anulado'], 2);

        if (($g['formato'] ?? '') === 'csv') {
            return $this->csv("anulaciones-ediciones-{$desde}-{$hasta}", ['Factura', 'Emisión', 'Estado', 'Cliente', 'Agencia', 'Cajero', 'Total', 'Anulada el', 'Anulada por', 'Motivo', 'Ediciones', 'Última edición', 'Editada por'],
                array_map(static fn ($i) => [$i['numero'], $i['fecha_emision'], $i['estado'], $i['cliente'], $i['agencia'], $i['cajero'], $i['importe_total'], $i['anulada_at'], $i['anulada_por'], $i['motivo_anulacion'], $i['ediciones'], $i['editada_at'], $i['editada_por']], $items));
        }

        return $this->respond(['desde' => $desde, 'hasta' => $hasta, 'totales' => $tot, 'items' => $items]);
    }

    /**
     * Productos más vendidos con su stock actual: ?desde= &hasta= &establecimiento_id= &q= &orden=importe|cantidad|stock_asc|stock_desc &limit= (máx. 100) &formato=csv
     * Importe sin IVA de facturas emitidas (no anuladas); no descuenta las devoluciones por nota de crédito.
     * Con agencia filtrada, el stock es el de esa agencia; sin filtro, el total de la empresa.
     */
    public function productos()
    {
        if (! $this->permitido()) {
            return $this->respond(['mensaje' => 'Este reporte está disponible para gerencia y supervisión general.'], 403);
        }
        $g     = $this->request->getGet();
        $desde = $this->fecha('desde', date('Y-m-01'));
        $hasta = $this->fecha('hasta', date('Y-m-d'));
        $est   = (int) ($g['establecimiento_id'] ?? 0);
        $db    = db_connect();

        $w   = ' WHERE v.fecha_emision >= ? AND v.fecha_emision <= ?';
        $arg = [$desde . ' 00:00:00', $hasta . ' 23:59:59'];
        if ($est) {
            $w .= ' AND pe.establecimiento_id = ?';
            $arg[] = $est;
        }
        if ($q = trim((string) ($g['q'] ?? ''))) {
            $w .= ' AND (p.nombre LIKE ? OR p.codigo LIKE ? OR p.codigo_barras LIKE ?)';
            array_push($arg, "%{$q}%", "%{$q}%", "%{$q}%");
        }
        $orden  = in_array($g['orden'] ?? '', ['cantidad', 'stock_asc', 'stock_desc'], true) ? $g['orden'] : 'importe';
        $limit  = max(1, min(100, (int) ($g['limit'] ?? 30)));
        $stock  = $est ? 'COALESCE(se.stock, 0)' : 'p.stock';
        // Por stock: los que no controlan stock van al final y, a igual stock, primero el más vendido
        $orderBy = match ($orden) {
            'cantidad'   => 'cantidad DESC, p.nombre',
            'stock_asc'  => "(p.controla_stock = 0), {$stock} ASC, importe DESC",
            'stock_desc' => "(p.controla_stock = 0), {$stock} DESC, importe DESC",
            default      => 'importe DESC, p.nombre',
        };
        $joinSe = $est ? 'LEFT JOIN stock_establecimiento se ON se.producto_id = p.id AND se.establecimiento_id = ' . $est : '';
        $base   = "FROM venta_detalles d JOIN ventas v ON v.id = d.venta_id AND v.estado = 'EMITIDA' JOIN puntos_emision pe ON pe.id = v.punto_emision_id
                   JOIN productos p ON p.id = d.producto_id {$joinSe}{$w}";

        $sql = "SELECT p.id, p.codigo, p.nombre, p.controla_stock, p.stock_minimo, {$stock} AS stock, ROUND(SUM(d.cantidad), 2) AS cantidad, ROUND(SUM(d.base_imponible), 2) AS importe,
                ROUND(SUM(d.descuento), 2) AS descuento, COUNT(DISTINCT v.id) AS facturas
                {$base} GROUP BY p.id, p.codigo, p.nombre, p.controla_stock, p.stock_minimo, {$stock} ORDER BY {$orderBy} LIMIT {$limit}";
        $items = $db->query($sql, $arg)->getResultArray();
        foreach ($items as &$i) {
            $ctrl = (int) $i['controla_stock'] === 1;
            $i['controla_stock'] = $ctrl;
            $i['stock'] = $ctrl ? round((float) $i['stock'], 2) : null;
            $i['bajo_minimo'] = $ctrl && (float) $i['stock'] <= (float) $i['stock_minimo'];
        }
        unset($i);

        if (($g['formato'] ?? '') === 'csv') {
            return $this->csv("productos-mas-vendidos-{$desde}-{$hasta}", ['Código', 'Producto', 'Cantidad vendida', 'Total vendido (sin IVA)', 'Descuentos', 'Facturas', 'Stock actual', 'Stock mínimo'],
                array_map(static fn ($i) => [$i['codigo'], $i['nombre'], $i['cantidad'], $i['importe'], $i['descuento'], $i['facturas'], $i['stock'] ?? 'No controla', $i['controla_stock'] ? $i['stock_minimo'] : ''], $items));
        }
        $t = $db->query("SELECT COUNT(DISTINCT d.producto_id) AS productos, ROUND(COALESCE(SUM(d.base_imponible), 0), 2) AS importe, ROUND(COALESCE(SUM(d.cantidad), 0), 2) AS cantidad {$base}", $arg)->getRowArray();

        return $this->respond(['desde' => $desde, 'hasta' => $hasta, 'orden' => $orden, 'items' => $items,
            'totales' => ['productos' => (int) $t['productos'], 'importe' => (float) $t['importe'], 'cantidad' => (float) $t['cantidad'], 'mostrados' => count($items), 'importe_mostrado' => round(array_sum(array_column($items, 'importe')), 2), 'bajo_minimo' => count(array_filter($items, static fn ($i) => $i['bajo_minimo']))]]);
    }
}
