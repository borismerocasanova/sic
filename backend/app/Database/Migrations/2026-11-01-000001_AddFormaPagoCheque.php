<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Forma de pago "Cheque" (se declara al SRI como código 20, otros con utilización del sistema financiero) y fuera el concepto "Taxis" de los vales de caja. */
class AddFormaPagoCheque extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('formas_pago', [
            'codigo_sri' => ['type' => 'CHAR', 'constraint' => 2, 'null' => true, 'after' => 'codigo', 'comment' => 'Código que se declara en el XML si difiere del interno'],
        ]);
        $this->db->table('formas_pago')->ignore(true)->insert([
            'codigo' => 'CH', 'codigo_sri' => '20', 'nombre' => 'Cheque', 'es_efectivo' => 0, 'sistema_financiero' => 1, 'requiere_documento' => 1, 'activo' => 1,
        ]);
        $this->db->query("ALTER TABLE venta_pagos MODIFY tipo_documento ENUM('TRANSFERENCIA','DEPOSITO','CHEQUE') NULL");

        $this->db->query("UPDATE vales_caja SET tipo = 'GASTO_VARIOS' WHERE tipo = 'TAXI'");
        $this->db->query("ALTER TABLE vales_caja MODIFY tipo ENUM('DEPOSITO','GASTO_VARIOS','AUTORIZACION_GERENCIA','RETIRO','INGRESO') NOT NULL DEFAULT 'DEPOSITO' COMMENT 'Todos sacan efectivo de la caja salvo INGRESO'");
    }

    public function down(): void
    {
        $this->db->query("ALTER TABLE vales_caja MODIFY tipo ENUM('DEPOSITO','GASTO_VARIOS','TAXI','AUTORIZACION_GERENCIA','RETIRO','INGRESO') NOT NULL DEFAULT 'DEPOSITO'");
        $this->db->query("UPDATE venta_pagos SET tipo_documento = 'TRANSFERENCIA' WHERE tipo_documento = 'CHEQUE'");
        $this->db->query("ALTER TABLE venta_pagos MODIFY tipo_documento ENUM('TRANSFERENCIA','DEPOSITO') NULL");
        $this->db->table('formas_pago')->where('codigo', 'CH')->delete();
        $this->forge->dropColumn('formas_pago', 'codigo_sri');
    }
}
