<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Opción para exigir un cliente identificado (no consumidor final) al emitir ventas. Solo agrega una columna. */
class AddExigirClienteIdentificado extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('empresa', [
            'exigir_cliente' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1, 'comment' => '1 = las ventas requieren un cliente identificado (no consumidor final)'],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('empresa', 'exigir_cliente');
    }
}
