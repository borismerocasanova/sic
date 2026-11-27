<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/**
 * Anexo Transaccional Simplificado (ATS) del SRI: informe mensual de compras, ventas, retenciones y comprobantes anulados.
 *
 * `calcular()` arma los datos del mes desde las tablas del sistema (vista previa + advertencias) y `xml()` los serializa en el
 * formato del DIMM Formularios (`<iva>`). El archivo debe contrastarse con la ficha técnica y el XSD vigentes del SRI antes de
 * cargarlo en producción (se recomienda abrirlo una vez en el DIMM para validarlo).
 *
 * Criterios:
 *  - Compras: transacciones REGISTRADAS del mes (por fecha de registro) con su factura y su retención emitida.
 *  - Ventas: facturas EMITIDAS del mes agrupadas por cliente (consumidor final consolidado) y notas de crédito (tipo 04);
 *    las retenciones recibidas se asignan al mes de la factura que cobran.
 *  - Anulados: facturas anuladas en el mes y retenciones anuladas en el mes, un renglón por comprobante.
 */
class AtsService
{
    private BaseConnection $db;

    /** Código IVA del SRI por tipo de retención (tabla de conceptos de IVA) → etiqueta del ATS. */
    private const RET_IVA = ['9' => 'valRetBien10', '10' => 'valRetServ20', '1' => 'valorRetBienes', '11' => 'valRetServ50', '2' => 'valorRetServicios', '3' => 'valRetServ100'];
    /** Tipo de documento del proveedor del sistema → tabla 4 del ATS. */
    private const TIPO_COMPROBANTE = ['01' => '01', '02' => '02', '03' => '03'];

    public function __construct()
    {
        $this->db = db_connect();
    }

    private static function error(string $m, int $code = 422): \DomainException
    {
        return new \DomainException($m, $code);
    }

    private static function d(float|string|null $v): string
    {
        return number_format((float) $v, 2, '.', '');
    }

    private static function fecha(?string $f): string
    {
        return $f ? date('d/m/Y', strtotime($f)) : '';
    }

    /** Tipo de identificación del proveedor del sistema → ATS (01 RUC, 02 cédula, 03 pasaporte/exterior). */
    private static function tpProveedor(string $t): string
    {
        return match ($t) { '04' => '01', '05' => '02', default => '03' };
    }

    /** Tipo de identificación del cliente del sistema → ATS (04 RUC, 05 cédula, 06 pasaporte/exterior, 07 consumidor final). */
    private static function tpCliente(string $t): string
    {
        return match ($t) { '04' => '04', '05' => '05', '07' => '07', default => '06' };
    }

    /** Separa «001-002-000000123» en [est, pto, secuencial]. */
    private static function partes(string $numero): array
    {
        $p = explode('-', $numero);

        return count($p) === 3 ? $p : ['000', '000', str_pad(preg_replace('/\D/', '', $numero), 9, '0', STR_PAD_LEFT)];
    }

    /** Formas de pago del SRI (códigos distintos) de una lista de códigos internos. */
    private function formasSri(array $codigos, string $porDefecto): array
    {
        $codigos = array_values(array_unique(array_filter($codigos)));
        if (! $codigos) {
            return [$porDefecto];
        }
        $filas = $this->db->table('formas_pago')->select('codigo, codigo_sri')->whereIn('codigo', $codigos)->get()->getResultArray();
        // si la forma no trae código SRI propio y su código ya es numérico (19, 20…), ese es el de la tabla 24 del SRI
        $r = array_values(array_unique(array_filter(array_map(fn ($f) => $f['codigo_sri'] ?: (ctype_digit((string) $f['codigo']) ? $f['codigo'] : null), $filas))));

        return $r ?: [$porDefecto];
    }

