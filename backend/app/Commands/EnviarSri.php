<?php

namespace App\Commands;

use App\Libraries\FirmaElectronica;
use App\Services\EnvioSriService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

/**
 * Firma y envía al SRI los comprobantes pendientes (facturas, notas de crédito, guías, retenciones) hasta autorizarlos.
 *
 *   php spark sic:enviar-sri
 *
 * Se ejecuta solo: tras emitir un documento (en segundo plano) y cada minuto desde el cron como respaldo:
 *   * * * * * cd /ruta/backend && php spark sic:enviar-sri >> writable/logs/sri-cron.log 2>&1
 *
 * Solo reintenta los que no llegaron a un resultado definitivo (PENDIENTE, FIRMADO, RECIBIDO). Los DEVUELTO, NO_AUTORIZADO o con
 * ERROR requieren corregir el documento y se reenvían a mano desde Comprobantes electrónicos. Un solo proceso a la vez (bloqueo).
 */
class EnviarSri extends BaseCommand
{
    protected $group       = 'sic';
    protected $name        = 'sic:enviar-sri';
    protected $description = 'Envía al SRI los comprobantes electrónicos pendientes.';
    protected $usage       = 'sic:enviar-sri';

    private const MAX_INTENTOS = 12;
    private const MAX_POR_CORRIDA = 60;

    public function run(array $params)
    {
        if (! EnvioSriService::automatico()) {
            return; // envío manual: solo se envía desde Comprobantes electrónicos
        }
        $lock = fopen(WRITEPATH . 'sri-envio.lock', 'c');
        if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
            return; // ya hay otro envío en curso
        }
        $f = FirmaElectronica::estado();
        if (! ($f['cargada'] ?? false) || ! ($f['vigente'] ?? false)) {
            CLI::write('Sin firma electrónica vigente: no se envía nada.', 'yellow');

            return;
        }

        $db  = db_connect();
        $svc = new EnvioSriService();
        $n   = 0;
        $ok  = 0;
        $vistos = [];
        while ($n < self::MAX_POR_CORRIDA) {
            $q = $db->table('comprobantes_electronicos ce')->select('ce.id')
                ->join('ventas v', 'v.id = ce.venta_id', 'left')->join('retenciones r', 'r.id = ce.retencion_id', 'left')->join('guias_remision gr', 'gr.id = ce.guia_remision_id', 'left')
                ->whereIn('ce.estado', ['PENDIENTE', 'FIRMADO', 'RECIBIDO'])->where('ce.intentos <', self::MAX_INTENTOS)
                ->where("COALESCE(v.estado, r.estado, gr.estado, 'EMITIDA') = 'EMITIDA'", null, false)
                ->groupStart()->where('ce.ultimo_envio', null)->orWhere('ce.ultimo_envio <', date('Y-m-d H:i:s', time() - 120))->groupEnd();
            if ($vistos) {
                $q->whereNotIn('ce.id', $vistos);
            }
            $row = $q->orderBy('ce.id')->limit(1)->get()->getRowArray();
            if (! $row) {
                break;
            }
            $vistos[] = (int) $row['id'];
            $n++;
            try {
                $r = $svc->enviar((int) $row['id']);
                $ok += $r['estado'] === 'AUTORIZADO' ? 1 : 0;
                CLI::write("{$r['numero']}: {$r['estado']}");
            } catch (\Throwable $e) {
                CLI::write("Comprobante {$row['id']}: {$e->getMessage()}", 'red');
            }
        }
        if ($n) {
            CLI::write("Procesados {$n}, autorizados {$ok}.");
        }
        flock($lock, LOCK_UN);
    }
}
