<?php

namespace App\Services;

use App\Libraries\FirmaElectronica;
use App\Libraries\Sri\ClienteSri;
use App\Libraries\Sri\XadesBes;
use CodeIgniter\Database\BaseConnection;

/**
 * Firma el XML de una factura y lo tramita en el SRI (recepción → autorización).
 * Es idempotente: se puede repetir sobre un comprobante RECIBIDO para consultar su autorización.
 */
class EnvioSriService
{
    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    /**
     * Lanza `sic:enviar-sri` en segundo plano (no hace esperar al usuario). Si no se puede lanzar, el cron lo envía en el minuto siguiente.
     * Solo si el envío es automático (Configuración › Empresa › SRI); en modo manual no hace nada.
     */
    public static function automatico(): bool
    {
        return (int) (db_connect()->table('empresa')->select('sri_envio_automatico')->where('id', 1)->get()->getRow('sri_envio_automatico') ?? 1) === 1;
    }

    public static function enSegundoPlano(): void
    {
        if (! self::automatico() || ! function_exists('exec') || ! is_file(ROOTPATH . 'spark')) {
            return;
        }
        $php = (PHP_SAPI === 'cli' ? PHP_BINARY : (PHP_BINDIR . '/php'));
        if (! is_executable($php)) {
            $php = 'php';
        }
        try {
            @exec('cd ' . escapeshellarg(rtrim(ROOTPATH, '/')) . ' && nohup ' . escapeshellarg($php) . ' spark sic:enviar-sri > /dev/null 2>&1 &');
        } catch (\Throwable $e) {
            log_message('error', 'No se pudo lanzar el envío al SRI: {m}', ['m' => $e->getMessage()]);
        }
    }

