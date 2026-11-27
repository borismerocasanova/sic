<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Agencia donde se recibió cada abono de plan y cada pago de crédito. Un plan se abre en una agencia y puede abonarse en otra,
 * y un cobro lo recibe la caja de cualquier agencia: se guarda en el propio movimiento (no se deduce del plan ni de la factura).
 */
class AddEstablecimientoPagos extends Migration
{
    public function up(): void
    {
        foreach (['plan_movimientos', 'cobros_cliente'] as $t) {
            $this->db->query("ALTER TABLE {$t} ADD COLUMN establecimiento_id INT UNSIGNED NULL COMMENT 'Agencia donde se recibió el pago', ADD KEY idx_{$t}_estab (establecimiento_id)");
        }
        $caja = '(SELECT pe.establecimiento_id FROM sesiones_caja sc JOIN puntos_emision pe ON pe.id = sc.punto_emision_id WHERE sc.id = m.sesion_caja_id)';
        // Primero la agencia de la caja que lo recibió; si no hubo caja, la del plan (abonos) o la de la factura (cobros)
        $this->db->query("UPDATE plan_movimientos m JOIN planes_acumulativos p ON p.id = m.plan_id SET m.establecimiento_id = COALESCE({$caja}, p.establecimiento_id)");
        $this->db->query("UPDATE cobros_cliente m JOIN cuentas_por_cobrar c ON c.id = m.cuenta_id LEFT JOIN ventas v ON v.id = c.venta_id
            SET m.establecimiento_id = COALESCE({$caja}, (SELECT e.id FROM establecimientos e WHERE e.codigo = v.establecimiento))");
    }

    public function down(): void
    {
        foreach (['plan_movimientos', 'cobros_cliente'] as $t) {
            $this->db->query("ALTER TABLE {$t} DROP KEY idx_{$t}_estab, DROP COLUMN establecimiento_id");
        }
    }
}
