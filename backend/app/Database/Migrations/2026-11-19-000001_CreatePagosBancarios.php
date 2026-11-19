<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Bandeja única de comprobantes bancarios (transferencias, depósitos, cheques y vouchers de tarjeta): se arma sobre los pagos ya registrados
 * (ventas, abonos de planes y cobros de crédito) sin modificarlos. Aquí solo se guarda el estado de revisión/conciliación de cada documento
 * y la imagen del comprobante de los cobros de crédito.
 */
class CreatePagosBancarios extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('cobros_cliente', ['comprobante' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true, 'after' => 'banco_tarjeta_id']]);

        $this->forge->addField([
            'id'              => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'clave'           => ['type' => 'VARCHAR', 'constraint' => 120, 'comment' => 'Identidad del documento: D|año|número|banco, T|marca|voucher|lote|banco o X|origen|id'],
            'estado'          => ['type' => 'ENUM', 'constraint' => ['REVISADO', 'OBSERVADO'], 'default' => 'REVISADO'],
            'nota'            => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'revisado_por'    => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'revisado_at'     => ['type' => 'DATETIME', 'null' => true],
            'conciliacion_ref' => ['type' => 'VARCHAR', 'constraint' => 60, 'null' => true, 'comment' => 'Reservado para la conciliación bancaria futura'],
            'conciliado_at'   => ['type' => 'DATETIME', 'null' => true],
            'created_at'      => ['type' => 'DATETIME', 'null' => true],
            'updated_at'      => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey('clave');
        $this->forge->createTable('pagos_bancarios_rev');
    }

    public function down(): void
    {
        $this->forge->dropTable('pagos_bancarios_rev', true);
        $this->forge->dropColumn('cobros_cliente', 'comprobante');
    }
}
