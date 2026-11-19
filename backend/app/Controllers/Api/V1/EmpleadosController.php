<?php

namespace App\Controllers\Api\V1;

use App\Libraries\Sri\Identificacion;

/** Empleados y sus cargos. Los usuarios pueden vincularse a un empleado, pero un empleado no requiere usuario. */
class EmpleadosController extends BaseApi
{
    // ------------------------------------------------------------------ cargos
    public function cargos()
    {
        $db = db_connect();
        $c  = $db->query('SELECT c.*, (SELECT COUNT(*) FROM empleado_cargos ec WHERE ec.cargo_id = c.id) AS empleados FROM cargos c ORDER BY c.activo DESC, c.nombre')->getResultArray();

        return $this->respond($c);
    }

    public function guardarCargo($id = null)
    {
        $d  = $this->datos();
        $db = db_connect();
        $n  = trim((string) ($d['nombre'] ?? ''));
        if ($n === '' || mb_strlen($n) > 100) {
            return $this->errorValidacion(['nombre' => 'El nombre del cargo es obligatorio (máx. 100).']);
        }
        $q = $db->table('cargos')->where('nombre', $n);
        if ($id) {
            $q->where('id !=', $id);
        }
        if ($q->countAllResults()) {
            return $this->errorValidacion(['nombre' => 'Ya existe un cargo con ese nombre.']);
        }
        $fila = ['nombre' => $n, 'es_vendedor' => (int) (bool) ($d['es_vendedor'] ?? 0), 'activo' => (int) (bool) ($d['activo'] ?? 1)];
        if ($id) {
            if (! $db->table('cargos')->where('id', $id)->countAllResults()) {
                return $this->failNotFound('Cargo no encontrado.');
            }
            $db->table('cargos')->where('id', $id)->update($fila);
            $rid = (int) $id;
        } else {
            $db->table('cargos')->insert($fila);
            $rid = (int) $db->insertID();
        }

        return $this->respond($db->table('cargos')->where('id', $rid)->get()->getRowArray(), $id ? 200 : 201);
    }

    // ------------------------------------------------------------------ empleados
    private function conCargos(array $filas): array
    {
        if (! $filas) {
            return [];
        }
        $ids = array_column($filas, 'id');
        $por = [];
        foreach (db_connect()->table('empleado_cargos ec')->select('ec.empleado_id, c.id, c.nombre, c.es_vendedor')->join('cargos c', 'c.id = ec.cargo_id')->whereIn('ec.empleado_id', $ids)->orderBy('c.nombre')->get()->getResultArray() as $r) {
            $por[$r['empleado_id']][] = ['id' => (int) $r['id'], 'nombre' => $r['nombre'], 'es_vendedor' => (int) $r['es_vendedor']];
        }

        return array_map(function ($f) use ($por) {
            $f['cargos']      = $por[$f['id']] ?? [];
            $f['es_vendedor'] = (bool) array_filter($f['cargos'], fn ($c) => $c['es_vendedor']);

            return $f;
        }, $filas);
    }

    /** ?q= &activos=0 &cargo_id= &vendedores=1 */
    public function index()
    {
        [$limit, $offset, $pagina] = $this->paginar(200);
        $b = db_connect()->table('empleados e')->select('e.*, u.username AS usuario, u.id AS usuario_id')->join('usuarios u', 'u.empleado_id = e.id', 'left');
        if ($this->request->getGet('activos') !== '0') {
            $b->where('e.activo', 1);
        }
        if ($q = trim((string) $this->request->getGet('q'))) {
            $b->groupStart()->like('e.nombre', $q)->orLike('e.identificacion', $q)->orLike('e.email', $q)->groupEnd();
        }
        if ($c = (int) $this->request->getGet('cargo_id')) {
            $b->where('EXISTS (SELECT 1 FROM empleado_cargos ec WHERE ec.empleado_id = e.id AND ec.cargo_id = ' . $c . ')', null, false);
        }
        if ($this->request->getGet('vendedores') === '1') {
            $b->where('EXISTS (SELECT 1 FROM empleado_cargos ec JOIN cargos c ON c.id = ec.cargo_id WHERE ec.empleado_id = e.id AND c.es_vendedor = 1 AND c.activo = 1)', null, false);
        }
        $total = $b->countAllResults(false);

        return $this->respond(['items' => $this->conCargos($b->orderBy('e.activo', 'DESC')->orderBy('e.nombre')->limit($limit, $offset)->get()->getResultArray()), 'total' => $total, 'page' => $pagina, 'limit' => $limit]);
    }

