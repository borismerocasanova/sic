<?php

namespace App\Controllers\Api\V1;

use App\Libraries\Auth;
use App\Models\UsuarioModel;

class AuthController extends BaseApi
{
    public function login()
    {
        $d = $this->datos();
        if (! $this->validateData($d, ['username' => 'required|max_length[150]', 'password' => 'required|max_length[200]'])) {
            return $this->errorValidacion($this->validator->getErrors());
        }

        $model   = new UsuarioModel();
        $usuario = $model->groupStart()->where('username', $d['username'])->orWhere('email', $d['username'])->groupEnd()->first();

        // Mismo mensaje para usuario inexistente / clave errónea / inactivo.
        if (! $usuario || ! $usuario['activo'] || ! password_verify($d['password'], $usuario['password_hash'])) {
            return $this->respond(['mensaje' => 'Usuario o contraseña incorrectos.'], 401);
        }
        if (password_needs_rehash($usuario['password_hash'], PASSWORD_DEFAULT)) {
            $model->update($usuario['id'], ['password_hash' => password_hash($d['password'], PASSWORD_DEFAULT)]);
        }
        $model->update($usuario['id'], ['ultimo_login' => date('Y-m-d H:i:s')]);
        unset($usuario['password_hash']);

        return $this->respond(['usuario' => $this->conAgencia($usuario)] + Auth::emitir($usuario));
    }

    public function me()
    {
        return $this->respond(['usuario' => $this->conAgencia($this->usuario())]);
    }

    /** Datos que el propio usuario puede modificar: nombre, correo y teléfono (usuario, rol y punto los define el administrador). */
    public function actualizarPerfil()
    {
        $id = (int) $this->usuario()['id'];
        $d  = $this->datos();
        if (! $this->validateData($d, [
            'nombre'   => 'required|min_length[3]|max_length[150]',
            'email'    => "required|valid_email|max_length[150]|is_unique[usuarios.email,id,$id]",
            'telefono' => 'permit_empty|regex_match[/^[0-9 +()\-]{6,30}$/]',
        ])) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        $model = new UsuarioModel();
        $model->update($id, [
            'nombre' => trim($d['nombre']), 'email' => strtolower(trim($d['email'])),
            'telefono' => ($d['telefono'] ?? '') !== '' ? trim($d['telefono']) : null,
        ]);
        $u = $model->find($id);
        unset($u['password_hash']);

        return $this->respond(['usuario' => $this->conAgencia($u)]);
    }

    /** Agrega al usuario el establecimiento y punto de emisión asignados (para mostrarlos en el perfil). */
    private function conAgencia(array $u): array
    {
        $u['roles']   = Auth::rolesDe($u);
        $u['modulos'] = \App\Libraries\Modulos::activos(); // módulos habilitados de la empresa
        $u['agencia'] = null;
        $u['alcance_establecimiento_id'] = Auth::alcance($u); // supervisor local: id de su agencia; null = global
        if (! empty($u['punto_emision_id'])) {
            $a = db_connect()->table('puntos_emision pe')->select('e.id AS establecimiento_id, e.codigo AS establecimiento, e.nombre AS agencia, e.logo, pe.codigo AS punto_emision, pe.descripcion')
                ->join('establecimientos e', 'e.id = pe.establecimiento_id')->where('pe.id', $u['punto_emision_id'])->get()->getRowArray();
            if ($a) {
                $a['logo_url'] = EstablecimientosController::logoUrl((int) $a['establecimiento_id'], $a['logo']);
                unset($a['logo']);
                $u['agencia'] = $a;
            }
        }

        return $u;
    }

    public function cambiarPassword()
    {
        $d = $this->datos();
        if (! $this->validateData($d, ['actual' => 'required', 'nueva' => 'required|min_length[8]|max_length[200]'])) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        $model = new UsuarioModel();
        $u     = $model->find($this->usuario()['id']);
        if (! password_verify($d['actual'], $u['password_hash'])) {
            return $this->respond(['mensaje' => 'La contraseña actual no es correcta.'], 422);
        }
        if ($d['nueva'] === $d['actual']) {
            return $this->respond(['mensaje' => 'La nueva contraseña debe ser distinta de la actual.'], 422);
        }
        $model->update($u['id'], ['password_hash' => password_hash($d['nueva'], PASSWORD_DEFAULT), 'debe_cambiar_password' => 0]);

        return $this->respond(['mensaje' => 'Contraseña actualizada.']);
    }
}
