<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Porcentaje de descuento por línea (proformas y facturas). Solo agrega columnas; las filas existentes quedan en 0. */
class AddDescuentoPorcentaje extends Migration
{
    public function up(): void
    {
        $col = ['descuento_pct' => ['type' => 'DECIMAL', 'constraint' => '7,4', 'default' => 0, 'comment' => 'Descuento sobre el precio de lista, en %']];
        $this->forge->addColumn('proforma_detalles', $col);
        $this->forge->addColumn('venta_detalles', $col);
    }

    public function down(): void
    {
        $this->forge->dropColumn('venta_detalles', 'descuento_pct');
        $this->forge->dropColumn('proforma_detalles', 'descuento_pct');
    }
}
