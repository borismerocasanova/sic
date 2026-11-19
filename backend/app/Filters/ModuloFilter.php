<?php

namespace App\Filters;

use App\Libraries\Modulos;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/** Global: bloquea las rutas del API que pertenecen a un módulo deshabilitado (Configuración › Módulos del sistema). */
class ModuloFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $path = trim($request->getUri()->getPath(), '/');
        if (! str_starts_with($path, 'api/v1/')) {
            return;
        }
        $modulo = Modulos::deRuta(substr($path, 7));
        if ($modulo !== null && ! Modulos::activo($modulo)) {
            return service('response')->setStatusCode(403)->setJSON(['mensaje' => 'El módulo «' . Modulos::CATALOGO[$modulo]['nombre'] . '» no está habilitado. Un administrador puede activarlo en Configuración › Módulos del sistema.']);
        }
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
    }
}
