<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Tesorería: el egreso nace PENDIENTE (reserva las cuentas por pagar, sin asiento) y pasa a PAGADO al pagarse, solo o dentro de un lote de pago grupal.
 * Un egreso pagado solo se anula con un código de baja de un solo uso emitido por otro usuario.
 * Los egresos anteriores (que ya descontaban la cuenta por pagar al registrarse) quedan como PAGADO.
 */
class TesoreriaLotesYBajas extends Migration
{
    public function up(): void
    {
        $this->db->query("ALTER TABLE comprobantes_banco MODIFY estado ENUM('REGISTRADO','PENDIENTE','PAGADO','ANULADO') NOT NULL DEFAULT 'REGISTRADO'");
        $this->forge->addColumn('comprobantes_banco', [
            'fecha_pago' => ['type' => 'DATE', 'null' => true, 'after' => 'fecha'],
            'lote_id'    => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'after' => 'estado'],
            'pagado_por' => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'pagado_at'  => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->db->query("UPDATE comprobantes_banco SET estado = 'PAGADO', fecha_pago = fecha, pagado_por = usuario_id, pagado_at = created_at WHERE tipo = 'EGRESO' AND estado = 'REGISTRADO'");
        $this->db->query("UPDATE comprobantes_banco SET fecha_pago = fecha WHERE tipo = 'EGRESO' AND estado = 'ANULADO' AND fecha_pago IS NULL");

        $this->forge->addField([
            'id'                 => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'secuencia'          => ['type' => 'INT', 'unsigned' => true],
            'numero'             => ['type' => 'VARCHAR', 'constraint' => 15],
            'cuenta_bancaria_id' => ['type' => 'INT', 'unsigned' => true],
            'fecha'              => ['type' => 'DATE', 'null' => true, 'comment' => 'Fecha del pago (al confirmar)'],
            'referencia'         => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true, 'comment' => 'N.º de la transferencia masiva o del débito del banco'],
            'estado'             => ['type' => 'ENUM', 'constraint' => ['BORRADOR', 'PAGADO', 'ANULADO'], 'default' => 'BORRADOR'],
            'motivo_anulacion'   => ['type' => 'VARCHAR', 'constraint' => 300, 'null' => true],
            'pagado_por'         => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'pagado_at'          => ['type' => 'DATETIME', 'null' => true],
            'usuario_id'         => ['type' => 'INT', 'unsigned' => true],
            'created_at'         => ['type' => 'DATETIME', 'null' => true],
            'updated_at'         => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey('secuencia');
        $this->forge->addKey('estado');
        $this->forge->addForeignKey('cuenta_bancaria_id', 'cuentas_bancarias', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('usuario_id', 'usuarios', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('lotes_pago');

        $this->forge->addField([
            'id'             => ['type' => 'INT', 'unsigned' => true, 'auto_increment' => true],
            'comprobante_id' => ['type' => 'INT', 'unsigned' => true],
            'codigo_hash'    => ['type' => 'CHAR', 'constraint' => 64],
            'generado_por'   => ['type' => 'INT', 'unsigned' => true],
            'generado_at'    => ['type' => 'DATETIME'],
            'expira_at'      => ['type' => 'DATETIME'],
            'usado_por'      => ['type' => 'INT', 'unsigned' => true, 'null' => true],
            'usado_at'       => ['type' => 'DATETIME', 'null' => true],
            'invalidado_at'  => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('comprobante_id');
        $this->forge->addForeignKey('comprobante_id', 'comprobantes_banco', 'id', 'CASCADE', 'RESTRICT');
        $this->forge->createTable('codigos_baja');
    }

    public function down(): void
    {
        $this->forge->dropTable('codigos_baja', true);
        $this->forge->dropTable('lotes_pago', true);
        $this->db->query("UPDATE comprobantes_banco SET estado = 'REGISTRADO' WHERE estado IN ('PENDIENTE', 'PAGADO')");
        $this->forge->dropColumn('comprobantes_banco', ['fecha_pago', 'lote_id', 'pagado_por', 'pagado_at']);
        $this->db->query("ALTER TABLE comprobantes_banco MODIFY estado ENUM('REGISTRADO','ANULADO') NOT NULL DEFAULT 'REGISTRADO'");
    }
}
