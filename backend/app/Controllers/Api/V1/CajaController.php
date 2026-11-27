<?php

namespace App\Controllers\Api\V1;

use App\Libraries\Caja;
use App\Libraries\CierreCaja;

class CajaController extends BaseApi
{
    /** Sesión de caja abierta del usuario con su resumen (null si no hay). */
    public function actual()
    {
        return $this->respond(['sesion' => $this->publico($this->resumen($this->abierta())), 'usa_caja' => Caja::usa(), 'arqueo_ciego' => Caja::ciego()]);
    }

    public function abrir()
    {
        $u = $this->usuario();
        $d = $this->datos();
        $d['monto_apertura'] = Caja::usa() ? ($d['monto_apertura'] ?? null) : ($d['monto_apertura'] ?? 0);
        if (! $this->validateData($d, ['monto_apertura' => 'required|decimal|greater_than_equal_to[0]'])) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        // El cajero vende únicamente en el punto de emisión que se le asignó; admin y supervisor eligen
        if (\App\Libraries\Auth::limitadoAPropias($u, 'cajero')) {
            if (! $u['punto_emision_id']) {
                return $this->respond(['mensaje' => 'Su usuario no tiene un punto de emisión asignado. Pida al administrador que se lo asigne.'], 409);
            }
            $puntoId = (int) $u['punto_emision_id'];
        } else {
            $puntoId = (int) ($d['punto_emision_id'] ?? $u['punto_emision_id'] ?? 0);
        }
        $punto = $puntoId ? db_connect()->table('puntos_emision pe')->join('establecimientos e', 'e.id = pe.establecimiento_id')
            ->where(['pe.id' => $puntoId, 'pe.activo' => 1, 'e.activo' => 1])->select('pe.*')->get()->getRowArray() : null;
        if (! $punto) {
            return $this->errorValidacion(['punto_emision_id' => 'Seleccione la agencia donde va a vender.']);
        }
        if (\App\Libraries\Auth::fueraDeAlcance($u, $punto['establecimiento_id'])) { // supervisor local: solo su agencia
            return $this->respond(['mensaje' => 'Su usuario es supervisor de una sola agencia: solo puede operar en ella.'], 403);
        }
        if ($this->abierta()) {
            return $this->respond(['mensaje' => 'Ya tiene una caja abierta.'], 409);
        }
        $ahora = date('Y-m-d H:i:s');
        $db    = db_connect();
        try {
            $db->table('sesiones_caja')->insert([
                'usuario_id' => $u['id'], 'punto_emision_id' => $punto['id'], 'estado' => 'ABIERTA',
                'fecha_apertura' => $ahora, 'monto_apertura' => $d['monto_apertura'], 'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
        } catch (\CodeIgniter\Database\Exceptions\DatabaseException $e) { // índice único: otra solicitud abrió la caja en el mismo instante
            if ((int) $e->getCode() === 1062) {
                return $this->respond(['mensaje' => 'Ya tiene una caja abierta.'], 409);
            }
            throw $e;
        }

        return $this->respondCreated(['sesion' => $this->publico($this->resumen($this->abierta()))]);
    }

    /** Denominaciones de efectivo admitidas en el arqueo (USD). */
    private const DENOMINACIONES = ['100', '50', '20', '10', '5', '2', '1', '0.50', '0.25', '0.10', '0.05', '0.01'];

    /**
     * Cierra la caja con su arqueo: efectivo contado (total o por denominaciones) y, opcionalmente,
     * lo contado en las demás formas de pago (vouchers, cheques, transferencias) frente a lo esperado.
     */
    public function cerrar()
    {
        $s = $this->abierta();
        if (! $s) {
            return $this->respond(['mensaje' => 'No tiene una caja abierta.'], 409);
        }
        $d = $this->datos();
        $r = $this->resumen($s);
        $esperado = $r['efectivo_esperado'];

        $denom = [];
        if (is_array($d['denominaciones'] ?? null)) {
            $suma = 0.0;
            foreach (self::DENOMINACIONES as $v) {
                $n = (int) ($d['denominaciones'][$v] ?? 0);
                if ($n < 0) {
                    return $this->errorValidacion(['denominaciones' => 'Las cantidades no pueden ser negativas.']);
                }
                if ($n > 0) {
                    $denom[$v] = $n;
                    $suma += $n * (float) $v;
                }
            }
            $d['efectivo_contado'] = round($suma, 2);
        }
        if (! Caja::usa()) { // sin arqueo: solo se libera la sesión (p. ej. para cambiar de agencia)
            $d['efectivo_contado'] = $esperado;
        }
        if (! $this->validateData($d, ['efectivo_contado' => 'required|decimal|greater_than_equal_to[0]', 'observaciones' => 'permit_empty|max_length[500]'])) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        $contado = round((float) $d['efectivo_contado'], 2);

        // Formas de pago distintas del efectivo (el crédito no se cobra en caja)
        $otros = [];
        foreach ($r['por_forma_pago'] as $f) {
            if ($f['es_efectivo'] || $f['codigo'] === 'CR') {
                continue;
            }
            $o = $otros[$f['codigo']] ??= ['codigo' => $f['codigo'], 'nombre' => preg_replace('/^(Cobros de crédito|Planes acumulativos) · /u', '', $f['nombre']), 'esperado' => 0.0];
            $o['esperado'] += (float) $f['total'];
            $otros[$f['codigo']] = $o;
        }
        foreach ($otros as $cod => &$o) {
            $o['esperado'] = round($o['esperado'], 2);
            $o['contado']  = is_numeric($d['otros'][$cod] ?? null) ? max(0, round((float) $d['otros'][$cod], 2)) : $o['esperado'];
            $o['diferencia'] = round($o['contado'] - $o['esperado'], 2);
        }
        unset($o);

        $ahora = date('Y-m-d H:i:s');
        $arqueo = ['denominaciones' => $denom, 'otros' => array_values($otros), 'vales' => $this->listaVales((int) $s['id']),
            'resumen' => array_intersect_key($r, array_flip(['num_ventas', 'total_ventas', 'por_forma_pago', 'planes_abonos', 'planes_devoluciones', 'num_abonos', 'efectivo_devuelto', 'vuelto_ventas', 'vales_ingreso', 'vales_salida']))];
        db_connect()->table('sesiones_caja')->where('id', $s['id'])->update([
            'estado' => 'CERRADA', 'fecha_cierre' => $ahora, 'efectivo_esperado' => $esperado, 'efectivo_contado' => $contado,
            'diferencia' => round($contado - $esperado, 2), 'observaciones' => $d['observaciones'] ?? null,
            'arqueo' => json_encode($arqueo, JSON_UNESCAPED_UNICODE), 'updated_at' => $ahora,
        ]);

        return $this->respond([
            'mensaje' => 'Caja cerrada.', 'efectivo_esperado' => $esperado, 'efectivo_contado' => $contado,
            'diferencia' => round($contado - $esperado, 2), 'otros' => array_values($otros), 'resumen' => $r, 'sesion_id' => (int) $s['id'],
        ]);
    }

    /** Recibo del cierre y arqueo (ticket de 80 mm en HTML para imprimir). Lo ve su cajero, o admin/supervisor. */
    public function recibo($id = null)
    {
        $u = $this->usuario();
        $c = CierreCaja::datos((int) $id);
        if (! $c || (\App\Libraries\Auth::limitadoAPropias($u, 'cajero') && (int) $c['usuario']['id'] !== (int) $u['id'])) {
            return $this->failNotFound('Cierre de caja no encontrado.');
        }
        $est = db_connect()->table('establecimientos')->where('codigo', $c['establecimiento'])->get()->getRowArray() ?? [];
        if (\App\Libraries\Auth::fueraDeAlcance($u, $est['id'] ?? 0)) {
            return $this->failNotFound('Cierre de caja no encontrado.');
        }

        return $this->response->setContentType('text/html')->setBody(view('documentos/cierre_caja', [
            'c' => $c, 'empresa' => db_connect()->table('empresa')->where('id', 1)->get()->getRowArray(), 'est' => $est,
        ]));
    }

    /**
     * Reporte de cuadres de caja (sesiones cerradas): ?desde= &hasta= &establecimiento_id= &q= (cajero) &diferencia=1 (solo con diferencia) &formato=csv
     * El cajero ve solo sus cierres; un supervisor local, los de su agencia.
     */
    public function cierres()
    {
        $u = $this->usuario();
        $g = $this->request->getGet();
        $desde = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($g['desde'] ?? '')) ? $g['desde'] : date('Y-m-01');
        $hasta = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($g['hasta'] ?? '')) ? $g['hasta'] : date('Y-m-d');
        $b = db_connect()->table('sesiones_caja s')
            ->select('s.id, s.fecha_apertura, s.fecha_cierre, s.monto_apertura, s.efectivo_esperado, s.efectivo_contado, s.diferencia, s.observaciones, s.arqueo, us.nombre AS cajero, e.nombre AS agencia, e.codigo AS establecimiento, pe.codigo AS punto_emision')
            ->join('usuarios us', 'us.id = s.usuario_id')->join('puntos_emision pe', 'pe.id = s.punto_emision_id')->join('establecimientos e', 'e.id = pe.establecimiento_id')
            ->where('s.estado', 'CERRADA')->where('s.fecha_cierre >=', $desde . ' 00:00:00')->where('s.fecha_cierre <=', $hasta . ' 23:59:59');
        if (\App\Libraries\Auth::limitadoAPropias($u, 'cajero')) {
            $b->where('s.usuario_id', $u['id']);
        }
        if (($a = \App\Libraries\Auth::alcance($u)) !== null) {
            $b->where('e.id', $a);
        } elseif ($est = (int) ($g['establecimiento_id'] ?? 0)) {
            $b->where('e.id', $est);
        }
        if ($q = trim((string) ($g['q'] ?? ''))) {
            $b->like('us.nombre', $q);
        }
        if (($g['diferencia'] ?? '') === '1') {
            $b->where('ABS(s.diferencia) >', 0.004, false);
        }
        $items = $b->orderBy('s.fecha_cierre', 'DESC')->get()->getResultArray();
        $tot = ['cierres' => count($items), 'esperado' => 0.0, 'contado' => 0.0, 'sobrantes' => 0.0, 'faltantes' => 0.0, 'con_diferencia' => 0];
        foreach ($items as &$i) {
            $a = json_decode((string) $i['arqueo'], true) ?: [];
            $i['total_ventas'] = round((float) ($a['resumen']['total_ventas'] ?? 0), 2);
            $i['num_ventas']   = (int) ($a['resumen']['num_ventas'] ?? 0);
            $i['dif_otras']    = round(array_sum(array_map(static fn ($o) => (float) $o['diferencia'], $a['otros'] ?? [])), 2);
            $i['numero']       = 'CC-' . str_pad((string) $i['id'], 6, '0', STR_PAD_LEFT);
            unset($i['arqueo']);
            $d = (float) $i['diferencia'];
            $tot['esperado'] += (float) $i['efectivo_esperado'];
            $tot['contado']  += (float) $i['efectivo_contado'];
            $tot['sobrantes'] += $d > 0 ? $d : 0;
            $tot['faltantes'] += $d < 0 ? -$d : 0;
            $tot['con_diferencia'] += abs($d) > 0.004 ? 1 : 0;
        }
        unset($i);
        $tot = array_map(static fn ($v) => is_float($v) ? round($v, 2) : $v, $tot);

        if (($g['formato'] ?? '') === 'csv') {
            $f = fopen('php://temp', 'w+');
            fwrite($f, "\xEF\xBB\xBF");
            fputcsv($f, ['Cierre', 'Apertura', 'Cierre fecha', 'Agencia', 'Punto', 'Cajero', 'Fondo inicial', 'Ventas', 'Total ventas', 'Efectivo esperado', 'Efectivo contado', 'Diferencia', 'Dif. otras formas', 'Observaciones'], ';');
            foreach ($items as $i) {
                fputcsv($f, [$i['numero'], $i['fecha_apertura'], $i['fecha_cierre'], $i['agencia'], $i['establecimiento'] . '-' . $i['punto_emision'], $i['cajero'], $i['monto_apertura'], $i['num_ventas'], $i['total_ventas'], $i['efectivo_esperado'], $i['efectivo_contado'], $i['diferencia'], $i['dif_otras'], $i['observaciones']], ';');
            }
            rewind($f);
            $out = stream_get_contents($f);
            fclose($f);

            return $this->response->setContentType('text/csv; charset=utf-8')->setHeader('Content-Disposition', "attachment; filename=\"cuadres-caja-{$desde}-{$hasta}.csv\"")->setBody($out);
        }

        return $this->respond(['items' => $items, 'totales' => $tot, 'desde' => $desde, 'hasta' => $hasta]);
    }

