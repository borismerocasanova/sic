<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Empleados y cargos; referencia opcional usuario → empleado; vendedor de la venta. */
class AddEmpleadosCargos extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id'          => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'nombre'      => ['type' => 'VARCHAR', 'constraint' => 100],
            'es_vendedor' => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0, 'comment' => 'Los empleados con este cargo pueden ser el vendedor de una venta (comisiones)'],
            'activo'      => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('nombre');
        $this->forge->createTable('cargos');
        foreach ([['Gerente', 0], ['Administrador', 0], ['Vendedor', 1], ['Cajero', 0], ['Bodeguero', 0], ['Contador', 0], ['Despachador', 0]] as [$n, $v]) {
            $this->db->table('cargos')->insert(['nombre' => $n, 'es_vendedor' => $v, 'activo' => 1]);
        }

        $this->forge->addField([
            'id'                  => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'tipo_identificacion' => ['type' => 'CHAR', 'constraint' => 2, 'default' => '05'],
            'identificacion'      => ['type' => 'VARCHAR', 'constraint' => 20],
            'nombre'              => ['type' => 'VARCHAR', 'constraint' => 150, 'comment' => 'Nombres y apellidos'],
            'email'               => ['type' => 'VARCHAR', 'constraint' => 150, 'null' => true],
            'telefono'            => ['type' => 'VARCHAR', 'constraint' => 30, 'null' => true],
            'direccion'           => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'fecha_ingreso'       => ['type' => 'DATE', 'null' => true],
            'activo'              => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 1],
            'created_at'          => ['type' => 'DATETIME', 'null' => true],
            'updated_at'          => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('identificacion');
        $this->forge->createTable('empleados');

        $this->forge->addField([
            'empleado_id' => ['type' => 'INT', 'unsigned' => true],
            'cargo_id'    => ['type' => 'INT', 'unsigned' => true],
        ]);
        $this->forge->addPrimaryKey(['empleado_id', 'cargo_id']);
        $this->forge->addForeignKey('empleado_id', 'empleados', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->addForeignKey('cargo_id', 'cargos', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('empleado_cargos');

        // El usuario puede (o no) estar vinculado a un empleado
        $this->forge->addColumn('usuarios', ['empleado_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true]]);
        $this->db->query('ALTER TABLE usuarios ADD UNIQUE KEY uq_usuario_empleado (empleado_id)');
        $this->db->query('ALTER TABLE usuarios ADD CONSTRAINT fk_usuario_empleado FOREIGN KEY (empleado_id) REFERENCES empleados(id) ON DELETE SET NULL');

        $this->forge->addColumn('ventas', [
            'vendedor_empleado_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'vendedor_nombre'      => ['type' => 'VARCHAR', 'constraint' => 150, 'null' => true],
        ]);
        $this->db->query('ALTER TABLE ventas ADD KEY idx_ventas_vendedor (vendedor_empleado_id)');

        $this->forge->addColumn('empresa', [
            'vendedor_modo' => ['type' => 'ENUM', 'constraint' => ['USUARIO', 'EMPLEADO'], 'default' => 'USUARIO',
                'comment' => 'USUARIO: el vendedor es quien registra la venta (modificable); EMPLEADO: se debe designar al empleado vendedor (comisiones)'],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('empresa', 'vendedor_modo');
        $this->db->query('ALTER TABLE ventas DROP KEY idx_ventas_vendedor');
        $this->forge->dropColumn('ventas', ['vendedor_empleado_id', 'vendedor_nombre']);
        $this->db->query('ALTER TABLE usuarios DROP FOREIGN KEY fk_usuario_empleado');
        $this->forge->dropColumn('usuarios', 'empleado_id');
        $this->forge->dropTable('empleado_cargos', true);
        $this->forge->dropTable('empleados', true);
        $this->forge->dropTable('cargos', true);
    }
}
