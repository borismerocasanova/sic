<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Marca y modelo del producto al momento de facturar (van en el XML como detalle adicional y en columnas del RIDE). */
class AddMarcaModeloVentaDetalles extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('venta_detalles', [
            'marca'  => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'modelo' => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('venta_detalles', ['marca', 'modelo']);
    }
}
