<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Bodega de despacho parametrizable: de qué establecimiento (bodega) se descuenta el stock de una proforma/orden o venta.
 *  AGENCIA: la del propio usuario/caja (comportamiento anterior) · ELEGIR: el vendedor o cajero elige la bodega · CENTRAL: una sola bodega para todos.
 */
class AddBodegaDespacho extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('empresa', [
            'bodega_modo'       => ['type' => 'ENUM', 'constraint' => ['AGENCIA', 'ELEGIR', 'CENTRAL'], 'default' => 'AGENCIA'],
            'bodega_central_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'comment' => 'Bodega única cuando el modo es CENTRAL'],
        ]);
        $this->forge->addColumn('proformas', ['bodega_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'comment' => 'Establecimiento del que se descuenta el stock']]);
        $this->forge->addColumn('ventas', ['bodega_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'comment' => 'Establecimiento del que se descontó el stock']]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('ventas', 'bodega_id');
        $this->forge->dropColumn('proformas', 'bodega_id');
        $this->forge->dropColumn('empresa', ['bodega_modo', 'bodega_central_id']);
    }
}
