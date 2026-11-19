<?php

namespace App\Controllers\Api\V1;

use App\Services\DocumentoVenta;
use App\Services\NotaCreditoService;

/** Notas de crédito electrónicas (devoluciones). Solo administración y supervisión. */
class NotasCreditoController extends BaseApi
{
    public function index()
    {
        [$limit, $offset, $pagina] = $this->paginar();
        $b = db_connect()->table('notas_credito n')
            ->select('n.id, n.numero, n.fecha_emision, n.tipo, n.motivo, n.importe_total, v.numero AS factura, c.razon_social AS cliente, c.identificacion, ce.estado AS estado_sri, ce.clave_acceso')
            ->join('ventas v', 'v.id = n.venta_id')->join('clientes c', 'c.id = n.cliente_id')->join('comprobantes_electronicos ce', 'ce.nota_credito_id = n.id', 'left');
        if ($q = trim((string) $this->request->getGet('q'))) {
            $b->groupStart()->like('n.numero', $q)->orLike('v.numero', $q)->orLike('c.razon_social', $q)->orLike('c.identificacion', $q)->groupEnd();
        }
        if ($c = \App\Libraries\Auth::condicionPunto($this->usuario(), 'n.punto_emision_id')) { // supervisor local: solo su agencia
            $b->where($c, null, false);
        }
        $total = $b->countAllResults(false);

        return $this->respond(['items' => $b->orderBy('n.id', 'DESC')->limit($limit, $offset)->get()->getResultArray(), 'total' => $total, 'page' => $pagina, 'limit' => $limit]);
    }

    /** Saldo y líneas devolvibles de una factura. */
    public function disponible($ventaId = null)
    {
        if (\App\Libraries\Auth::fueraDeAlcanceDoc($this->usuario(), 'ventas', $ventaId)) {
            return $this->respond(['mensaje' => 'La factura pertenece a otra agencia.'], 404);
        }
        try {
            return $this->respond((new NotaCreditoService())->disponible((int) $ventaId));
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], $e->getCode() ?: 422);
        }
    }

    public function create()
    {
        if (\App\Libraries\Auth::fueraDeAlcanceDoc($this->usuario(), 'ventas', $this->datos()['venta_id'] ?? 0)) {
            return $this->respond(['mensaje' => 'La factura pertenece a otra agencia.'], 404);
        }
        try {
            $r = (new NotaCreditoService())->emitir($this->datos(), $this->usuario());
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], $e->getCode() ?: 422);
        }

        \App\Services\EnvioSriService::enSegundoPlano();

        return $this->respondCreated($r);
    }

    public function show($id = null)
    {
        $db = db_connect();
        $n  = $db->table('notas_credito n')->select('n.*, v.numero AS factura, c.razon_social AS cliente, c.identificacion, ce.estado AS estado_sri, ce.clave_acceso, ce.numero_autorizacion, ce.mensajes')
            ->join('ventas v', 'v.id = n.venta_id')->join('clientes c', 'c.id = n.cliente_id')->join('comprobantes_electronicos ce', 'ce.nota_credito_id = n.id', 'left')
            ->where('n.id', $id)->get()->getRowArray();
        if (! $n || \App\Libraries\Auth::fueraDeAlcancePunto($this->usuario(), $n['punto_emision_id'])) {
            return $this->failNotFound('Nota de crédito no encontrada.');
        }
        $n['detalles'] = $db->table('nota_credito_detalles')->where('nota_credito_id', $id)->get()->getResultArray();

        return $this->respond($n);
    }

    public function xml($id = null)
    {
        if (\App\Libraries\Auth::fueraDeAlcanceDoc($this->usuario(), 'notas_credito', $id)) {
            return $this->failNotFound('Comprobante no encontrado.');
        }
        $ce = db_connect()->table('comprobantes_electronicos')->where('nota_credito_id', $id)->get()->getRowArray();
        if (! $ce) {
            return $this->failNotFound('Comprobante no encontrado.');
        }

        return $this->response->setContentType('application/xml')->setBody($ce['xml_autorizado'] ?: ($ce['xml_firmado'] ?: $ce['xml_generado']));
    }

    public function ride($id = null)
    {
        $doc = DocumentoVenta::cargarNota((int) $id);
        if (! $doc || \App\Libraries\Auth::fueraDeAlcanceDoc($this->usuario(), 'notas_credito', $id)) {
            return $this->failNotFound('Nota de crédito no encontrada.');
        }

        return $this->response->setContentType('application/pdf')
            ->setHeader('Content-Disposition', 'inline; filename="nota-credito-' . $doc['nota']['numero'] . '.pdf"')->setBody(DocumentoVenta::ridePdfNota($doc));
    }
}
