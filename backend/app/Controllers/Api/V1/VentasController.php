<?php

namespace App\Controllers\Api\V1;

use App\Services\DocumentoVenta;
use App\Services\VentaService;

class VentasController extends BaseApi
{
    public function index()
    {
        [$limit, $offset, $pagina] = $this->paginar();
        $u  = $this->usuario();
        $db = db_connect();
        $b  = $db->table('ventas v')
            ->select('e.nombre AS agencia, v.establecimiento, v.punto_emision, v.tipo_comprobante, v.id, v.numero, v.fecha_emision, v.importe_total, v.estado, c.razon_social AS cliente, c.identificacion, u.nombre AS vendedor, ce.id AS comprobante_id, ce.estado AS estado_sri, ce.clave_acceso, (v.estado = \'ANULADA\' AND ce.estado = \'AUTORIZADO\' AND v.anulacion_sri_confirmada_at IS NULL) AS anular_en_sri', false)
            ->join('clientes c', 'c.id = v.cliente_id')->join('usuarios u', 'u.id = v.usuario_id')
            ->join('puntos_emision pe', 'pe.id = v.punto_emision_id', 'left')->join('establecimientos e', 'e.id = pe.establecimiento_id', 'left')
            ->join('comprobantes_electronicos ce', 'ce.venta_id = v.id', 'left');

        if (\App\Libraries\Auth::limitadoAPropias($u, 'cajero')) {
            $b->where('v.usuario_id', $u['id']);
        }
        \App\Libraries\Auth::acotar($b, $u, 'pe.establecimiento_id'); // supervisor local: solo su agencia
        if (($est = (int) $this->request->getGet('establecimiento_id')) && \App\Libraries\Auth::alcance($u) === null) {
            $b->where('pe.establecimiento_id', $est);
        }
        if ($this->request->getGet('para_nc') === '1') { // facturas sobre las que se puede emitir una nota de crédito
            $b->where('v.estado', 'EMITIDA')->where('ce.estado', 'AUTORIZADO')->where('c.tipo_identificacion !=', '07');
        }
        if ($this->request->getGet('anulacion_sri_pendiente') === '1') { // anuladas que estaban autorizadas y falta confirmar su anulación en el SRI
            $b->where('v.estado', 'ANULADA')->where('ce.estado', 'AUTORIZADO')->where('v.anulacion_sri_confirmada_at IS NULL', null, false);
        }
        if ($tipo = ['FACTURA' => '01', 'NOTA_VENTA' => 'NV'][(string) $this->request->getGet('tipo')] ?? null) {
            $b->where('v.tipo_comprobante', $tipo);
        }
        if (in_array($this->request->getGet('estado'), ['EMITIDA', 'ANULADA'], true)) {
            $b->where('v.estado', $this->request->getGet('estado'));
        }
        if ($desde = $this->request->getGet('desde')) {
            $b->where('v.fecha_emision >=', $desde . ' 00:00:00');
        }
        if ($hasta = $this->request->getGet('hasta')) {
            $b->where('v.fecha_emision <=', $hasta . ' 23:59:59');
        }
        if ($q = trim((string) $this->request->getGet('q'))) {
            $b->groupStart()->like('v.numero', $q)->orLike('c.razon_social', $q)->orLike('c.identificacion', $q)->groupEnd();
        }
        $total = $b->countAllResults(false);
        $r = $db->query('SELECT COUNT(*) n, COALESCE(SUM(t.estado = \'ANULADA\'), 0) anuladas, COALESCE(SUM(t.estado <> \'ANULADA\' AND t.estado_sri = \'AUTORIZADO\'), 0) autorizadas,
            COALESCE(SUM(t.estado <> \'ANULADA\' AND t.tipo_comprobante = \'01\' AND (t.estado_sri IS NULL OR t.estado_sri <> \'AUTORIZADO\')), 0) por_autorizar, COALESCE(SUM(CASE WHEN t.estado <> \'ANULADA\' THEN t.importe_total ELSE 0 END), 0) vendido
            FROM (' . $b->getCompiledSelect(false) . ') t')->getRowArray(); // resumen de todo lo filtrado, no solo de la página
        $resumen = ['ventas' => (int) $r['n'], 'autorizadas' => (int) $r['autorizadas'], 'por_autorizar' => (int) $r['por_autorizar'], 'anuladas' => (int) $r['anuladas'], 'vendido' => round((float) $r['vendido'], 2)];
        $items = $b->orderBy('v.id', 'DESC')->limit($limit, $offset)->get()->getResultArray();
        foreach ($items as &$it) {
            $it['anular_en_sri'] = (bool) $it['anular_en_sri'];
        }
        unset($it);

        $f = \App\Libraries\FirmaElectronica::estado();

        return $this->respond(['items' => $items, 'total' => $total, 'resumen' => $resumen, 'page' => $pagina, 'limit' => $limit, 'firma' => ($f['cargada'] ?? false) && ($f['vigente'] ?? false)]);
    }

    public function show($id = null)
    {
        $db = db_connect();
        $v  = $db->table('ventas v')
            ->select('e.nombre AS agencia, v.*, c.razon_social AS cliente, c.identificacion, c.tipo_identificacion, c.email AS cliente_email, u.nombre AS vendedor, ce.id AS comprobante_id, ce.clave_acceso, ce.estado AS estado_sri, ce.numero_autorizacion, ce.fecha_autorizacion, ce.mensajes')
            ->join('clientes c', 'c.id = v.cliente_id')->join('usuarios u', 'u.id = v.usuario_id')
            ->join('puntos_emision pe', 'pe.id = v.punto_emision_id', 'left')->join('establecimientos e', 'e.id = pe.establecimiento_id', 'left')
            ->join('comprobantes_electronicos ce', 'ce.venta_id = v.id', 'left')
            ->where('v.id', $id)->get()->getRowArray();
        if (! $v || (\App\Libraries\Auth::limitadoAPropias($this->usuario(), 'cajero') && (int) $v['usuario_id'] !== (int) $this->usuario()['id']) || \App\Libraries\Auth::fueraDeAlcancePunto($this->usuario(), $v['punto_emision_id'])) {
            return $this->failNotFound('Venta no encontrada.');
        }
        $v['mensajes'] = $v['mensajes'] ? (json_decode($v['mensajes'], true) ?: []) : [];
        $v['tiene_orden_compra_archivo'] = ! empty($v['orden_compra_archivo']);
        unset($v['orden_compra_archivo']);
        $v['detalles'] = $db->table('venta_detalles')->where('venta_id', $id)->get()->getResultArray();
        $v['pagos']    = $db->table('venta_pagos vp')
            ->select('vp.id, vp.forma_pago_codigo, vp.total, vp.credito, vp.plazo, vp.entidad_origen_id, vp.cuenta_empresa_id, vp.banco_tarjeta_id, fp.nombre, fp.requiere_documento, vp.tipo_documento, vp.numero_documento, vp.fecha_documento, vp.tarjeta_tipo, vp.numero_voucher, vp.tarjeta_lote, bt.nombre AS banco_tarjeta, (vp.comprobante IS NOT NULL) AS tiene_comprobante, eo.nombre AS entidad_origen, ec.nombre AS entidad_cuenta, cb.numero AS cuenta_numero, cb.tipo_cuenta AS cuenta_tipo, cb.alias AS cuenta_alias')
            ->join('formas_pago fp', 'fp.codigo = vp.forma_pago_codigo')
            ->join('entidades_financieras eo', 'eo.id = vp.entidad_origen_id', 'left')->join('entidades_financieras bt', 'bt.id = vp.banco_tarjeta_id', 'left')
            ->join('cuentas_bancarias cb', 'cb.id = vp.cuenta_empresa_id', 'left')->join('entidades_financieras ec', 'ec.id = cb.entidad_id', 'left')
            ->where('vp.venta_id', $id)->get()->getResultArray();
        $v['anular_en_sri'] = $v['estado'] === 'ANULADA' && $v['estado_sri'] === 'AUTORIZADO' && ! $v['anulacion_sri_confirmada_at'];
        if (\App\Libraries\Auth::tiene($this->usuario(), 'admin') || \App\Libraries\Auth::tiene($this->usuario(), 'supervisor')) {
            $svc = new VentaService();
            $v['impedimento_edicion']   = $svc->impedimento($v, true);
            $v['impedimento_anulacion'] = $svc->impedimento($v, false);
        }

        return $this->respond($v);
    }

    public function create()
    {
        $d = $this->datos();
        if (! $this->validateData($d, [
            'cliente_id'    => 'permit_empty|is_natural_no_zero',
            'observaciones' => 'permit_empty|max_length[300]',
            'vendedor_empleado_id' => 'permit_empty|is_natural_no_zero',
            'vendedor_nombre' => 'permit_empty|max_length[150]',
            'orden_compra' => 'permit_empty|alpha_numeric|max_length[20]',
        ])) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        try {
            $venta = (new VentaService())->emitir($d, $this->usuario());
        } catch (\App\Services\CreditoException $e) {
            return $this->respond(['mensaje' => $e->getMessage(), 'codigo' => 'CREDITO_AUTORIZACION'], 409); // el POS pide la autorización del supervisor
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], $e->getCode() ?: 422);
        }

        \App\Services\EnvioSriService::enSegundoPlano();

        return $this->respondCreated($venta);
    }

    /** Corrige una factura aún no autorizada (administrador y supervisor). Recibe lo mismo que create() más `motivo_edicion`. */
    public function editar($id = null)
    {
        if (! $this->documento($id)) {
            return $this->failNotFound('Venta no encontrada.');
        }
        $d = $this->datos();
        if (! $this->validateData($d, [
            'cliente_id'     => 'permit_empty|is_natural_no_zero',
            'observaciones'  => 'permit_empty|max_length[300]',
            'motivo_edicion' => 'required|min_length[5]|max_length[300]',
            'vendedor_empleado_id' => 'permit_empty|is_natural_no_zero',
            'vendedor_nombre' => 'permit_empty|max_length[150]',
            'orden_compra'   => 'permit_empty|alpha_numeric|max_length[20]',
        ])) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        try {
            $venta = (new VentaService())->editar((int) $id, $d, $this->usuario());
        } catch (\App\Services\CreditoException $e) {
            return $this->respond(['mensaje' => $e->getMessage(), 'codigo' => 'CREDITO_AUTORIZACION'], 409);
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], $e->getCode() ?: 422);
        }

