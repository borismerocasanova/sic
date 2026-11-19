<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Vendedor elegido en la proforma (empleado); si es nulo, el del usuario que la registra. */
class AddVendedorProformas extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('proformas', ['vendedor_empleado_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true]]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('proformas', 'vendedor_empleado_id');
    }
}
