<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Cruce de los movimientos del extracto con las líneas del libro contable de la cuenta de banco (conciliación por movimientos). Solo agrega una tabla. */
class AddConciliacionLibro extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'            => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'movimiento_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'comment' => 'NULL = saldo inicial / partida ya conciliada antes de usar el extracto'],
            'linea_id'      => ['type' => 'INT', 'unsigned' => true],
            'monto'         => ['type' => 'DECIMAL', 'constraint' => '14,2', 'comment' => 'Efecto en el banco: positivo = ingreso, negativo = egreso'],
            'usuario_id'    => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'created_at'    => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey('linea_id');
        $this->forge->addKey('movimiento_id');
        $this->forge->createTable('extracto_libro');
    }

    public function down(): void
    {
        $this->forge->dropTable('extracto_libro', true);
    }
}