    /** Datos del mes: informante, compras, ventas, ventas por establecimiento, anulados, resumen y advertencias. */
    public function calcular(int $anio, int $mes): array
    {
        if ($anio < 2000 || $anio > 2100 || $mes < 1 || $mes > 12) {
            throw self::error('Indique un año y un mes válidos.');
        }
        $emp = $this->db->table('empresa')->where('id', 1)->get()->getRowArray();
        if (! $emp || ! preg_match('/^\d{13}$/', (string) $emp['ruc'])) {
            throw self::error('Configure el RUC de la empresa antes de generar el ATS.');
        }
        $desde = sprintf('%04d-%02d-01', $anio, $mes);
        $hasta = date('Y-m-t', strtotime($desde));
        $adv   = [];

        $estabs = (int) $this->db->table('establecimientos')->where('activo', 1)->countAllResults();

        $compras  = $this->compras($desde, $hasta, $adv);
        $ventas   = $this->ventas($desde, $hasta, $adv);
        $porEstab = $this->ventasPorEstablecimiento($desde, $hasta);
        $anulados = $this->anulados($desde, $hasta);

        $totalVentas = 0.0;
        foreach ($porEstab as $e) {
            $totalVentas += $e['ventas'];
        }
        $resumen = [
            'compras'          => count($compras),
            'compras_base'     => round(array_sum(array_map(fn ($c) => $c['baseNoGraIva'] + $c['baseImponible'] + $c['baseImpGrav'] + $c['baseImpExe'], $compras)), 2),
            'compras_iva'      => round(array_sum(array_column($compras, 'montoIva')), 2),
            'retenciones'      => count(array_filter($compras, fn ($c) => $c['retencion'] !== null)),
            'ventas_renglones' => count($ventas),
            'comprobantes_venta' => array_sum(array_column($ventas, 'numeroComprobantes')),
            'ventas_neto'      => round($totalVentas, 2),
            'anulados'         => count($anulados),
        ];

        return [
            'anio' => $anio, 'mes' => $mes, 'ruc' => $emp['ruc'], 'razon_social' => $emp['razon_social'], 'num_establecimientos' => max(1, $estabs),
            'total_ventas' => round($totalVentas, 2), 'compras' => $compras, 'ventas' => $ventas, 'ventas_establecimiento' => $porEstab,
            'anulados' => $anulados, 'resumen' => $resumen, 'advertencias' => $adv,
        ];
    }

