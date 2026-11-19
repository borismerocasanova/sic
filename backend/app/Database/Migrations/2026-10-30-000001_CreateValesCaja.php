<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Vales de caja: salidas de efectivo (depósitos al banco, retiros) e ingresos extraordinarios; afectan el cuadre y el arqueo. */
class CreateValesCaja extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'               => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'numero'           => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
            'sesion_caja_id'   => ['type' => 'INT', 'unsigned' => true],
            'usuario_id'       => ['type' => 'INT', 'unsigned' => true],
            'tipo'             => ['type' => 'ENUM', 'constraint' => ['DEPOSITO', 'RETIRO', 'INGRESO'], 'default' => 'DEPOSITO', 'comment' => 'DEPOSITO y RETIRO sacan efectivo de la caja; INGRESO lo aumenta'],
            'monto'            => ['type' => 'DECIMAL', 'constraint' => '14,2'],
            'concepto'         => ['type' => 'VARCHAR', 'constraint' => 300],
            'banco'            => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'referencia'       => ['type' => 'VARCHAR', 'constraint' => 60, 'null' => true, 'comment' => 'N° de papeleta / comprobante de depósito'],
            'estado'           => ['type' => 'ENUM', 'constraint' => ['REGISTRADO', 'ANULADO'], 'default' => 'REGISTRADO'],
            'motivo_anulacion' => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'created_at'       => ['type' => 'DATETIME', 'null' => true],
            'updated_at'       => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('sesion_caja_id');
        $this->forge->createTable('vales_caja');
    }

    public function down(): void
    {
        $this->forge->dropTable('vales_caja', true);
    }
}
