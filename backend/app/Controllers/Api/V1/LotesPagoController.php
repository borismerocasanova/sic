<?php

namespace App\Controllers\Api\V1;

use App\Libraries\Auth;
use App\Services\LotePagoService;

/** Pagos grupales de tesorería (administración y supervisión global). */
class LotesPagoController extends BaseApi
{
    private function ejecutar(callable $fn, int $ok = 200)
    {
        $u = $this->usuario();
        if (Auth::alcance($u) !== null) {
            return $this->respond(['mensaje' => 'Tesorería está disponible para administración y supervisión global.'], 403);
        }
        try {
            return $this->respond($fn(new LotePagoService(), $u), $ok);
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], $e->getCode() ?: 422);
        }
    }

    public function index()
    {
        [$limit, $offset, $pagina] = $this->paginar();

        return $this->ejecutar(fn (LotePagoService $s) => $s->listar($this->request->getGet(), $limit, $offset) + ['page' => $pagina, 'limit' => $limit]);
    }

    public function show($id = null)
    {
        return $this->ejecutar(fn (LotePagoService $s) => $s->obtener((int) $id) ?? throw new \DomainException('Pago grupal no encontrado.', 404));
    }

    public function create()
    {
        $d = $this->datos();

        return $this->ejecutar(fn (LotePagoService $s, array $u) => $s->crear($d, $u), 201);
    }

    public function agregar($id = null)
    {
        $d = $this->datos();

        return $this->ejecutar(fn (LotePagoService $s, array $u) => $s->agregar((int) $id, (array) ($d['comprobante_ids'] ?? []), $u));
    }

    public function quitar($id = null, $comprobanteId = null)
    {
        return $this->ejecutar(fn (LotePagoService $s, array $u) => $s->quitar((int) $id, (int) $comprobanteId, $u));
    }

    public function pagar($id = null)
    {
        $d = $this->datos();

        return $this->ejecutar(fn (LotePagoService $s, array $u) => $s->pagar((int) $id, $d, $u));
    }

    public function descartar($id = null)
    {
        $d = $this->datos();

        return $this->ejecutar(fn (LotePagoService $s, array $u) => $s->descartar((int) $id, (string) ($d['motivo'] ?? ''), $u));
    }

    public function csv($id = null)
    {
        $u = $this->usuario();
        if (Auth::alcance($u) !== null) {
            return $this->respond(['mensaje' => 'Tesorería está disponible para administración y supervisión global.'], 403);
        }
        try {
            $r = (new LotePagoService())->csv((int) $id);
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], $e->getCode() ?: 422);
        }

        return $this->response->setContentType('text/csv; charset=utf-8')->setHeader('Content-Disposition', "attachment; filename=\"{$r['nombre']}.csv\"")->setBody($r['contenido']);
    }
}
