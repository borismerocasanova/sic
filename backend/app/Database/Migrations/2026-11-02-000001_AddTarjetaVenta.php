<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Pagos con tarjeta de débito/crédito: tipo de tarjeta (obligatorio) y número de voucher (opcional). */
class AddTarjetaVenta extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('formas_pago', [
            'es_tarjeta' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0, 'after' => 'requiere_documento'],
        ]);
        $this->db->query("UPDATE formas_pago SET es_tarjeta = 1 WHERE codigo IN ('16','19')");
        $this->forge->addColumn('venta_pagos', [
            'tarjeta_tipo'   => ['type' => 'VARCHAR', 'constraint' => 30, 'null' => true],
            'numero_voucher' => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('venta_pagos', ['tarjeta_tipo', 'numero_voucher']);
        $this->forge->dropColumn('formas_pago', 'es_tarjeta');
    }
}
