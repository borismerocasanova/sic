<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Comprobantes de tesorería: egresos (pago de cuentas por pagar y otros conceptos), ingresos (depósitos a la cuenta) y notas de crédito /
 * débito bancarias. Cada comprobante genera un asiento contable y su movimiento aparece en la conciliación bancaria.
 * Los pagos a proveedores hechos con un egreso quedan enlazados (`pagos_proveedor.comprobante_id`) y se contabilizan en el asiento del egreso.
 */
class CreateComprobantesBanco extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'                => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'tipo'              => ['type' => 'ENUM', 'constraint' => ['EGRESO', 'INGRESO', 'NOTA_CREDITO', 'NOTA_DEBITO']],
            'secuencia'         => ['type' => 'INT', 'unsigned' => true],
            'numero'            => ['type' => 'VARCHAR', 'constraint' => 15],
            'fecha'             => ['type' => 'DATE'],
            'cuenta_bancaria_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'comment' => 'NULL = efectivo de caja (egresos)'],
            'forma_pago_codigo' => ['type' => 'CHAR', 'constraint' => 2, 'null' => true],
            'referencia'        => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true, 'comment' => 'N° de cheque, transferencia, papeleta de depósito o nota'],
            'proveedor_id'      => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'beneficiario'      => ['type' => 'VARCHAR', 'constraint' => 200, 'null' => true, 'comment' => 'Pagado a (egreso) o recibido de (ingreso)'],
            'concepto'          => ['type' => 'VARCHAR', 'constraint' => 300],
            'total'             => ['type' => 'DECIMAL', 'constraint' => '14,2'],
            'estado'            => ['type' => 'ENUM', 'constraint' => ['REGISTRADO', 'ANULADO'], 'default' => 'REGISTRADO'],
            'motivo_anulacion'  => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'anulado_por'       => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'anulado_at'        => ['type' => 'DATETIME', 'null' => true],
            'usuario_id'        => ['type' => 'INT', 'unsigned' => true],
            'created_at'        => ['type' => 'DATETIME', 'null' => true],
            'updated_at'        => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['tipo', 'secuencia']);
        $this->forge->addKey(['tipo', 'fecha']);
        $this->forge->addKey('cuenta_bancaria_id');
        $this->forge->addKey('proveedor_id');
        $this->forge->addForeignKey('usuario_id', 'usuarios', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('comprobantes_banco');

        $this->forge->addField([
            'id'                 => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'comprobante_id'     => ['type' => 'INT', 'unsigned' => true],
            'transaccion_id'     => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'comment' => 'Cuenta por pagar que cancela (solo egresos)'],
            'cuenta_contable_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'comment' => 'Contrapartida contable (conceptos, ingresos y notas)'],
            'detalle'            => ['type' => 'VARCHAR', 'constraint' => 200, 'null' => true],
            'monto'              => ['type' => 'DECIMAL', 'constraint' => '14,2'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('comprobante_id');
        $this->forge->addKey('transaccion_id');
        $this->forge->addForeignKey('comprobante_id', 'comprobantes_banco', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->createTable('comprobante_banco_lineas');

        $this->forge->addColumn('pagos_proveedor', ['comprobante_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'after' => 'transaccion_id']]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('pagos_proveedor', 'comprobante_id');
        $this->forge->dropTable('comprobante_banco_lineas', true);
        $this->forge->dropTable('comprobantes_banco', true);
    }
}
