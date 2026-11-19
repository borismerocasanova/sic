<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Opciones del RIDE (solo impresión; no viajan en el XML): datos del producto bajo la descripción y leyenda al pie. */
class AddRideOpciones extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('empresa', [
            'ride_campos_producto' => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true, 'comment' => 'marca,modelo,codigo_barras,categoria separados por coma'],
            'ride_leyenda'         => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true, 'comment' => 'Leyenda al pie del RIDE (no va en el XML)'],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('empresa', ['ride_campos_producto', 'ride_leyenda']);
    }
}
