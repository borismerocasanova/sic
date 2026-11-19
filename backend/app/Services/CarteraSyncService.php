<?php

namespace App\Services;

use App\Libraries\Sri\Identificacion;
use App\Libraries\Sri\LectorFactura;
use CodeIgniter\Database\BaseConnection;

/**
 * Carga de cartera desde el sistema anterior: cupos de crédito por cliente y facturas a crédito con su saldo vigente.
 * Es idempotente: repetir la carga actualiza lo ya cargado (mientras SIC no haya registrado cobros sobre esa cuenta).
 */
class CarteraSyncService
{
    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    private static function fecha(mixed $v): ?string
    {
        $v = trim((string) $v);
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $v, $m)) {
            $v = "{$m[3]}-{$m[2]}-{$m[1]}";
        }

        return preg_match('/^\d{4}-\d{2}-\d{2}/', $v) && strtotime($v) ? date('Y-m-d', strtotime($v)) : null;
    }

    /** Cliente por identificación; se crea si no existe (con los datos que llegan) o se completan datos vacíos. */
    private function cliente(array $it, bool $simular): ?int
    {
        $ident = trim((string) ($it['identificacion'] ?? ''));
        if ($ident === '') {
            throw new \DomainException('Falta la identificación del cliente.');
        }
        $c = $this->db->table('clientes')->select('id')->where('identificacion', $ident)->get()->getRowArray();
        if ($c) {
            return (int) $c['id'];
        }
        $nombre = mb_strtoupper(trim((string) ($it['razon_social'] ?? '')));
        if ($nombre === '') {
            throw new \DomainException("El cliente {$ident} no existe en SIC: envíe su razon_social para crearlo.");
        }
        if ($simular) {
            return null;
        }
        $tipo = (string) ($it['tipo_identificacion'] ?? '');
        if (! in_array($tipo, ['04', '05', '06', '08'], true)) {
            $tipo = strlen($ident) === 13 ? '04' : (strlen($ident) === 10 ? '05' : '06');
        }
        $ahora = date('Y-m-d H:i:s');
        $this->db->table('clientes')->insert([
            'tipo_identificacion' => $tipo, 'identificacion' => $ident, 'razon_social' => mb_substr($nombre, 0, 300),
            'direccion' => mb_substr(trim((string) ($it['direccion'] ?? '')), 0, 300) ?: null, 'email' => filter_var($it['email'] ?? '', FILTER_VALIDATE_EMAIL) ? strtolower($it['email']) : null,
            'telefono' => mb_substr(trim((string) ($it['telefono'] ?? '')), 0, 30) ?: null, 'created_at' => $ahora, 'updated_at' => $ahora,
        ]);

        return (int) $this->db->insertID();
    }

    /**
     * Cupo de crédito de un cliente: identificacion, limite_credito, plazo_dias?, credito_activo? (por defecto 1 si hay límite), bloqueado?
     *
     * @return array{referencia: string, resultado: string, mensaje?: string}
     */
    public function cupo(array $it, bool $simular): array
    {
        $ref = (string) ($it['identificacion'] ?? '');
        try {
            $id = $this->cliente($it, $simular);
            $limite = round((float) ($it['limite_credito'] ?? $it['monto'] ?? -1), 2);
            if ($limite < 0) {
                throw new \DomainException('Falta limite_credito (monto del crédito asignado).');
            }
            $upd = [
                'limite_credito' => $limite, 'credito_activo' => (int) filter_var($it['credito_activo'] ?? ($limite > 0), FILTER_VALIDATE_BOOLEAN),
                'plazo_credito_dias' => max(0, min(365, (int) ($it['plazo_dias'] ?? 30))), 'updated_at' => date('Y-m-d H:i:s'),
            ];
            if (array_key_exists('bloqueado', $it)) {
                $upd['credito_bloqueado'] = (int) filter_var($it['bloqueado'], FILTER_VALIDATE_BOOLEAN);
            }
            if (! $simular) {
                $this->db->table('clientes')->where('id', $id)->update($upd);
            }

            return ['referencia' => $ref, 'resultado' => 'actualizado'];
        } catch (\DomainException $e) {
            return ['referencia' => $ref, 'resultado' => 'error', 'mensaje' => $e->getMessage()];
        }
    }

    /**
     * Factura a crédito con saldo vigente. Campos: identificacion (+ razon_social si el cliente no existe), numero, fecha_emision, saldo,
     * total_credito? (monto del crédito; por defecto el total de la factura o el saldo), total_factura?, vencimiento? | plazo_dias?,
     * establecimiento? (código), clave_acceso?, referencia? (id en el sistema de origen), xml? (comprobante: completa los datos que falten).
     *
     * @return array{referencia: string, resultado: string, mensaje?: string}
     */
    public function cuenta(array $it, bool $simular): array
    {
        $ref = (string) ($it['referencia'] ?? $it['numero'] ?? '');
        try {
            $xmlTxt = trim((string) ($it['xml'] ?? ''));
            $xml = null;
            if ($xmlTxt !== '') {
                if (strlen($xmlTxt) > 2_000_000) {
                    throw new \DomainException('El XML supera 2 MB.');
                }
                $xml = LectorFactura::leer($xmlTxt);
                $it['numero']         = $it['numero'] ?? $xml['numero'];
                $it['clave_acceso']   = $it['clave_acceso'] ?? $xml['clave_acceso'];
                $it['fecha_emision']  = $it['fecha_emision'] ?? $xml['fecha_emision'];
                $it['total_factura']  = $it['total_factura'] ?? $xml['totales']['importe_total'];
                $it['identificacion'] = $it['identificacion'] ?? $xml['comprador']['identificacion'];
                $it['razon_social']   = $it['razon_social'] ?? $xml['comprador']['razon_social'];
                $it['direccion']      = $it['direccion'] ?? $xml['comprador']['direccion'];
            }
            $numero = trim((string) ($it['numero'] ?? ''));
            if (! preg_match('/^\d{3}-\d{3}-\d{9}$/', $numero)) {
                throw new \DomainException('El número de factura debe tener el formato 001-001-000000123.');
            }
            $ref = (string) ($it['referencia'] ?? $numero);
            $emision = self::fecha($it['fecha_emision'] ?? null);
            if (! $emision) {
                throw new \DomainException('Falta fecha_emision (AAAA-MM-DD).');
            }
            if (! isset($it['saldo']) || ! is_numeric($it['saldo']) || (float) $it['saldo'] < 0) {
                throw new \DomainException('Falta el saldo vigente (saldo).');
            }
            $saldo = round((float) $it['saldo'], 2);
            $totalFactura = isset($it['total_factura']) && is_numeric($it['total_factura']) ? round((float) $it['total_factura'], 2) : null;
            $total = round((float) ($it['total_credito'] ?? $totalFactura ?? $saldo), 2);
            if ($saldo > $total + 0.004) {
                throw new \DomainException('El saldo vigente no puede superar el monto del crédito.');
            }
            $venc = self::fecha($it['vencimiento'] ?? null);
            $plazo = $venc ? max(0, (int) round((strtotime($venc) - strtotime($emision)) / 86400)) : max(0, (int) ($it['plazo_dias'] ?? 30));
            $venc ??= date('Y-m-d', strtotime("{$emision} +{$plazo} days"));
            $clave = trim((string) ($it['clave_acceso'] ?? '')) ?: null;
            if ($clave && ! preg_match('/^\d{49}$/', $clave)) {
                throw new \DomainException('La clave de acceso debe tener 49 dígitos.');
            }
            $cod = trim((string) ($it['establecimiento'] ?? '')) ?: substr($numero, 0, 3); // por defecto, el del número de factura
            $cod = str_pad(ltrim($cod, '0') === '' ? '0' : ltrim($cod, '0'), 3, '0', STR_PAD_LEFT);
            $estab = $this->db->table('establecimientos')->select('id')->where('codigo', $cod)->get()->getRowArray()['id'] ?? null;

            $clienteId = $this->cliente($it, $simular);

            // ¿La factura ya existe en SIC?
            $venta = $this->db->query("SELECT v.id FROM ventas v LEFT JOIN comprobantes_electronicos ce ON ce.venta_id = v.id WHERE v.estado = 'EMITIDA' AND (v.numero = ?" . ($clave ? ' OR ce.clave_acceso = ?' : '') . ') LIMIT 1', $clave ? [$numero, $clave] : [$numero])->getRowArray();
            $ventaId = $venta ? (int) $venta['id'] : null;
            if ($ventaId && $this->db->table('cuentas_por_cobrar')->where('venta_id', $ventaId)->where('estado <>', 'ANULADA')->where('origen', 'SISTEMA')->countAllResults()) {
                throw new \DomainException("La factura {$numero} ya tiene su cuenta por cobrar en SIC.");
            }

            $fila = [
                'venta_id' => $ventaId, 'cliente_id' => $clienteId, 'origen' => 'MIGRADA', 'referencia_externa' => mb_substr($ref, 0, 80), 'numero_documento' => $numero, 'clave_acceso' => $clave,
                'fecha' => $emision, 'fecha_emision' => $emision, 'plazo_dias' => $plazo, 'vencimiento' => $venc, 'total' => $total, 'total_original' => $totalFactura ?? $total,
                'cobrado_inicial' => round($total - $saldo, 2), 'establecimiento_id' => $estab, 'updated_at' => date('Y-m-d H:i:s'),
            ];
            if ($xmlTxt !== '') {
                $fila['xml_comprobante'] = $xmlTxt;
            }

            $ex = $clienteId ? $this->db->table('cuentas_por_cobrar')->where(['cliente_id' => $clienteId, 'referencia_externa' => $fila['referencia_externa']])->get()->getRowArray() : null;
            if ($ex) {
                if ($this->db->table('cobros_cliente')->where(['cuenta_id' => $ex['id'], 'estado' => 'REGISTRADO'])->countAllResults()) {
                    return ['referencia' => $ref, 'resultado' => 'sin_cambios', 'mensaje' => 'SIC ya registró cobros sobre esta cuenta: no se modifica.'];
                }
                $fila['cobrado'] = $fila['cobrado_inicial'];
                $fila['estado']  = $saldo <= 0.004 ? 'PAGADA' : 'PENDIENTE';
                if (! $simular) {
                    $this->db->table('cuentas_por_cobrar')->where('id', $ex['id'])->update($fila);
                }

                return ['referencia' => $ref, 'resultado' => 'actualizado'];
            }
            $fila += ['cobrado' => $fila['cobrado_inicial'], 'estado' => $saldo <= 0.004 ? 'PAGADA' : 'PENDIENTE', 'created_at' => date('Y-m-d H:i:s')];
            if (! $simular) {
                $this->db->table('cuentas_por_cobrar')->insert($fila);
            }

            return ['referencia' => $ref, 'resultado' => 'creado'];
        } catch (\DomainException $e) {
            return ['referencia' => $ref, 'resultado' => 'error', 'mensaje' => $e->getMessage()];
        }
    }
}
