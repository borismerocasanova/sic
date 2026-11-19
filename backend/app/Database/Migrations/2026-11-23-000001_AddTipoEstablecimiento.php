<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Tipo de establecimiento (matriz, sucursal, bodega, planta…). Informativo: no cambia la facturación. */
class AddTipoEstablecimiento extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('establecimientos', [
            'tipo' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'SUCURSAL', 'after' => 'nombre_comercial'],
        ]);
        $this->db->query("UPDATE establecimientos SET tipo = 'MATRIZ' WHERE codigo = '001'");
    }

    public function down(): void
    {
        $this->forge->dropColumn('establecimientos', 'tipo');
    }
}
