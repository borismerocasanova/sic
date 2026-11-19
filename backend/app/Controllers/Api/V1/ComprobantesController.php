<?php

namespace App\Controllers\Api\V1;

use App\Libraries\FirmaElectronica;
use App\Services\EnvioSriService;

/** Comprobantes electrónicos pendientes de autorización del SRI y su envío manual. */
class ComprobantesController extends BaseApi
{
    private const LOTE = 10;

    /** ?estado=pendientes|AUTORIZADO|NO_AUTORIZADO|DEVUELTO|ERROR|RECIBIDO|PENDIENTE|FIRMADO &q= &page= &limit= */
    public function index()
    {
        [$limit, $offset, $pagina] = $this->paginar(100);
        $db     = db_connect();
        $estado = (string) ($this->request->getGet('estado') ?: 'pendientes');
        $b = $db->table('comprobantes_electronicos ce')
            ->select("ce.id, ce.tipo_comprobante, ce.estado, ce.clave_acceso, ce.ambiente, ce.intentos, ce.ultimo_envio, ce.mensajes, ce.numero_autorizacion, ce.fecha_autorizacion, COALESCE(v.numero, nc.numero, r.numero, gr.numero) AS numero, COALESCE(v.fecha_emision, nc.fecha_emision, r.fecha_emision, gr.fecha_emision) AS fecha_emision, COALESCE(v.importe_total, nc.importe_total, r.total_retenido, 0) AS importe_total, COALESCE(v.estado, r.estado, gr.estado, 'EMITIDA') AS venta_estado, COALESCE(c.razon_social, pv.razon_social, gr.dest_razon_social) AS cliente, COALESCE(c.identificacion, pv.identificacion, gr.dest_identificacion) AS identificacion", false)
            ->join('ventas v', 'v.id = ce.venta_id', 'left')->join('notas_credito nc', 'nc.id = ce.nota_credito_id', 'left')->join('retenciones r', 'r.id = ce.retencion_id', 'left')->join('guias_remision gr', 'gr.id = ce.guia_remision_id', 'left')
            ->join('clientes c', 'c.id = COALESCE(v.cliente_id, nc.cliente_id)', 'left')->join('proveedores pv', 'pv.id = r.proveedor_id', 'left');
        if ($estado === 'pendientes') {
            $b->where('ce.estado !=', 'AUTORIZADO')->where("COALESCE(v.estado, r.estado, gr.estado, 'EMITIDA') = 'EMITIDA'", null, false);
        } else {
            $b->where('ce.estado', $estado);
        }
        if ($q = trim((string) $this->request->getGet('q'))) {
            $b->groupStart()->like('v.numero', $q)->orLike('nc.numero', $q)->orLike('r.numero', $q)->orLike('gr.numero', $q)->orLike('c.razon_social', $q)->orLike('pv.razon_social', $q)->orLike('c.identificacion', $q)->groupEnd();
        }
        $u    = $this->usuario();
        $expr = 'COALESCE(v.punto_emision_id, nc.punto_emision_id, r.punto_emision_id, gr.punto_emision_id)';
        if ($c = \App\Libraries\Auth::condicionPunto($u, $expr)) { // supervisor local: solo los comprobantes de su agencia
            $b->where($c, null, false);
        }
        $total = $b->countAllResults(false);
        $items = $b->orderBy('fecha_emision')->limit($limit, $offset)->get()->getResultArray();
        foreach ($items as &$i) {
            $i['mensajes'] = $i['mensajes'] ? json_decode($i['mensajes'], true) : [];
        }

        $cuentas = [];
        foreach ($db->query("SELECT ce.estado, COUNT(*) n FROM comprobantes_electronicos ce LEFT JOIN ventas v ON v.id = ce.venta_id LEFT JOIN retenciones r ON r.id = ce.retencion_id LEFT JOIN guias_remision gr ON gr.id = ce.guia_remision_id LEFT JOIN notas_credito nc ON nc.id = ce.nota_credito_id WHERE COALESCE(v.estado, r.estado, gr.estado, 'EMITIDA') = 'EMITIDA'" . ($c ? " AND {$c}" : '') . " GROUP BY ce.estado")->getResultArray() as $r) {
            $cuentas[$r['estado']] = (int) $r['n'];
        }

        return $this->respond([
            'items' => $items, 'total' => $total, 'page' => $pagina, 'limit' => $limit, 'resumen' => $cuentas,
            'firma' => (FirmaElectronica::estado()['cargada'] ?? false) && (FirmaElectronica::estado()['vigente'] ?? false),
        ]);
    }

