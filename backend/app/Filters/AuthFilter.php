<?php

namespace App\Filters;

use App\Libraries\Auth;
use App\Models\UsuarioModel;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

class AuthFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $header = $request->getHeaderLine('Authorization');
        if (! preg_match('/^Bearer\s+(\S+)$/i', $header, $m) || ! ($claims = Auth::decodificar($m[1]))) {
            return service('response')->setStatusCode(401)->setJSON(['mensaje' => 'No autenticado.']);
        }

        $usuario = (new UsuarioModel())->find((int) $claims->sub);
        if (! $usuario || ! $usuario['activo']) {
            return service('response')->setStatusCode(401)->setJSON(['mensaje' => 'Usuario inactivo o inexistente.']);
        }
        unset($usuario['password_hash']);
        $usuario['roles'] = Auth::rolesDe($usuario);
        Auth::establecer($usuario);
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
    }
}
