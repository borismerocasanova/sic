<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Catálogo editable de tipos de tarjeta (débito/crédito) que se eligen al cobrar. */
class CreateTiposTarjeta extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'     => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'nombre' => ['type' => 'VARCHAR', 'constraint' => 30],
            'activo' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('nombre');
        $this->forge->createTable('tipos_tarjeta');
        $this->db->table('tipos_tarjeta')->insertBatch(array_map(fn ($n) => ['nombre' => $n, 'activo' => 1], ['VISA', 'MASTERCARD', 'DINERS CLUB', 'DISCOVER', 'AMERICAN EXPRESS', 'OTRA']));
    }

    public function down(): void
    {
        $this->forge->dropTable('tipos_tarjeta', true);
    }
}
