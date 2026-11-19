<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Guías de remisión electrónicas (comprobante 06): traslado de mercadería con transportista, destinatario y detalle sin valores. */
class AddGuiasRemision extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'                  => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'tipo_identificacion' => ['type' => 'CHAR', 'constraint' => 2],
            'identificacion'      => ['type' => 'VARCHAR', 'constraint' => 20],
            'razon_social'        => ['type' => 'VARCHAR', 'constraint' => 300],
            'placa'               => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
            'telefono'            => ['type' => 'VARCHAR', 'constraint' => 30, 'null' => true],
            'activo'              => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'created_at'          => ['type' => 'DATETIME', 'null' => true],
            'updated_at'          => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('identificacion');
        $this->forge->createTable('transportistas');

        $this->forge->addField([
            'id'                   => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'venta_id'             => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'comment' => 'Factura que sustenta el traslado'],
            'usuario_id'           => ['type' => 'INT', 'unsigned' => true],
            'punto_emision_id'     => ['type' => 'INT', 'unsigned' => true],
            'establecimiento'      => ['type' => 'CHAR', 'constraint' => 3],
            'punto_emision'        => ['type' => 'CHAR', 'constraint' => 3],
            'secuencial'           => ['type' => 'CHAR', 'constraint' => 9],
            'numero'               => ['type' => 'VARCHAR', 'constraint' => 17],
            'fecha_emision'        => ['type' => 'DATETIME'],
            'dir_partida'          => ['type' => 'VARCHAR', 'constraint' => 300],
            'transportista_id'     => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'transp_tipo_identificacion' => ['type' => 'CHAR', 'constraint' => 2],
            'transp_identificacion' => ['type' => 'VARCHAR', 'constraint' => 20],
            'transp_razon_social'  => ['type' => 'VARCHAR', 'constraint' => 300],
            'placa'                => ['type' => 'VARCHAR', 'constraint' => 20],
            'fecha_ini_transporte' => ['type' => 'DATE'],
            'fecha_fin_transporte' => ['type' => 'DATE'],
            'motivo_traslado'      => ['type' => 'VARCHAR', 'constraint' => 300],
            'ruta'                 => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'dest_identificacion'  => ['type' => 'VARCHAR', 'constraint' => 20],
            'dest_razon_social'    => ['type' => 'VARCHAR', 'constraint' => 300],
            'dest_direccion'       => ['type' => 'VARCHAR', 'constraint' => 300],
            'cod_estab_destino'    => ['type' => 'CHAR', 'constraint' => 3, 'null' => true],
            'doc_sustento_numero'  => ['type' => 'VARCHAR', 'constraint' => 17, 'null' => true],
            'doc_sustento_fecha'   => ['type' => 'DATE', 'null' => true],
            'doc_sustento_autorizacion' => ['type' => 'VARCHAR', 'constraint' => 49, 'null' => true],
            'estado'               => ['type' => 'ENUM', 'constraint' => ['EMITIDA', 'ANULADA'], 'default' => 'EMITIDA'],
            'motivo_anulacion'     => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'created_at'           => ['type' => 'DATETIME', 'null' => true],
            'updated_at'           => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['punto_emision_id', 'secuencial']);
        $this->forge->addKey('venta_id');
        $this->forge->addKey('fecha_emision');
        $this->forge->addForeignKey('venta_id', 'ventas', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('usuario_id', 'usuarios', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('punto_emision_id', 'puntos_emision', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('guias_remision');

        $this->forge->addField([
            'id'          => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'guia_id'     => ['type' => 'INT', 'unsigned' => true],
            'producto_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'codigo'      => ['type' => 'VARCHAR', 'constraint' => 25],
            'descripcion' => ['type' => 'VARCHAR', 'constraint' => 300],
            'cantidad'    => ['type' => 'DECIMAL', 'constraint' => '14,4'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addForeignKey('guia_id', 'guias_remision', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->createTable('guia_remision_detalles');

        $this->forge->addColumn('comprobantes_electronicos', [
            'guia_remision_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'after' => 'retencion_id'],
        ]);
        $this->db->query('ALTER TABLE comprobantes_electronicos ADD UNIQUE KEY uq_ce_guia (guia_remision_id)');
        $this->db->query('ALTER TABLE comprobantes_electronicos ADD CONSTRAINT fk_ce_guia FOREIGN KEY (guia_remision_id) REFERENCES guias_remision(id) ON DELETE RESTRICT');
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE comprobantes_electronicos DROP FOREIGN KEY fk_ce_guia');
        $this->forge->dropColumn('comprobantes_electronicos', 'guia_remision_id');
        $this->forge->dropTable('guia_remision_detalles', true);
        $this->forge->dropTable('guias_remision', true);
        $this->forge->dropTable('transportistas', true);
    }
}
