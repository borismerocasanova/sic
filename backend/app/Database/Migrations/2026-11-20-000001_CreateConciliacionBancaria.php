<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Conciliación de los comprobantes bancarios contra el extracto del banco: extractos importados, sus movimientos y los comprobantes que cubre cada uno. */
class CreateConciliacionBancaria extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'                => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'cuenta_empresa_id' => ['type' => 'INT', 'unsigned' => true],
            'nombre'            => ['type' => 'VARCHAR', 'constraint' => 150, 'null' => true, 'comment' => 'Archivo o descripción del extracto'],
            'fecha_desde'       => ['type' => 'DATE', 'null' => true],
            'fecha_hasta'       => ['type' => 'DATE', 'null' => true],
            'estado'            => ['type' => 'ENUM', 'constraint' => ['ACTIVO', 'ANULADO'], 'default' => 'ACTIVO'],
            'usuario_id'        => ['type' => 'INT', 'unsigned' => true],
            'created_at'        => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('cuenta_empresa_id');
        $this->forge->createTable('extractos_bancarios');

        $this->forge->addField([
            'id'                => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'extracto_id'       => ['type' => 'INT', 'unsigned' => true],
            'cuenta_empresa_id' => ['type' => 'INT', 'unsigned' => true],
            'fecha'             => ['type' => 'DATE'],
            'descripcion'       => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'referencia'        => ['type' => 'VARCHAR', 'constraint' => 60, 'null' => true, 'comment' => 'N° de documento / comprobante según el banco'],
            'monto'             => ['type' => 'DECIMAL', 'constraint' => '14,2', 'comment' => 'Positivo = crédito (ingreso a la cuenta); negativo = débito'],
            'saldo'             => ['type' => 'DECIMAL', 'constraint' => '14,2', 'null' => true],
            'huella'            => ['type' => 'CHAR', 'constraint' => 32, 'comment' => 'Evita duplicar movimientos al reimportar extractos que se solapan'],
            'estado'            => ['type' => 'ENUM', 'constraint' => ['PENDIENTE', 'CONCILIADO', 'IGNORADO'], 'default' => 'PENDIENTE'],
            'nota'              => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'conciliado_por'    => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'conciliado_at'     => ['type' => 'DATETIME', 'null' => true],
            'created_at'        => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['cuenta_empresa_id', 'huella']);
        $this->forge->addKey(['cuenta_empresa_id', 'estado', 'fecha']);
        $this->forge->addKey('extracto_id');
        $this->forge->createTable('extracto_movimientos');

        $this->forge->addField([
            'id'            => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'movimiento_id' => ['type' => 'INT', 'unsigned' => true],
            'clave'         => ['type' => 'VARCHAR', 'constraint' => 120, 'comment' => 'Clave del comprobante en pagos_bancarios_rev'],
            'monto'         => ['type' => 'DECIMAL', 'constraint' => '14,2'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey('clave');
        $this->forge->addKey('movimiento_id');
        $this->forge->createTable('extracto_conciliados');
    }

    public function down(): void
    {
        $this->forge->dropTable('extracto_conciliados', true);
        $this->forge->dropTable('extracto_movimientos', true);
        $this->forge->dropTable('extractos_bancarios', true);
    }
}
