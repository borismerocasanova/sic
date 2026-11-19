<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Orden de compra del cliente en la venta: número (campo adicional del XML) y archivo (imagen o PDF). */
class AddOrdenCompraVenta extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('ventas', [
            'orden_compra_numero'  => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
            'orden_compra_archivo' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('ventas', ['orden_compra_numero', 'orden_compra_archivo']);
    }
}
