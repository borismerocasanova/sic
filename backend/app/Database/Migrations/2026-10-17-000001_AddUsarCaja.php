<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Apertura y cierre de caja opcionales (configurable en Empresa). Por defecto se mantienen. */
class AddUsarCaja extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('empresa', [
            'usar_caja' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1, 'comment' => '1 = el cajero abre y cierra caja; 0 = vende directo en su punto de emisión'],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('empresa', 'usar_caja');
    }
}
