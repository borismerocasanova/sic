<?php

namespace App\Controllers\Api\V1;

/** Administración de las llaves de API de aplicaciones externas. Solo rol admin. */
class IntegracionesController extends BaseApi
{
    private function nuevaLlave(): array
    {
        $llave = 'sic_' . bin2hex(random_bytes(24));

        return [$llave, substr($llave, 4, 8), hash('sha256', $llave)];
    }

    public function index()
    {
        $filas = db_connect()->query(
            'SELECT a.id, a.nombre, a.prefijo, a.permiso, a.activo, a.ultimo_uso, a.created_at,
                    (SELECT MAX(created_at) FROM sync_log s WHERE s.api_cliente_id = a.id) AS ultima_sync,
                    (SELECT COALESCE(SUM(errores), 0) FROM sync_log s WHERE s.api_cliente_id = a.id AND s.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)) AS errores_7d
               FROM api_clientes a ORDER BY a.activo DESC, a.nombre'
        )->getResultArray();

        return $this->respond(['items' => $filas]);
    }

    /** La llave completa se devuelve UNA sola vez, al crearla o regenerarla. */
    public function crear()
    {
        $d = $this->datos();
        if (! $this->validateData($d, ['nombre' => 'required|min_length[3]|max_length[100]', 'permiso' => 'required|in_list[LECTURA,ESCRITURA]'])) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        [$llave, $prefijo, $hash] = $this->nuevaLlave();
        $ahora = date('Y-m-d H:i:s');
        db_connect()->table('api_clientes')->insert([
            'nombre' => trim($d['nombre']), 'prefijo' => $prefijo, 'clave_hash' => $hash, 'permiso' => $d['permiso'], 'activo' => 1,
            'creado_por' => $this->usuario()['id'], 'created_at' => $ahora, 'updated_at' => $ahora,
        ]);

        return $this->respondCreated(['id' => db_connect()->insertID(), 'llave' => $llave]);
    }

    public function actualizar($id = null)
    {
        $d  = $this->datos();
        $db = db_connect();
        if (! $db->table('api_clientes')->where('id', $id)->countAllResults()) {
            return $this->failNotFound('Integración no encontrada.');
        }
        if (! $this->validateData($d, ['nombre' => 'required|min_length[3]|max_length[100]', 'permiso' => 'required|in_list[LECTURA,ESCRITURA]'])) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        $db->table('api_clientes')->where('id', $id)->update([
            'nombre' => trim($d['nombre']), 'permiso' => $d['permiso'], 'activo' => (int) (bool) ($d['activo'] ?? 1), 'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return $this->respond(['id' => (int) $id]);
    }

    /** Genera una llave nueva; la anterior deja de funcionar de inmediato. */
    public function regenerar($id = null)
    {
        $db = db_connect();
        if (! $db->table('api_clientes')->where('id', $id)->countAllResults()) {
            return $this->failNotFound('Integración no encontrada.');
        }
        [$llave, $prefijo, $hash] = $this->nuevaLlave();
        $db->table('api_clientes')->where('id', $id)->update(['prefijo' => $prefijo, 'clave_hash' => $hash, 'updated_at' => date('Y-m-d H:i:s')]);

        return $this->respond(['llave' => $llave]);
    }
}
