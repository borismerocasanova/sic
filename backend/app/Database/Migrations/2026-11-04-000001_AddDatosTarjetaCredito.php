<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Datos del pago con tarjeta: lote y banco emisor (junto al voucher y la marca). En tarjeta de crédito todos son obligatorios. */
class AddDatosTarjetaCredito extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('venta_pagos', [
            'tarjeta_lote'      => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true, 'after' => 'numero_voucher'],
            'banco_tarjeta_id'  => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'after' => 'tarjeta_lote', 'comment' => 'Banco emisor de la tarjeta (entidades_financieras)'],
        ]);
        $this->forge->addColumn('formas_pago', [
            'tarjeta_datos_obligatorios' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0, 'after' => 'es_tarjeta', 'comment' => '1 = voucher, lote y banco emisor son obligatorios'],
        ]);
        $this->db->query("UPDATE formas_pago SET tarjeta_datos_obligatorios = 1 WHERE codigo = '19'");
    }

    public function down(): void
    {
        $this->forge->dropColumn('formas_pago', 'tarjeta_datos_obligatorios');
        $this->forge->dropColumn('venta_pagos', ['tarjeta_lote', 'banco_tarjeta_id']);
    }
}
