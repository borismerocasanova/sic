<?php

namespace App\Controllers\Api\V1;

use App\Controllers\BaseController;
use CodeIgniter\API\ResponseTrait;

abstract class BaseApi extends BaseController
{
    use ResponseTrait;

    protected $format = 'json';

    /** Cuerpo JSON de la petición como arreglo. */
    protected function datos(): array
    {
        return $this->request->getJSON(true) ?? [];
    }

    protected function usuario(): array
    {
        return \App\Libraries\Auth::usuario();
    }

    protected function errorValidacion(array $errores)
    {
        return $this->respond(['mensaje' => 'Datos inválidos.', 'errores' => $errores], 422);
    }

    /** Paginación simple: devuelve [limit, offset]. */
    protected function paginar(int $maxLimit = 100): array
    {
        $limit  = max(1, min($maxLimit, (int) ($this->request->getGet('limit') ?? 25)));
        $pagina = max(1, (int) ($this->request->getGet('page') ?? 1));

        return [$limit, ($pagina - 1) * $limit, $pagina];
    }
}
