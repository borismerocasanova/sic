<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Retenciones en la fuente (comprobante electrónico 07) sobre las facturas de proveedores, para empresas agentes de retención.
 * Los conceptos y porcentajes son un punto de partida: se mantienen en Configuración › Conceptos de retención y deben
 * contrastarse con la tabla vigente del SRI.
 */
class AddRetenciones extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'          => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'impuesto'    => ['type' => 'ENUM', 'constraint' => ['RENTA', 'IVA']],
            'codigo'      => ['type' => 'VARCHAR', 'constraint' => 10, 'comment' => 'Código de retención del SRI'],
            'nombre'      => ['type' => 'VARCHAR', 'constraint' => 300],
            'porcentaje'  => ['type' => 'DECIMAL', 'constraint' => '6,2'],
            'sugerido_para' => ['type' => 'ENUM', 'constraint' => ['BIEN', 'SERVICIO'], 'null' => true],
            'activo'      => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['impuesto', 'codigo']);
        $this->forge->createTable('retencion_conceptos');

        $c = [
            ['RENTA', '303', 'Honorarios profesionales y demás pagos por servicios relacionados con el título profesional', 10, 'SERVICIO'],
            ['RENTA', '304', 'Servicios donde prevalece el intelecto sobre la mano de obra', 8, null],
            ['RENTA', '307', 'Servicios donde prevalece la mano de obra sobre el intelecto', 2, 'SERVICIO'],
            ['RENTA', '308', 'Servicios entre sociedades', 2, null],
            ['RENTA', '309', 'Servicios de publicidad y comunicación', 1.75, null],
            ['RENTA', '310', 'Transporte privado de pasajeros o servicio público o privado de carga', 1, null],
            ['RENTA', '312', 'Transferencia de bienes muebles de naturaleza corporal', 1.75, 'BIEN'],
            ['RENTA', '320', 'Arrendamiento de bienes inmuebles', 8, null],
            ['RENTA', '322', 'Seguros y reaseguros (primas y cesiones)', 1.75, null],
            ['RENTA', '332', 'Pagos no sujetos a retención en la fuente', 0, null],
            ['IVA', '9', 'Retención del 10% del IVA', 10, null],
            ['IVA', '10', 'Retención del 20% del IVA', 20, null],
            ['IVA', '1', 'Retención del 30% del IVA (bienes)', 30, 'BIEN'],
            ['IVA', '11', 'Retención del 50% del IVA', 50, null],
            ['IVA', '2', 'Retención del 70% del IVA (servicios)', 70, 'SERVICIO'],
            ['IVA', '3', 'Retención del 100% del IVA', 100, null],
            ['IVA', '7', 'Retención en cero (0%)', 0, null],
        ];
        foreach ($c as [$imp, $cod, $nom, $pct, $sug]) {
            $this->db->table('retencion_conceptos')->insert(['impuesto' => $imp, 'codigo' => $cod, 'nombre' => $nom, 'porcentaje' => $pct, 'sugerido_para' => $sug, 'activo' => 1]);
        }

        $this->forge->addField([
            'id'               => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'transaccion_id'   => ['type' => 'INT', 'unsigned' => true],
            'documento_id'     => ['type' => 'INT', 'unsigned' => true],
            'proveedor_id'     => ['type' => 'INT', 'unsigned' => true],
            'usuario_id'       => ['type' => 'INT', 'unsigned' => true],
            'punto_emision_id' => ['type' => 'INT', 'unsigned' => true],
            'establecimiento'  => ['type' => 'CHAR', 'constraint' => 3],
            'punto_emision'    => ['type' => 'CHAR', 'constraint' => 3],
            'secuencial'       => ['type' => 'CHAR', 'constraint' => 9],
            'numero'           => ['type' => 'VARCHAR', 'constraint' => 17],
            'fecha_emision'    => ['type' => 'DATETIME'],
            'periodo_fiscal'   => ['type' => 'CHAR', 'constraint' => 7],
            'cod_sustento'     => ['type' => 'CHAR', 'constraint' => 2],
            'total_retenido'   => ['type' => 'DECIMAL', 'constraint' => '14,2'],
            'estado'           => ['type' => 'ENUM', 'constraint' => ['EMITIDA', 'ANULADA'], 'default' => 'EMITIDA'],
            'motivo_anulacion' => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'created_at'       => ['type' => 'DATETIME', 'null' => true],
            'updated_at'       => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['punto_emision_id', 'secuencial']);
        $this->forge->addKey('transaccion_id');
        $this->forge->addForeignKey('transaccion_id', 'transacciones_proveedor', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('documento_id', 'documentos_proveedor', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('proveedor_id', 'proveedores', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('punto_emision_id', 'puntos_emision', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('retenciones');

        $this->forge->addField([
            'id'             => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'retencion_id'   => ['type' => 'INT', 'unsigned' => true],
            'impuesto'       => ['type' => 'ENUM', 'constraint' => ['RENTA', 'IVA']],
            'codigo'         => ['type' => 'VARCHAR', 'constraint' => 10],
            'concepto'       => ['type' => 'VARCHAR', 'constraint' => 300],
            'base_imponible' => ['type' => 'DECIMAL', 'constraint' => '14,2'],
            'porcentaje'     => ['type' => 'DECIMAL', 'constraint' => '6,2'],
            'valor_retenido' => ['type' => 'DECIMAL', 'constraint' => '14,2'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addForeignKey('retencion_id', 'retenciones', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->createTable('retencion_detalles');

        $this->forge->addColumn('comprobantes_electronicos', [
            'retencion_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'after' => 'nota_credito_id'],
        ]);
        $this->db->query('ALTER TABLE comprobantes_electronicos ADD UNIQUE KEY uq_ce_retencion (retencion_id)');
        $this->db->query('ALTER TABLE comprobantes_electronicos ADD CONSTRAINT fk_ce_retencion FOREIGN KEY (retencion_id) REFERENCES retenciones(id) ON DELETE RESTRICT');
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE comprobantes_electronicos DROP FOREIGN KEY fk_ce_retencion');
        $this->forge->dropColumn('comprobantes_electronicos', 'retencion_id');
        $this->forge->dropTable('retencion_detalles', true);
        $this->forge->dropTable('retenciones', true);
        $this->forge->dropTable('retencion_conceptos', true);
    }
}
