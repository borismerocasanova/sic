<?php

namespace App\Models;

use CodeIgniter\Model;

class ClienteModel extends Model
{
    protected $table         = 'clientes';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['tipo_identificacion', 'identificacion', 'razon_social', 'direccion', 'email', 'telefono', 'contribuyente_especial', 'activo',
        'credito_activo', 'limite_credito', 'plazo_credito_dias', 'credito_bloqueado'];
    protected $useTimestamps = true;
}
