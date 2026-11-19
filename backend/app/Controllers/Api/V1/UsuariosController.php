<?php

namespace App\Controllers\Api\V1;

use App\Libraries\Auth;
use App\Models\UsuarioModel;

/** Administración de usuarios y su vínculo con un punto de emisión. Solo rol admin. */
class UsuariosController extends BaseApi
{
    private const ROLES = 'admin,supervisor,gerencia,cajero,vendedor';

    public function index()
    {
        $q  = trim((string) $this->request->getGet('q'));
        $b  = db_connect()->table('usuarios u')
            ->select('u.id, u.nombre, u.username, u.email, u.rol, u.activo, u.punto_emision_id, u.empleado_id, emp.nombre AS empleado, u.ultimo_login, u.debe_cambiar_password, e.codigo AS establecimiento, pe.codigo AS punto_emision, e.nombre AS agencia')
            ->join('puntos_emision pe', 'pe.id = u.punto_emision_id', 'left')->join('establecimientos e', 'e.id = pe.establecimiento_id', 'left')->join('empleados emp', 'emp.id = u.empleado_id', 'left');
        if ($q !== '') {
            $b->groupStart()->like('u.nombre', $q)->orLike('u.username', $q)->orLike('u.email', $q)->groupEnd();
        }
        if ($this->request->getGet('sin_punto') === '1') {
            $b->where('u.punto_emision_id', null);
        }

        $items = $b->orderBy('u.activo', 'DESC')->orderBy('u.nombre')->get()->getResultArray();
        foreach ($items as &$it) {
            $it['roles'] = Auth::rolesDe($it);
        }
        unset($it);

        return $this->respond(['items' => $items]);
    }

    public function create()
    {
        $d = $this->datos();
        if (! $this->validateData($d, $this->reglas() + ['password' => 'required|min_length[8]|max_length[200]'])) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        if ($e = $this->validarPunto($d)) {
            return $this->errorValidacion($e);
        }
        if ($e = $this->validarEmpleado($d, null)) {
            return $this->errorValidacion($e);
        }
        $d['roles'] = $this->rolesDe($d);
        $d['rol']   = $d['roles'][0];
        $m  = new UsuarioModel();
        $id = $m->insert($this->campos($d) + ['password_hash' => password_hash($d['password'], PASSWORD_DEFAULT), 'debe_cambiar_password' => 1], true);

        $this->guardarRoles((int) $id, $d['roles']);

        return $this->respondCreated(['id' => $id]);
    }

    public function update($id = null)
    {
        $m = new UsuarioModel();
        $u = $m->find($id);
        if (! $u) {
            return $this->failNotFound('Usuario no encontrado.');
        }
        $d = $this->datos();
        if (! $this->validateData($d, $this->reglas((int) $id))) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        if ($e = $this->validarPunto($d)) {
            return $this->errorValidacion($e);
        }
        if ($e = $this->validarEmpleado($d, (int) $id)) {
            return $this->errorValidacion($e);
        }
        $activo = (int) (bool) ($d['activo'] ?? 1);
        $d['roles'] = $this->rolesDe($d);
        $d['rol']   = $d['roles'][0];

        // Nunca debe quedar el sistema sin un administrador activo (ni el usuario puede quitarse el acceso)
        $dejaDeSerAdmin = Auth::tiene($u, 'admin') && $u['activo'] && (! in_array('admin', $d['roles'], true) || ! $activo);
        $otrosAdmins = db_connect()->table('usuarios u')->where(['u.activo' => 1, 'u.id !=' => (int) $id])->where("(u.rol = 'admin' OR EXISTS (SELECT 1 FROM usuario_roles r WHERE r.usuario_id = u.id AND r.rol = 'admin'))", null, false)->countAllResults();
        if ($dejaDeSerAdmin && $otrosAdmins === 0) {
            return $this->respond(['mensaje' => 'Debe existir al menos un administrador activo.'], 409);
        }
        if ((int) $id === (int) $this->usuario()['id'] && ! $activo) {
            return $this->respond(['mensaje' => 'No puede desactivar su propio usuario.'], 409);
        }
        if (! $activo && db_connect()->table('sesiones_caja')->where(['usuario_id' => $id, 'estado' => 'ABIERTA'])->countAllResults()) {
            return $this->respond(['mensaje' => 'El usuario tiene una caja abierta; debe cerrarla antes de desactivarlo.'], 409);
        }
        $m->update($id, $this->campos($d) + ['activo' => $activo]);
        $this->guardarRoles((int) $id, $d['roles']);

        return $this->respond(['id' => (int) $id]);
    }

