<?php

namespace App\Controllers\Api\V1;

use App\Libraries\Sri\Identificacion;
use App\Services\DocumentoVenta;
use App\Services\GuiaRemisionService;

/** Guías de remisión electrónicas y su catálogo de transportistas. */
class GuiasRemisionController extends BaseApi
{
    private function ejecutar(callable $fn, bool $crea = false)
    {
        try {
            $r = $fn();
            \App\Services\EnvioSriService::enSegundoPlano();

            return $crea ? $this->respondCreated($r) : $this->respond($r);
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], $e->getCode() ?: 422);
        }
    }

    public function index()
    {
        [$limit, $offset, $pagina] = $this->paginar();
        $u = $this->usuario();
        $b = db_connect()->table('guias_remision g')
            ->select('g.id, g.numero, g.fecha_emision, g.estado, g.motivo_traslado, g.dest_razon_social, g.transp_razon_social, g.placa, g.doc_sustento_numero, ce.estado AS estado_sri, ce.clave_acceso')
            ->join('comprobantes_electronicos ce', 'ce.guia_remision_id = g.id', 'left');
        if (\App\Libraries\Auth::limitadoAPropias($u, 'cajero')) {
            $b->where('g.usuario_id', $u['id']);
        }
        if ($c = \App\Libraries\Auth::condicionPunto($u, 'g.punto_emision_id')) { // supervisor local: solo su agencia
            $b->where($c, null, false);
        }
        if ($q = trim((string) $this->request->getGet('q'))) {
            $b->groupStart()->like('g.numero', $q)->orLike('g.dest_razon_social', $q)->orLike('g.transp_razon_social', $q)->orLike('g.placa', $q)->orLike('g.doc_sustento_numero', $q)->groupEnd();
        }
        $total = $b->countAllResults(false);

        return $this->respond(['items' => $b->orderBy('g.id', 'DESC')->limit($limit, $offset)->get()->getResultArray(), 'total' => $total, 'page' => $pagina, 'limit' => $limit]);
    }

    public function desdeFactura($ventaId = null)
    {
        if (\App\Libraries\Auth::fueraDeAlcanceDoc($this->usuario(), 'ventas', $ventaId)) {
            return $this->failNotFound('Factura no encontrada.');
        }
        return $this->ejecutar(fn () => (new GuiaRemisionService())->desdeFactura((int) $ventaId, $this->usuario()));
    }

    public function create()
    {
        return $this->ejecutar(fn () => (new GuiaRemisionService())->emitir($this->datos(), $this->usuario()), true);
    }

    public function show($id = null)
    {
        $g = (new GuiaRemisionService())->obtener((int) $id);
        if (! $g || (\App\Libraries\Auth::limitadoAPropias($this->usuario(), 'cajero') && (int) $g['usuario_id'] !== (int) $this->usuario()['id']) || \App\Libraries\Auth::fueraDeAlcanceDoc($this->usuario(), 'guias_remision', $id)) {
            return $this->failNotFound('Guía no encontrada.');
        }

        return $this->respond($g);
    }

    public function anular($id = null)
    {
        if (\App\Libraries\Auth::fueraDeAlcanceDoc($this->usuario(), 'guias_remision', $id)) {
            return $this->failNotFound('Guía no encontrada.');
        }
        return $this->ejecutar(fn () => (new GuiaRemisionService())->anular((int) $id, (string) ($this->datos()['motivo'] ?? '')));
    }

    public function xml($id = null)
    {
        if (\App\Libraries\Auth::fueraDeAlcanceDoc($this->usuario(), 'guias_remision', $id)) {
            return $this->failNotFound('Comprobante no encontrado.');
        }
        $ce = db_connect()->table('comprobantes_electronicos')->where('guia_remision_id', $id)->get()->getRowArray();

        return $ce ? $this->response->setContentType('application/xml')->setBody($ce['xml_autorizado'] ?: ($ce['xml_firmado'] ?: $ce['xml_generado'])) : $this->failNotFound('Comprobante no encontrado.');
    }

    public function ride($id = null)
    {
        $doc = DocumentoVenta::cargarGuia((int) $id);
        if (! $doc || \App\Libraries\Auth::fueraDeAlcanceDoc($this->usuario(), 'guias_remision', $id)) {
            return $this->failNotFound('Guía no encontrada.');
        }

        return $this->response->setContentType('application/pdf')
            ->setHeader('Content-Disposition', 'inline; filename="guia-' . $doc['guia']['numero'] . '.pdf"')->setBody(DocumentoVenta::ridePdfVista('documentos/ride_guia', $doc));
    }

    // ---- Transportistas
    public function transportistas()
    {
        $b = db_connect()->table('transportistas')->where('activo', 1);
        if ($q = trim((string) $this->request->getGet('q'))) {
            $b->groupStart()->like('razon_social', $q)->orLike('identificacion', $q)->orLike('placa', $q)->groupEnd();
        }

        return $this->respond($b->orderBy('razon_social')->limit(50)->get()->getResultArray());
    }

    public function guardarTransportista($id = null)
    {
        $d  = $this->datos();
        $db = db_connect();
        $tipo = (string) ($d['tipo_identificacion'] ?? '');
        $ident = trim((string) ($d['identificacion'] ?? ''));
        if (! in_array($tipo, ['04', '05', '06', '08'], true) || ($msg = Identificacion::validar($tipo, $ident))) {
            return $this->errorValidacion(['identificacion' => $msg ?? 'Tipo de identificación no válido.']);
        }
        if (trim((string) ($d['razon_social'] ?? '')) === '') {
            return $this->errorValidacion(['razon_social' => 'El nombre o razón social es obligatorio.']);
        }
        $fila = ['tipo_identificacion' => $tipo, 'identificacion' => $ident, 'razon_social' => mb_substr(trim($d['razon_social']), 0, 300),
            'placa' => strtoupper(mb_substr(trim((string) ($d['placa'] ?? '')), 0, 20)) ?: null, 'telefono' => mb_substr(trim((string) ($d['telefono'] ?? '')), 0, 30) ?: null, 'updated_at' => date('Y-m-d H:i:s')];
        $ex = $db->table('transportistas')->where('identificacion', $ident)->get()->getRowArray();
        if ($ex && (int) $ex['id'] !== (int) $id) {
            return $this->errorValidacion(['identificacion' => 'Ya existe un transportista con esa identificación.']);
        }
        if ($id) {
            $db->table('transportistas')->where('id', $id)->update($fila);
            $rid = (int) $id;
        } else {
            $db->table('transportistas')->insert($fila + ['activo' => 1, 'created_at' => date('Y-m-d H:i:s')]);
            $rid = (int) $db->insertID();
        }

        return $this->respond($db->table('transportistas')->where('id', $rid)->get()->getRowArray());
    }
}
