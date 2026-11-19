<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Marca de contribuyente especial en los clientes. Solo agrega una columna. */
class AddContribuyenteEspecialClientes extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('clientes', [
            'contribuyente_especial' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0, 'after' => 'telefono'],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('clientes', 'contribuyente_especial');
    }
}
