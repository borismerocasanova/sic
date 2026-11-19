<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Tipos de vale de caja: gastos varios, taxis y gastos autorizados por gerencia (con quién autorizó). */
class AddTiposVale extends Migration
{
    public function up(): void
    {
        $this->db->query("ALTER TABLE vales_caja MODIFY tipo ENUM('DEPOSITO','GASTO_VARIOS','TAXI','AUTORIZACION_GERENCIA','RETIRO','INGRESO') NOT NULL DEFAULT 'DEPOSITO' COMMENT 'Todos sacan efectivo de la caja salvo INGRESO'");
        $this->forge->addColumn('vales_caja', [
            'autorizado_por' => ['type' => 'VARCHAR', 'constraint' => 150, 'null' => true, 'after' => 'referencia', 'comment' => 'Quien autorizó (gastos por autorización de gerencia)'],
        ]);
    }

    public function down(): void
    {
        $this->db->query("UPDATE vales_caja SET tipo = 'RETIRO' WHERE tipo IN ('GASTO_VARIOS','TAXI','AUTORIZACION_GERENCIA')");
        $this->forge->dropColumn('vales_caja', 'autorizado_por');
        $this->db->query("ALTER TABLE vales_caja MODIFY tipo ENUM('DEPOSITO','RETIRO','INGRESO') NOT NULL DEFAULT 'DEPOSITO'");
    }
}
