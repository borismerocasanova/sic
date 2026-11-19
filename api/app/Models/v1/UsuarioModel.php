<?php

namespace App\Models\v1;

use CodeIgniter\Model;
use CodeIgniter\Database\Config;

class UsuarioModel extends Model 
{
    protected $table        = 'ctrl_usuario';
    protected $primaryKey   = 'usuario';
    protected $useAutoIncrement = false;
    public $lastId = 0;

    protected $returnType     = 'object';
    protected $useSoftDeletes = false;
    protected $allowedFields = ["periodo", "usuario", "clave", "autorizado", "inventario", "facturacion", "cartera", "bancos", "contabilidad", "dimm", "compras", "depositos", "gastos", "debitos_creditos", "productos", "codigo", "cobradores"];

    protected $validationRules = [
        'usuario' => 'required|max_length[128]|min_length[6]', 
        'clave' => 'required|max_length[30]|min_length[10]',
    ];

    protected $validationMessages = [
        'usuario' => [
            'required' => 'El número de serie es obligatorio.',
            'min_length' => 'El número de serie debe tener almenos 3 caracteres.',
        ],
        'clave' => [
            'required' => 'Debe indicar una marca.',
            'min_length' => 'Debe especificar una marca válida.'
        ]
    ];

    public function login($empresa, $periodo, $usuario, $password) {
        $db = $this->db($empresa);
        $query = $db->query("select * from ctrl_usuario where periodo = ? AND usuario = ?", [$periodo, $usuario]);
        $item = $query->getFirstRow();
        if ($item != null) {
            if ($password != $item->clave) return null;
            $item->empresa = $empresa;
            unset($item->clave);
        }
        return $item;
    }

    public function loginrecaudacion($empresa, $periodo, $usuario, $password) {
        $item = $this->login($empresa, $periodo, $usuario, $password);
        if ($item->cobradores != 1) $item = null; 
        return $item;
    }

    public function cobradores($user) {
        $db = $this->db($user->empresa);
        $query = $db->query("SELECT * FROM car_cobradores WHERE periodo = ?", [$periodo]);

    }
}