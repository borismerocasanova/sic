<?php

namespace App\Libraries;

/** Sesión de caja del usuario. Si la empresa no usa apertura/cierre, la sesión se mantiene sola en segundo plano. */
class Caja
{
    public static function usa(): bool
    {
        return (int) (db_connect()->table('empresa')->select('usar_caja')->where('id', 1)->get()->getRowArray()['usar_caja'] ?? 1) === 1;
    }

    /** Arqueo ciego: no se muestra el efectivo esperado de la caja hasta emitir el recibo del cierre. */
    public static function ciego(): bool
    {
        return (int) (db_connect()->table('empresa')->select('arqueo_ciego')->where('id', 1)->get()->getRowArray()['arqueo_ciego'] ?? 0) === 1;
    }

    /**
     * Sesión abierta del usuario. Sin apertura/cierre obligatorios, el cajero con punto de emisión asignado
     * siempre tiene una (se abre sola y se renueva si cambian su punto de emisión); admin y supervisor eligen la agencia una vez.
     */
    public static function sesion(array $u): ?array
    {
        $db = db_connect();
        $s  = $db->table('sesiones_caja')->where(['usuario_id' => $u['id'], 'estado' => 'ABIERTA'])->get()->getRowArray();
        if (self::usa()) {
            return $s;
        }
        $asignado = (int) ($u['punto_emision_id'] ?? 0);
        if (! \App\Libraries\Auth::tiene($u, 'cajero') || ! $asignado) {
            return $s;
        }
        if ($s && (int) $s['punto_emision_id'] === $asignado) {
            return $s;
        }
        $punto = $db->table('puntos_emision pe')->join('establecimientos e', 'e.id = pe.establecimiento_id')
            ->where(['pe.id' => $asignado, 'pe.activo' => 1, 'e.activo' => 1])->select('pe.id')->get()->getRowArray();
        if (! $punto) {
            return $s;
        }
        $ahora = date('Y-m-d H:i:s');
        if ($s) { // cambió su punto de emisión: se cierra la sesión anterior sin arqueo
            $db->table('sesiones_caja')->where('id', $s['id'])->update(['estado' => 'CERRADA', 'fecha_cierre' => $ahora, 'updated_at' => $ahora]);
        }
        try {
            $db->table('sesiones_caja')->insert(['usuario_id' => $u['id'], 'punto_emision_id' => $asignado, 'estado' => 'ABIERTA', 'fecha_apertura' => $ahora, 'monto_apertura' => 0, 'created_at' => $ahora, 'updated_at' => $ahora]);
        } catch (\CodeIgniter\Database\Exceptions\DatabaseException $e) { // otra solicitud simultánea la abrió primero: se usa esa
            if ((int) $e->getCode() !== 1062) {
                throw $e;
            }

            return $db->table('sesiones_caja')->where(['usuario_id' => $u['id'], 'estado' => 'ABIERTA'])->get()->getRowArray();
        }

        return $db->table('sesiones_caja')->where('id', $db->insertID())->get()->getRowArray();
    }
}
