<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * El stock se controla por establecimiento. `productos.stock` pasa a ser el total (suma de los establecimientos).
 * Las existencias actuales se asignan al primer establecimiento activo (el principal).
 */
class AddStockPorEstablecimiento extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'producto_id'        => ['type' => 'INT', 'unsigned' => true],
            'establecimiento_id' => ['type' => 'INT', 'unsigned' => true],
            'stock'              => ['type' => 'DECIMAL', 'constraint' => '14,4', 'default' => 0],
            'updated_at'         => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey(['producto_id', 'establecimiento_id']);
        $this->forge->addForeignKey('producto_id', 'productos', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->addForeignKey('establecimiento_id', 'establecimientos', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('stock_establecimiento');

        $this->forge->addColumn('movimientos_inventario', [
            'establecimiento_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'after' => 'producto_id'],
        ]);

        $principal = $this->db->query('SELECT id FROM establecimientos WHERE activo = 1 ORDER BY codigo LIMIT 1')->getRowArray()
            ?? $this->db->query('SELECT id FROM establecimientos ORDER BY codigo LIMIT 1')->getRowArray();
        if ($principal) {
            $e = (int) $principal['id'];
            $this->db->query("INSERT INTO stock_establecimiento (producto_id, establecimiento_id, stock, updated_at)
                SELECT id, {$e}, stock, NOW() FROM productos WHERE tipo = 'BIEN' AND stock <> 0");
            $this->db->query("UPDATE movimientos_inventario SET establecimiento_id = {$e} WHERE establecimiento_id IS NULL");
        }
    }

    public function down(): void
    {
        $this->forge->dropColumn('movimientos_inventario', 'establecimiento_id');
        $this->forge->dropTable('stock_establecimiento', true);
    }
}
