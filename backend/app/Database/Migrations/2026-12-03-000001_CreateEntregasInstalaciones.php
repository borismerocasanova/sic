<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Control de entrega de ventas: series de cada unidad entregada e instalaciones agendadas.
 * Las unidades se guardan por producto (no por línea de factura) porque al editar una factura sus líneas se vuelven a crear.
 * Los instaladores son proveedores de servicio externos, con registro propio (contacto, datos legales y documentos con vigencia).
 */
class CreateEntregasInstalaciones extends Migration
{
    private function ts(): array
    {
        return ['created_at' => ['type' => 'DATETIME', 'null' => true], 'updated_at' => ['type' => 'DATETIME', 'null' => true]];
    }

    private function int(bool $null = false): array
    {
        return ['type' => 'INT', 'unsigned' => true, 'null' => $null];
    }

    private function texto(int $n): array
    {
        return ['type' => 'VARCHAR', 'constraint' => $n, 'null' => true];
    }

    public function up(): void
    {
        $this->forge->addField([
            'id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'tipo_identificacion' => ['type' => 'CHAR', 'constraint' => 2, 'default' => '05'], 'identificacion' => ['type' => 'VARCHAR', 'constraint' => 20],
            'nombre' => ['type' => 'VARCHAR', 'constraint' => 300, 'comment' => 'Nombres completos o razón social'], 'nombre_comercial' => $this->texto(200),
            'representante_legal' => $this->texto(200), 'representante_identificacion' => $this->texto(20),
            'telefono' => $this->texto(30), 'telefono_alterno' => $this->texto(30), 'email' => $this->texto(150), 'direccion' => $this->texto(300), 'ciudad' => $this->texto(80),
            'contacto_nombre' => $this->texto(200), 'contacto_telefono' => $this->texto(30),
            'especialidades' => $this->texto(300), 'cobertura' => $this->texto(300),
            'banco' => $this->texto(100), 'cuenta_tipo' => $this->texto(20), 'cuenta_numero' => $this->texto(30),
            'observaciones' => $this->texto(500), 'activo' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1], ...$this->ts(),
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey('identificacion');
        $this->forge->createTable('instaladores');

        // Respaldo legal: contrato, certificaciones, licencias, pólizas… con su vigencia
        $this->forge->addField([
            'id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true], 'instalador_id' => $this->int(),
            'tipo' => ['type' => 'VARCHAR', 'constraint' => 30], 'numero' => $this->texto(60), 'entidad' => $this->texto(200),
            'emitido' => ['type' => 'DATE', 'null' => true], 'vence' => ['type' => 'DATE', 'null' => true], 'detalle' => $this->texto(300),
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['instalador_id', 'vence']);
        $this->forge->addForeignKey('instalador_id', 'instaladores', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->createTable('instalador_documentos');

        $this->forge->addField([
            'id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true], 'venta_id' => $this->int(),
            'estado' => ['type' => 'ENUM', 'constraint' => ['EN_PROCESO', 'ENTREGADA'], 'default' => 'EN_PROCESO'],
            'requiere_instalacion' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'recibe_identificacion' => $this->texto(20), 'recibe_nombre' => $this->texto(200), 'observaciones' => $this->texto(500),
            'entregada_at' => ['type' => 'DATETIME', 'null' => true], 'entregada_por' => $this->int(true), 'usuario_id' => $this->int(), ...$this->ts(),
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey('venta_id');
        $this->forge->addForeignKey('venta_id', 'ventas', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('entregas');

        $this->forge->addField([
            'id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true], 'entrega_id' => $this->int(), 'producto_id' => $this->int(),
            'orden' => ['type' => 'SMALLINT', 'unsigned' => true], 'serie' => $this->texto(100), 'sin_serie' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey(['entrega_id', 'producto_id', 'orden']);
        $this->forge->addKey(['serie', 'producto_id']);
        $this->forge->addForeignKey('entrega_id', 'entregas', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->createTable('entrega_unidades');

        $this->forge->addField([
            'id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true], 'entrega_id' => $this->int(), 'instalador_id' => $this->int(),
            'inicio' => ['type' => 'DATETIME'], 'fin' => ['type' => 'DATETIME'],
            'direccion' => $this->texto(300), 'contacto' => $this->texto(200), 'telefono' => $this->texto(30), 'notas' => $this->texto(500),
            'estado' => ['type' => 'ENUM', 'constraint' => ['PROGRAMADA', 'REALIZADA', 'CANCELADA'], 'default' => 'PROGRAMADA'],
            'cierre_notas' => $this->texto(500), 'cerrada_at' => ['type' => 'DATETIME', 'null' => true], 'cerrada_por' => $this->int(true), 'usuario_id' => $this->int(), ...$this->ts(),
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['instalador_id', 'inicio']);
        $this->forge->addKey('entrega_id');
        $this->forge->addForeignKey('entrega_id', 'entregas', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->addForeignKey('instalador_id', 'instaladores', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('instalaciones');

        $this->forge->addField([
            'id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true], 'instalador_id' => $this->int(),
            'dia' => ['type' => 'TINYINT', 'unsigned' => true, 'comment' => '1 = lunes … 7 = domingo'], 'desde' => ['type' => 'TIME'], 'hasta' => ['type' => 'TIME'],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['instalador_id', 'dia']);
        $this->forge->addForeignKey('instalador_id', 'instaladores', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->createTable('instalador_horarios');

        $this->forge->addField([
            'id' => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true], 'instalador_id' => $this->int(),
            'desde' => ['type' => 'DATETIME'], 'hasta' => ['type' => 'DATETIME'], 'motivo' => $this->texto(200), 'created_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey(['instalador_id', 'desde']);
        $this->forge->addForeignKey('instalador_id', 'instaladores', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->createTable('instalador_ausencias');
    }

    public function down(): void
    {
        foreach (['instalador_ausencias', 'instalador_horarios', 'instalaciones', 'instalador_documentos', 'instaladores', 'entrega_unidades', 'entregas'] as $t) {
            $this->forge->dropTable($t, true);
        }
    }
}
