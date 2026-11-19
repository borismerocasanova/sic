<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Un usuario puede tener varios roles. `usuarios.rol` queda como rol principal (el de mayor jerarquía) y
 * `usuario_roles` guarda todos, incluido el principal. Los usuarios existentes conservan su rol actual.
 */
class CreateUsuarioRoles extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'usuario_id' => ['type' => 'INT', 'unsigned' => true],
            'rol'        => ['type' => 'ENUM', 'constraint' => ['admin', 'supervisor', 'cajero', 'vendedor']],
        ]);
        $this->forge->addKey(['usuario_id', 'rol'], true);
        $this->forge->addForeignKey('usuario_id', 'usuarios', 'id', 'CASCADE', 'CASCADE');
        $this->forge->createTable('usuario_roles');

        $this->db->query('INSERT INTO usuario_roles (usuario_id, rol) SELECT id, rol FROM usuarios');
    }

    public function down(): void
    {
        $this->forge->dropTable('usuario_roles', true);
    }
}
