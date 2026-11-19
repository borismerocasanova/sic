<?php

namespace App\Filters;

use App\Libraries\Auth;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/** Uso: 'filter' => 'role:admin,supervisor' (siempre después de 'auth'). */
class RoleFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $u = Auth::usuario();
        if (! $u || ! Auth::tiene($u, ...($arguments ?? []))) {
            return service('response')->setStatusCode(403)->setJSON(['mensaje' => 'No tiene permisos para esta acción.']);
        }
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
    }
}