    private function compras(string $desde, string $hasta, array &$adv): array
    {
        $ts = $this->db->table('transacciones_proveedor t')
            ->select('t.id, t.fecha, t.importe_total, d.id AS doc_id, d.tipo_documento, d.numero AS doc_numero, d.clave_acceso, d.numero_autorizacion, d.fecha_emision, p.tipo_identificacion, p.identificacion, p.razon_social')
            ->join('documentos_proveedor d', 'd.id = t.documento_id')->join('proveedores p', 'p.id = t.proveedor_id')
            ->where('t.estado', 'REGISTRADA')->where('t.fecha >=', $desde)->where('t.fecha <=', $hasta)
            ->orderBy('t.fecha')->orderBy('t.id')->get()->getResultArray();
        $salida = [];
        foreach ($ts as $t) {
            if (! isset(self::TIPO_COMPROBANTE[$t['tipo_documento']])) {
                $adv[] = "Compra {$t['doc_numero']} ({$t['razon_social']}): el tipo de documento no está soportado en el ATS y se omitió.";
                continue;
            }
            $b = ['baseNoGraIva' => 0.0, 'baseImponible' => 0.0, 'baseImpGrav' => 0.0, 'baseImpExe' => 0.0, 'montoIva' => 0.0];
            foreach ($this->db->table('documento_proveedor_lineas')->where('documento_id', $t['doc_id'])->get()->getResultArray() as $l) {
                $base = (float) $l['base_imponible'];
                match ((string) $l['codigo_porcentaje']) {
                    '6' => $b['baseNoGraIva'] += $base,
                    '7' => $b['baseImpExe'] += $base,
                    '0' => $b['baseImponible'] += $base,
                    default => $b['baseImpGrav'] += $base,
                };
                $b['montoIva'] += (float) $l['valor_iva'];
            }
            $b = array_map(fn ($v) => round($v, 2), $b);

            $ret = $this->db->table('retenciones r')->select('r.id, r.numero, r.fecha_emision, r.cod_sustento, ce.numero_autorizacion, ce.clave_acceso')
                ->join('comprobantes_electronicos ce', 'ce.retencion_id = r.id', 'left')
                ->where(['r.transaccion_id' => $t['id'], 'r.estado' => 'EMITIDA'])->get()->getRowArray();
            $retIva  = array_fill_keys(array_values(self::RET_IVA), 0.0);
            $air     = [];
            $retencion = null;
            if ($ret) {
                foreach ($this->db->table('retencion_detalles')->where('retencion_id', $ret['id'])->get()->getResultArray() as $d) {
                    if ($d['impuesto'] === 'IVA') {
                        if (isset(self::RET_IVA[$d['codigo']])) {
                            $retIva[self::RET_IVA[$d['codigo']]] += (float) $d['valor_retenido'];
                        }
                    } else {
                        $air[] = ['codRetAir' => $d['codigo'], 'baseImpAir' => (float) $d['base_imponible'], 'porcentajeAir' => (float) $d['porcentaje'], 'valRetAir' => (float) $d['valor_retenido']];
                    }
                }
                [$re, $rp, $rs] = self::partes($ret['numero']);
                $aut = (string) ($ret['numero_autorizacion'] ?: $ret['clave_acceso']);
                if ($aut === '') {
                    $adv[] = "Retención {$ret['numero']}: aún no tiene número de autorización del SRI.";
                }
                $retencion = ['numero' => $ret['numero'], 'estab' => $re, 'pto' => $rp, 'sec' => $rs, 'autorizacion' => $aut, 'fecha' => substr($ret['fecha_emision'], 0, 10)];
            }
            [$est, $pto, $sec] = self::partes($t['doc_numero']);
            $aut = (string) ($t['numero_autorizacion'] ?: $t['clave_acceso']);
            if ($aut === '') {
                $adv[] = "Compra {$t['doc_numero']} ({$t['razon_social']}): la factura no tiene número de autorización.";
            }
            $formas = [];
            if ((float) $t['importe_total'] >= 500) {
                $codigos = array_column($this->db->table('pagos_proveedor')->select('forma_pago_codigo')->where(['transaccion_id' => $t['id'], 'estado' => 'REGISTRADO'])->get()->getResultArray(), 'forma_pago_codigo');
                $formas  = $this->formasSri($codigos, '20');
            }
            $salida[] = [
                'transaccion_id' => (int) $t['id'], 'codSustento' => $ret['cod_sustento'] ?? ($this->tipoTransaccion((int) $t['id']) === 'COMPRA' ? '06' : '01'),
                'tpIdProv' => self::tpProveedor($t['tipo_identificacion']), 'idProv' => $t['identificacion'], 'proveedor' => $t['razon_social'],
                'tipoComprobante' => self::TIPO_COMPROBANTE[$t['tipo_documento']], 'fechaRegistro' => $t['fecha'],
                'establecimiento' => $est, 'puntoEmision' => $pto, 'secuencial' => $sec, 'fechaEmision' => $t['fecha_emision'], 'autorizacion' => $aut,
                'importeTotal' => (float) $t['importe_total'], 'retIva' => array_map(fn ($v) => round($v, 2), $retIva), 'air' => $air,
                'formasDePago' => $formas, 'retencion' => $retencion,
            ] + $b;
        }

        return $salida;
    }

    private function tipoTransaccion(int $id): string
    {
        return (string) $this->db->table('transacciones_proveedor')->select('tipo')->where('id', $id)->get()->getRow('tipo');
    }

