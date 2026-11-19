<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Agencia (establecimiento) en la que se abrió cada plan acumulativo: un supervisor local solo ve los planes de su agencia.
 * Los planes ya creados toman la agencia de su primer abono (caja) o, si no tiene, la del usuario que lo creó.
 */
class AddEstablecimientoPlanes extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('planes_acumulativos', [
            'establecimiento_id' => ['type' => 'INT', 'unsigned' => true, 'null' => true, 'after' => 'usuario_id', 'comment' => 'Agencia donde se abrió el plan'],
        ]);
        $this->db->query('ALTER TABLE planes_acumulativos ADD INDEX establecimiento_id (establecimiento_id)');
        $this->db->query('UPDATE planes_acumulativos p SET establecimiento_id = (
                SELECT pe.establecimiento_id FROM plan_movimientos m JOIN sesiones_caja sc ON sc.id = m.sesion_caja_id JOIN puntos_emision pe ON pe.id = sc.punto_emision_id
                 WHERE m.plan_id = p.id ORDER BY m.id LIMIT 1)');
        $this->db->query('UPDATE planes_acumulativos p JOIN usuarios u ON u.id = p.usuario_id JOIN puntos_emision pe ON pe.id = u.punto_emision_id
                             SET p.establecimiento_id = pe.establecimiento_id WHERE p.establecimiento_id IS NULL');
    }

    public function down(): void
    {
        $this->forge->dropColumn('planes_acumulativos', 'establecimiento_id');
    }
}
