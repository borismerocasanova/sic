<?php

namespace App\Services;

use App\Libraries\Sri\CalculadoraVenta;
use App\Libraries\Sri\ClaveAcceso;
use App\Libraries\Sri\RetencionXml;
use CodeIgniter\Database\BaseConnection;

/**
 * Retenciones en la fuente (renta e IVA) sobre las facturas de proveedores. Solo si la empresa es agente de retención.
 * Una transacción tiene a lo sumo una retención vigente; para corregirla se anula y se emite otra.
 */
class RetencionService
{
    /** Tabla 5 del SRI (ATS): sustento tributario. */
    public const SUSTENTOS = [
        '01' => 'Crédito tributario para declaración de IVA (servicios y bienes distintos de inventarios y activos fijos)',
        '02' => 'Costo o gasto para declaración de IR (servicios y bienes distintos de inventarios y activos fijos)',
        '03' => 'Activo fijo - crédito tributario para declaración de IVA',
        '04' => 'Activo fijo - costo o gasto para declaración de IR',
        '06' => 'Inventario - crédito tributario para declaración de IVA',
        '07' => 'Inventario - costo o gasto para declaración de IR',
    ];

    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    private static function error(string $m, int $code = 422): \DomainException
    {
        return new \DomainException($m, $code);
    }

    private function empresa(): array
    {
        return $this->db->table('empresa')->where('id', 1)->get()->getRowArray();
    }

    /** Datos para armar el formulario: bases, sustento y conceptos sugeridos. */
    public function sugerir(int $transId): array
    {
        $t = $this->db->table('transacciones_proveedor')->where('id', $transId)->get()->getRowArray();
        if (! $t) {
            throw self::error('Transacción no encontrada.', 404);
        }
        $emp  = $this->empresa();
        $vig  = $this->db->table('retenciones')->where(['transaccion_id' => $transId, 'estado' => 'EMITIDA'])->countAllResults();
        $motivo = ! trim((string) ($emp['agente_retencion'] ?? '')) ? 'La empresa no está registrada como agente de retención (Empresa y SRI › Agente de retención).'
            : ($t['estado'] !== 'REGISTRADA' ? 'La transacción está anulada.' : (! $t['documento_id'] ? 'La transacción no tiene una factura vigente.' : ($vig ? 'Ya tiene una retención vigente. Anúlela para emitir otra.' : null)));
        $paraBien = $t['tipo'] === 'COMPRA' ? 'BIEN' : 'SERVICIO';
        $conceptos = $this->db->table('retencion_conceptos')->where('activo', 1)->orderBy('impuesto')->orderBy('codigo')->get()->getResultArray();
        $sug = static fn (string $imp) => array_values(array_filter($conceptos, fn ($c) => $c['impuesto'] === $imp && $c['sugerido_para'] === $paraBien))[0] ?? null;

        return [
            'es_agente' => (bool) trim((string) ($emp['agente_retencion'] ?? '')), 'permitida' => $motivo === null, 'motivo_no_permitida' => $motivo,
            'base_renta' => (float) $t['total_sin_impuestos'], 'base_iva' => (float) $t['total_iva'],
            'saldo' => round((float) $t['importe_total'] - (float) $t['pagado'] - (float) $t['retenido'], 2),
            'cod_sustento' => $t['tipo'] === 'COMPRA' ? '06' : '01', 'sustentos' => self::SUSTENTOS,
            'conceptos' => $conceptos, 'sugerido_renta' => $sug('RENTA'), 'sugerido_iva' => ((float) $t['total_iva'] > 0 ? $sug('IVA') : null),
        ];
    }