    /** Detalle de un cierre (mismos datos del recibo, en JSON). */
    public function cierre($id = null)
    {
        $u = $this->usuario();
        $c = CierreCaja::datos((int) $id);
        if (! $c || (\App\Libraries\Auth::limitadoAPropias($u, 'cajero') && (int) $c['usuario']['id'] !== (int) $u['id'])) {
            return $this->failNotFound('Cierre de caja no encontrado.');
        }
        $est = db_connect()->table('establecimientos')->where('codigo', $c['establecimiento'])->get()->getRowArray() ?? [];
        if (\App\Libraries\Auth::fueraDeAlcance($u, $est['id'] ?? 0)) {
            return $this->failNotFound('Cierre de caja no encontrado.');
        }

        return $this->respond($c);
    }

    /**
     * Reporte de ingresos (dinero recibido) por punto de venta, planes acumulativos y cuentas por cobrar:
     * ?desde= &hasta= &origen=VENTA|PLAN|COBRO &forma= &establecimiento_id= &usuario_id= &formato=csv &page= &limit=
     * Solo administración y supervisión general (los cajeros y los supervisores de una sola agencia no lo ven).
     */
    public function ingresos()
    {
        $u = $this->usuario();
        if (! \App\Libraries\Auth::tiene($u, 'admin', 'supervisor', 'gerencia') || \App\Libraries\Auth::alcance($u) !== null) {
            return $this->respond(['mensaje' => 'El reporte de ingresos está disponible solo para administración y supervisión general.'], 403);
        }
        $g = $this->request->getGet();
        $f = [
            'desde' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($g['desde'] ?? '')) ? $g['desde'] : date('Y-m-01'),
            'hasta' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($g['hasta'] ?? '')) ? $g['hasta'] : date('Y-m-d'),
            'origen' => $g['origen'] ?? null, 'forma' => $g['forma'] ?? null, 'establecimiento_id' => $g['establecimiento_id'] ?? null, 'usuario_id' => $g['usuario_id'] ?? null,
        ];
        $db = db_connect();
        [$sql, $arg] = \App\Libraries\Ingresos::sql($f);

        if (($g['formato'] ?? '') === 'csv') {
            $filas = $db->query($sql . ' ORDER BY x.fecha, x.origen, x.origen_id', $arg)->getResultArray();
            $h = fopen('php://temp', 'w+');
            fwrite($h, "\xEF\xBB\xBF");
            fputcsv($h, ['Fecha', 'Origen', 'Referencia', 'Cliente', 'Forma de pago', 'Documento / voucher', 'Monto', 'Agencia', 'Cajero', 'Cierre de caja'], ';');
            foreach ($filas as $r) {
                fputcsv($h, [$r['fecha'], \App\Libraries\Ingresos::ORIGENES[$r['origen']], $r['referencia'], $r['cliente'], $r['forma_pago'], $r['documento'], $r['monto'], $r['agencia'], $r['cajero'], $r['sesion_caja_id'] ? 'CC-' . str_pad((string) $r['sesion_caja_id'], 6, '0', STR_PAD_LEFT) : ''], ';');
            }
            rewind($h);
            $out = stream_get_contents($h);
            fclose($h);

            return $this->response->setContentType('text/csv; charset=utf-8')->setHeader('Content-Disposition', "attachment; filename=\"ingresos-{$f['desde']}-{$f['hasta']}.csv\"")->setBody($out);
        }

        $agr = static fn (string $col, string $extra = '') => "SELECT {$col} AS clave{$extra}, COUNT(*) AS n, ROUND(SUM(x.monto), 2) AS total FROM ({$sql}) x GROUP BY {$col}{$extra}";
        $por = [
            'origen' => $db->query($agr('x.origen') . ' ORDER BY total DESC', $arg)->getResultArray(),
            'forma'  => $db->query($agr('x.forma_pago_codigo', ', x.forma_pago, x.es_efectivo') . ' ORDER BY total DESC', $arg)->getResultArray(),
            'dia'    => $db->query($agr('x.fecha') . ' ORDER BY x.fecha', $arg)->getResultArray(),
            'cajero' => $db->query($agr('x.usuario_id', ', x.cajero') . ' ORDER BY total DESC', $arg)->getResultArray(),
            'agencia' => $db->query($agr('x.establecimiento_id', ', x.agencia') . ' ORDER BY total DESC', $arg)->getResultArray(),
        ];
        $cruce = $db->query("SELECT x.origen, x.forma_pago_codigo AS forma, ROUND(SUM(x.monto), 2) AS total FROM ({$sql}) x GROUP BY x.origen, x.forma_pago_codigo", $arg)->getResultArray();
        $tot = $db->query("SELECT COUNT(*) n, COALESCE(ROUND(SUM(x.monto), 2), 0) total, COALESCE(ROUND(SUM(CASE WHEN x.es_efectivo = 1 THEN x.monto ELSE 0 END), 2), 0) efectivo FROM ({$sql}) x", $arg)->getRowArray();
        [$limit, $offset, $pagina] = $this->paginar(200);
        $items = $db->query($sql . ' ORDER BY x.fecha DESC, x.origen, x.origen_id DESC LIMIT ? OFFSET ?', array_merge($arg, [$limit, $offset]))->getResultArray();

        return $this->respond(['desde' => $f['desde'], 'hasta' => $f['hasta'], 'totales' => ['pagos' => (int) $tot['n'], 'total' => (float) $tot['total'], 'efectivo' => (float) $tot['efectivo'], 'otras_formas' => round((float) $tot['total'] - (float) $tot['efectivo'], 2)],
            'por' => $por, 'cruce' => $cruce, 'origenes' => \App\Libraries\Ingresos::ORIGENES, 'items' => $items, 'total' => (int) $tot['n'], 'page' => $pagina, 'limit' => $limit]);
    }

    /** Vales de la caja abierta. */
    public function vales()
    {
        $s = $this->abierta();
        if (! $s) {
            return $this->respond(['items' => []]);
        }

        return $this->respond(['items' => $this->listaVales((int) $s['id'])]);
    }

    /** Registra un vale: salida (depósito al banco, gastos varios, taxis, gasto autorizado por gerencia) o INGRESO (aporte a la caja). */
    public function crearVale()
    {
        $s = $this->abierta();
        if (! $s) {
            return $this->respond(['mensaje' => 'Abra una caja para registrar vales.'], 409);
        }
        $d = $this->datos();
        if (! $this->validateData($d, [
            'tipo' => 'required|in_list[DEPOSITO,GASTO_VARIOS,AUTORIZACION_GERENCIA,RETIRO,INGRESO]', 'autorizado_por' => 'permit_empty|max_length[150]', 'monto' => 'required|decimal|greater_than[0]',
            'concepto' => 'required|max_length[300]', 'banco' => 'permit_empty|max_length[100]', 'referencia' => 'permit_empty|max_length[60]',
        ])) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        $monto = round((float) $d['monto'], 2);
        if ($d['tipo'] === 'DEPOSITO' && trim((string) ($d['banco'] ?? '')) === '') {
            return $this->errorValidacion(['banco' => 'Indique el banco del depósito.']);
        }
        if ($d['tipo'] === 'AUTORIZACION_GERENCIA' && trim((string) ($d['autorizado_por'] ?? '')) === '') {
            return $this->errorValidacion(['autorizado_por' => 'Indique quién de gerencia autorizó el gasto.']);
        }
        if ($d['tipo'] !== 'INGRESO' && $monto > $this->resumen($s)['efectivo_esperado'] + 0.004) {
            return $this->respond(['mensaje' => 'El vale supera el efectivo disponible en la caja.'], 409);
        }
        $db = db_connect();
        $ahora = date('Y-m-d H:i:s');
        $db->transStart();
        $db->table('vales_caja')->insert([
            'sesion_caja_id' => $s['id'], 'usuario_id' => $this->usuario()['id'], 'tipo' => $d['tipo'], 'monto' => $monto, 'concepto' => trim($d['concepto']),
            'banco' => trim((string) ($d['banco'] ?? '')) ?: null, 'referencia' => trim((string) ($d['referencia'] ?? '')) ?: null,
            'autorizado_por' => $d['tipo'] === 'AUTORIZACION_GERENCIA' ? trim($d['autorizado_por']) : null,
            'estado' => 'REGISTRADO', 'created_at' => $ahora, 'updated_at' => $ahora,
        ]);
        $id = (int) $db->insertID();
        $db->table('vales_caja')->where('id', $id)->update(['numero' => 'VC-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT)]);
        $db->transComplete();

        return $this->respondCreated(['items' => $this->listaVales((int) $s['id']), 'sesion' => $this->publico($this->resumen($s))]);
    }

    public function anularVale($id = null)
    {
        $s = $this->abierta();
        $v = $s ? db_connect()->table('vales_caja')->where(['id' => (int) $id, 'sesion_caja_id' => $s['id']])->get()->getRowArray() : null;
        if (! $v) {
            return $this->failNotFound('Vale no encontrado en la caja abierta.');
        }
        if ($v['estado'] === 'ANULADO') {
            return $this->respond(['mensaje' => 'El vale ya está anulado.'], 409);
        }
        $motivo = trim((string) ($this->datos()['motivo'] ?? ''));
        db_connect()->table('vales_caja')->where('id', $v['id'])->update(['estado' => 'ANULADO', 'motivo_anulacion' => mb_substr($motivo, 0, 300) ?: null, 'updated_at' => date('Y-m-d H:i:s')]);
        // Anular un ingreso no puede dejar la caja en negativo
        if ($this->resumen($s)['efectivo_esperado'] < -0.004) {
            db_connect()->table('vales_caja')->where('id', $v['id'])->update(['estado' => 'REGISTRADO', 'motivo_anulacion' => null]);

            return $this->respond(['mensaje' => 'No se puede anular: el efectivo de la caja quedaría negativo.'], 409);
        }

        return $this->respond(['items' => $this->listaVales((int) $s['id']), 'sesion' => $this->publico($this->resumen($s))]);
    }

    private function listaVales(int $sesionId): array
    {
        return db_connect()->table('vales_caja')->select('id, numero, tipo, monto, concepto, banco, referencia, autorizado_por, estado, motivo_anulacion, created_at')
            ->where('sesion_caja_id', $sesionId)->orderBy('id', 'DESC')->get()->getResultArray();
    }

    private function abierta(): ?array
    {
        return Caja::sesion($this->usuario());
    }

    /** Con arqueo ciego se retiran del resumen el efectivo esperado y todo lo que permita deducirlo. */
    private function publico(?array $r): ?array
    {
        if (! $r || ! Caja::ciego()) {
            return $r;
        }
        foreach (['planes_abonos', 'planes_devoluciones', 'efectivo_esperado', 'efectivo_devuelto', 'vuelto_ventas', 'vales_salida', 'vales_ingreso', 'monto_apertura', 'total_ventas'] as $k) {
            unset($r[$k]);
        }
        $r['por_forma_pago'] = array_values(array_filter($r['por_forma_pago'], fn ($f) => ! $f['es_efectivo'] && $f['codigo'] !== 'CR'));
        $r['ciego'] = true;

        return $r;
    }

    private function resumen(?array $s): ?array
    {
        if (! $s) {
            return null;
        }
        $db = db_connect();
        $porForma = $db->query(
            "SELECT IF(vp.credito = 1, 'CR', vp.forma_pago_codigo) AS codigo, IF(vp.credito = 1, 'Ventas a crédito', fp.nombre) AS nombre, fp.es_efectivo, SUM(vp.total) AS total
               FROM venta_pagos vp
               JOIN ventas v ON v.id = vp.venta_id AND v.estado = 'EMITIDA'
               JOIN formas_pago fp ON fp.codigo = vp.forma_pago_codigo
              WHERE v.sesion_caja_id = ? AND vp.plan_abono_id IS NULL GROUP BY IF(vp.credito = 1, 'CR', vp.forma_pago_codigo), IF(vp.credito = 1, 'Ventas a crédito', fp.nombre), fp.es_efectivo",
            [$s['id']]
        )->getResultArray();
        // Cobros de cuentas por cobrar recibidos en esta caja
        $cobros = $db->query(
            "SELECT m.forma_pago_codigo AS codigo, CONCAT('Cobros de crédito · ', fp.nombre) AS nombre, fp.es_efectivo, SUM(m.monto) AS total
               FROM cobros_cliente m JOIN formas_pago fp ON fp.codigo = m.forma_pago_codigo
              WHERE m.sesion_caja_id = ? AND m.tipo = 'COBRO' AND m.estado = 'REGISTRADO' GROUP BY m.forma_pago_codigo, fp.nombre, fp.es_efectivo",
            [$s['id']]
        )->getResultArray();
        // Abonos de planes acumulativos recibidos en esta caja (las devoluciones restan)
        $abonos = $db->query(
            "SELECT m.forma_pago_codigo AS codigo, CONCAT('Planes acumulativos · ', fp.nombre) AS nombre, fp.es_efectivo, SUM(CASE WHEN m.tipo = 'ABONO' THEN m.monto ELSE -m.monto END) AS total
               FROM plan_movimientos m JOIN formas_pago fp ON fp.codigo = m.forma_pago_codigo
              WHERE m.sesion_caja_id = ? AND m.estado = 'REGISTRADO' GROUP BY m.forma_pago_codigo, fp.nombre, fp.es_efectivo",
            [$s['id']]
        )->getResultArray();
        // Cada renglón lleva su categoría de origen para el cuadre y los reportes
        foreach ($porForma as &$pf) {
            $pf['origen'] = 'VENTAS';
        }
        foreach ($cobros as &$pf) {
            $pf['origen'] = 'COBROS_CREDITO';
        }
        foreach ($abonos as &$pf) {
            $pf['origen'] = 'PLANES';
        }
        unset($pf);
        $porForma = array_merge($porForma, $cobros, $abonos);
        $pl = $db->query("SELECT COALESCE(SUM(CASE WHEN tipo = 'ABONO' THEN monto ELSE 0 END),0) AS ab, COALESCE(SUM(CASE WHEN tipo = 'DEVOLUCION' THEN monto ELSE 0 END),0) AS dev, SUM(tipo = 'ABONO') AS n FROM plan_movimientos WHERE sesion_caja_id = ? AND estado = 'REGISTRADO'", [$s['id']])->getRowArray();
        foreach ($porForma as &$pf) { // lo vendido a crédito no entra en caja, sea cual sea su forma de pago
            if ($pf['codigo'] === 'CR') {
                $pf['es_efectivo'] = 0;
            }
        }
        unset($pf);
        $t = $db->query(
            "SELECT COUNT(*) AS n, COALESCE(SUM(importe_total),0) AS total, COALESCE(SUM(tipo_comprobante = 'NV'),0) AS n_nv, COALESCE(SUM(CASE WHEN tipo_comprobante = 'NV' THEN importe_total ELSE 0 END),0) AS total_nv FROM ventas WHERE sesion_caja_id = ? AND estado = 'EMITIDA'",
            [$s['id']]
        )->getRowArray();
        $efectivo = array_sum(array_map(fn ($f) => $f['es_efectivo'] ? (float) $f['total'] : 0, $porForma));
        $devuelto = (float) $db->query('SELECT COALESCE(SUM(efectivo_devuelto),0) s FROM notas_credito WHERE sesion_caja_id = ?', [$s['id']])->getRowArray()['s'];
        $vuelto   = (float) $db->query("SELECT COALESCE(SUM(vuelto),0) s FROM ventas WHERE sesion_caja_id = ? AND estado = 'EMITIDA'", [$s['id']])->getRowArray()['s'];
        $efectivo -= $devuelto;
        $v = $db->query("SELECT COALESCE(SUM(CASE WHEN tipo = 'INGRESO' THEN monto ELSE 0 END),0) AS ing, COALESCE(SUM(CASE WHEN tipo <> 'INGRESO' THEN monto ELSE 0 END),0) AS sal FROM vales_caja WHERE sesion_caja_id = ? AND estado = 'REGISTRADO'", [$s['id']])->getRowArray();
        $valesIngreso = (float) $v['ing'];
        $valesSalida  = (float) $v['sal'];
        $efectivo += $valesIngreso - $valesSalida;

        $ag = $db->table('puntos_emision pe')->select('e.codigo AS establecimiento, pe.codigo AS punto_emision, e.nombre AS agencia, e.id AS establecimiento_id, e.logo')
            ->join('establecimientos e', 'e.id = pe.establecimiento_id')->where('pe.id', $s['punto_emision_id'])->get()->getRowArray();
        $ag['logo_url'] = EstablecimientosController::logoUrl((int) $ag['establecimiento_id'], $ag['logo']);
        unset($ag['logo']);

        // array_merge: las columnas de cierre de la sesión (efectivo_esperado = NULL mientras está abierta) no deben pisar el cálculo
        return array_merge($s, $ag, [
            'num_ventas' => (int) $t['n'], 'total_ventas' => (float) $t['total'], 'num_notas_venta' => (int) $t['n_nv'], 'total_notas_venta' => round((float) $t['total_nv'], 2), // incluidas en las ventas
            'por_forma_pago' => $porForma, 'planes_abonos' => round((float) $pl['ab'], 2), 'planes_devoluciones' => round((float) $pl['dev'], 2), 'num_abonos' => (int) $pl['n'], 'efectivo_devuelto' => $devuelto, 'vuelto_ventas' => $vuelto, 'vales_salida' => $valesSalida, 'vales_ingreso' => $valesIngreso, 'efectivo_esperado' => round((float) $s['monto_apertura'] + $efectivo, 2),
        ]);
    }
}
