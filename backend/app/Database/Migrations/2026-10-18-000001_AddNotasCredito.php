<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Notas de crédito electrónicas (devoluciones de productos o de valores) sobre facturas emitidas a clientes identificados. */
class AddNotasCredito extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'                 => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'venta_id'           => ['type' => 'INT', 'unsigned' => true],
            'cliente_id'         => ['type' => 'INT', 'unsigned' => true],
            'usuario_id'         => ['type' => 'INT', 'unsigned' => true],
            'punto_emision_id'   => ['type' => 'INT', 'unsigned' => true],
            'sesion_caja_id'     => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'tipo'               => ['type' => 'ENUM', 'constraint' => ['PRODUCTOS', 'VALOR'], 'default' => 'PRODUCTOS'],
            'motivo'             => ['type' => 'VARCHAR', 'constraint' => 300],
            'establecimiento'    => ['type' => 'CHAR', 'constraint' => 3],
            'punto_emision'      => ['type' => 'CHAR', 'constraint' => 3],
            'secuencial'         => ['type' => 'CHAR', 'constraint' => 9],
            'numero'             => ['type' => 'VARCHAR', 'constraint' => 17],
            'fecha_emision'      => ['type' => 'DATETIME'],
            'total_sin_impuestos' => ['type' => 'DECIMAL', 'constraint' => '14,2'],
            'total_iva'          => ['type' => 'DECIMAL', 'constraint' => '14,2', 'default' => 0],
            'importe_total'      => ['type' => 'DECIMAL', 'constraint' => '14,2'],
            'reingresa_stock'    => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'efectivo_devuelto'  => ['type' => 'DECIMAL', 'constraint' => '14,2', 'default' => 0, 'comment' => 'Efectivo entregado al cliente desde la caja'],
            'estado'             => ['type' => 'ENUM', 'constraint' => ['EMITIDA'], 'default' => 'EMITIDA'],
            'created_at'         => ['type' => 'DATETIME', 'null' => true],
            'updated_at'         => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['punto_emision_id', 'secuencial']);
        $this->forge->addKey('venta_id');
        $this->forge->addKey('fecha_emision');
        $this->forge->addForeignKey('venta_id', 'ventas', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('cliente_id', 'clientes', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('usuario_id', 'usuarios', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('punto_emision_id', 'puntos_emision', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('notas_credito');

        $this->forge->addField([
            'id'                => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'nota_credito_id'   => ['type' => 'INT', 'unsigned' => true],
            'venta_detalle_id'  => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'producto_id'       => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'codigo'            => ['type' => 'VARCHAR', 'constraint' => 25],
            'descripcion'       => ['type' => 'VARCHAR', 'constraint' => 300],
            'cantidad'          => ['type' => 'DECIMAL', 'constraint' => '14,4'],
            'precio_unitario'   => ['type' => 'DECIMAL', 'constraint' => '14,6'],
            'descuento'         => ['type' => 'DECIMAL', 'constraint' => '14,2', 'default' => 0],
            'base_imponible'    => ['type' => 'DECIMAL', 'constraint' => '14,2'],
            'codigo_impuesto'   => ['type' => 'CHAR', 'constraint' => 1],
            'codigo_porcentaje' => ['type' => 'VARCHAR', 'constraint' => 4],
            'tarifa'            => ['type' => 'DECIMAL', 'constraint' => '5,2'],
            'valor_iva'         => ['type' => 'DECIMAL', 'constraint' => '14,2'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('venta_detalle_id');
        $this->forge->addForeignKey('nota_credito_id', 'notas_credito', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->createTable('nota_credito_detalles');

        // El comprobante electrónico pasa a poder pertenecer a una factura o a una nota de crédito
        $this->db->query('ALTER TABLE comprobantes_electronicos MODIFY venta_id INT UNSIGNED NULL');
        $this->forge->addColumn('comprobantes_electronicos', [
            'tipo_comprobante' => ['type' => 'CHAR', 'constraint' => 2, 'default' => '01', 'after' => 'venta_id'],
            'nota_credito_id'  => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'after' => 'tipo_comprobante'],
        ]);
        $this->db->query('ALTER TABLE comprobantes_electronicos ADD UNIQUE KEY uq_ce_nota (nota_credito_id)');
        $this->db->query('ALTER TABLE comprobantes_electronicos ADD CONSTRAINT fk_ce_nota FOREIGN KEY (nota_credito_id) REFERENCES notas_credito(id) ON DELETE RESTRICT');
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE comprobantes_electronicos DROP FOREIGN KEY fk_ce_nota');
        $this->forge->dropColumn('comprobantes_electronicos', ['tipo_comprobante', 'nota_credito_id']);
        $this->forge->dropTable('nota_credito_detalles', true);
        $this->forge->dropTable('notas_credito', true);
    }
}