    /**
     * @param array $in cod_sustento, lineas: [{impuesto: RENTA|IVA, concepto_id, base_imponible}]
     */
    public function emitir(int $transId, array $in, array $usuario): array
    {
        $this->db->transException(true)->transStart();
        try {
            $id = $this->persistir($transId, $in, $usuario);
            $this->db->transComplete();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return $this->obtener($id);
    }

    private function persistir(int $transId, array $in, array $usuario): int
    {
        $emp = $this->empresa();
        if (! trim((string) ($emp['agente_retencion'] ?? ''))) {
            throw self::error('La empresa no está registrada como agente de retención.');
        }
        $t = $this->db->query('SELECT * FROM transacciones_proveedor WHERE id = ? FOR UPDATE', [$transId])->getRowArray();
        if (! $t || $t['estado'] !== 'REGISTRADA' || ! $t['documento_id']) {
            throw self::error('La transacción no admite retención (está anulada o sin factura).', 409);
        }
        if ($this->db->table('retenciones')->where(['transaccion_id' => $transId, 'estado' => 'EMITIDA'])->countAllResults()) {
            throw self::error('La transacción ya tiene una retención vigente. Anúlela para emitir otra.', 409);
        }
        $doc  = $this->db->table('documentos_proveedor')->where('id', $t['documento_id'])->get()->getRowArray();
        $prov = $this->db->table('proveedores')->where('id', $t['proveedor_id'])->get()->getRowArray();
        $sust = (string) ($in['cod_sustento'] ?? '');
        if (! isset(self::SUSTENTOS[$sust])) {
            throw self::error('Seleccione el sustento tributario.');
        }
        if (empty($in['lineas']) || ! is_array($in['lineas'])) {
            throw self::error('Indique al menos un concepto de retención.');
        }

        $detalles = [];
        $baseRenta = $baseIva = $total = 0.0;
        foreach ($in['lineas'] as $i => $l) {
            $n = $i + 1;
            $c = $this->db->table('retencion_conceptos')->where(['id' => (int) ($l['concepto_id'] ?? 0), 'activo' => 1])->get()->getRowArray();
            if (! $c) {
                throw self::error("Línea {$n}: seleccione el concepto de retención.");
            }
            $base = CalculadoraVenta::r2((float) ($l['base_imponible'] ?? 0));
            if ($base <= 0) {
                throw self::error("Línea {$n}: la base imponible debe ser mayor a cero.");
            }
            $valor = CalculadoraVenta::r2($base * (float) $c['porcentaje'] / 100);
            if ($c['impuesto'] === 'RENTA') {
                $baseRenta = CalculadoraVenta::r2($baseRenta + $base);
            } else {
                $baseIva = CalculadoraVenta::r2($baseIva + $base);
            }
            $total = CalculadoraVenta::r2($total + $valor);
            $detalles[] = ['impuesto' => $c['impuesto'], 'codigo' => $c['codigo'], 'concepto' => $c['nombre'], 'base_imponible' => $base, 'porcentaje' => (float) $c['porcentaje'], 'valor_retenido' => $valor];
        }
        if ($baseRenta > (float) $t['total_sin_impuestos'] + 0.001) {
            throw self::error(sprintf('La base de renta ($%.2f) supera el subtotal de la factura ($%.2f).', $baseRenta, $t['total_sin_impuestos']));
        }
        if ($baseIva > (float) $t['total_iva'] + 0.001) {
            throw self::error(sprintf('La base de IVA ($%.2f) supera el IVA de la factura ($%.2f).', $baseIva, $t['total_iva']));
        }
        $saldo = round((float) $t['importe_total'] - (float) $t['pagado'] - (float) $t['retenido'], 2);
        if ($total > $saldo + 0.001) {
            throw self::error(sprintf('La retención ($%.2f) supera el saldo por pagar ($%.2f). Anule pagos si corresponde.', $total, $saldo));
        }

        // Punto de emisión: el del usuario si es de la agencia de la transacción; si no, el primero activo de esa agencia
        $punto = null;
        if (! empty($usuario['punto_emision_id'])) {
            $punto = $this->db->table('puntos_emision')->where(['id' => $usuario['punto_emision_id'], 'establecimiento_id' => $t['establecimiento_id'], 'activo' => 1])->get()->getRowArray();
        }
        $punto ??= $this->db->table('puntos_emision')->where(['establecimiento_id' => $t['establecimiento_id'], 'activo' => 1])->orderBy('codigo')->get()->getRowArray();
        if (! $punto) {
            throw self::error('La agencia de la transacción no tiene un punto de emisión activo.', 409);
        }
        $est = $this->db->table('establecimientos')->where('id', $punto['establecimiento_id'])->get()->getRowArray();
        $sec = $this->db->query('SELECT id, ultimo FROM secuenciales WHERE punto_emision_id = ? AND tipo_comprobante = ? FOR UPDATE', [$punto['id'], RetencionXml::TIPO])->getRowArray();
        if (! $sec) {
            $this->db->table('secuenciales')->insert(['punto_emision_id' => $punto['id'], 'tipo_comprobante' => RetencionXml::TIPO, 'ultimo' => 0]);
            $sec = ['id' => $this->db->insertID(), 'ultimo' => 0];
        }
        $nuevo = (int) $sec['ultimo'] + 1;
        $this->db->table('secuenciales')->where('id', $sec['id'])->update(['ultimo' => $nuevo]);
        $secuencial = str_pad((string) $nuevo, 9, '0', STR_PAD_LEFT);
        $ahora = date('Y-m-d H:i:s');

        $cab = [
            'transaccion_id' => $transId, 'documento_id' => (int) $doc['id'], 'proveedor_id' => (int) $prov['id'], 'usuario_id' => $usuario['id'],
            'punto_emision_id' => (int) $punto['id'], 'establecimiento' => $est['codigo'], 'punto_emision' => $punto['codigo'], 'secuencial' => $secuencial,
            'numero' => "{$est['codigo']}-{$punto['codigo']}-{$secuencial}", 'fecha_emision' => $ahora, 'periodo_fiscal' => date('m/Y'), 'cod_sustento' => $sust,
            'total_retenido' => $total, 'estado' => 'EMITIDA', 'created_at' => $ahora, 'updated_at' => $ahora,
        ];
        $this->db->table('retenciones')->insert($cab);
        $retId = (int) $this->db->insertID();
        foreach ($detalles as $d) {
            $this->db->table('retencion_detalles')->insert(['retencion_id' => $retId] + $d);
        }
        $this->db->table('transacciones_proveedor')->where('id', $transId)->update(['retenido' => round((float) $t['retenido'] + $total, 2), 'updated_at' => $ahora]);

        // Impuestos del documento sustento, agrupados por tarifa
        $grupos = [];
        foreach ($this->db->table('documento_proveedor_lineas')->where('documento_id', $doc['id'])->get()->getResultArray() as $l) {
            $k = $l['codigo_porcentaje'];
            $grupos[$k] ??= ['codigo_porcentaje' => $k, 'tarifa' => (float) $l['tarifa'], 'base' => 0.0, 'valor' => 0.0];
            $grupos[$k]['base']  = CalculadoraVenta::r2($grupos[$k]['base'] + (float) $l['base_imponible']);
            $grupos[$k]['valor'] = CalculadoraVenta::r2($grupos[$k]['valor'] + (float) $l['valor_iva']);
        }
        $clave = ClaveAcceso::generar(new \DateTimeImmutable($ahora), RetencionXml::TIPO, $emp['ruc'], (int) $emp['ambiente'], $est['codigo'], $punto['codigo'], $secuencial, (int) $emp['tipo_emision']);
        $xml = (new RetencionXml())->generar($emp, $cab, $prov, [
            'numero' => $doc['numero'], 'fecha_emision' => $doc['fecha_emision'], 'fecha_registro' => substr((string) $t['created_at'], 0, 10) ?: $doc['fecha_emision'],
            'autorizacion' => $doc['clave_acceso'] ?: $doc['numero_autorizacion'], 'total_sin_impuestos' => $doc['total_sin_impuestos'], 'importe_total' => $doc['importe_total'],
            'impuestos' => array_values($grupos),
        ], $detalles, $clave, (string) ($est['direccion'] ?? $emp['direccion_matriz']), $est['nombre_comercial'] ?? null);
        $this->db->table('comprobantes_electronicos')->insert([
            'venta_id' => null, 'tipo_comprobante' => RetencionXml::TIPO, 'retencion_id' => $retId, 'clave_acceso' => $clave, 'ambiente' => $emp['ambiente'],
            'estado' => 'PENDIENTE', 'xml_generado' => $xml, 'created_at' => $ahora, 'updated_at' => $ahora,
        ]);
        $this->evento($transId, (int) $doc['id'], 'RETENCION', sprintf('Retención %s por $%.2f', $cab['numero'], $total), $usuario);

        return $retId;
    }

    /**
     * Anula la retención en el sistema y libera el valor retenido en la cuenta por pagar.
     * Si ya fue autorizada por el SRI, además debe anularse en el portal del SRI (aviso `anular_en_sri`).
     */
    public function anular(int $retId, string $motivo, array $usuario): array
    {
        $motivo = trim($motivo);
        if ($motivo === '') {
            throw self::error('Indique el motivo.');
        }
        $this->db->transException(true)->transStart();
        try {
            $this->anularInterno($retId, $motivo, $usuario);
            $this->db->transComplete();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return $this->obtener($retId);
    }

    /** Debe llamarse dentro de una transacción. */
    public function anularInterno(int $retId, string $motivo, array $usuario): void
    {
        $r = $this->db->query('SELECT * FROM retenciones WHERE id = ? FOR UPDATE', [$retId])->getRowArray();
        if (! $r) {
            throw self::error('Retención no encontrada.', 404);
        }
        if ($r['estado'] !== 'EMITIDA') {
            throw self::error('La retención ya está anulada.', 409);
        }
        $t = $this->db->query('SELECT * FROM transacciones_proveedor WHERE id = ? FOR UPDATE', [$r['transaccion_id']])->getRowArray();
        $ahora = date('Y-m-d H:i:s');
        $this->db->table('retenciones')->where('id', $retId)->update(['estado' => 'ANULADA', 'motivo_anulacion' => mb_substr($motivo, 0, 300), 'updated_at' => $ahora]);
        $this->db->table('transacciones_proveedor')->where('id', $t['id'])->update(['retenido' => max(0, round((float) $t['retenido'] - (float) $r['total_retenido'], 2)), 'updated_at' => $ahora]);
        $this->evento((int) $t['id'], (int) $r['documento_id'], 'RETENCION_ANULADA', "Retención {$r['numero']} anulada. Motivo: {$motivo}", $usuario);
    }

    public function obtener(int $id): ?array
    {
        $r = $this->db->table('retenciones r')->select('r.*, p.razon_social AS proveedor, p.identificacion, d.numero AS factura, ce.estado AS estado_sri, ce.clave_acceso, ce.numero_autorizacion, ce.mensajes, ce.id AS comprobante_id')
            ->join('proveedores p', 'p.id = r.proveedor_id')->join('documentos_proveedor d', 'd.id = r.documento_id')->join('comprobantes_electronicos ce', 'ce.retencion_id = r.id', 'left')->where('r.id', $id)->get()->getRowArray();
        if (! $r) {
            return null;
        }
        $r['detalles'] = $this->db->table('retencion_detalles')->where('retencion_id', $id)->orderBy('id')->get()->getResultArray();
        $r['anular_en_sri'] = $r['estado'] === 'ANULADA' && $r['estado_sri'] === 'AUTORIZADO';

        return $r;
    }

    private function evento(int $transId, ?int $docId, string $accion, string $detalle, array $usuario): void
    {
        $this->db->table('transaccion_eventos')->insert([
            'transaccion_id' => $transId, 'documento_id' => $docId, 'accion' => $accion, 'detalle' => mb_substr($detalle, 0, 500),
            'usuario_id' => $usuario['id'] ?? null, 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }
}
