<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Firma y envío de comprobantes al SRI: guarda el XML firmado y la fecha del último envío. */
class AddEnvioSri extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('comprobantes_electronicos', [
            'xml_firmado'  => ['type' => 'LONGTEXT', 'null' => true, 'after' => 'xml_generado'],
            'ultimo_envio' => ['type' => 'DATETIME', 'null' => true, 'after' => 'intentos'],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('comprobantes_electronicos', ['xml_firmado', 'ultimo_envio']);
    }
}
