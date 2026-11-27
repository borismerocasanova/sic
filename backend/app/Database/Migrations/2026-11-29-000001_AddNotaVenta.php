<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Nota de venta: documento interno sin comprobante electrónico (`ventas.tipo_comprobante = 'NV'`), con su propia numeración por punto de emisión
 * («NV-001-001-000000001»). El número de la venta se amplía para admitir el prefijo.
 */
class AddNotaVenta extends Migration
{
    public function up(): void
    {
        $this->db->query('ALTER TABLE ventas MODIFY numero VARCHAR(25) NOT NULL');
    }

    public function down(): void
    {
        $this->db->query("DELETE FROM venta_pagos WHERE venta_id IN (SELECT id FROM ventas WHERE tipo_comprobante = 'NV')");
        $this->db->query('ALTER TABLE ventas MODIFY numero VARCHAR(17) NOT NULL');
    }
}
