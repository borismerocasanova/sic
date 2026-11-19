<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Rol «gerencia»: solo lectura de paneles y reportes (de toda la empresa). */
class AddRolGerencia extends Migration
{
    public function up(): void
    {
        $this->db->query("ALTER TABLE usuarios MODIFY rol ENUM('admin','supervisor','gerencia','cajero','vendedor') NOT NULL DEFAULT 'cajero'");
        $this->db->query("ALTER TABLE usuario_roles MODIFY rol ENUM('admin','supervisor','gerencia','cajero','vendedor') NOT NULL");
    }

    public function down(): void
    {
        $this->db->query("DELETE FROM usuario_roles WHERE rol = 'gerencia'");
        $this->db->query("UPDATE usuarios SET rol = 'cajero' WHERE rol = 'gerencia'");
        $this->db->query("ALTER TABLE usuarios MODIFY rol ENUM('admin','supervisor','cajero','vendedor') NOT NULL DEFAULT 'cajero'");
        $this->db->query("ALTER TABLE usuario_roles MODIFY rol ENUM('admin','supervisor','cajero','vendedor') NOT NULL");
    }
}
