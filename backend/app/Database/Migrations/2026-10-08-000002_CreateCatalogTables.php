<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreateCatalogTables extends Migration
{
    private function timestamps(): array
    {
        return [
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ];
    }

    public function up(): void
    {
        // Tarifas de impuesto según Ficha Técnica SRI (tabla 16/17)
        $this->forge->addField([
            'id'                => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'codigo_impuesto'   => ['type' => 'CHAR', 'constraint' => 1, 'comment' => '2=IVA, 3=ICE, 5=IRBPNR'],
            'codigo_porcentaje' => ['type' => 'VARCHAR', 'constraint' => 4],
            'nombre'            => ['type' => 'VARCHAR', 'constraint' => 80],
            'tarifa'            => ['type' => 'DECIMAL', 'constraint' => '5,2', 'default' => 0],
            'activo'            => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['codigo_impuesto', 'codigo_porcentaje']);
        $this->forge->createTable('impuestos');

        // Formas de pago SRI (tabla 24)
        $this->forge->addField([
            'id'          => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'codigo'      => ['type' => 'CHAR', 'constraint' => 2],
            'nombre'      => ['type' => 'VARCHAR', 'constraint' => 120],
            'es_efectivo' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'sistema_financiero' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0, 'comment' => 'Pago realizado a través del sistema financiero (válido para ventas de monto alto)'],
            'requiere_documento' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0, 'comment' => 'Exige datos y comprobante de transferencia/depósito'],
            'activo'      => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('codigo');
        $this->forge->createTable('formas_pago');

        // Entidades financieras (bancos y cooperativas) y cuentas de la empresa donde se reciben depósitos/transferencias
        $this->forge->addField([
            'id'     => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'nombre' => ['type' => 'VARCHAR', 'constraint' => 120],
            'activo' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('nombre');
        $this->forge->createTable('entidades_financieras');

        $this->forge->addField([
            'id'          => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'entidad_id'  => ['type' => 'INT', 'unsigned' => true],
            'tipo_cuenta' => ['type' => 'ENUM', 'constraint' => ['CORRIENTE', 'AHORROS'], 'default' => 'CORRIENTE'],
            'numero'      => ['type' => 'VARCHAR', 'constraint' => 30],
            'titular'     => ['type' => 'VARCHAR', 'constraint' => 150, 'null' => true],
            'alias'       => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'activo'      => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            ...$this->timestamps(),
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['entidad_id', 'numero']);
        $this->forge->addForeignKey('entidad_id', 'entidades_financieras', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('cuentas_bancarias');

        $this->forge->addField([
            'id'     => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'nombre' => ['type' => 'VARCHAR', 'constraint' => 100],
            'codigo_legado' => ['type' => 'VARCHAR', 'constraint' => 10, 'null' => true],
            'activo' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('nombre');
        $this->forge->addUniqueKey('codigo_legado');
        $this->forge->createTable('categorias');

        $this->forge->addField([
            'id'            => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'codigo'        => ['type' => 'VARCHAR', 'constraint' => 10, 'null' => true, 'comment' => 'Código del sistema anterior'],
            'nombre'        => ['type' => 'VARCHAR', 'constraint' => 100],
            'activo'        => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('codigo');
        $this->forge->addUniqueKey('nombre');
        $this->forge->createTable('marcas');

        $this->forge->addField([
            'id'            => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'codigo'        => ['type' => 'VARCHAR', 'constraint' => 25],
            'codigo_barras' => ['type' => 'VARCHAR', 'constraint' => 50, 'null' => true],
            'nombre'        => ['type' => 'VARCHAR', 'constraint' => 300],
            'modelo'        => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'marca_id'      => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'categoria_id'  => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'tipo'          => ['type' => 'ENUM', 'constraint' => ['BIEN', 'SERVICIO'], 'default' => 'BIEN'],
            'precio'        => ['type' => 'DECIMAL', 'constraint' => '14,6', 'default' => 0, 'comment' => 'Precio de venta sin impuestos'],
            'costo'         => ['type' => 'DECIMAL', 'constraint' => '14,4', 'default' => 0],
            'impuesto_id'   => ['type' => 'INT', 'unsigned' => true],
            'controla_stock'=> ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'stock'         => ['type' => 'DECIMAL', 'constraint' => '14,4', 'default' => 0],
            'stock_minimo'  => ['type' => 'DECIMAL', 'constraint' => '14,4', 'default' => 0],
            'activo'        => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            ...$this->timestamps(),
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('codigo');
        $this->forge->addUniqueKey('codigo_barras');
        $this->forge->addKey('nombre');
        $this->forge->addForeignKey('categoria_id', 'categorias', 'id', 'SET NULL', 'RESTRICT');
        $this->forge->addForeignKey('marca_id', 'marcas', 'id', 'SET NULL', 'RESTRICT');
        $this->forge->addForeignKey('impuesto_id', 'impuestos', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('productos');

        $this->forge->addField([
            'id'                   => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'tipo_identificacion'  => ['type' => 'CHAR', 'constraint' => 2, 'comment' => '04 RUC, 05 cédula, 06 pasaporte, 07 consumidor final, 08 exterior'],
            'identificacion'       => ['type' => 'VARCHAR', 'constraint' => 20],
            'razon_social'         => ['type' => 'VARCHAR', 'constraint' => 300],
            'direccion'            => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'email'                => ['type' => 'VARCHAR', 'constraint' => 150, 'null' => true],
            'telefono'             => ['type' => 'VARCHAR', 'constraint' => 30, 'null' => true],
            'activo'               => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            ...$this->timestamps(),
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('identificacion');
        $this->forge->addKey('razon_social');
        $this->forge->createTable('clientes');
    }

    public function down(): void
    {
        foreach (['clientes', 'productos', 'marcas', 'categorias', 'cuentas_bancarias', 'entidades_financieras', 'formas_pago', 'impuestos'] as $t) {
            $this->forge->dropTable($t, true);
        }
    }
}
