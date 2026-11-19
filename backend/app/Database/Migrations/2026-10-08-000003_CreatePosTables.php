<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

class CreatePosTables extends Migration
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
        // ---- Sesiones de caja (apertura / arqueo / cierre)
        $this->forge->addField([
            'id'                => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'usuario_id'        => ['type' => 'INT', 'unsigned' => true],
            'punto_emision_id'  => ['type' => 'INT', 'unsigned' => true],
            'estado'            => ['type' => 'ENUM', 'constraint' => ['ABIERTA', 'CERRADA'], 'default' => 'ABIERTA'],
            'fecha_apertura'    => ['type' => 'DATETIME'],
            'monto_apertura'    => ['type' => 'DECIMAL', 'constraint' => '14,2', 'default' => 0],
            'fecha_cierre'      => ['type' => 'DATETIME', 'null' => true],
            'efectivo_esperado' => ['type' => 'DECIMAL', 'constraint' => '14,2', 'null' => true],
            'efectivo_contado'  => ['type' => 'DECIMAL', 'constraint' => '14,2', 'null' => true],
            'diferencia'        => ['type' => 'DECIMAL', 'constraint' => '14,2', 'null' => true],
            'observaciones'     => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            ...$this->timestamps(),
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey(['usuario_id', 'estado']);
        $this->forge->addForeignKey('usuario_id', 'usuarios', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('punto_emision_id', 'puntos_emision', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('sesiones_caja');

        // ---- Ventas (cabecera del comprobante)
        $this->forge->addField([
            'id'                     => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'sesion_caja_id'         => ['type' => 'INT', 'unsigned' => true],
            'usuario_id'             => ['type' => 'INT', 'unsigned' => true],
            'cliente_id'             => ['type' => 'INT', 'unsigned' => true],
            'punto_emision_id'       => ['type' => 'INT', 'unsigned' => true],
            'tipo_comprobante'       => ['type' => 'CHAR', 'constraint' => 2, 'default' => '01'],
            'establecimiento'        => ['type' => 'CHAR', 'constraint' => 3],
            'punto_emision'          => ['type' => 'CHAR', 'constraint' => 3],
            'secuencial'             => ['type' => 'CHAR', 'constraint' => 9],
            'numero'                 => ['type' => 'VARCHAR', 'constraint' => 17],
            'fecha_emision'          => ['type' => 'DATETIME'],
            'total_sin_impuestos'    => ['type' => 'DECIMAL', 'constraint' => '14,2'],
            'total_descuento'        => ['type' => 'DECIMAL', 'constraint' => '14,2', 'default' => 0],
            'total_iva'              => ['type' => 'DECIMAL', 'constraint' => '14,2', 'default' => 0],
            'importe_total'          => ['type' => 'DECIMAL', 'constraint' => '14,2'],
            'pagado'                 => ['type' => 'DECIMAL', 'constraint' => '14,2'],
            'vuelto'                 => ['type' => 'DECIMAL', 'constraint' => '14,2', 'default' => 0],
            'estado'                 => ['type' => 'ENUM', 'constraint' => ['EMITIDA', 'ANULADA'], 'default' => 'EMITIDA'],
            'observaciones'          => ['type' => 'VARCHAR', 'constraint' => 500, 'null' => true],
            ...$this->timestamps(),
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['punto_emision_id', 'tipo_comprobante', 'secuencial']);
        $this->forge->addKey('fecha_emision');
        $this->forge->addForeignKey('sesion_caja_id', 'sesiones_caja', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('usuario_id', 'usuarios', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('cliente_id', 'clientes', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('punto_emision_id', 'puntos_emision', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('ventas');

        $this->forge->addField([
            'id'                => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'venta_id'          => ['type' => 'INT', 'unsigned' => true],
            'producto_id'       => ['type' => 'INT', 'unsigned' => true],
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
        $this->forge->addForeignKey('venta_id', 'ventas', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->addForeignKey('producto_id', 'productos', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('venta_detalles');

        $this->forge->addField([
            'id'                => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'venta_id'          => ['type' => 'INT', 'unsigned' => true],
            'forma_pago_codigo' => ['type' => 'CHAR', 'constraint' => 2],
            'total'             => ['type' => 'DECIMAL', 'constraint' => '14,2'],
            'plazo'             => ['type' => 'SMALLINT', 'unsigned' => true, 'null' => true],
            'unidad_tiempo'     => ['type' => 'VARCHAR', 'constraint' => 10, 'null' => true],
            // Transferencia / depósito (formas de pago con utilización del sistema financiero)
            'tipo_documento'    => ['type' => 'ENUM', 'constraint' => ['TRANSFERENCIA', 'DEPOSITO'], 'null' => true],
            'numero_documento'  => ['type' => 'VARCHAR', 'constraint' => 40, 'null' => true],
            'fecha_documento'   => ['type' => 'DATE', 'null' => true],
            'anio'              => ['type' => 'SMALLINT', 'unsigned' => true, 'null' => true, 'comment' => 'Año de la fecha del documento'],
            'entidad_origen_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'cuenta_empresa_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'comprobante'       => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true, 'comment' => 'Imagen/PDF en writable/uploads/comprobantes'],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['anio', 'numero_documento']); // el número puede repetirse entre años, no dentro del mismo año
        $this->forge->addForeignKey('venta_id', 'ventas', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->addForeignKey('entidad_origen_id', 'entidades_financieras', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('cuenta_empresa_id', 'cuentas_bancarias', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('venta_pagos');

        // ---- Comprobante electrónico asociado (XML, clave de acceso, respuesta SRI)
        $this->forge->addField([
            'id'                   => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'venta_id'             => ['type' => 'INT', 'unsigned' => true],
            'clave_acceso'         => ['type' => 'CHAR', 'constraint' => 49],
            'ambiente'             => ['type' => 'TINYINT', 'constraint' => 1],
            'estado'               => ['type' => 'ENUM', 'constraint' => ['PENDIENTE', 'FIRMADO', 'RECIBIDO', 'AUTORIZADO', 'NO_AUTORIZADO', 'DEVUELTO', 'ERROR'], 'default' => 'PENDIENTE'],
            'numero_autorizacion'  => ['type' => 'VARCHAR', 'constraint' => 49, 'null' => true],
            'fecha_autorizacion'   => ['type' => 'DATETIME', 'null' => true],
            'xml_generado'         => ['type' => 'LONGTEXT', 'null' => true],
            'xml_autorizado'       => ['type' => 'LONGTEXT', 'null' => true],
            'mensajes'             => ['type' => 'TEXT', 'null' => true],
            'intentos'             => ['type' => 'SMALLINT', 'unsigned' => true, 'default' => 0],
            ...$this->timestamps(),
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('clave_acceso');
        $this->forge->addUniqueKey('venta_id');
        $this->forge->addKey('estado');
        $this->forge->addForeignKey('venta_id', 'ventas', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->createTable('comprobantes_electronicos');

        // ---- Kardex simple
        $this->forge->addField([
            'id'              => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'producto_id'     => ['type' => 'INT', 'unsigned' => true],
            'tipo'            => ['type' => 'ENUM', 'constraint' => ['ENTRADA', 'SALIDA', 'AJUSTE']],
            'cantidad'        => ['type' => 'DECIMAL', 'constraint' => '14,4'],
            'stock_resultante'=> ['type' => 'DECIMAL', 'constraint' => '14,4'],
            'referencia_tipo' => ['type' => 'VARCHAR', 'constraint' => 30, 'null' => true],
            'referencia_id'   => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'usuario_id'      => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'created_at'      => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey(['producto_id', 'created_at']);
        $this->forge->addForeignKey('producto_id', 'productos', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('movimientos_inventario');
    }

    public function down(): void
    {
        foreach (['movimientos_inventario', 'comprobantes_electronicos', 'venta_pagos', 'venta_detalles', 'ventas', 'sesiones_caja'] as $t) {
            $this->forge->dropTable($t, true);
        }
    }
}
