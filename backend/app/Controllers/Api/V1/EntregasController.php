<?php

namespace App\Controllers\Api\V1;

use App\Services\EntregaService;

/** Control de entrega de ventas: series por unidad e instalación. */
class EntregasController extends BaseApi
{
    private function ejecutar(callable $fn)
    {
        try {
            return $this->respond($fn(new EntregaService(), $this->usuario()));
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], $e->getCode() ?: 422);
        }
    }

    public function index()
    {
        [$limit, $offset, $pagina] = $this->paginar();

        return $this->ejecutar(fn (EntregaService $s, array $u) => $s->listar($this->request->getGet(), $limit, $offset, $u) + ['page' => $pagina, 'limit' => $limit]);
    }

    public function show($ventaId = null)
    {
        return $this->ejecutar(fn (EntregaService $s, array $u) => $s->obtener((int) $ventaId, $u));
    }

    public function guardar($ventaId = null)
    {
        $d = $this->datos();

        return $this->ejecutar(fn (EntregaService $s, array $u) => $s->guardar((int) $ventaId, $d, $u));
    }

    public function agendar($ventaId = null)
    {
        $d = $this->datos();

        return $this->ejecutar(fn (EntregaService $s, array $u) => $s->agendar((int) $ventaId, $d, $u));
    }

    public function cerrarInstalacion($id = null)
    {
        $d = $this->datos();

        return $this->ejecutar(fn (EntregaService $s, array $u) => $s->cerrarInstalacion((int) $id, (string) ($d['estado'] ?? ''), (string) ($d['notas'] ?? ''), $u));
    }
}
