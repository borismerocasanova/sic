<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Envío de comprobantes al SRI parametrizable: automático (al emitir y por cron) o manual (desde Comprobantes electrónicos). */
class AddSriEnvioAutomatico extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('empresa', ['sri_envio_automatico' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1]]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('empresa', 'sri_envio_automatico');
    }
}