    private function ventas(string $desde, string $hasta, array &$adv): array
    {
        $grupos = [];
        $clave  = function (array $c, string $tipo) use (&$grupos) {
            $tp = self::tpCliente($c['tipo_identificacion']);
            $k  = "$tp|{$c['identificacion']}|$tipo";
            $grupos[$k] ??= [
                'tpIdCliente' => $tp, 'idCliente' => $c['identificacion'], 'cliente' => $c['razon_social'], 'tipoComprobante' => $tipo, 'tipoEmision' => $tipo === '04' ? 'E' : 'E',
                'numeroComprobantes' => 0, 'baseNoGraIva' => 0.0, 'baseImponible' => 0.0, 'baseImpGrav' => 0.0, 'montoIva' => 0.0, 'montoIce' => 0.0,
                'valorRetIva' => 0.0, 'valorRetRenta' => 0.0, 'formasDePago' => [], 'ventas_ids' => [],
            ];

            return $k;
        };
        $acum = function (string $k, array $f) use (&$grupos) {
            $g = &$grupos[$k];
            $g['numeroComprobantes']++;
            $g['baseNoGraIva'] += (float) $f['no_obj'];
            $g['baseImponible'] += (float) $f['cero'] + (float) $f['exento'];
            $g['baseImpGrav']  += (float) $f['grav'];
            $g['montoIva']     += (float) $f['iva'];
        };
        $sql = "SELECT v.id, v.importe_total, c.tipo_identificacion, c.identificacion, c.razon_social,
                    SUM(CASE WHEN d.codigo_porcentaje = '6' THEN d.base_imponible ELSE 0 END) AS no_obj,
                    SUM(CASE WHEN d.codigo_porcentaje = '0' THEN d.base_imponible ELSE 0 END) AS cero,
                    SUM(CASE WHEN d.codigo_porcentaje = '7' THEN d.base_imponible ELSE 0 END) AS exento,
                    SUM(CASE WHEN d.codigo_porcentaje NOT IN ('0','6','7') THEN d.base_imponible ELSE 0 END) AS grav,
                    SUM(d.valor_iva) AS iva
                FROM ventas v JOIN clientes c ON c.id = v.cliente_id JOIN venta_detalles d ON d.venta_id = v.id
                WHERE v.estado = 'EMITIDA' AND v.tipo_comprobante = '01' AND DATE(v.fecha_emision) BETWEEN ? AND ?
                GROUP BY v.id, v.importe_total, c.tipo_identificacion, c.identificacion, c.razon_social";
        foreach ($this->db->query($sql, [$desde, $hasta])->getResultArray() as $f) {
            $k = $clave($f, '18');
            $acum($k, $f);
            $grupos[$k]['ventas_ids'][] = (int) $f['id'];
            if ((float) $f['importe_total'] >= 500) {
                $codigos = array_column($this->db->table('venta_pagos')->select('forma_pago_codigo')->where('venta_id', $f['id'])->get()->getResultArray(), 'forma_pago_codigo');
                $grupos[$k]['formasDePago'] = array_values(array_unique([...$grupos[$k]['formasDePago'], ...$this->formasSri($codigos, '01')]));
            }
        }

        // Notas de crédito emitidas en el mes (valores positivos, tipo 04)
        $sqlNc = "SELECT n.id, c.tipo_identificacion, c.identificacion, c.razon_social,
                    SUM(CASE WHEN d.codigo_porcentaje = '6' THEN d.base_imponible ELSE 0 END) AS no_obj,
                    SUM(CASE WHEN d.codigo_porcentaje = '0' THEN d.base_imponible ELSE 0 END) AS cero,
                    SUM(CASE WHEN d.codigo_porcentaje = '7' THEN d.base_imponible ELSE 0 END) AS exento,
                    SUM(CASE WHEN d.codigo_porcentaje NOT IN ('0','6','7') THEN d.base_imponible ELSE 0 END) AS grav,
                    SUM(d.valor_iva) AS iva
                FROM notas_credito n JOIN clientes c ON c.id = n.cliente_id JOIN nota_credito_detalles d ON d.nota_credito_id = n.id
                WHERE DATE(n.fecha_emision) BETWEEN ? AND ?
                GROUP BY n.id, c.tipo_identificacion, c.identificacion, c.razon_social";
        foreach ($this->db->query($sqlNc, [$desde, $hasta])->getResultArray() as $f) {
            $acum($clave($f, '04'), $f);
        }

        // Retenciones recibidas: se asignan al mes de la factura cobrada
        $sqlRet = "SELECT c.tipo_identificacion, c.identificacion, c.razon_social, cc.monto, cc.ret_renta, cc.ret_iva
                FROM cobros_cliente cc JOIN cuentas_por_cobrar cx ON cx.id = cc.cuenta_id JOIN ventas v ON v.id = cx.venta_id JOIN clientes c ON c.id = cc.cliente_id
                WHERE cc.tipo = 'RETENCION' AND cc.estado = 'REGISTRADO' AND v.estado = 'EMITIDA' AND DATE(v.fecha_emision) BETWEEN ? AND ?";
        $sinDesglose = 0;
        foreach ($this->db->query($sqlRet, [$desde, $hasta])->getResultArray() as $r) {
            $k = $clave($r, '18');
            if ($r['ret_renta'] === null && $r['ret_iva'] === null) {
                $sinDesglose++;
                continue;
            }
            $grupos[$k]['valorRetRenta'] += (float) $r['ret_renta'];
            $grupos[$k]['valorRetIva']   += (float) $r['ret_iva'];
        }
        if ($sinDesglose) {
            $adv[] = "$sinDesglose retención(es) recibida(s) no tienen el desglose de renta e IVA y no se incluyeron en valorRetRenta/valorRetIva.";
        }

        $salida = [];
        foreach ($grupos as $g) {
            if ($g['numeroComprobantes'] === 0) {
                continue; // retención sin comprobantes en el mes (no debería ocurrir)
            }
            unset($g['ventas_ids']);
            foreach (['baseNoGraIva', 'baseImponible', 'baseImpGrav', 'montoIva', 'montoIce', 'valorRetIva', 'valorRetRenta'] as $c) {
                $g[$c] = round($g[$c], 2);
            }
            $salida[] = $g;
        }
        usort($salida, fn ($a, $b) => [$a['tipoComprobante'], $a['idCliente']] <=> [$b['tipoComprobante'], $b['idCliente']]);

        return $salida;
    }