    public function resetPassword($id = null)
    {
        $m = new UsuarioModel();
        if (! $m->find($id)) {
            return $this->failNotFound('Usuario no encontrado.');
        }
        $d = $this->datos();
        if (! $this->validateData($d, ['password' => 'required|min_length[8]|max_length[200]'])) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        $m->update($id, ['password_hash' => password_hash($d['password'], PASSWORD_DEFAULT), 'debe_cambiar_password' => 1]);

        return $this->respond(['mensaje' => 'Contraseña restablecida; el usuario deberá cambiarla al ingresar.']);
    }

    private function reglas(?int $id = null): array
    {
        return [
            'nombre'           => 'required|max_length[150]',
            'username'         => "required|min_length[3]|max_length[60]|regex_match[/^[a-z0-9._-]+$/]|is_unique[usuarios.username,id,$id]",
            'email'            => "required|valid_email|max_length[150]|is_unique[usuarios.email,id,$id]",
            'roles'            => 'required',
            'roles.*'          => 'in_list[' . self::ROLES . ']',
            'punto_emision_id' => 'permit_empty|is_natural_no_zero',
        ];
    }

    /** Roles recibidos, sin repetir y ordenados por jerarquía; el primero es el principal. Acepta también `rol` (un solo rol). */
    private function rolesDe(array $d): array
    {
        $roles = array_values(array_unique(array_filter((array) ($d['roles'] ?? ($d['rol'] ?? [])), 'is_string')));
        usort($roles, static fn ($a, $b) => array_search($a, Auth::ROLES, true) <=> array_search($b, Auth::ROLES, true));

        return $roles;
    }

    private function guardarRoles(int $id, array $roles): void
    {
        $db = db_connect();
        $db->table('usuario_roles')->where('usuario_id', $id)->delete();
        foreach ($roles as $rol) {
            $db->table('usuario_roles')->insert(['usuario_id' => $id, 'rol' => $rol]);
        }
    }

    /** El cajero siempre debe tener punto de emisión; si se indica, debe existir y estar activo. */
    private function validarPunto(array $d): array
    {
        $pid = (int) ($d['punto_emision_id'] ?? 0);
        if (in_array('cajero', $this->rolesDe($d), true) && ! $pid) {
            return ['punto_emision_id' => 'El cajero debe tener un punto de emisión asignado.'];
        }
        if ($pid && ! db_connect()->table('puntos_emision')->where(['id' => $pid, 'activo' => 1])->countAllResults()) {
            return ['punto_emision_id' => 'El punto de emisión no existe o está inactivo.'];
        }

        return [];
    }

    /** El empleado vinculado es opcional; si se indica, debe existir y no estar asignado a otro usuario. */
    private function validarEmpleado(array $d, ?int $usuarioId): ?array
    {
        if (empty($d['empleado_id'])) {
            return null;
        }
        $db = db_connect();
        if (! $db->table('empleados')->where(['id' => (int) $d['empleado_id'], 'activo' => 1])->countAllResults()) {
            return ['empleado_id' => 'El empleado no existe o está inactivo.'];
        }
        $q = $db->table('usuarios')->where('empleado_id', (int) $d['empleado_id']);
        if ($usuarioId) {
            $q->where('id !=', $usuarioId);
        }

        return $q->countAllResults() ? ['empleado_id' => 'Ese empleado ya está vinculado a otro usuario.'] : null;
    }

    private function campos(array $d): array
    {
        return [
            'nombre' => trim($d['nombre']), 'username' => $d['username'], 'email' => strtolower($d['email']), 'rol' => $d['rol'],
            'punto_emision_id' => ! empty($d['punto_emision_id']) ? (int) $d['punto_emision_id'] : null,
            'empleado_id' => ! empty($d['empleado_id']) ? (int) $d['empleado_id'] : null,
        ];
    }
}
