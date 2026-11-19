<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Venta sin existencias, parametrizable por establecimiento (bodega de despacho): el stock puede quedar en negativo. */
class AddVentaSinStock extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('establecimientos', [
            'permite_venta_sin_stock' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0, 'comment' => '1 = se puede facturar sin existencias en esta bodega (el stock queda negativo)'],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('establecimientos', 'permite_venta_sin_stock');
    }
}
