<?php

namespace App\Controllers\Api\V1;

use App\Libraries\Auth;
use App\Services\ChequeService;

/** Cheques girados: consulta, impresión y formato por cuenta bancaria. */
class ChequesController extends BaseApi
{
    public function index()
    {
        [$limit, $offset, $pagina] = $this->paginar();

        return $this->respond((new ChequeService())->listar($this->request->getGet(), $limit, $offset, $this->usuario()) + ['page' => $pagina, 'limit' => $limit]);
    }

    public function cuentas()
    {
        return $this->respond(['items' => (new ChequeService())->cuentas()]);
    }

    public function impresos()
    {
        return $this->respond(['marcados' => (new ChequeService())->marcarImpresos((array) ($this->datos()['ids'] ?? []), $this->usuario())]);
    }

    public function formato($cuentaId = null)
    {
        if (Auth::alcance($this->usuario()) !== null) {
            return $this->respond(['mensaje' => 'El formato de los cheques lo configura administración o supervisión global.'], 403);
        }
        try {
            return $this->respond(['formato' => (new ChequeService())->guardarFormato((int) $cuentaId, $this->datos())]);
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], $e->getCode() ?: 422);
        }
    }
}
