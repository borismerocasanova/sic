<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Arqueo de caja: detalle del conteo (denominaciones de efectivo y valores por forma de pago) guardado al cerrar. */
class AddArqueoCaja extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('sesiones_caja', [
            'arqueo' => ['type' => 'TEXT', 'null' => true, 'comment' => 'JSON: denominaciones contadas y diferencias por forma de pago'],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('sesiones_caja', 'arqueo');
    }
}
