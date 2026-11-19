<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Imagen opcional del producto (archivo en writable/uploads/productos). */
class AddImagenProductos extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('productos', ['imagen' => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true]]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('productos', 'imagen');
    }
}
