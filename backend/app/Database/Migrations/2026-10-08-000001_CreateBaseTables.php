<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Forge;
use CodeIgniter\Database\Migration;

/**
 * Datos de la empresa (una sola fila: el sistema no es multiempresa),
 * estructura de emisión del SRI y usuarios.
 */
class CreateBaseTables extends Migration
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
        // ---- Empresa (fila única, id = 1)
        $this->forge->addField([
            'id'                      => ['type' => 'TINYINT', 'unsigned' => true],
            'ruc'                     => ['type' => 'VARCHAR', 'constraint' => 13],
            'razon_social'            => ['type' => 'VARCHAR', 'constraint' => 300],
            'direccion_matriz'        => ['type' => 'VARCHAR', 'constraint' => 300],
            'telefono'                => ['type' => 'VARCHAR', 'constraint' => 30, 'null' => true],
            'email'                   => ['type' => 'VARCHAR', 'constraint' => 150, 'null' => true],
            'obligado_contabilidad'   => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'contribuyente_especial'  => ['type' => 'VARCHAR', 'constraint' => 13, 'null' => true],
            'agente_retencion'        => ['type' => 'VARCHAR', 'constraint' => 8, 'null' => true],
            'regimen'                 => ['type' => 'ENUM', 'constraint' => ['GENERAL', 'RIMPE_EMPRENDEDOR', 'RIMPE_NEGOCIO_POPULAR'], 'default' => 'GENERAL'],
            'ambiente'                => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1, 'comment' => '1=pruebas, 2=producción'],
            'tipo_emision'            => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'monto_sistema_financiero' => ['type' => 'DECIMAL', 'constraint' => '14,2', 'default' => 500, 'comment' => 'Desde este total la venta debe pagarse por el sistema financiero (no efectivo)'],
            'firma_p12_ruta'          => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true, 'comment' => 'Archivo .p12 cifrado en writable/uploads/firmas'],
            'firma_p12_clave'         => ['type' => 'TEXT', 'null' => true, 'comment' => 'Clave del .p12 cifrada con la llave de la aplicación (encryption.key)'],
            'firma_titular'           => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'firma_emisor'            => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'firma_serial'            => ['type' => 'VARCHAR', 'constraint' => 80, 'null' => true],
            'firma_desde'             => ['type' => 'DATETIME', 'null' => true],
            'firma_vence'             => ['type' => 'DATETIME', 'null' => true],
            ...$this->timestamps(),
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->createTable('empresa');

        // ---- Establecimientos y puntos de emisión (serie 001-001)
        $this->forge->addField([
            'id'        => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'codigo'    => ['type' => 'CHAR', 'constraint' => 3],
            'nombre'    => ['type' => 'VARCHAR', 'constraint' => 150, 'comment' => 'Nombre interno de la agencia'],
            'nombre_comercial' => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true, 'comment' => 'Nombre de fantasía registrado en el SRI para este establecimiento'],
            'direccion' => ['type' => 'VARCHAR', 'constraint' => 300],
            'telefono'  => ['type' => 'VARCHAR', 'constraint' => 60, 'null' => true],
            'email'     => ['type' => 'VARCHAR', 'constraint' => 150, 'null' => true],
            'logo'      => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true, 'comment' => 'Archivo en writable/uploads/logos'],
            'activo'    => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            ...$this->timestamps(),
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('codigo');
        $this->forge->createTable('establecimientos');

        $this->forge->addField([
            'id'                 => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'establecimiento_id' => ['type' => 'INT', 'unsigned' => true],
            'codigo'             => ['type' => 'CHAR', 'constraint' => 3],
            'descripcion'        => ['type' => 'VARCHAR', 'constraint' => 150],
            'activo'             => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            ...$this->timestamps(),
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['establecimiento_id', 'codigo']);
        $this->forge->addForeignKey('establecimiento_id', 'establecimientos', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('puntos_emision');

        // Secuenciales por punto de emisión y tipo de comprobante (01 factura, 04 NC, ...)
        $this->forge->addField([
            'id'               => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'punto_emision_id' => ['type' => 'INT', 'unsigned' => true],
            'tipo_comprobante' => ['type' => 'CHAR', 'constraint' => 2],
            'ultimo'           => ['type' => 'INT', 'unsigned' => true, 'default' => 0],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['punto_emision_id', 'tipo_comprobante']);
        $this->forge->addForeignKey('punto_emision_id', 'puntos_emision', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('secuenciales');

        // ---- Usuarios
        $this->forge->addField([
            'id'               => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'nombre'           => ['type' => 'VARCHAR', 'constraint' => 150],
            'username'         => ['type' => 'VARCHAR', 'constraint' => 60],
            'email'            => ['type' => 'VARCHAR', 'constraint' => 150],
            'telefono'         => ['type' => 'VARCHAR', 'constraint' => 30, 'null' => true],
            'password_hash'    => ['type' => 'VARCHAR', 'constraint' => 255],
            'rol'              => ['type' => 'ENUM', 'constraint' => ['admin', 'supervisor', 'cajero'], 'default' => 'cajero'],
            'punto_emision_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'activo'           => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'debe_cambiar_password' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'permisos_legado'  => ['type' => 'VARCHAR', 'constraint' => 16, 'null' => true, 'comment' => 'Banderas S/N del sistema anterior'],
            'ultimo_login'     => ['type' => 'DATETIME', 'null' => true],
            ...$this->timestamps(),
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('username');
        $this->forge->addUniqueKey('email');
        $this->forge->addForeignKey('punto_emision_id', 'puntos_emision', 'id', 'SET NULL', 'RESTRICT');
        $this->forge->createTable('usuarios');
    }

    public function down(): void
    {
        foreach (['usuarios', 'secuenciales', 'puntos_emision', 'establecimientos', 'empresa'] as $t) {
            $this->forge->dropTable($t, true);
        }
    }
}