    private function listoParaEnviar(): ?string
    {
        $f = FirmaElectronica::estado();
        if (! ($f['cargada'] ?? false)) {
            return 'Registre la firma electrónica en Configuración › Empresa antes de enviar comprobantes al SRI.';
        }
        if (! ($f['vigente'] ?? false)) {
            return 'La firma electrónica está vencida.';
        }

        return null;
    }

    public function enviar($id = null)
    {
        $u = $this->usuario();
        if (\App\Libraries\Auth::limitadoAPropias($u, 'cajero')) { // el cajero solo envía las facturas que él emitió
            $propia = db_connect()->table('comprobantes_electronicos ce')->join('ventas v', 'v.id = ce.venta_id')
                ->where(['ce.id' => (int) $id, 'v.usuario_id' => (int) $u['id']])->countAllResults();
            if (! $propia) {
                return $this->failForbidden('Solo puede enviar al SRI las facturas que usted emitió.');
            }
        }
        if (\App\Libraries\Auth::alcance($u) !== null) { // supervisor local: solo comprobantes de su agencia
            $ok = db_connect()->table('comprobantes_electronicos ce')->join('ventas v', 'v.id = ce.venta_id', 'left')->join('notas_credito nc', 'nc.id = ce.nota_credito_id', 'left')->join('retenciones r', 'r.id = ce.retencion_id', 'left')->join('guias_remision gr', 'gr.id = ce.guia_remision_id', 'left')
                ->where('ce.id', (int) $id)->where(\App\Libraries\Auth::condicionPunto($u, 'COALESCE(v.punto_emision_id, nc.punto_emision_id, r.punto_emision_id, gr.punto_emision_id)'), null, false)->countAllResults();
            if (! $ok) {
                return $this->failForbidden('Ese comprobante pertenece a otra agencia.');
            }
        }
        if ($m = $this->listoParaEnviar()) {
            return $this->errorValidacion(['firma' => $m]);
        }
        set_time_limit(120);
        try {
            return $this->respond((new EnvioSriService())->enviar((int) $id));
        } catch (\DomainException $e) {
            return $this->errorValidacion(['comprobante' => $e->getMessage()]);
        }
    }

    /** Envía los más antiguos pendientes (hasta 10 por llamada para no exceder el tiempo; repita hasta que `quedan` sea 0). */
    public function enviarPendientes()
    {
        if ($m = $this->listoParaEnviar()) {
            return $this->errorValidacion(['firma' => $m]);
        }
        set_time_limit(300);
        // supervisor local: solo los comprobantes de su agencia (sin restricción para los demás)
        $cond = \App\Libraries\Auth::condicionPunto($this->usuario(), 'COALESCE(v.punto_emision_id, nc.punto_emision_id, r.punto_emision_id, gr.punto_emision_id)') ?? '1 = 1';
        $db  = db_connect();
        $ids = array_column($db->table('comprobantes_electronicos ce')->select('ce.id')->join('ventas v', 'v.id = ce.venta_id', 'left')->join('retenciones r', 'r.id = ce.retencion_id', 'left')->join('guias_remision gr', 'gr.id = ce.guia_remision_id', 'left')->join('notas_credito nc', 'nc.id = ce.nota_credito_id', 'left')
            ->whereIn('ce.estado', ['PENDIENTE', 'FIRMADO', 'RECIBIDO', 'ERROR', 'DEVUELTO'])->where("COALESCE(v.estado, r.estado, gr.estado, 'EMITIDA') = 'EMITIDA'", null, false)->where($cond, null, false)
            ->orderBy('ce.id')->limit(self::LOTE)->get()->getResultArray(), 'id');
        $svc = new EnvioSriService();
        $out = [];
        foreach ($ids as $id) {
            try {
                $out[] = $svc->enviar((int) $id);
            } catch (\DomainException $e) {
                $out[] = ['id' => (int) $id, 'estado' => 'ERROR', 'mensajes' => [], 'error' => $e->getMessage()];
            }
        }
        $quedan = $db->table('comprobantes_electronicos ce')->join('ventas v', 'v.id = ce.venta_id', 'left')->join('retenciones r', 'r.id = ce.retencion_id', 'left')->join('guias_remision gr', 'gr.id = ce.guia_remision_id', 'left')->join('notas_credito nc', 'nc.id = ce.nota_credito_id', 'left')
            ->whereIn('ce.estado', ['PENDIENTE', 'FIRMADO', 'RECIBIDO'])->where("COALESCE(v.estado, r.estado, gr.estado, 'EMITIDA') = 'EMITIDA'", null, false)->where($cond, null, false)->countAllResults();

        return $this->respond(['procesados' => count($out), 'autorizados' => count(array_filter($out, fn ($r) => $r['estado'] === 'AUTORIZADO')), 'resultados' => $out, 'quedan' => $quedan]);
    }
}