    /** @return array{id: int, numero: string, estado: string, mensajes: list<array>, error?: string} */
    public function enviar(int $comprobanteId): array
    {
        $c = $this->db->table('comprobantes_electronicos ce')->select("ce.*, COALESCE(v.numero, nc.numero, r.numero, gr.numero) AS numero, COALESCE(v.estado, r.estado, gr.estado, 'EMITIDA') AS venta_estado")
            ->join('ventas v', 'v.id = ce.venta_id', 'left')->join('notas_credito nc', 'nc.id = ce.nota_credito_id', 'left')->join('retenciones r', 'r.id = ce.retencion_id', 'left')->join('guias_remision gr', 'gr.id = ce.guia_remision_id', 'left')->where('ce.id', $comprobanteId)->get()->getRowArray();
        if (! $c) {
            throw new \DomainException('Comprobante no encontrado.');
        }
        $res = fn (string $estado, array $m = [], ?string $error = null) => ['id' => $comprobanteId, 'numero' => $c['numero'], 'estado' => $estado, 'mensajes' => $m] + ($error ? ['error' => $error] : []);
        if ($c['estado'] === 'AUTORIZADO') {
            return $res('AUTORIZADO');
        }
        if ($c['venta_estado'] !== 'EMITIDA') {
            throw new \DomainException("El comprobante {$c['numero']} está anulado: no se envía al SRI.");
        }

        $ahora = date('Y-m-d H:i:s');
        $upd   = ['intentos' => (int) $c['intentos'] + 1, 'ultimo_envio' => $ahora, 'updated_at' => $ahora];
        $sri   = new ClienteSri((int) $c['ambiente']);

        try {
            // 1) Firma (una sola vez: el XML firmado se conserva para reintentos)
            $firmado = $c['xml_firmado'];
            if (! $firmado) {
                $p       = FirmaElectronica::cargar();
                $firmado = XadesBes::firmar((string) $c['xml_generado'], $p['cert'], $p['pkey']);
                $upd['xml_firmado'] = $firmado;
                $upd['estado']      = 'FIRMADO';
            }

            // 2) Recepción (si ya fue recibido, solo se consulta la autorización)
            if ($c['estado'] !== 'RECIBIDO') {
                $r = $sri->recepcion($firmado);
                // 43 = «clave de acceso registrada»: el SRI ya lo tiene, se consulta su autorización
                $yaRegistrada = (bool) array_filter($r['mensajes'], fn ($m) => ($m['identificador'] ?? '') === '43');
                if ($r['estado'] !== 'RECIBIDA' && ! $yaRegistrada) {
                    $upd += ['estado' => 'DEVUELTO', 'mensajes' => json_encode($r['mensajes'], JSON_UNESCAPED_UNICODE)];
                    $this->db->table('comprobantes_electronicos')->update($upd, ['id' => $comprobanteId]);

                    return $res('DEVUELTO', $r['mensajes']);
                }
                $upd['estado'] = 'RECIBIDO';
            }

            // 3) Autorización (el SRI puede tardar unos segundos)
            $a = ['estado' => 'EN PROCESO', 'mensajes' => []];
            for ($i = 0; $i < 3; $i++) {
                $a = $sri->autorizacion($c['clave_acceso']);
                if ($a['estado'] !== 'EN PROCESO') {
                    break;
                }
                sleep(2);
            }
            $upd['mensajes'] = $a['mensajes'] ? json_encode($a['mensajes'], JSON_UNESCAPED_UNICODE) : null;
            if ($a['estado'] === 'AUTORIZADO') {
                $upd += [
                    'estado' => 'AUTORIZADO', 'numero_autorizacion' => $a['numero'] ?: $c['clave_acceso'],
                    'fecha_autorizacion' => $a['fecha'] ? date('Y-m-d H:i:s', strtotime($a['fecha'])) : $ahora,
                    'xml_autorizado' => $this->envolver($a, $firmado),
                ];
            } elseif (str_starts_with($a['estado'], 'NO AUTORIZADO') || $a['estado'] === 'RECHAZADA') {
                $upd['estado'] = 'NO_AUTORIZADO';
            }
            $this->db->table('comprobantes_electronicos')->update($upd, ['id' => $comprobanteId]);

            return $res($upd['estado'] ?? $c['estado'], $a['mensajes']);
        } catch (\DomainException $e) { // firma ausente/ilegible, XML inválido
            $this->db->table('comprobantes_electronicos')->update($upd + ['estado' => 'ERROR', 'mensajes' => json_encode([['mensaje' => $e->getMessage(), 'tipo' => 'ERROR']], JSON_UNESCAPED_UNICODE)], ['id' => $comprobanteId]);

            return $res('ERROR', [], $e->getMessage());
        } catch (\Throwable $e) { // sin comunicación con el SRI: el estado no cambia, se reintenta luego
            log_message('error', 'Envío SRI {n}: {m}', ['n' => $c['numero'], 'm' => $e->getMessage()]);
            $this->db->table('comprobantes_electronicos')->update($upd + ['mensajes' => json_encode([['mensaje' => $e->getMessage(), 'tipo' => 'ERROR']], JSON_UNESCAPED_UNICODE)], ['id' => $comprobanteId]);

            return $res($upd['estado'] ?? $c['estado'], [], $e->getMessage());
        }
    }

    /** Documento «autorizacion» con el comprobante firmado dentro (formato que entrega el SRI). */
    private function envolver(array $a, string $firmado): string
    {
        $x = static fn (string $s) => htmlspecialchars($s, ENT_XML1);

        return '<?xml version="1.0" encoding="UTF-8"?><autorizacion><estado>AUTORIZADO</estado><numeroAutorizacion>' . $x((string) $a['numero'])
            . '</numeroAutorizacion><fechaAutorizacion>' . $x((string) $a['fecha']) . '</fechaAutorizacion><ambiente>' . $x((string) $a['ambiente'])
            . '</ambiente><comprobante><![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', preg_replace('/^<\?xml[^>]*\?>\s*/', '', $firmado)) . ']]></comprobante></autorizacion>';
    }
}
