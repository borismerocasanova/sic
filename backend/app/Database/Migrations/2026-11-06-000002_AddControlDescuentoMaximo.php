<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Control del descuento máximo (precio mínimo) parametrizable: si se desactiva, el precio queda a decisión del vendedor/cajero. */
class AddControlDescuentoMaximo extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('empresa', [
            'controlar_descuento_maximo' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1, 'comment' => '1 = el precio no puede bajar del mínimo del producto; 0 = sin tope'],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('empresa', 'controlar_descuento_maximo');
    }
}
