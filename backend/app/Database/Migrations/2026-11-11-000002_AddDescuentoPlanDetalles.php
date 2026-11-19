<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Los productos de un plan acumulativo pueden acordarse con descuento (% sobre el precio de lista). */
class AddDescuentoPlanDetalles extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('plan_detalles', ['descuento_pct' => ['type' => 'DECIMAL', 'constraint' => '7,4', 'default' => 0, 'after' => 'precio_unitario']]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('plan_detalles', 'descuento_pct');
    }
}