    /** Ventas netas (sin IVA, menos notas de crédito) por establecimiento. */
    private function ventasPorEstablecimiento(string $desde, string $hasta): array
    {
        $r = [];
        $f = $this->db->query("SELECT v.establecimiento AS cod, SUM(v.total_sin_impuestos) AS t FROM ventas v WHERE v.estado = 'EMITIDA' AND v.tipo_comprobante = '01' AND DATE(v.fecha_emision) BETWEEN ? AND ? GROUP BY v.establecimiento", [$desde, $hasta])->getResultArray();
        foreach ($f as $x) {
            $r[$x['cod']] = (float) $x['t'];
        }
        $n = $this->db->query('SELECT n.establecimiento AS cod, SUM(n.total_sin_impuestos) AS t FROM notas_credito n WHERE DATE(n.fecha_emision) BETWEEN ? AND ? GROUP BY n.establecimiento', [$desde, $hasta])->getResultArray();
        foreach ($n as $x) {
            $r[$x['cod']] = ($r[$x['cod']] ?? 0.0) - (float) $x['t'];
        }
        ksort($r);
        $salida = [];
        foreach ($r as $cod => $v) {
            $salida[] = ['codEstab' => (string) $cod, 'ventas' => round($v, 2)];
        }

        return $salida;
    }

