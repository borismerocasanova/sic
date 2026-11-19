<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Transferencias de productos entre establecimientos con bodega en tránsito.
 *
 * El stock en tránsito es el «establecimiento 0»: no existe como establecimiento, pero lleva siempre el destino de la transferencia.
 * Vive en `stock_transito` (por transferencia y producto) y en el kardex (`movimientos_inventario.establecimiento_id = 0`).
 */
class CreateTransferencias extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'                => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'numero'            => ['type' => 'VARCHAR', 'constraint' => 15],
            'origen_id'         => ['type' => 'INT', 'unsigned' => true],
            'destino_id'        => ['type' => 'INT', 'unsigned' => true],
            'estado'            => ['type' => 'ENUM', 'constraint' => ['BORRADOR', 'ENVIADA', 'RECIBIDA', 'ANULADA'], 'default' => 'BORRADOR'],
            'observaciones'     => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'usuario_id'        => ['type' => 'INT', 'unsigned' => true],
            'guia_remision_id'  => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'enviada_por'       => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'fecha_envio'       => ['type' => 'DATETIME', 'null' => true],
            'recibida_por'      => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'fecha_recepcion'   => ['type' => 'DATETIME', 'null' => true],
            'obs_recepcion'     => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'revision'          => ['type' => 'ENUM', 'constraint' => ['NINGUNA', 'PENDIENTE', 'ATENDIDA'], 'default' => 'NINGUNA'],
            'revision_nota'     => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'revision_por'      => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'revision_fecha'    => ['type' => 'DATETIME', 'null' => true],
            'motivo_anulacion'  => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'created_at'        => ['type' => 'DATETIME', 'null' => true],
            'updated_at'        => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('numero');
        $this->forge->addKey(['estado', 'destino_id']);
        $this->forge->addKey('origen_id');
        $this->forge->addKey('revision');
        $this->forge->addForeignKey('origen_id', 'establecimientos', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('destino_id', 'establecimientos', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('transferencias');

        $this->forge->addField([
            'id'                => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'transferencia_id'  => ['type' => 'INT', 'unsigned' => true],
            'producto_id'       => ['type' => 'INT', 'unsigned' => true],
            'cantidad'          => ['type' => 'DECIMAL', 'constraint' => '14,4', 'comment' => 'Cantidad enviada'],
            'cantidad_recibida' => ['type' => 'DECIMAL', 'constraint' => '14,4', 'null' => true, 'comment' => 'Cantidad contada al recibir (el stock del destino sube por la enviada)'],
            'costo_unitario'    => ['type' => 'DECIMAL', 'constraint' => '14,4', 'default' => 0, 'comment' => 'Costo del producto al enviar'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['transferencia_id', 'producto_id']);
        $this->forge->addForeignKey('transferencia_id', 'transferencias', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->addForeignKey('producto_id', 'productos', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('transferencia_detalles');

        // Bodega en tránsito («establecimiento 0»): siempre con el destino de la transferencia
        $this->forge->addField([
            'transferencia_id' => ['type' => 'INT', 'unsigned' => true],
            'producto_id'      => ['type' => 'INT', 'unsigned' => true],
            'destino_id'       => ['type' => 'INT', 'unsigned' => true],
            'cantidad'         => ['type' => 'DECIMAL', 'constraint' => '14,4'],
        ]);
        $this->forge->addPrimaryKey(['transferencia_id', 'producto_id']);
        $this->forge->addKey(['producto_id', 'destino_id']);
        $this->forge->addForeignKey('transferencia_id', 'transferencias', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->addForeignKey('producto_id', 'productos', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('stock_transito');

        $this->db->query("ALTER TABLE guias_remision ADD COLUMN transferencia_id INT UNSIGNED NULL AFTER venta_id");
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE guias_remision DROP COLUMN transferencia_id');
        foreach (['stock_transito', 'transferencia_detalles', 'transferencias'] as $t) {
            $this->forge->dropTable($t, true);
        }
    }
}
