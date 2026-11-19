<?php

namespace App\Filters;

use App\Libraries\Auth;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Autentica aplicaciones externas con una llave de API (cabecera `X-API-Key`).
 * Uso: 'filter' => 'apikey' (lectura) o 'apikey:escritura' (exige permiso de escritura).
 */
class ApiKeyFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $json = static fn (string $m, int $c) => service('response')->setStatusCode($c)->setJSON(['mensaje' => $m]);

        $llave = trim($request->getHeaderLine('X-API-Key'));
        if ($llave === '' && preg_match('/^Bearer\s+(sic_\S+)$/i', $request->getHeaderLine('Authorization'), $m)) {
            $llave = $m[1];
        }
        if (! preg_match('/^sic_[a-f0-9]{48}$/', $llave)) {
            return $json('Llave de API ausente o inválida.', 401);
        }

        $db  = db_connect();
        $row = $db->table('api_clientes')->where(['prefijo' => substr($llave, 4, 8), 'activo' => 1])->get()->getRowArray();
        if (! $row || ! hash_equals($row['clave_hash'], hash('sha256', $llave))) {
            return $json('Llave de API ausente o inválida.', 401);
        }
        if (in_array('escritura', $arguments ?? [], true) && $row['permiso'] !== 'ESCRITURA') {
            return $json('La llave solo tiene permiso de lectura.', 403);
        }
        // Marca de último uso (como máximo una escritura por minuto)
        if (! $row['ultimo_uso'] || strtotime($row['ultimo_uso']) < time() - 60) {
            $db->table('api_clientes')->where('id', $row['id'])->update(['ultimo_uso' => date('Y-m-d H:i:s')]);
        }
        unset($row['clave_hash']);
        Auth::establecerApi($row);
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
    }
}
