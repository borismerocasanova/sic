<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Planes acumulativos: el cliente acuerda llevarse uno o varios productos y los va pagando con abonos.
 * Al completarse (paga todo y retira lo acordado, o usa lo acumulado para otros productos) se emite una factura
 * derivada del plan, cuyos pagos son los abonos. `plan_movimientos` guarda abonos y devoluciones (entran al arqueo de caja).
 */
class CreatePlanesAcumulativos extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'                => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'numero'            => ['type' => 'VARCHAR', 'constraint' => 12, 'null' => true],
            'cliente_id'        => ['type' => 'INT', 'unsigned' => true],
            'usuario_id'        => ['type' => 'INT', 'unsigned' => true],
            'fecha'             => ['type' => 'DATETIME'],
            'estado'            => ['type' => 'ENUM', 'constraint' => ['ACTIVO', 'COMPLETADO', 'CANCELADO'], 'default' => 'ACTIVO'],
            'precio_congelado'  => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1, 'comment' => 'Al facturar se respeta el precio acordado de los productos del plan'],
            'total_referencial' => ['type' => 'DECIMAL', 'constraint' => '14,2', 'default' => 0, 'comment' => 'Valor con IVA de los productos al momento del acuerdo'],
            'observaciones'     => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'venta_id'          => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'tipo_liquidacion'  => ['type' => 'ENUM', 'constraint' => ['PRODUCTOS_PLAN', 'OTROS_PRODUCTOS'], 'null' => true],
            'acumulado_aplicado' => ['type' => 'DECIMAL', 'constraint' => '14,2', 'null' => true],
            'completado_at'     => ['type' => 'DATETIME', 'null' => true],
            'motivo_cancelacion' => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'created_at'        => ['type' => 'DATETIME', 'null' => true],
            'updated_at'        => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('cliente_id');
        $this->forge->addKey('estado');
        $this->forge->addUniqueKey('numero');
        $this->forge->addForeignKey('cliente_id', 'clientes', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('usuario_id', 'usuarios', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('planes_acumulativos');

        $this->forge->addField([
            'id'              => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'plan_id'         => ['type' => 'INT', 'unsigned' => true],
            'producto_id'     => ['type' => 'INT', 'unsigned' => true],
            'descripcion'     => ['type' => 'VARCHAR', 'constraint' => 300],
            'cantidad'        => ['type' => 'DECIMAL', 'constraint' => '14,4'],
            'precio_unitario' => ['type' => 'DECIMAL', 'constraint' => '14,6', 'comment' => 'Precio de lista sin IVA acordado'],
            'tarifa'          => ['type' => 'DECIMAL', 'constraint' => '5,2'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('plan_id');
        $this->forge->addForeignKey('plan_id', 'planes_acumulativos', 'id', 'CASCADE', 'CASCADE');
        $this->forge->addForeignKey('producto_id', 'productos', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('plan_detalles');

        $this->forge->addField([
            'id'                => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'plan_id'           => ['type' => 'INT', 'unsigned' => true],
            'tipo'              => ['type' => 'ENUM', 'constraint' => ['ABONO', 'DEVOLUCION'], 'default' => 'ABONO'],
            'estado'            => ['type' => 'ENUM', 'constraint' => ['REGISTRADO', 'ANULADO'], 'default' => 'REGISTRADO'],
            'fecha'             => ['type' => 'DATETIME'],
            'monto'             => ['type' => 'DECIMAL', 'constraint' => '14,2'],
            'forma_pago_codigo' => ['type' => 'CHAR', 'constraint' => 2],
            'tipo_documento'    => ['type' => 'ENUM', 'constraint' => ['TRANSFERENCIA', 'DEPOSITO', 'CHEQUE'], 'null' => true],
            'numero_documento'  => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true],
            'fecha_documento'   => ['type' => 'DATE', 'null' => true],
            'anio'              => ['type' => 'SMALLINT', 'unsigned' => true, 'null' => true],
            'doc_banco_ref'     => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'entidad_origen_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'cuenta_empresa_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'comprobante'       => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'tarjeta_tipo'      => ['type' => 'VARCHAR', 'constraint' => 30, 'null' => true],
            'numero_voucher'    => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true],
            'tarjeta_lote'      => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
            'banco_tarjeta_id'  => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'sesion_caja_id'    => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'usuario_id'        => ['type' => 'INT', 'unsigned' => true],
            'observaciones'     => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'created_at'        => ['type' => 'DATETIME', 'null' => true],
            'updated_at'        => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('plan_id');
        $this->forge->addKey('sesion_caja_id');
        $this->forge->addKey(['anio', 'numero_documento', 'doc_banco_ref']);
        $this->forge->addForeignKey('plan_id', 'planes_acumulativos', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('plan_movimientos');

        $this->forge->addColumn('ventas', ['plan_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'comment' => 'Plan acumulativo del que deriva la factura']]);
        $this->forge->addColumn('venta_pagos', ['plan_abono_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'comment' => 'El pago proviene de abonos de un plan acumulativo (ya contados en su caja)']]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('venta_pagos', 'plan_abono_id');
        $this->forge->dropColumn('ventas', 'plan_id');
        $this->forge->dropTable('plan_movimientos', true);
        $this->forge->dropTable('plan_detalles', true);
        $this->forge->dropTable('planes_acumulativos', true);
    }
}
