<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Crédito a clientes (cupo y plazo), cuentas por cobrar, cobros y retenciones recibidas. */
class AddCreditoCuentasPorCobrar extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('clientes', [
            'credito_activo'      => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'limite_credito'      => ['type' => 'DECIMAL', 'constraint' => '14,2', 'default' => 0],
            'plazo_credito_dias'  => ['type' => 'SMALLINT', 'unsigned' => true, 'default' => 30],
            'credito_bloqueado'   => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0, 'comment' => 'Bloqueo manual; solo un supervisor autoriza nuevas ventas a crédito'],
        ]);
        $this->forge->addColumn('empresa', [
            'credito_exigir_sistema_financiero' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1, 'comment' => 'Cobros de facturas >= monto del sistema financiero no pueden ser en efectivo'],
            'credito_dias_gracia'               => ['type' => 'SMALLINT', 'unsigned' => true, 'default' => 0, 'comment' => 'Días de vencida tolerados antes de bloquear nuevo crédito'],
        ]);
        $this->forge->addColumn('venta_pagos', [
            'credito' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0, 'after' => 'unidad_tiempo'],
        ]);

        $this->forge->addField([
            'id'            => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'venta_id'      => ['type' => 'INT', 'unsigned' => true],
            'cliente_id'    => ['type' => 'INT', 'unsigned' => true],
            'fecha'         => ['type' => 'DATE'],
            'plazo_dias'    => ['type' => 'SMALLINT', 'unsigned' => true],
            'vencimiento'   => ['type' => 'DATE'],
            'total'         => ['type' => 'DECIMAL', 'constraint' => '14,2', 'comment' => 'Valor a crédito de la factura'],
            'cobrado'       => ['type' => 'DECIMAL', 'constraint' => '14,2', 'default' => 0, 'comment' => 'Cobros + retenciones + notas de crédito aplicadas'],
            'estado'        => ['type' => 'ENUM', 'constraint' => ['PENDIENTE', 'PAGADA', 'ANULADA'], 'default' => 'PENDIENTE'],
            'autorizado_por' => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'comment' => 'Supervisor que autorizó exceder cupo o vencidas'],
            'created_at'    => ['type' => 'DATETIME', 'null' => true],
            'updated_at'    => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('venta_id');
        $this->forge->addKey(['cliente_id', 'estado']);
        $this->forge->addKey('vencimiento');
        $this->forge->addForeignKey('venta_id', 'ventas', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('cliente_id', 'clientes', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('cuentas_por_cobrar');

        $this->forge->addField([
            'id'                => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'cuenta_id'         => ['type' => 'INT', 'unsigned' => true],
            'cliente_id'        => ['type' => 'INT', 'unsigned' => true],
            'lote'              => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true, 'comment' => 'Agrupa los renglones de un mismo cobro repartido entre facturas'],
            'tipo'              => ['type' => 'ENUM', 'constraint' => ['COBRO', 'RETENCION', 'NOTA_CREDITO']],
            'fecha'             => ['type' => 'DATE'],
            'monto'             => ['type' => 'DECIMAL', 'constraint' => '14,2'],
            'forma_pago_codigo' => ['type' => 'CHAR', 'constraint' => 2, 'null' => true],
            'referencia'        => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'observaciones'     => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'ret_numero'        => ['type' => 'VARCHAR', 'constraint' => 17, 'null' => true],
            'ret_autorizacion'  => ['type' => 'VARCHAR', 'constraint' => 49, 'null' => true],
            'ret_renta'         => ['type' => 'DECIMAL', 'constraint' => '14,2', 'null' => true],
            'ret_iva'           => ['type' => 'DECIMAL', 'constraint' => '14,2', 'null' => true],
            'nota_credito_id'   => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'sesion_caja_id'    => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'usuario_id'        => ['type' => 'INT', 'unsigned' => true],
            'estado'            => ['type' => 'ENUM', 'constraint' => ['REGISTRADO', 'ANULADO'], 'default' => 'REGISTRADO'],
            'created_at'        => ['type' => 'DATETIME', 'null' => true],
            'updated_at'        => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('cuenta_id');
        $this->forge->addKey(['cliente_id', 'fecha']);
        $this->forge->addKey('lote');
        $this->forge->addForeignKey('cuenta_id', 'cuentas_por_cobrar', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('cliente_id', 'clientes', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('cobros_cliente');
    }

    public function down(): void
    {
        $this->forge->dropTable('cobros_cliente', true);
        $this->forge->dropTable('cuentas_por_cobrar', true);
        $this->forge->dropColumn('venta_pagos', 'credito');
        $this->forge->dropColumn('empresa', ['credito_exigir_sistema_financiero', 'credito_dias_gracia']);
        $this->forge->dropColumn('clientes', ['credito_activo', 'limite_credito', 'plazo_credito_dias', 'credito_bloqueado']);
    }
}