    private function validar(array $d, ?int $id): ?array
    {
        $tipo  = (string) ($d['tipo_identificacion'] ?? '');
        $ident = trim((string) ($d['identificacion'] ?? ''));
        if (! in_array($tipo, ['04', '05', '06', '08'], true) || ($msg = Identificacion::validar($tipo, $ident))) {
            return ['identificacion' => $msg ?? 'Tipo de identificación no válido.'];
        }
        if (! $this->validateData($d, ['nombre' => 'required|max_length[150]', 'email' => 'permit_empty|valid_email|max_length[150]', 'telefono' => 'permit_empty|max_length[30]', 'direccion' => 'permit_empty|max_length[300]', 'fecha_ingreso' => 'permit_empty|valid_date[Y-m-d]'])) {
            return $this->validator->getErrors();
        }
        $q = db_connect()->table('empleados')->where('identificacion', $ident);
        if ($id) {
            $q->where('id !=', $id);
        }
        if ($q->countAllResults()) {
            return ['identificacion' => 'Ya existe un empleado con esa identificación.'];
        }
        foreach ((array) ($d['cargo_ids'] ?? []) as $c) {
            if (! db_connect()->table('cargos')->where('id', (int) $c)->countAllResults()) {
                return ['cargo_ids' => 'Un cargo seleccionado no existe.'];
            }
        }

        return null;
    }

    private function guardar(array $d, ?int $id)
    {
        $db   = db_connect();
        $ahora = date('Y-m-d H:i:s');
        $fila = [
            'tipo_identificacion' => $d['tipo_identificacion'], 'identificacion' => trim($d['identificacion']), 'nombre' => mb_strtoupper(trim($d['nombre'])),
            'email' => strtolower(trim((string) ($d['email'] ?? ''))) ?: null, 'telefono' => trim((string) ($d['telefono'] ?? '')) ?: null,
            'direccion' => trim((string) ($d['direccion'] ?? '')) ?: null, 'fecha_ingreso' => ($d['fecha_ingreso'] ?? '') ?: null,
            'activo' => (int) (bool) ($d['activo'] ?? 1), 'updated_at' => $ahora,
        ];
        $db->transStart();
        if ($id) {
            $db->table('empleados')->where('id', $id)->update($fila);
        } else {
            $db->table('empleados')->insert($fila + ['created_at' => $ahora]);
            $id = (int) $db->insertID();
        }
        $db->table('empleado_cargos')->where('empleado_id', $id)->delete();
        foreach (array_unique(array_map('intval', (array) ($d['cargo_ids'] ?? []))) as $c) {
            $db->table('empleado_cargos')->insert(['empleado_id' => $id, 'cargo_id' => $c]);
        }
        $db->transComplete();

        return $this->conCargos([$db->table('empleados')->where('id', $id)->get()->getRowArray()])[0];
    }

    public function create()
    {
        $d = $this->datos();
        if ($e = $this->validar($d, null)) {
            return $this->errorValidacion($e);
        }

        return $this->respondCreated($this->guardar($d, null));
    }

    public function update($id = null)
    {
        if (! db_connect()->table('empleados')->where('id', $id)->countAllResults()) {
            return $this->failNotFound('Empleado no encontrado.');
        }
        $d = $this->datos();
        if ($e = $this->validar($d, (int) $id)) {
            return $this->errorValidacion($e);
        }

        return $this->respond($this->guardar($d, (int) $id));
    }

    /** Empleados con cargo de vendedor (para elegir el vendedor de una venta). */
    public function vendedores()
    {
        $filas = db_connect()->query("SELECT e.id, e.nombre FROM empleados e WHERE e.activo = 1 AND EXISTS
            (SELECT 1 FROM empleado_cargos ec JOIN cargos c ON c.id = ec.cargo_id WHERE ec.empleado_id = e.id AND c.es_vendedor = 1 AND c.activo = 1) ORDER BY e.nombre")->getResultArray();

        return $this->respond($filas);
    }
}
