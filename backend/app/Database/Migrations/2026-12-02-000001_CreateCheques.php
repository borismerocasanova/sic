<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Cheques girados. Un cheque nace de un comprobante de egreso (`comprobante_id`) o de un pago directo a proveedor
 * (`pagos_proveedor.cheque_id`, que puede repartirse entre varias cuentas por pagar). El formato de impresión es por cuenta bancaria.
 */
class CreateCheques extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'                 => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'cuenta_bancaria_id' => ['type' => 'INT', 'unsigned' => true],
            'numero'             => ['type' => 'VARCHAR', 'constraint' => 20],
            'fecha'              => ['type' => 'DATE'],
            'beneficiario'       => ['type' => 'VARCHAR', 'constraint' => 200],
            'monto'              => ['type' => 'DECIMAL', 'constraint' => '14,2'],
            'concepto'           => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'estado'             => ['type' => 'ENUM', 'constraint' => ['EMITIDO', 'ANULADO'], 'default' => 'EMITIDO'],
            'comprobante_id'     => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'establecimiento_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'impresiones'        => ['type' => 'SMALLINT', 'unsigned' => true, 'default' => 0],
            'impreso_at'         => ['type' => 'DATETIME', 'null' => true],
            'usuario_id'         => ['type' => 'INT', 'unsigned' => true],
            'created_at'         => ['type' => 'DATETIME', 'null' => true],
            'updated_at'         => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['cuenta_bancaria_id', 'numero']); // un cheque físico no se reutiliza, ni anulado
        $this->forge->addKey('comprobante_id');
        $this->forge->addForeignKey('usuario_id', 'usuarios', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('cheques');

        $this->forge->addColumn('pagos_proveedor', ['cheque_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'after' => 'comprobante_id']]);
        $this->forge->addColumn('cuentas_bancarias', ['cheque_formato' => ['type' => 'TEXT', 'null' => true]]);

        // Egresos con cheque ya registrados: si la referencia es un número, quedan disponibles para imprimir
        $this->db->query("INSERT IGNORE INTO cheques (cuenta_bancaria_id, numero, fecha, beneficiario, monto, concepto, estado, comprobante_id, usuario_id, created_at, updated_at)
            SELECT cuenta_bancaria_id, TRIM(referencia), fecha, COALESCE(beneficiario, ''), total, concepto, 'EMITIDO', id, usuario_id, created_at, updated_at
              FROM comprobantes_banco
             WHERE tipo = 'EGRESO' AND forma_pago_codigo = 'CH' AND estado <> 'ANULADO' AND cuenta_bancaria_id IS NOT NULL AND TRIM(referencia) REGEXP '^[0-9]{1,20}$'");
    }

    public function down(): void
    {
        $this->forge->dropColumn('cuentas_bancarias', 'cheque_formato');
        $this->forge->dropColumn('pagos_proveedor', 'cheque_id');
        $this->forge->dropTable('cheques', true);
    }
}
