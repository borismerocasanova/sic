<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Módulos habilitados por empresa (ver App\Libraries\Modulos). Los que ya se usaban quedan activos; los nuevos (hotel) se habilitan a mano. */
class AddModulosActivos extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('empresa', ['modulos_activos' => ['type' => 'VARCHAR', 'constraint' => 300, 'default' => 'inventario,facturacion,compras']]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('empresa', 'modulos_activos');
    }
}
