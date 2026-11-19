<?php

namespace App\Models;

use CodeIgniter\Model;

class UsuarioModel extends Model
{
    protected $table         = 'usuarios';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['nombre', 'username', 'email', 'telefono', 'password_hash', 'rol', 'punto_emision_id', 'activo', 'ultimo_login',
        'debe_cambiar_password', 'permisos_legado', 'empleado_id'];
    protected $useTimestamps = true;
}
