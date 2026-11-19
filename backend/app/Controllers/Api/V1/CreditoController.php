<?php

namespace App\Controllers\Api\V1;

use App\Services\CreditoService;

/** Crédito a clientes, cuentas por cobrar, cobros y retenciones recibidas. */
class CreditoController extends BaseApi
{
    private function ejecutar(callable $fn, bool $crea = false)
    {
        try {
            $r = $fn();

            return $crea ? $this->respondCreated($r) : $this->respond($r);
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], $e->getCode() ?: 422);
        }
    }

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

    /** Condición SQL de la agencia del supervisor local (null si no aplica). Alias: c = cuentas_por_cobrar, v = ventas (LEFT JOIN). */
    private function condAgencia(): ?string
    {
        $a = \App\Libraries\Auth::alcance($this->usuario());

        return $a === null ? null : "COALESCE((SELECT pe.establecimiento_id FROM puntos_emision pe WHERE pe.id = v.punto_emision_id), c.establecimiento_id) = {$a}";
    }

    public function estado($clienteId = null)
    {
        return $this->ejecutar(fn () => (new CreditoService())->estado((int) $clienteId));
    }

    public function autorizar()
    {
        $d = $this->datos();

        return $this->ejecutar(fn () => (new CreditoService())->autorizar((int) ($d['cliente_id'] ?? 0), (string) ($d['usuario'] ?? ''), (string) ($d['clave'] ?? ''), (int) $this->usuario()['id']));
    }

    /** ?estado=PENDIENTE|PAGADA &cliente_id= &vencidas=1 &q= &page= &limit= */
    public function index()
    {
        [$limit, $offset, $pagina] = $this->paginar(100);
        $hoy = date('Y-m-d');
        $b = db_connect()->table('cuentas_por_cobrar c')
            ->select('c.id, c.venta_id, c.cliente_id, c.fecha, c.vencimiento, c.plazo_dias, c.total, c.cobrado, c.estado, c.origen, (c.xml_comprobante IS NOT NULL) AS tiene_xml, COALESCE(v.numero, c.numero_documento) AS factura, COALESCE(v.importe_total, c.total_original, c.total) AS total_factura, cl.razon_social AS cliente, cl.identificacion', false)
            ->select('ROUND(c.total - c.cobrado, 2) AS saldo', false)
            ->join('ventas v', 'v.id = c.venta_id', 'left')->join('clientes cl', 'cl.id = c.cliente_id')->where('c.estado !=', 'ANULADA');
        $estado = (string) ($this->request->getGet('estado') ?: 'PENDIENTE');
        if (in_array($estado, ['PENDIENTE', 'PAGADA'], true)) {
            $b->where('c.estado', $estado);
        }
        if ($cl = (int) $this->request->getGet('cliente_id')) {
            $b->where('c.cliente_id', $cl);
        }
        if ($this->request->getGet('vencidas') === '1') {
            $b->where('c.estado', 'PENDIENTE')->where('c.vencimiento <', $hoy);
        }
        if ($q = trim((string) $this->request->getGet('q'))) {
            $b->groupStart()->like('v.numero', $q)->orLike('c.numero_documento', $q)->orLike('cl.razon_social', $q)->orLike('cl.identificacion', $q)->groupEnd();
        }
        if ($cn = $this->condAgencia()) { // supervisor local: solo las facturas de su agencia
            $b->where($cn, null, false);
        }
        $total = $b->countAllResults(false);
        $items = $b->orderBy('c.vencimiento')->orderBy('c.id')->limit($limit, $offset)->get()->getResultArray();
        foreach ($items as &$i) {
            $i['dias_vencido'] = $i['estado'] === 'PENDIENTE' ? max(0, (int) floor((strtotime($hoy) - strtotime($i['vencimiento'])) / 86400)) : 0;
        }

        return $this->respond(['items' => $items, 'total' => $total, 'page' => $pagina, 'limit' => $limit]);
    }

    /** Pagos recibidos de crédito: ?desde= &hasta= (fecha del pago) &cliente_id= &tipo= &estado= &formato=csv */
    public function cobros()
    {
        $g = $this->request->getGet();
        $f = ['desde' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($g['desde'] ?? '')) ? $g['desde'] : date('Y-m-01'),
            'hasta' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($g['hasta'] ?? '')) ? $g['hasta'] : date('Y-m-d'),
            'cliente_id' => $g['cliente_id'] ?? null, 'tipo' => $g['tipo'] ?? null, 'estado' => $g['estado'] ?? null, 'agencia_sql' => $this->condAgencia()];
        $filas = \App\Libraries\CobrosCredito::consulta($f)->orderBy('m.fecha')->orderBy('m.id')->get()->getResultArray();
        if (($g['formato'] ?? '') === 'csv') {
            return $this->csv("pagos-credito-{$f['desde']}-{$f['hasta']}", ['Fecha', 'Tipo', 'Estado', 'Identificación', 'Cliente', 'Factura', 'Forma de pago', 'Referencia', 'Monto', 'Cierre de caja', 'Usuario', 'Observaciones'],
                array_map(static fn ($r) => [$r['fecha'], $r['tipo'], $r['estado'], $r['identificacion'], $r['cliente'], $r['factura'], $r['forma_pago'] ?? '', $r['referencia'], $r['monto'], $r['sesion_caja_id'] ? 'CC-' . str_pad((string) $r['sesion_caja_id'], 6, '0', STR_PAD_LEFT) : '', $r['usuario'], $r['observaciones']], $filas));
        }
        $total = 0.0;
        foreach ($filas as $r) {
            $total += $r['estado'] === 'REGISTRADO' ? (float) $r['monto'] : 0;
        }

        return $this->respond(['items' => $filas, 'total' => round($total, 2)]);
    }

    /** Cartera por edades y totales por cliente: ?al=AAAA-MM-DD &formato=csv */
    public function resumen()
    {
        $db = db_connect();
        $al = $this->request->getGet('al');
        $al = $al && preg_match('/^\d{4}-\d{2}-\d{2}$/', $al) ? $al : date('Y-m-d');
        $cn = $this->condAgencia();
        $filas = $db->query("SELECT c.id, c.cliente_id, c.vencimiento, c.fecha, c.origen, c.venta_id, (c.xml_comprobante IS NOT NULL) AS tiene_xml, ROUND(c.total - c.cobrado, 2) AS saldo, COALESCE(v.numero, c.numero_documento) AS factura, cl.razon_social AS cliente, cl.identificacion, cl.limite_credito, cl.credito_activo
                FROM cuentas_por_cobrar c LEFT JOIN ventas v ON v.id = c.venta_id JOIN clientes cl ON cl.id = c.cliente_id
               WHERE c.estado = 'PENDIENTE' AND (c.total - c.cobrado) > 0.004" . ($cn ? " AND {$cn}" : '') . " ORDER BY cl.razon_social, c.vencimiento")->getResultArray();
        $rangos = ['por_vencer' => 0.0, 'd1_30' => 0.0, 'd31_60' => 0.0, 'd61_90' => 0.0, 'd91_mas' => 0.0];
        $porCliente = [];
        foreach ($filas as &$f) {
            $dias = (int) floor((strtotime($al) - strtotime($f['vencimiento'])) / 86400);
            $k = $dias <= 0 ? 'por_vencer' : ($dias <= 30 ? 'd1_30' : ($dias <= 60 ? 'd31_60' : ($dias <= 90 ? 'd61_90' : 'd91_mas')));
            $f['dias_vencido'] = max(0, $dias);
            $f['rango'] = $k;
            $s = (float) $f['saldo'];
            $rangos[$k] = round($rangos[$k] + $s, 2);
            $porCliente[$f['cliente_id']] ??= ['cliente_id' => (int) $f['cliente_id'], 'cliente' => $f['cliente'], 'identificacion' => $f['identificacion'], 'limite' => (float) $f['limite_credito'], 'credito_activo' => (int) $f['credito_activo'], 'saldo' => 0.0, 'vencido' => 0.0];
            $porCliente[$f['cliente_id']]['saldo'] = round($porCliente[$f['cliente_id']]['saldo'] + $s, 2);
            if ($dias > 0) {
                $porCliente[$f['cliente_id']]['vencido'] = round($porCliente[$f['cliente_id']]['vencido'] + $s, 2);
            }
        }
        unset($f);
        if ($this->request->getGet('formato') === 'csv') {
            return $this->csv("cartera-{$al}", ['Cliente', 'Identificacion', 'Factura', 'Fecha', 'Vencimiento', 'Dias vencido', 'Saldo'],
                array_map(fn ($f) => [$f['cliente'], $f['identificacion'], $f['factura'], $f['fecha'], $f['vencimiento'], $f['dias_vencido'], $f['saldo']], $filas));
        }

        return $this->respond([
            'al' => $al, 'rangos' => $rangos, 'total' => round(array_sum($rangos), 2),
            'vencido' => round($rangos['d1_30'] + $rangos['d31_60'] + $rangos['d61_90'] + $rangos['d91_mas'], 2), 'clientes' => array_values($porCliente), 'items' => $filas,
        ]);
    }

    /** Factura a crédito con sus cobros, retenciones y notas de crédito aplicados. */
    public function show($id = null)
    {
        $db = db_connect();
        $c = $db->table('cuentas_por_cobrar c')->select('c.*, (c.xml_comprobante IS NOT NULL) AS tiene_xml, COALESCE(v.numero, c.numero_documento) AS factura, COALESCE(v.importe_total, c.total_original, c.total) AS total_factura, cl.razon_social AS cliente, cl.identificacion', false)
            ->join('ventas v', 'v.id = c.venta_id', 'left')->join('clientes cl', 'cl.id = c.cliente_id')->where('c.id', $id);
        if ($cn = $this->condAgencia()) {
            $c->where($cn, null, false);
        }
        $c = $c->get()->getRowArray();
        unset($c['xml_comprobante']);
        if (! $c) {
            return $this->failNotFound('Cuenta por cobrar no encontrada.');
        }
        $c['saldo'] = round((float) $c['total'] - (float) $c['cobrado'], 2);
        $c['movimientos'] = $db->table('cobros_cliente m')->select('m.*, fp.nombre AS forma_pago, u.nombre AS usuario')
            ->join('formas_pago fp', 'fp.codigo = m.forma_pago_codigo', 'left')->join('usuarios u', 'u.id = m.usuario_id')->where('m.cuenta_id', $id)->orderBy('m.id')->get()->getResultArray();

        return $this->respond($c);
    }

    /** Datos de la factura que originó la deuda, leídos del XML (propio de la cuenta o el de la venta en SIC). ?formato=xml descarga el XML. */
    public function comprobante($id = null)
    {
        $db = db_connect();
        $c = $db->table('cuentas_por_cobrar c')->select('c.id, c.xml_comprobante, c.venta_id, v.punto_emision_id', false)->join('ventas v', 'v.id = c.venta_id', 'left')->where('c.id', (int) $id);
        if ($cn = $this->condAgencia()) {
            $c->where($cn, null, false);
        }
        $c = $c->get()->getRowArray();
        if (! $c) {
            return $this->failNotFound('Cuenta por cobrar no encontrada.');
        }
        $xml = $c['xml_comprobante'];
        if (! $xml && $c['venta_id']) {
            $ce  = $db->table('comprobantes_electronicos')->select('xml_autorizado, xml_generado')->where('venta_id', $c['venta_id'])->get()->getRowArray();
            $xml = ($ce['xml_autorizado'] ?? null) ?: ($ce['xml_generado'] ?? null);
        }
        if (! $xml) {
            return $this->failNotFound('Esta cuenta no tiene el XML del comprobante.');
        }
        if ($this->request->getGet('formato') === 'xml') {
            return $this->response->setContentType('application/xml; charset=utf-8')->setHeader('Content-Disposition', "attachment; filename=\"factura-cuenta-{$c['id']}.xml\"")->setBody($xml);
        }
        try {
            return $this->respond(\App\Libraries\Sri\LectorFactura::leer($xml));
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], 422);
        }
    }

    public function cobrar($clienteId = null)
    {
        return $this->ejecutar(fn () => (new CreditoService())->cobrar((int) $clienteId, $this->datos(), $this->usuario()), true);
    }

    public function retencion($cuentaId = null)
    {
        return $this->ejecutar(fn () => (new CreditoService())->registrarRetencion((int) $cuentaId, $this->datos(), $this->usuario()), true);
    }

    public function anularCobro($id = null)
    {
        return $this->ejecutar(fn () => (new CreditoService())->anularCobro((int) $id, $this->usuario()));
    }

    /** Movimientos de un cliente con saldo corrido: ?desde= &hasta= &formato=csv */
    public function estadoCuenta($clienteId = null)
    {
        $db = db_connect();
        $cl = $db->table('clientes')->where('id', (int) $clienteId)->get()->getRowArray();
        if (! $cl) {
            return $this->failNotFound('Cliente no encontrado.');
        }
        $f = fn ($v, $def) => $v && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : $def;
        $desde = $f($this->request->getGet('desde'), date('Y-m-01'));
        $hasta = $f($this->request->getGet('hasta'), date('Y-m-d'));

        $mov = [];
        foreach ($db->query("SELECT c.fecha, c.total, c.cobrado_inicial, COALESCE(v.numero, c.numero_documento) AS numero FROM cuentas_por_cobrar c LEFT JOIN ventas v ON v.id = c.venta_id WHERE c.cliente_id = ? AND c.estado <> 'ANULADA'", [$cl['id']])->getResultArray() as $r) {
            $mov[] = ['fecha' => $r['fecha'], 'orden' => 1, 'tipo' => 'Factura a crédito', 'detalle' => "Factura {$r['numero']}", 'cargo' => (float) $r['total'], 'abono' => 0.0];
            if ((float) $r['cobrado_inicial'] > 0) {
                $mov[] = ['fecha' => $r['fecha'], 'orden' => 1, 'tipo' => 'Cobros anteriores', 'detalle' => "Cobrado antes de la migración (fact. {$r['numero']})", 'cargo' => 0.0, 'abono' => (float) $r['cobrado_inicial']];
            }
        }
        foreach ($db->query("SELECT m.fecha, m.monto, m.tipo, m.referencia, m.ret_numero, fp.nombre, COALESCE(v.numero, c.numero_documento) AS numero FROM cobros_cliente m JOIN cuentas_por_cobrar c ON c.id = m.cuenta_id LEFT JOIN ventas v ON v.id = c.venta_id
                LEFT JOIN formas_pago fp ON fp.codigo = m.forma_pago_codigo WHERE m.cliente_id = ? AND m.estado = 'REGISTRADO'", [$cl['id']])->getResultArray() as $r) {
            $tipo = ['COBRO' => 'Cobro', 'RETENCION' => 'Retención recibida', 'NOTA_CREDITO' => 'Nota de crédito'][$r['tipo']];
            $det  = $r['tipo'] === 'RETENCION' ? "Retención {$r['ret_numero']}" : ($r['tipo'] === 'NOTA_CREDITO' ? 'Nota de crédito' : ($r['nombre'] . ($r['referencia'] ? " · {$r['referencia']}" : '')));
            $mov[] = ['fecha' => $r['fecha'], 'orden' => 2, 'tipo' => $tipo, 'detalle' => "{$det} (fact. {$r['numero']})", 'cargo' => 0.0, 'abono' => (float) $r['monto']];
        }
        usort($mov, fn ($a, $b) => [$a['fecha'], $a['orden']] <=> [$b['fecha'], $b['orden']]);
        $inicial = $saldo = 0.0;
        $filas = [];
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
            return $this->csv("estado-cuenta-cliente-{$cl['identificacion']}", ['Fecha', 'Tipo', 'Detalle', 'Cargo', 'Abono', 'Saldo'],
                array_merge([[$desde, 'Saldo inicial', '', '', '', $inicial]], array_map(fn ($m) => [$m['fecha'], $m['tipo'], $m['detalle'], $m['cargo'], $m['abono'], $m['saldo']], $filas)));
        }

        return $this->respond([
            'cliente' => ['id' => (int) $cl['id'], 'razon_social' => $cl['razon_social'], 'identificacion' => $cl['identificacion']], 'desde' => $desde, 'hasta' => $hasta,
            'saldo_inicial' => $inicial, 'cargos' => $cargos, 'abonos' => $abonos, 'saldo_final' => round($inicial + $cargos - $abonos, 2), 'movimientos' => $filas,
        ]);
    }
}