    /** Facturas y retenciones anuladas en el mes (un renglón por comprobante). */
    private function anulados(string $desde, string $hasta): array
    {
        $salida = [];
        $v = $this->db->query("SELECT v.tipo_comprobante AS tipo, v.establecimiento, v.punto_emision, v.secuencial, COALESCE(ce.numero_autorizacion, ce.clave_acceso, '') AS aut
                FROM ventas v LEFT JOIN comprobantes_electronicos ce ON ce.venta_id = v.id AND ce.tipo_comprobante = '01'
                WHERE v.estado = 'ANULADA' AND v.tipo_comprobante = '01' AND DATE(COALESCE(v.anulada_at, v.fecha_emision)) BETWEEN ? AND ?
                ORDER BY v.establecimiento, v.punto_emision, v.secuencial", [$desde, $hasta])->getResultArray();
        foreach ($v as $x) {
            $salida[] = ['tipoComprobante' => '01', 'establecimiento' => $x['establecimiento'], 'puntoEmision' => $x['punto_emision'], 'secuencialInicio' => $x['secuencial'], 'secuencialFin' => $x['secuencial'], 'autorizacion' => (string) $x['aut']];
        }
        $r = $this->db->query("SELECT r.establecimiento, r.punto_emision, r.secuencial, COALESCE(ce.numero_autorizacion, ce.clave_acceso, '') AS aut
                FROM retenciones r LEFT JOIN comprobantes_electronicos ce ON ce.retencion_id = r.id
                WHERE r.estado = 'ANULADA' AND DATE(r.updated_at) BETWEEN ? AND ?
                ORDER BY r.establecimiento, r.punto_emision, r.secuencial", [$desde, $hasta])->getResultArray();
        foreach ($r as $x) {
            $salida[] = ['tipoComprobante' => '07', 'establecimiento' => $x['establecimiento'], 'puntoEmision' => $x['punto_emision'], 'secuencialInicio' => $x['secuencial'], 'secuencialFin' => $x['secuencial'], 'autorizacion' => (string) $x['aut']];
        }

        return $salida;
    }

    /** Serializa los datos de `calcular()` al XML del ATS. */
    public function xml(array $a): string
    {
        $w = new \XMLWriter();
        $w->openMemory();
        $w->setIndent(true);
        $w->setIndentString('  ');
        $w->startDocument('1.0', 'UTF-8');
        $e = function (string $n, string|float|int $v) use ($w) {
            $w->writeElement($n, (string) $v);
        };
        $w->startElement('iva');
        $e('TipoIDInformante', 'R');
        $e('IdInformante', $a['ruc']);
        $e('razonSocial', mb_strtoupper(self::limpiar($a['razon_social'])));
        $e('Anio', $a['anio']);
        $e('Mes', str_pad((string) $a['mes'], 2, '0', STR_PAD_LEFT));
        $e('numEstabRuc', str_pad((string) $a['num_establecimientos'], 3, '0', STR_PAD_LEFT));
        $e('totalVentas', self::d($a['total_ventas']));
        $e('codigoOperativo', 'IVA');

        if ($a['compras']) {
            $w->startElement('compras');
            foreach ($a['compras'] as $c) {
                $w->startElement('detalleCompras');
                $e('codSustento', $c['codSustento']);
                $e('tpIdProv', $c['tpIdProv']);
                $e('idProv', $c['idProv']);
                $e('tipoComprobante', $c['tipoComprobante']);
                if ($c['tpIdProv'] === '03') {
                    $e('tipoProv', '01');
                    $e('denoProv', self::limpiar($c['proveedor']));
                }
                $e('parteRel', 'NO');
                $e('fechaRegistro', self::fecha($c['fechaRegistro']));
                $e('establecimiento', $c['establecimiento']);
                $e('puntoEmision', $c['puntoEmision']);
                $e('secuencial', $c['secuencial']);
                $e('fechaEmision', self::fecha($c['fechaEmision']));
                $e('autorizacion', $c['autorizacion']);
                foreach (['baseNoGraIva', 'baseImponible', 'baseImpGrav', 'baseImpExe'] as $k) {
                    $e($k, self::d($c[$k]));
                }
                $e('montoIce', '0.00');
                $e('montoIva', self::d($c['montoIva']));
                foreach (['valRetBien10', 'valRetServ20', 'valorRetBienes', 'valRetServ50', 'valorRetServicios', 'valRetServ100'] as $k) {
                    $e($k, self::d($c['retIva'][$k] ?? 0));
                }
                $e('totbasesImpReemb', '0.00');
                $w->startElement('pagoExterior');
                $e('pagoLocExt', '01');
                $e('paisEfecPago', 'NA');
                $e('aplicConvDobTrib', 'NA');
                $e('pagExtSujRetNorLeg', 'NA');
                $w->endElement();
                if ($c['formasDePago']) {
                    $w->startElement('formasDePago');
                    foreach ($c['formasDePago'] as $f) {
                        $e('formaPago', $f);
                    }
                    $w->endElement();
                }
                if ($c['air']) {
                    $w->startElement('air');
                    foreach ($c['air'] as $x) {
                        $w->startElement('detalleAir');
                        $e('codRetAir', $x['codRetAir']);
                        $e('baseImpAir', self::d($x['baseImpAir']));
                        $e('porcentajeAir', self::d($x['porcentajeAir']));
                        $e('valRetAir', self::d($x['valRetAir']));
                        $w->endElement();
                    }
                    $w->endElement();
                }
                if ($c['retencion'] && $c['retencion']['autorizacion'] !== '') {
                    $r = $c['retencion'];
                    $e('estabRetencion1', $r['estab']);
                    $e('ptoEmiRetencion1', $r['pto']);
                    $e('secRetencion1', $r['sec']);
                    $e('autRetencion1', $r['autorizacion']);
                    $e('fechaEmiRet1', self::fecha($r['fecha']));
                }
                $w->endElement();
            }
            $w->endElement();
        }

        if ($a['ventas']) {
            $w->startElement('ventas');
            foreach ($a['ventas'] as $v) {
                $w->startElement('detalleVentas');
                $e('tpIdCliente', $v['tpIdCliente']);
                $e('idCliente', $v['idCliente']);
                if ($v['tpIdCliente'] !== '07') {
                    $e('parteRelVtas', 'NO');
                }
                if ($v['tpIdCliente'] === '06') {
                    $e('tipoCliente', '01');
                    $e('DenoCli', self::limpiar($v['cliente']));
                }
                $e('tipoComprobante', $v['tipoComprobante']);
                $e('tipoEmision', $v['tipoEmision']);
                $e('numeroComprobantes', $v['numeroComprobantes']);
                foreach (['baseNoGraIva', 'baseImponible', 'baseImpGrav', 'montoIva', 'montoIce', 'valorRetIva', 'valorRetRenta'] as $k) {
                    $e($k, self::d($v[$k]));
                }
                if ($v['formasDePago']) {
                    $w->startElement('formasDePago');
                    foreach ($v['formasDePago'] as $f) {
                        $e('formaPago', $f);
                    }
                    $w->endElement();
                }
                $w->endElement();
            }
            $w->endElement();
        }

        if ($a['ventas_establecimiento']) {
            $w->startElement('ventasEstablecimiento');
            foreach ($a['ventas_establecimiento'] as $x) {
                $w->startElement('ventaEst');
                $e('codEstab', $x['codEstab']);
                $e('ventasEstab', self::d($x['ventas']));
                $e('ivaComp', '0.00');
                $w->endElement();
            }
            $w->endElement();
        }

        if ($a['anulados']) {
            $w->startElement('anulados');
            foreach ($a['anulados'] as $x) {
                $w->startElement('detalleAnulados');
                $e('tipoComprobante', $x['tipoComprobante']);
                $e('establecimiento', $x['establecimiento']);
                $e('puntoEmision', $x['puntoEmision']);
                $e('secuencialInicio', ltrim($x['secuencialInicio'], '0') === '' ? '0' : ltrim($x['secuencialInicio'], '0'));
                $e('secuencialFin', ltrim($x['secuencialFin'], '0') === '' ? '0' : ltrim($x['secuencialFin'], '0'));
                $e('autorizacion', $x['autorizacion']);
                $w->endElement();
            }
            $w->endElement();
        }

        $w->endElement();
        $w->endDocument();

        return $w->outputMemory();
    }

    /** Nombre del archivo del SRI: AT + mes + año. */
    public static function nombreArchivo(int $anio, int $mes): string
    {
        return sprintf('AT%02d%04d', $mes, $anio);
    }

    /** El DIMM no admite caracteres especiales en los nombres. */
    private static function limpiar(string $s): string
    {
        $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'ñ' => 'n', 'Ñ' => 'N', 'ü' => 'u', 'Ü' => 'U']);

        return trim(preg_replace('/[^A-Za-z0-9 .,&\-]/', ' ', $s));
    }
}
