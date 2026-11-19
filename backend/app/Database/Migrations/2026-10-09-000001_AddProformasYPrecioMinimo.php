<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Proformas (cotizaciones) del rol vendedor, precio mínimo de negociación por producto
 * y margen mínimo sobre el costo. Solo agrega: no modifica ni borra datos existentes.
 */
class AddProformasYPrecioMinimo extends Migration
{
    public function up(): void
    {
        // Precio mínimo de venta negociable por el vendedor (sin IVA). NULL = se calcula desde el costo y el margen mínimo
        $this->forge->addColumn('productos', [
            'precio_minimo' => ['type' => 'DECIMAL', 'constraint' => '14,6', 'null' => true, 'after' => 'precio'],
        ]);

        // Margen mínimo (% sobre el costo de compra) y vigencia por defecto de las proformas
        $this->forge->addColumn('empresa', [
            'margen_minimo_pct' => ['type' => 'DECIMAL', 'constraint' => '5,2', 'default' => 10, 'null' => false],
            'proforma_dias'     => ['type' => 'SMALLINT', 'unsigned' => true, 'default' => 15],
        ]);

        // Nuevo rol
        $this->db->query("ALTER TABLE usuarios MODIFY rol ENUM('admin','supervisor','cajero','vendedor') NOT NULL DEFAULT 'cajero'");

        $this->forge->addField([
            'id'                  => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'numero'              => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
            'usuario_id'          => ['type' => 'INT', 'unsigned' => true],
            'cliente_id'          => ['type' => 'INT', 'unsigned' => true],
            'establecimiento_id'  => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'fecha'               => ['type' => 'DATE'],
            'valida_hasta'        => ['type' => 'DATE'],
            'estado'              => ['type' => 'ENUM', 'constraint' => ['ABIERTA', 'CONVERTIDA', 'ANULADA'], 'default' => 'ABIERTA'],
            'total_sin_impuestos' => ['type' => 'DECIMAL', 'constraint' => '14,2'],
            'total_iva'           => ['type' => 'DECIMAL', 'constraint' => '14,2', 'default' => 0],
            'importe_total'       => ['type' => 'DECIMAL', 'constraint' => '14,2'],
            'observaciones'       => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            'venta_id'            => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'created_at'          => ['type' => 'DATETIME', 'null' => true],
            'updated_at'          => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('numero');
        $this->forge->addKey(['usuario_id', 'estado']);
        $this->forge->addKey('fecha');
        $this->forge->addForeignKey('usuario_id', 'usuarios', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('cliente_id', 'clientes', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('establecimiento_id', 'establecimientos', 'id', 'SET NULL', 'RESTRICT');
        $this->forge->addForeignKey('venta_id', 'ventas', 'id', 'SET NULL', 'RESTRICT');
        $this->forge->createTable('proformas');

        $this->forge->addField([
            'id'                => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'proforma_id'       => ['type' => 'INT', 'unsigned' => true],
            'producto_id'       => ['type' => 'INT', 'unsigned' => true],
            'codigo'            => ['type' => 'VARCHAR', 'constraint' => 25],
            'descripcion'       => ['type' => 'VARCHAR', 'constraint' => 300],
            'cantidad'          => ['type' => 'DECIMAL', 'constraint' => '14,4'],
            'precio_lista'      => ['type' => 'DECIMAL', 'constraint' => '14,6', 'comment' => 'Precio de lista sin IVA al cotizar'],
            'precio_minimo'     => ['type' => 'DECIMAL', 'constraint' => '14,6', 'null' => true, 'comment' => 'Mínimo negociable sin IVA al cotizar'],
            'precio_unitario'   => ['type' => 'DECIMAL', 'constraint' => '14,6', 'comment' => 'Precio negociado sin IVA'],
            'base_imponible'    => ['type' => 'DECIMAL', 'constraint' => '14,2'],
            'codigo_impuesto'   => ['type' => 'CHAR', 'constraint' => 1],
            'codigo_porcentaje' => ['type' => 'VARCHAR', 'constraint' => 4],
            'tarifa'            => ['type' => 'DECIMAL', 'constraint' => '5,2'],
            'valor_iva'         => ['type' => 'DECIMAL', 'constraint' => '14,2'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addForeignKey('proforma_id', 'proformas', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->addForeignKey('producto_id', 'productos', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('proforma_detalles');

        // La venta guarda de qué proforma proviene
        $this->forge->addColumn('ventas', [
            'proforma_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
        ]);
        $this->db->query('ALTER TABLE ventas ADD CONSTRAINT fk_ventas_proforma FOREIGN KEY (proforma_id) REFERENCES proformas (id) ON DELETE SET NULL');
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE ventas DROP FOREIGN KEY fk_ventas_proforma');
        $this->forge->dropColumn('ventas', 'proforma_id');
        $this->forge->dropTable('proforma_detalles', true);
        $this->forge->dropTable('proformas', true);
        // Los vendedores existentes pasan a cajero para poder volver al enum anterior sin perder usuarios
        $this->db->query("UPDATE usuarios SET rol = 'cajero' WHERE rol = 'vendedor'");
        $this->db->query("ALTER TABLE usuarios MODIFY rol ENUM('admin','supervisor','cajero') NOT NULL DEFAULT 'cajero'");
        $this->forge->dropColumn('empresa', ['margen_minimo_pct', 'proforma_dias']);
        $this->forge->dropColumn('productos', 'precio_minimo');
    }
}
