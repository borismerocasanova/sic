<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Anulación y edición de facturas por el administrador.
 *  - Anulación: motivo, quién y cuándo; si la factura ya estaba autorizada por el SRI, queda pendiente
 *    de confirmar que se anuló en el portal del SRI (quién y cuándo la confirmó).
 *  - Edición (solo facturas no autorizadas): contador y última edición, más una bitácora con el estado anterior.
 */
class AddAnulacionEdicionVentas extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('ventas', [
            'motivo_anulacion'            => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'anulada_por'                 => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'anulada_at'                  => ['type' => 'DATETIME', 'null' => true],
            'anulacion_sri_confirmada_por' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'anulacion_sri_confirmada_at' => ['type' => 'DATETIME', 'null' => true],
            'editada_por'                 => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'editada_at'                  => ['type' => 'DATETIME', 'null' => true],
            'ediciones'                   => ['type' => 'SMALLINT', 'unsigned' => true, 'default' => 0],
        ]);

        $this->forge->addField([
            'id'         => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'venta_id'   => ['type' => 'INT', 'unsigned' => true],
            'usuario_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'motivo'     => ['type' => 'VARCHAR', 'constraint' => 300],
            'antes'      => ['type' => 'LONGTEXT', 'null' => true, 'comment' => 'JSON: cabecera, detalles, pagos y clave de acceso previos'],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('venta_id');
        $this->forge->addForeignKey('venta_id', 'ventas', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('venta_ediciones');
    }

    public function down(): void
    {
        $this->forge->dropTable('venta_ediciones', true);
        $this->forge->dropColumn('ventas', ['motivo_anulacion', 'anulada_por', 'anulada_at', 'anulacion_sri_confirmada_por', 'anulacion_sri_confirmada_at', 'editada_por', 'editada_at', 'ediciones']);
    }
}
