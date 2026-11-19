<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Cuentas por cobrar migradas del sistema anterior: la factura puede no existir en SIC (venta_id nulo), con su saldo vigente
 * y, opcionalmente, el XML del comprobante para consultar sus datos.
 */
class AddCuentasMigradas extends Migration
{
    public function up(): void
    {
        $this->db->query('ALTER TABLE cuentas_por_cobrar MODIFY venta_id INT UNSIGNED NULL');
        $this->forge->addColumn('cuentas_por_cobrar', [
            'origen'             => ['type' => 'ENUM', 'constraint' => ['SISTEMA', 'MIGRADA'], 'default' => 'SISTEMA'],
            'referencia_externa' => ['type' => 'VARCHAR', 'constraint' => 80, 'null' => true, 'comment' => 'Identificador en el sistema de origen (evita duplicar al repetir la carga)'],
            'numero_documento'   => ['type' => 'VARCHAR', 'constraint' => 17, 'null' => true],
            'clave_acceso'       => ['type' => 'VARCHAR', 'constraint' => 49, 'null' => true],
            'fecha_emision'      => ['type' => 'DATE', 'null' => true],
            'total_original'     => ['type' => 'DECIMAL', 'constraint' => '14,2', 'null' => true, 'comment' => 'Importe total de la factura de origen'],
            'cobrado_inicial'    => ['type' => 'DECIMAL', 'constraint' => '14,2', 'default' => 0, 'comment' => 'Lo cobrado antes de la migración (los cobros nuevos se suman)'],
            'establecimiento_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'xml_comprobante'    => ['type' => 'LONGTEXT', 'null' => true],
        ]);
        $this->db->query('ALTER TABLE cuentas_por_cobrar ADD UNIQUE KEY uq_cpc_referencia (cliente_id, referencia_externa)');
        $this->db->query('ALTER TABLE cuentas_por_cobrar ADD KEY idx_cpc_estab (establecimiento_id)');
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE cuentas_por_cobrar DROP INDEX uq_cpc_referencia, DROP INDEX idx_cpc_estab');
        $this->forge->dropColumn('cuentas_por_cobrar', ['origen', 'referencia_externa', 'numero_documento', 'clave_acceso', 'fecha_emision', 'total_original', 'cobrado_inicial', 'establecimiento_id', 'xml_comprobante']);
    }
}
