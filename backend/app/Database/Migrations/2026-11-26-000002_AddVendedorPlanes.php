<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Vendedor que concretó el plan acumulativo (empleado o, en modo USUARIO, un nombre). Los planes anteriores quedan
 * con el empleado o usuario que los creó, que era quien los registraba.
 */
class AddVendedorPlanes extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('planes_acumulativos', [
            'vendedor_empleado_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'after' => 'usuario_id'],
            'vendedor_nombre'      => ['type' => 'VARCHAR', 'constraint' => 150, 'null' => true, 'after' => 'vendedor_empleado_id'],
        ]);
        $this->db->query('UPDATE planes_acumulativos p JOIN usuarios u ON u.id = p.usuario_id LEFT JOIN empleados e ON e.id = u.empleado_id
            SET p.vendedor_empleado_id = u.empleado_id, p.vendedor_nombre = COALESCE(e.nombre, u.nombre)');
    }

    public function down(): void
    {
        $this->forge->dropColumn('planes_acumulativos', ['vendedor_empleado_id', 'vendedor_nombre']);
    }
}
