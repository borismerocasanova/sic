<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Un usuario solo puede tener una caja ABIERTA a la vez. La verificación en código no alcanza ante dos solicitudes simultáneas
 * (doble clic, dos pestañas): la garantía la da la base de datos con un índice único sobre las sesiones abiertas.
 * Si hubiera duplicados previos, se cierran los más antiguos (queda abierta la última) para poder crear el índice.
 */
class UnicaCajaAbierta extends Migration
{
    public function up(): void
    {
        $dup = $this->db->query("SELECT usuario_id, MAX(id) AS ultima FROM sesiones_caja WHERE estado = 'ABIERTA' GROUP BY usuario_id HAVING COUNT(*) > 1")->getResultArray();
        foreach ($dup as $d) {
            $this->db->query(
                "UPDATE sesiones_caja SET estado = 'CERRADA', fecha_cierre = COALESCE(fecha_cierre, NOW()), updated_at = NOW(),
                    observaciones = CONCAT(COALESCE(observaciones, ''), ' [Cerrada automáticamente: caja abierta por duplicado]')
                 WHERE usuario_id = ? AND estado = 'ABIERTA' AND id <> ?",
                [$d['usuario_id'], $d['ultima']]
            );
        }
        $this->db->query("ALTER TABLE sesiones_caja
            ADD COLUMN usuario_abierta INT UNSIGNED GENERATED ALWAYS AS (IF(estado = 'ABIERTA', usuario_id, NULL)) STORED,
            ADD UNIQUE KEY uq_caja_abierta_usuario (usuario_abierta)");
    }

    public function down(): void
    {
        $this->db->query('ALTER TABLE sesiones_caja DROP INDEX uq_caja_abierta_usuario, DROP COLUMN usuario_abierta');
    }
}
