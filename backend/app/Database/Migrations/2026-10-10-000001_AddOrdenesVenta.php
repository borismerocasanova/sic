<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Órdenes de venta: cierran una proforma (ya no se puede modificar) y son lo que se factura en el POS.
 * Solo agrega estructura; no modifica datos existentes.
 */
class AddOrdenesVenta extends Migration
{
    public function up(): void
    {
        $this->db->query("ALTER TABLE proformas MODIFY estado ENUM('ABIERTA','CON_ORDEN','CONVERTIDA','ANULADA') NOT NULL DEFAULT 'ABIERTA'");

        $this->forge->addField([
            'id'            => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'numero'        => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
            'proforma_id'   => ['type' => 'INT', 'unsigned' => true],
            'usuario_id'    => ['type' => 'INT', 'unsigned' => true, 'comment' => 'Quien generó la orden'],
            'estado'        => ['type' => 'ENUM', 'constraint' => ['PENDIENTE', 'FACTURADA', 'ANULADA'], 'default' => 'PENDIENTE'],
            'observaciones' => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'venta_id'      => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'anulada_por'   => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'created_at'    => ['type' => 'DATETIME', 'null' => true],
            'updated_at'    => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('numero');
        $this->forge->addUniqueKey('proforma_id'); // una proforma genera una sola orden
        $this->forge->addKey('estado');
        $this->forge->addForeignKey('proforma_id', 'proformas', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('usuario_id', 'usuarios', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('venta_id', 'ventas', 'id', 'SET NULL', 'RESTRICT');
        $this->forge->createTable('ordenes_venta');

        $this->forge->addColumn('ventas', ['orden_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true]]);
        $this->db->query('ALTER TABLE ventas ADD CONSTRAINT fk_ventas_orden FOREIGN KEY (orden_id) REFERENCES ordenes_venta (id) ON DELETE SET NULL');
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE ventas DROP FOREIGN KEY fk_ventas_orden');
        $this->forge->dropColumn('ventas', 'orden_id');
        $this->forge->dropTable('ordenes_venta', true);
        // Las proformas con orden vuelven a "abiertas" para poder reducir el enum sin perder filas
        $this->db->query("UPDATE proformas SET estado = 'ABIERTA' WHERE estado = 'CON_ORDEN'");
        $this->db->query("ALTER TABLE proformas MODIFY estado ENUM('ABIERTA','CONVERTIDA','ANULADA') NOT NULL DEFAULT 'ABIERTA'");
    }
}
