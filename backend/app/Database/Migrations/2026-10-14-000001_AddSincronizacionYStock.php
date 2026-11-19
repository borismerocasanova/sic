<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * API de sincronización para aplicaciones externas (llaves, bitácora), historial de cambios de productos,
 * margen mínimo propio por producto y control de stock obligatorio para los bienes.
 */
class AddSincronizacionYStock extends Migration
{
    public function up(): void
    {
        // Margen mínimo propio del producto (NULL = usa el margen general de la empresa)
        $this->forge->addColumn('productos', [
            'margen_minimo_pct' => ['type' => 'DECIMAL', 'constraint' => '5,2', 'null' => true, 'after' => 'precio_minimo'],
        ]);

        // Un bien no se puede vender sin existencias: todo bien controla stock (los servicios no)
        $this->db->query("UPDATE productos SET controla_stock = 1 WHERE tipo = 'BIEN'");

        // Llaves de acceso de aplicaciones externas (solo se guarda el hash; la llave se muestra una vez)
        $this->forge->addField([
            'id'         => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'nombre'     => ['type' => 'VARCHAR', 'constraint' => 100],
            'prefijo'    => ['type' => 'CHAR', 'constraint' => 8],
            'clave_hash' => ['type' => 'CHAR', 'constraint' => 64],
            'permiso'    => ['type' => 'ENUM', 'constraint' => ['LECTURA', 'ESCRITURA'], 'default' => 'ESCRITURA'],
            'activo'     => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'ultimo_uso' => ['type' => 'DATETIME', 'null' => true],
            'creado_por' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('prefijo');
        $this->forge->createTable('api_clientes');

        // Bitácora de cada sincronización
        $this->forge->addField([
            'id'             => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'api_cliente_id' => ['type' => 'INT', 'unsigned' => true],
            'recibidos'      => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'creados'        => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'actualizados'   => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'errores'        => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
            'simulacion'     => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'ip'             => ['type' => 'VARCHAR', 'constraint' => 45, 'null' => true],
            'created_at'     => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('created_at');
        $this->forge->addForeignKey('api_cliente_id', 'api_clientes', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->createTable('sync_log');

        // Historial de cambios en precios, costos, mínimos y otros datos del producto
        $this->forge->addField([
            'id'          => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'producto_id' => ['type' => 'INT', 'unsigned' => true],
            'campo'       => ['type' => 'VARCHAR', 'constraint' => 40],
            'anterior'    => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true],
            'nuevo'       => ['type' => 'VARCHAR', 'constraint' => 120, 'null' => true],
            'origen'      => ['type' => 'VARCHAR', 'constraint' => 80, 'comment' => 'usuario:<username> o api:<nombre>'],
            'created_at'  => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey(['producto_id', 'created_at']);
        $this->forge->addForeignKey('producto_id', 'productos', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->createTable('producto_cambios');
    }

    public function down(): void
    {
        $this->forge->dropTable('producto_cambios', true);
        $this->forge->dropTable('sync_log', true);
        $this->forge->dropTable('api_clientes', true);
        $this->forge->dropColumn('productos', 'margen_minimo_pct');
    }
}
