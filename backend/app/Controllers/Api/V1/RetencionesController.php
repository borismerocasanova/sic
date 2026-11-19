<?php

namespace App\Controllers\Api\V1;

use App\Services\DocumentoVenta;
use App\Services\RetencionService;

/** Retenciones sobre facturas de proveedores y catálogo de conceptos. */
class RetencionesController extends BaseApi
{
    private function ejecutar(callable $fn, int $ok = 200)
    {
        try {
            $r = $fn();
            \App\Services\EnvioSriService::enSegundoPlano();

            return $ok === 201 ? $this->respondCreated($r) : $this->respond($r);
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], $e->getCode() ?: 422);
        }
    }

    public function sugerir($transId = null)
    {
        if (\App\Libraries\Auth::fueraDeAlcanceDoc($this->usuario(), 'transacciones_proveedor', $transId, 'establecimiento_id', true)) {
            return $this->failNotFound('Transacción no encontrada.');
        }
        return $this->ejecutar(fn () => (new RetencionService())->sugerir((int) $transId));
    }

    public function emitir($transId = null)
    {
        if (\App\Libraries\Auth::fueraDeAlcanceDoc($this->usuario(), 'transacciones_proveedor', $transId, 'establecimiento_id', true)) {
            return $this->failNotFound('Transacción no encontrada.');
        }
        return $this->ejecutar(fn () => (new RetencionService())->emitir((int) $transId, $this->datos(), $this->usuario()), 201);
    }

    public function anular($id = null)
    {
        if (\App\Libraries\Auth::fueraDeAlcanceDoc($this->usuario(), 'retenciones', $id)) {
            return $this->failNotFound('Retención no encontrada.');
        }
        return $this->ejecutar(fn () => (new RetencionService())->anular((int) $id, (string) ($this->datos()['motivo'] ?? ''), $this->usuario()));
    }

    public function show($id = null)
    {
        if (\App\Libraries\Auth::fueraDeAlcanceDoc($this->usuario(), 'retenciones', $id)) {
            return $this->failNotFound('Retención no encontrada.');
        }
        $r = (new RetencionService())->obtener((int) $id);

        return $r ? $this->respond($r) : $this->failNotFound('Retención no encontrada.');
    }

    public function xml($id = null)
    {
        if (\App\Libraries\Auth::fueraDeAlcanceDoc($this->usuario(), 'retenciones', $id)) {
            return $this->failNotFound('Retención no encontrada.');
        }
        $ce = db_connect()->table('comprobantes_electronicos')->where('retencion_id', $id)->get()->getRowArray();
        if (! $ce) {
            return $this->failNotFound('Comprobante no encontrado.');
        }

        return $this->response->setContentType('application/xml')->setBody($ce['xml_autorizado'] ?: ($ce['xml_firmado'] ?: $ce['xml_generado']));
    }

    public function ride($id = null)
    {
        if (\App\Libraries\Auth::fueraDeAlcanceDoc($this->usuario(), 'retenciones', $id)) {
            return $this->failNotFound('Retención no encontrada.');
        }
        $doc = DocumentoVenta::cargarRetencion((int) $id);
        if (! $doc) {
            return $this->failNotFound('Retención no encontrada.');
        }

        return $this->response->setContentType('application/pdf')
            ->setHeader('Content-Disposition', 'inline; filename="retencion-' . $doc['ret']['numero'] . '.pdf"')->setBody(DocumentoVenta::ridePdfVista('documentos/ride_retencion', $doc));
    }

    // ---- Catálogo de conceptos (administrador)
    public function conceptos()
    {
        return $this->respond(db_connect()->table('retencion_conceptos')->orderBy('impuesto')->orderBy('codigo')->get()->getResultArray());
    }

    public function crearConcepto()
    {
        $d = $this->datos();
        $db = db_connect();
        if (! $this->validateData($d, [
            'impuesto' => 'required|in_list[RENTA,IVA]', 'codigo' => 'required|max_length[10]', 'nombre' => 'required|max_length[300]',
            'porcentaje' => 'required|decimal|greater_than_equal_to[0]|less_than_equal_to[100]', 'sugerido_para' => 'permit_empty|in_list[BIEN,SERVICIO]',
        ])) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        if ($db->table('retencion_conceptos')->where(['impuesto' => $d['impuesto'], 'codigo' => $d['codigo']])->countAllResults()) {
            return $this->errorValidacion(['codigo' => 'Ya existe ese código para el impuesto.']);
        }
        $db->table('retencion_conceptos')->insert(['impuesto' => $d['impuesto'], 'codigo' => trim($d['codigo']), 'nombre' => trim($d['nombre']), 'porcentaje' => $d['porcentaje'], 'sugerido_para' => $d['sugerido_para'] ?: null, 'activo' => 1]);

        return $this->respondCreated($db->table('retencion_conceptos')->where('id', $db->insertID())->get()->getRowArray());
    }

    public function actualizarConcepto($id = null)
    {
        $d = $this->datos();
        $db = db_connect();
        if (! $db->table('retencion_conceptos')->where('id', $id)->countAllResults()) {
            return $this->failNotFound('Concepto no encontrado.');
        }
        if (! $this->validateData($d, ['nombre' => 'required|max_length[300]', 'porcentaje' => 'required|decimal|greater_than_equal_to[0]|less_than_equal_to[100]', 'sugerido_para' => 'permit_empty|in_list[BIEN,SERVICIO]'])) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        $db->table('retencion_conceptos')->where('id', $id)->update(['nombre' => trim($d['nombre']), 'porcentaje' => $d['porcentaje'], 'sugerido_para' => $d['sugerido_para'] ?: null, 'activo' => (int) (bool) ($d['activo'] ?? 1)]);

        return $this->respond($db->table('retencion_conceptos')->where('id', $id)->get()->getRowArray());
    }
}
