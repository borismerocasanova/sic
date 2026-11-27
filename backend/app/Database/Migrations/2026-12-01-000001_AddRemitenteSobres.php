<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/** Remitente predeterminado para la impresión de sobres (JSON). Vacío: se usan los datos de la empresa. */
class AddRemitenteSobres extends Migration
{
    public function up()
    {
        $this->forge->addColumn('empresa', ['remitente_sobres' => ['type' => 'TEXT', 'null' => true]]);
    }

    public function down()
    {
        $this->forge->dropColumn('empresa', 'remitente_sobres');
    }
}
