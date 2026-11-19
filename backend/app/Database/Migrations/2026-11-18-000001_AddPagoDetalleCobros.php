<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Los cobros de cuentas por cobrar guardan los mismos datos de pago que el punto de venta (documento bancario y tarjeta). Solo agrega columnas. */
class AddPagoDetalleCobros extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('cobros_cliente', [
            'tipo_documento'    => ['type' => 'ENUM', 'constraint' => ['TRANSFERENCIA', 'DEPOSITO', 'CHEQUE'], 'null' => true, 'after' => 'forma_pago_codigo'],
            'numero_documento'  => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true, 'after' => 'tipo_documento'],
            'fecha_documento'   => ['type' => 'DATE', 'null' => true, 'after' => 'numero_documento'],
            'anio'              => ['type' => 'SMALLINT', 'unsigned' => true, 'null' => true, 'after' => 'fecha_documento'],
            'doc_banco_ref'     => ['type' => 'INT', 'unsigned' => true, 'default' => 0, 'after' => 'anio'],
            'entidad_origen_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'after' => 'doc_banco_ref'],
            'cuenta_empresa_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'after' => 'entidad_origen_id'],
            'tarjeta_tipo'      => ['type' => 'VARCHAR', 'constraint' => 30, 'null' => true, 'after' => 'cuenta_empresa_id'],
            'numero_voucher'    => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true, 'after' => 'tarjeta_tipo'],
            'tarjeta_lote'      => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true, 'after' => 'numero_voucher'],
            'banco_tarjeta_id'  => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'after' => 'tarjeta_lote'],
        ]);
        $this->db->query('ALTER TABLE cobros_cliente ADD INDEX idx_cobros_documento (anio, numero_documento, doc_banco_ref)');
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE cobros_cliente DROP INDEX idx_cobros_documento');
        $this->forge->dropColumn('cobros_cliente', ['tipo_documento', 'numero_documento', 'fecha_documento', 'anio', 'doc_banco_ref', 'entidad_origen_id', 'cuenta_empresa_id', 'tarjeta_tipo', 'numero_voucher', 'tarjeta_lote', 'banco_tarjeta_id']);
    }
}
