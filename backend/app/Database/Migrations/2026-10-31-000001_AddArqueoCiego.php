<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Arqueo ciego (parametrizable): el efectivo esperado de la caja no se muestra hasta emitir el recibo del cierre. */
class AddArqueoCiego extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('empresa', [
            'arqueo_ciego' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0, 'comment' => '1 = no mostrar el efectivo esperado/disponible hasta el recibo del cierre'],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('empresa', 'arqueo_ciego');
    }
}