        \App\Services\EnvioSriService::enSegundoPlano();

        return $this->respond($venta);
    }

    /** Anula una factura (administrador y supervisor). Si estaba autorizada, queda pendiente de confirmar su anulación en el SRI. */
    public function anular($id = null)
    {
        if (! $this->documento($id)) {
            return $this->failNotFound('Venta no encontrada.');
        }
        try {
            return $this->respond((new VentaService())->anular((int) $id, (string) ($this->datos()['motivo'] ?? ''), $this->usuario()));
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], $e->getCode() ?: 422);
        }
    }

    /** Confirma que la factura anulada ya se anuló en el portal del SRI. */
    public function confirmarAnulacionSri($id = null)
    {
        if (! $this->documento($id)) {
            return $this->failNotFound('Venta no encontrada.');
        }
        try {
            return $this->respond((new VentaService())->confirmarAnulacionSri((int) $id, $this->usuario()));
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], $e->getCode() ?: 422);
        }
    }

    /** XML del comprobante (sin firma hasta que se implemente la fase de firmado/envío). */
    public function xml($id = null)
    {
        if (! $this->documento($id)) {
            return $this->failNotFound('Comprobante no encontrado.');
        }
        $ce = db_connect()->table('comprobantes_electronicos')->where('venta_id', $id)->get()->getRowArray();
        if (! $ce) {
            return $this->failNotFound('Comprobante no encontrado.');
        }

        return $this->response->setContentType('application/xml')->setBody($ce['xml_autorizado'] ?: $ce['xml_generado']);
    }

    /** Carga el documento validando el acceso (el cajero solo ve sus ventas). */
    private function documento($id): ?array
    {
        $doc = DocumentoVenta::cargar((int) $id);
        $u   = $this->usuario();
        if (! $doc || (\App\Libraries\Auth::limitadoAPropias($u, 'cajero') && (int) $doc['venta']['usuario_id'] !== (int) $u['id']) || \App\Libraries\Auth::fueraDeAlcancePunto($u, $doc['venta']['punto_emision_id'])) {
            return null;
        }

        return $doc;
    }

    /** RIDE en A4 (PDF). */
    public function ride($id = null)
    {
        $doc = $this->documento($id);
        if (! $doc) {
            return $this->failNotFound('Venta no encontrada.');
        }
        if ($doc['venta']['tipo_comprobante'] === \App\Services\VentaService::TIPO_NOTA_VENTA) {
            return $this->respond(['mensaje' => 'Las notas de venta no tienen RIDE: imprima el recibo.'], 409);
        }

        return $this->response->setContentType('application/pdf')
            ->setHeader('Content-Disposition', 'inline; filename="factura-' . $doc['venta']['numero'] . '.pdf"')
            ->setBody(DocumentoVenta::ridePdf($doc));
    }

    /** Recibo tipo ticket de 80 mm (HTML para imprimir). */
    public function recibo($id = null)
    {
        $doc = $this->documento($id);

        return $doc ? $this->response->setContentType('text/html')->setBody(DocumentoVenta::reciboHtml($doc)) : $this->failNotFound('Venta no encontrada.');
    }

    // ----------------------------------------------- comprobantes de transferencia/depósito
    /** Pago con documento bancario al que el usuario puede acceder. */
    private function pagoConDocumento($ventaId, $pagoId): ?array
    {
        $doc = $this->documento($ventaId); // valida que el cajero solo acceda a sus ventas
        if (! $doc) {
            return null;
        }

        return db_connect()->table('venta_pagos')->where(['id' => $pagoId, 'venta_id' => $ventaId])->where('numero_documento IS NOT NULL', null, false)->get()->getRowArray();
    }

    /** Archivo de la orden de compra del cliente (imagen o PDF) de una venta. */
    public function subirOrdenCompra($ventaId = null)
    {
        $doc = $this->documento($ventaId);
        if (! $doc) {
            return $this->failNotFound('Venta no encontrada.');
        }
        $f = $this->request->getFile('archivo');
        if (! $f || ! $f->isValid() || $f->hasMoved()) {
            return $this->errorValidacion(['archivo' => 'Seleccione el archivo de la orden de compra.']);
        }
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'][$f->getMimeType()] ?? null;
        if (! $ext || $f->getSize() > 8 * 1024 * 1024) {
            return $this->errorValidacion(['archivo' => 'La orden de compra debe ser JPG, PNG, WebP o PDF de máximo 8 MB.']);
        }
        $nombre = "venta{$ventaId}-" . bin2hex(random_bytes(4)) . ".{$ext}";
        $f->move(WRITEPATH . 'uploads/ordenes_compra', $nombre, true);
        $previo = $doc['venta']['orden_compra_archivo'] ?? null;
        if ($previo) {
            @unlink(WRITEPATH . 'uploads/ordenes_compra/' . basename($previo));
        }
        db_connect()->table('ventas')->where('id', $ventaId)->update(['orden_compra_archivo' => $nombre]);

        return $this->respond(['mensaje' => 'Orden de compra guardada.']);
    }

    public function verOrdenCompra($ventaId = null)
    {
        $doc  = $this->documento($ventaId);
        $arch = $doc['venta']['orden_compra_archivo'] ?? null;
        $ruta = $arch ? WRITEPATH . 'uploads/ordenes_compra/' . basename($arch) : null;
        if (! $ruta || ! is_file($ruta)) {
            return $this->failNotFound('Sin archivo de orden de compra.');
        }

        return $this->response->setContentType(mime_content_type($ruta) ?: 'application/octet-stream')->setHeader('Content-Disposition', 'inline')->setBody(file_get_contents($ruta));
    }

    public function subirComprobante($ventaId = null, $pagoId = null)
    {
        $p = $this->pagoConDocumento($ventaId, $pagoId);
        if (! $p) {
            return $this->failNotFound('Pago no encontrado o sin documento bancario.');
        }
        $f = $this->request->getFile('archivo');
        if (! $f || ! $f->isValid() || $f->hasMoved()) {
            return $this->errorValidacion(['archivo' => 'Seleccione la imagen del comprobante.']);
        }
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'][$f->getMimeType()] ?? null;
        if (! $ext || $f->getSize() > 6 * 1024 * 1024) {
            return $this->errorValidacion(['archivo' => 'El comprobante debe ser JPG, PNG, WebP o PDF de máximo 6 MB.']);
        }
        $carpeta = 'comprobantes/' . $p['anio'];
        $nombre  = "pago{$p['id']}-" . bin2hex(random_bytes(4)) . ".{$ext}";
        $f->move(WRITEPATH . "uploads/{$carpeta}", $nombre, true);
        if ($p['comprobante']) {
            @unlink(WRITEPATH . 'uploads/' . $p['comprobante']);
        }
        db_connect()->table('venta_pagos')->where('id', $p['id'])->update(['comprobante' => "{$carpeta}/{$nombre}"]);

        return $this->respond(['mensaje' => 'Comprobante guardado.']);
    }

    public function verComprobante($ventaId = null, $pagoId = null)
    {
        $p = $this->pagoConDocumento($ventaId, $pagoId);
        $ruta = $p && $p['comprobante'] ? WRITEPATH . 'uploads/' . $p['comprobante'] : null;
        if (! $ruta || ! is_file($ruta) || str_contains($p['comprobante'], '..')) {
            return $this->failNotFound('Sin comprobante.');
        }

        return $this->response->setContentType(mime_content_type($ruta) ?: 'application/octet-stream')
            ->setHeader('Content-Disposition', 'inline')->setBody(file_get_contents($ruta));
    }
}
