<?php

namespace App\Controllers\Api\V1;

use App\Libraries\Modulos;

/** Administración de los módulos habilitados (solo administradores). */
class ModulosController extends BaseApi
{
    public function index()
    {
        $act = Modulos::activos();
        $out = [];
        foreach (Modulos::CATALOGO as $codigo => $m) {
            $out[] = ['codigo' => $codigo, 'nombre' => $m['nombre'], 'descripcion' => $m['descripcion'], 'requiere' => $m['requiere'], 'activo' => in_array($codigo, $act, true)];
        }

        return $this->respond(['modulos' => $out]);
    }

    public function guardar()
    {
        try {
            $act = Modulos::guardar((array) ($this->datos()['activos'] ?? []));
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], 422);
        }

        return $this->respond(['activos' => $act]);
    }
}
