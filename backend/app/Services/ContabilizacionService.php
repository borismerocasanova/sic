<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/**
 * Asientos automáticos. Revisa los documentos del sistema (ventas, notas de crédito, cobros, compras, pagos a proveedores,
 * retenciones, abonos de planes y vales de caja) y genera —o corrige— su asiento contable. Es idempotente:
 * un documento ya contabilizado y sin cambios no se toca; uno anulado o editado se reversa y, si sigue vigente, se vuelve a contabilizar.
 *
 * Las ventas NO generan un asiento por factura: se contabilizan en un solo asiento por caja y día (origen `CAJA:AAAA-MM-DD`,
 * origen_id = sesión de caja) cuando la caja se cierra o el día ya terminó. Las facturas que ya tenían su propio asiento (origen
 * `VENTA`, de antes de este cambio) lo conservan y quedan fuera del asiento del día.
 */
class ContabilizacionService
{
    private BaseConnection $db;
    private ContabilidadService $cont;
    private array $param = [];
    private ?array $formas = null;

    /** origen => [tabla, alias, fecha SQL, condición «vigente», huella SQL (cambia si el documento se edita)] */
    private const FUENTES = [
        'VENTA'     => ['ventas', 'DATE(t.fecha_emision)', "t.estado = 'EMITIDA'", "CONCAT(t.importe_total, '|', t.total_iva, '|', t.ediciones)"],
        'NOTA_CRED' => ['notas_credito', 'DATE(t.fecha_emision)', "t.estado = 'EMITIDA'", "CONCAT(t.importe_total, '|', t.total_iva)"],
        'COBRO'     => ['cobros_cliente', 't.fecha', "t.estado = 'REGISTRADO' AND t.tipo IN ('COBRO','RETENCION')", "CONCAT(t.monto, '|', COALESCE(t.ret_renta,0), '|', COALESCE(t.ret_iva,0))"],
        'COMPRA'    => ['transacciones_proveedor', 't.fecha', "t.estado = 'REGISTRADA'", "CONCAT(t.importe_total, '|', t.total_iva, '|', COALESCE(t.categoria_gasto_id,0))"],
        'PAGO_PROV' => ['pagos_proveedor', 't.fecha', "t.estado = 'REGISTRADO' AND t.comprobante_id IS NULL", "CONCAT(t.monto, '|', t.forma_pago_codigo)"], // los pagos de un comprobante de egreso van en su asiento
        'RETENCION' => ['retenciones', 'DATE(t.fecha_emision)', "t.estado = 'EMITIDA'", "CONCAT(t.total_retenido)"],
        'PLAN'      => ['plan_movimientos', 'DATE(t.fecha)', "t.estado = 'REGISTRADO'", "CONCAT(t.monto, '|', t.forma_pago_codigo, '|', t.tipo)"],
        // ingresos y notas al registrarse; egresos al pagarse (los de un lote van en el asiento del lote)
        'BANCO'     => ['comprobantes_banco', 'COALESCE(t.fecha_pago, t.fecha)', "(t.estado = 'REGISTRADO' OR (t.estado = 'PAGADO' AND t.lote_id IS NULL))", "CONCAT(t.total, '|', COALESCE(t.cuenta_bancaria_id, 0), '|', t.fecha)"],
        'LOTE'      => ['lotes_pago', 't.fecha', "t.estado = 'PAGADO' AND EXISTS (SELECT 1 FROM comprobantes_banco c WHERE c.lote_id = t.id AND c.estado = 'PAGADO')",
            "CONCAT(COALESCE(t.fecha, ''), '|', (SELECT COUNT(*) FROM comprobantes_banco c WHERE c.lote_id = t.id AND c.estado = 'PAGADO'), '|', (SELECT COALESCE(SUM(c.total), 0) FROM comprobantes_banco c WHERE c.lote_id = t.id AND c.estado = 'PAGADO'))"],
        'VALE'      => ['vales_caja', 'DATE(t.created_at)', "t.estado = 'REGISTRADO'", "CONCAT(t.monto, '|', t.tipo)"],
    ];

    private const MAX_POR_CORRIDA = 1500;

    public function __construct()
    {
        $this->db   = db_connect();
        $this->cont = new ContabilidadService();
    }

    private static function error(string $m): \DomainException
    {
        return new \DomainException($m, 422);
    }

    private static function r2(float $v): float
    {
        return round($v + 1e-9 * ($v <=> 0), 2);
    }

    // ------------------------------------------------------------------ cuentas
    private function cuenta(string $clave): int
    {
        if (! $this->param) {
            $this->param = array_column($this->db->table('cont_parametros')->get()->getResultArray(), 'cuenta_id', 'clave');
        }
        $id = (int) ($this->param[$clave] ?? 0);
        if (! $id) {
            throw self::error("Falta configurar la cuenta contable «{$clave}» (Contabilidad › Configuración).");
        }

        return $id;
    }

    /** Cuenta donde entra o sale el dinero de una forma de pago. */
    private function cuentaForma(string $codigo, ?int $cuentaEmpresaId = null): int
    {
        $this->formas ??= array_column($this->db->table('formas_pago')->get()->getResultArray(), null, 'codigo');
        $f = $this->formas[$codigo] ?? null;
        if ($f && (int) $f['es_efectivo'] === 1) {
            return $this->cuenta('caja');
        }
        if ($f && (int) $f['es_tarjeta'] === 1) {
            return $this->cuenta('tarjetas');
        }
        if ($cuentaEmpresaId) {
            $cc = (int) ($this->db->table('cuentas_bancarias')->select('cuenta_contable_id')->where('id', $cuentaEmpresaId)->get()->getRow('cuenta_contable_id') ?? 0);
            if ($cc) {
                return $cc;
            }
        }

        return $this->cuenta('bancos');
    }

    // ------------------------------------------------------------------ constructores de asientos
    /** @return array{fecha: string, concepto: string, estab: ?int, lineas: list<array>} */
    private function armar(string $origen, int $id): array
    {
        return match ($origen) {
            'VENTA'     => $this->venta($id),
            'NOTA_CRED' => $this->notaCredito($id),
            'COBRO'     => $this->cobro($id),
            'COMPRA'    => $this->compra($id),
            'PAGO_PROV' => $this->pagoProveedor($id),
            'RETENCION' => $this->retencion($id),
            'PLAN'      => $this->plan($id),
            'VALE'      => $this->vale($id),
            'BANCO'     => $this->banco($id),
            'LOTE'      => $this->lote($id),
        };
    }

    private function venta(int $id): array
    {
        $v = $this->db->table('ventas v')->select('v.*, pe.establecimiento_id AS estab')->join('puntos_emision pe', 'pe.id = v.punto_emision_id', 'left')->where('v.id', $id)->get()->getRowArray();
        $total = (float) $v['importe_total'];
        $deb = [];
        $suma = 0.0;
        foreach ($this->db->table('venta_pagos')->where('venta_id', $id)->get()->getResultArray() as $p) {
            $monto = (float) $p['total'];
            $cta = ! empty($p['plan_abono_id']) ? $this->cuenta('anticipos_clientes') : ((int) $p['credito'] === 1 ? $this->cuenta('clientes') : $this->cuentaForma($p['forma_pago_codigo'], $p['cuenta_empresa_id'] ? (int) $p['cuenta_empresa_id'] : null));
            $deb[] = ['cuenta_id' => $cta, 'debe' => $monto, 'haber' => 0, 'detalle' => "Cobro factura {$v['numero']}", 'efectivo' => ! empty($p['plan_abono_id']) || (int) $p['credito'] === 1 ? false : $cta === $this->cuenta('caja')];
            $suma += $monto;
        }
        $exceso = self::r2($suma - $total); // vuelto: no es ingreso, se descuenta del efectivo recibido
        foreach ($deb as &$d) {
            if ($exceso > 0.004 && $d['efectivo']) {
                $r = min($exceso, $d['debe']);
                $d['debe'] -= $r;
                $exceso -= $r;
            }
            unset($d['efectivo']);
        }
        unset($d);
        $faltante = self::r2($total - array_sum(array_column($deb, 'debe')));
        if ($faltante > 0.004) {
            $deb[] = ['cuenta_id' => $this->cuenta('clientes'), 'debe' => $faltante, 'haber' => 0, 'detalle' => "Saldo factura {$v['numero']}"];
        }
        $iva = (float) $v['total_iva'];
        $lineas = array_merge($deb, [
            ['cuenta_id' => $this->cuenta($v['tipo_comprobante'] === 'NV' ? 'ventas_notas' : 'ventas'), 'debe' => 0, 'haber' => self::r2($total - $iva), 'detalle' => "Venta {$v['numero']}"],
            ['cuenta_id' => $this->cuenta('iva_ventas'), 'debe' => 0, 'haber' => $iva, 'detalle' => 'IVA en ventas'],
        ]);
        $costo = (float) $this->db->query("SELECT COALESCE(SUM(d.cantidad * p.costo), 0) c FROM venta_detalles d JOIN productos p ON p.id = d.producto_id WHERE d.venta_id = ? AND p.tipo = 'BIEN' AND p.controla_stock = 1", [$id])->getRow('c');
        if ($costo > 0.004) {
            $lineas[] = ['cuenta_id' => $this->cuenta('costo_ventas'), 'debe' => self::r2($costo), 'haber' => 0, 'detalle' => "Costo de ventas {$v['numero']}"];
            $lineas[] = ['cuenta_id' => $this->cuenta('inventario'), 'debe' => 0, 'haber' => self::r2($costo), 'detalle' => "Salida de inventario {$v['numero']}"];
        }

        return ['fecha' => substr($v['fecha_emision'], 0, 10), 'concepto' => "Factura de venta {$v['numero']}", 'estab' => $v['estab'] ? (int) $v['estab'] : null, 'lineas' => $lineas];
    }

    private function notaCredito(int $id): array
    {
        $n = $this->db->table('notas_credito n')->select('n.*, pe.establecimiento_id AS estab')->join('puntos_emision pe', 'pe.id = n.punto_emision_id', 'left')->where('n.id', $id)->get()->getRowArray();
        $aCredito = $this->db->table('cuentas_por_cobrar')->where('venta_id', $n['venta_id'])->where('estado <>', 'ANULADA')->countAllResults() > 0;
        $lineas = [
            ['cuenta_id' => $this->cuenta('devoluciones_ventas'), 'debe' => (float) $n['total_sin_impuestos'], 'haber' => 0, 'detalle' => "Nota de crédito {$n['numero']}"],
            ['cuenta_id' => $this->cuenta('iva_ventas'), 'debe' => (float) $n['total_iva'], 'haber' => 0, 'detalle' => 'IVA de la devolución'],
            ['cuenta_id' => $aCredito ? $this->cuenta('clientes') : $this->cuenta('caja'), 'debe' => 0, 'haber' => (float) $n['importe_total'], 'detalle' => $aCredito ? 'Reduce la cuenta por cobrar' : 'Devolución al cliente'],
        ];
        if ((int) $n['reingresa_stock'] === 1) {
            $costo = (float) $this->db->query("SELECT COALESCE(SUM(d.cantidad * p.costo), 0) c FROM nota_credito_detalles d JOIN productos p ON p.id = d.producto_id WHERE d.nota_credito_id = ? AND p.tipo = 'BIEN' AND p.controla_stock = 1", [$id])->getRow('c');
            if ($costo > 0.004) {
                $lineas[] = ['cuenta_id' => $this->cuenta('inventario'), 'debe' => self::r2($costo), 'haber' => 0, 'detalle' => 'Reingreso a inventario'];
                $lineas[] = ['cuenta_id' => $this->cuenta('costo_ventas'), 'debe' => 0, 'haber' => self::r2($costo), 'detalle' => 'Reverso del costo de ventas'];
            }
        }

        return ['fecha' => substr($n['fecha_emision'], 0, 10), 'concepto' => "Nota de crédito {$n['numero']}", 'estab' => $n['estab'] ? (int) $n['estab'] : null, 'lineas' => $lineas];
    }

    private function cobro(int $id): array
    {
        $c = $this->db->table('cobros_cliente c')->select("c.*, COALESCE(v.numero, cp.numero_documento) AS factura, COALESCE(c.establecimiento_id, pe.establecimiento_id) AS estab", false)
            ->join('cuentas_por_cobrar cp', 'cp.id = c.cuenta_id')->join('ventas v', 'v.id = cp.venta_id', 'left')->join('puntos_emision pe', 'pe.id = v.punto_emision_id', 'left')->where('c.id', $id)->get()->getRowArray();
        $monto = (float) $c['monto'];
        if ($c['tipo'] === 'RETENCION') {
            $renta = (float) $c['ret_renta'];
            $iva = (float) $c['ret_iva'];
            $renta += self::r2($monto - $renta - $iva); // cualquier diferencia de redondeo va a renta
            $lineas = [
                ['cuenta_id' => $this->cuenta('ret_renta_cobrar'), 'debe' => $renta, 'haber' => 0, 'detalle' => "Retención {$c['ret_numero']}"],
                ['cuenta_id' => $this->cuenta('ret_iva_cobrar'), 'debe' => $iva, 'haber' => 0, 'detalle' => "Retención de IVA {$c['ret_numero']}"],
                ['cuenta_id' => $this->cuenta('clientes'), 'debe' => 0, 'haber' => $monto, 'detalle' => "Factura {$c['factura']}"],
            ];
            $concepto = "Retención recibida {$c['ret_numero']} (fact. {$c['factura']})";
        } else {
            $lineas = [
                ['cuenta_id' => $this->cuentaForma((string) $c['forma_pago_codigo']), 'debe' => $monto, 'haber' => 0, 'detalle' => 'Cobro a cliente'],
                ['cuenta_id' => $this->cuenta('clientes'), 'debe' => 0, 'haber' => $monto, 'detalle' => "Factura {$c['factura']}"],
            ];
            $concepto = "Cobro de la factura {$c['factura']}";
        }

        return ['fecha' => $c['fecha'], 'concepto' => $concepto, 'estab' => $c['estab'] ? (int) $c['estab'] : null, 'lineas' => $lineas];
    }

    private function compra(int $id): array
    {
        $t = $this->db->table('transacciones_proveedor t')->select('t.*, p.razon_social AS proveedor, cg.cuenta_contable_id AS cuenta_gasto')->join('proveedores p', 'p.id = t.proveedor_id', 'left')->join('categorias_gasto cg', 'cg.id = t.categoria_gasto_id', 'left')->where('t.id', $id)->get()->getRowArray();
        $debe = $t['tipo'] === 'COMPRA' ? $this->cuenta('inventario') : ((int) $t['cuenta_gasto'] ?: $this->cuenta('gastos_generales'));
        $lineas = [
            ['cuenta_id' => $debe, 'debe' => (float) $t['total_sin_impuestos'], 'haber' => 0, 'detalle' => $t['concepto'] ?: ($t['tipo'] === 'COMPRA' ? 'Compra de mercadería' : 'Gasto')],
            ['cuenta_id' => $this->cuenta('iva_credito'), 'debe' => (float) $t['total_iva'], 'haber' => 0, 'detalle' => 'IVA crédito tributario'],
            ['cuenta_id' => $this->cuenta('proveedores'), 'debe' => 0, 'haber' => (float) $t['importe_total'], 'detalle' => (string) $t['proveedor']],
        ];

        return ['fecha' => $t['fecha'], 'concepto' => ($t['tipo'] === 'COMPRA' ? 'Compra' : 'Gasto') . " {$t['numero']} · {$t['proveedor']}", 'estab' => $t['establecimiento_id'] ? (int) $t['establecimiento_id'] : null, 'lineas' => $lineas];
    }

    /** Cuenta contable del banco (o de la caja, en egresos en efectivo) de un comprobante. */
    private function cuentaBancoDe(array $c): int
    {
        if ($c['cuenta_bancaria_id']) {
            return (int) ($this->db->table('cuentas_bancarias')->select('cuenta_contable_id')->where('id', $c['cuenta_bancaria_id'])->get()->getRow('cuenta_contable_id') ?? 0) ?: $this->cuenta('bancos');
        }

        return $this->cuentaForma((string) $c['forma_pago_codigo']); // egreso en efectivo: sale de la caja
    }

    /** Renglones del comprobante contra la cuenta del banco: debe (si el dinero sale) o haber (si entra). */
    private function lineasBanco(array $c, bool $salida): array
    {
        $lineas = [];
        foreach ($this->db->table('comprobante_banco_lineas l')->select('l.*, t.numero AS cxp')->join('transacciones_proveedor t', 't.id = l.transaccion_id', 'left')->where('l.comprobante_id', $c['id'])->orderBy('l.id')->get()->getResultArray() as $l) {
            $cuenta = $l['transaccion_id'] ? $this->cuenta('proveedores') : (int) $l['cuenta_contable_id'];
            $detalle = $l['transaccion_id'] ? 'Documento ' . ($l['cxp'] ?: '#' . $l['transaccion_id']) : ($l['detalle'] ?: $c['concepto']);
            $lineas[] = ['cuenta_id' => $cuenta, 'debe' => $salida ? (float) $l['monto'] : 0, 'haber' => $salida ? 0 : (float) $l['monto'], 'detalle' => $detalle];
        }

        return $lineas;
    }

    /** Comprobantes de egreso, ingreso y notas bancarias: una cuenta (banco o caja) contra los renglones del comprobante. */
    private function banco(int $id): array
    {
        $c = $this->db->table('comprobantes_banco')->where('id', $id)->get()->getRowArray();
        $nombres = ['EGRESO' => 'Comprobante de egreso', 'INGRESO' => 'Comprobante de ingreso', 'NOTA_CREDITO' => 'Nota de crédito bancaria', 'NOTA_DEBITO' => 'Nota de débito bancaria'];
        $salida = in_array($c['tipo'], ['EGRESO', 'NOTA_DEBITO'], true); // el dinero sale de la cuenta del banco o caja
        $lineas = $this->lineasBanco($c, $salida);
        $lineas[] = ['cuenta_id' => $this->cuentaBancoDe($c), 'debe' => $salida ? 0 : (float) $c['total'], 'haber' => $salida ? (float) $c['total'] : 0, 'detalle' => $c['referencia'] ? "{$c['numero']} · {$c['referencia']}" : $c['numero']];
        $quien = trim((string) $c['beneficiario']);

        return ['fecha' => $c['fecha_pago'] ?: $c['fecha'], 'concepto' => "{$nombres[$c['tipo']]} {$c['numero']} · " . ($quien !== '' ? "$quien · " : '') . $c['concepto'], 'estab' => null, 'lineas' => $lineas];
    }

    /** Pago grupal: los renglones de todos sus egresos pagados contra el banco. Las transferencias salen en un solo débito; cada cheque, en el suyo (así aparece en el extracto). */
    private function lote(int $id): array
    {
        $l = $this->db->table('lotes_pago')->where('id', $id)->get()->getRowArray();
        $cb = ['cuenta_bancaria_id' => $l['cuenta_bancaria_id'], 'forma_pago_codigo' => null];
        $lineas = [];
        $total = 0.0;
        $n = 0;
        foreach ($this->db->table('comprobantes_banco')->where(['lote_id' => $id, 'estado' => 'PAGADO'])->orderBy('id')->get()->getResultArray() as $c) {
            array_push($lineas, ...$this->lineasBanco($c, true));
            if ($c['forma_pago_codigo'] === ChequeService::FORMA) {
                $lineas[] = ['cuenta_id' => $this->cuentaBancoDe($cb), 'debe' => 0, 'haber' => (float) $c['total'], 'detalle' => "{$c['numero']} · {$c['referencia']}"];
            } else {
                $total += (float) $c['total'];
            }
            $n++;
        }
        if (self::r2($total) > 0) {
            $lineas[] = ['cuenta_id' => $this->cuentaBancoDe($cb), 'debe' => 0, 'haber' => self::r2($total), 'detalle' => $l['referencia'] ? "{$l['numero']} · {$l['referencia']}" : $l['numero']];
        }

        return ['fecha' => $l['fecha'], 'concepto' => sprintf('Pago grupal %s · %d egreso%s', $l['numero'], $n, $n === 1 ? '' : 's') . ($l['referencia'] ? " · {$l['referencia']}" : ''), 'estab' => null, 'lineas' => $lineas];
    }

    private function pagoProveedor(int $id): array
    {
        $p = $this->db->table('pagos_proveedor p')->select('p.*, t.numero, t.establecimiento_id, pr.razon_social AS proveedor, ch.cuenta_bancaria_id AS cheque_cuenta, ch.numero AS cheque_numero')->join('cheques ch', 'ch.id = p.cheque_id', 'left')->join('transacciones_proveedor t', 't.id = p.transaccion_id')->join('proveedores pr', 'pr.id = t.proveedor_id', 'left')->where('p.id', $id)->get()->getRowArray();

        return ['fecha' => $p['fecha'], 'concepto' => "Pago a proveedor {$p['proveedor']} (doc. {$p['numero']})", 'estab' => $p['establecimiento_id'] ? (int) $p['establecimiento_id'] : null, 'lineas' => [
            ['cuenta_id' => $this->cuenta('proveedores'), 'debe' => (float) $p['monto'], 'haber' => 0, 'detalle' => "Documento {$p['numero']}"],
            ['cuenta_id' => $this->cuentaForma((string) $p['forma_pago_codigo'], $p['cheque_cuenta'] ? (int) $p['cheque_cuenta'] : null), 'debe' => 0, 'haber' => (float) $p['monto'], 'detalle' => $p['cheque_numero'] ? "Pago a proveedor · cheque {$p['cheque_numero']}" : 'Pago a proveedor'],
        ]];
    }

    private function retencion(int $id): array
    {
        $r = $this->db->table('retenciones r')->select('r.*, p.razon_social AS proveedor, t.establecimiento_id')->join('proveedores p', 'p.id = r.proveedor_id', 'left')->join('transacciones_proveedor t', 't.id = r.transaccion_id', 'left')->where('r.id', $id)->get()->getRowArray();
        $renta = $iva = 0.0;
        foreach ($this->db->table('retencion_detalles')->where('retencion_id', $id)->get()->getResultArray() as $d) {
            $d['impuesto'] === 'IVA' ? $iva += (float) $d['valor_retenido'] : $renta += (float) $d['valor_retenido'];
        }
        $total = (float) $r['total_retenido'];
        $renta += self::r2($total - $renta - $iva);

        return ['fecha' => substr($r['fecha_emision'], 0, 10), 'concepto' => "Retención emitida {$r['numero']} · {$r['proveedor']}", 'estab' => $r['establecimiento_id'] ? (int) $r['establecimiento_id'] : null, 'lineas' => [
            ['cuenta_id' => $this->cuenta('proveedores'), 'debe' => $total, 'haber' => 0, 'detalle' => "Retención {$r['numero']}"],
            ['cuenta_id' => $this->cuenta('ret_renta_pagar'), 'debe' => 0, 'haber' => $renta, 'detalle' => 'Retención en la fuente'],
            ['cuenta_id' => $this->cuenta('ret_iva_pagar'), 'debe' => 0, 'haber' => $iva, 'detalle' => 'Retención de IVA'],
        ]];
    }

    private function plan(int $id): array
    {
        $m = $this->db->table('plan_movimientos m')->select('m.*, p.numero')->select('COALESCE(m.establecimiento_id, p.establecimiento_id) AS establecimiento_id', false)->join('planes_acumulativos p', 'p.id = m.plan_id')->where('m.id', $id)->get()->getRowArray();
        $caja = $this->cuentaForma((string) $m['forma_pago_codigo'], $m['cuenta_empresa_id'] ? (int) $m['cuenta_empresa_id'] : null);
        $monto = (float) $m['monto'];
        $abono = $m['tipo'] === 'ABONO';

        return ['fecha' => substr($m['fecha'], 0, 10), 'concepto' => ($abono ? 'Abono' : 'Devolución') . " del plan {$m['numero']}", 'estab' => $m['establecimiento_id'] ? (int) $m['establecimiento_id'] : null, 'lineas' => [
            ['cuenta_id' => $abono ? $caja : $this->cuenta('anticipos_clientes'), 'debe' => $monto, 'haber' => 0, 'detalle' => "Plan {$m['numero']}"],
            ['cuenta_id' => $abono ? $this->cuenta('anticipos_clientes') : $caja, 'debe' => 0, 'haber' => $monto, 'detalle' => "Plan {$m['numero']}"],
        ]];
    }

    private function vale(int $id): array
    {
        $v = $this->db->table('vales_caja v')->select('v.*, pe.establecimiento_id AS estab')->join('sesiones_caja sc', 'sc.id = v.sesion_caja_id')->join('puntos_emision pe', 'pe.id = sc.punto_emision_id', 'left')->where('v.id', $id)->get()->getRowArray();
        $caja = $this->cuenta('caja');
        $monto = (float) $v['monto'];
        [$d, $h] = match ($v['tipo']) {
            'DEPOSITO'     => [$this->cuenta('bancos'), $caja],
            'GASTO_VARIOS' => [$this->cuenta('gastos_varios'), $caja],
            'INGRESO'      => [$caja, $this->cuenta('otros_ingresos')],
            default        => [$this->cuenta('otras_cxc'), $caja], // retiros y autorizaciones de gerencia
        };

        return ['fecha' => substr($v['created_at'], 0, 10), 'concepto' => "Vale de caja {$v['numero']} · {$v['concepto']}", 'estab' => $v['estab'] ? (int) $v['estab'] : null, 'lineas' => [
            ['cuenta_id' => $d, 'debe' => $monto, 'haber' => 0, 'detalle' => $v['concepto']],
            ['cuenta_id' => $h, 'debe' => 0, 'haber' => $monto, 'detalle' => $v['concepto']],
        ]];
    }

    // ------------------------------------------------------------------ sincronización
    /** Documentos por contabilizar, reversar o corregir. @return list<array{origen: string, id: int, vigente: bool, huella: string, fecha: string, asiento_id: ?int}> */
    private function candidatos(int $limite): array
    {
        $out = [];
        foreach (self::FUENTES as $origen => [$tabla, $fecha, $vigente, $huella]) {
            $sql = "SELECT * FROM (SELECT t.id, ({$vigente}) AS vig, MD5({$huella}) AS huella, {$fecha} AS fecha, a.id AS asiento_id, a.origen_hash AS hash_prev
                      FROM {$tabla} t LEFT JOIN cont_asientos a ON a.origen_tipo = ? AND a.origen_id = t.id AND a.origen_vigente = 1) x
                    WHERE ((x.vig = 1 AND (x.asiento_id IS NULL OR x.hash_prev IS NULL OR x.hash_prev <> x.huella)) OR (x.vig = 0 AND x.asiento_id IS NOT NULL))"
                . ($origen === 'VENTA' ? ' AND x.asiento_id IS NOT NULL' : '') // las ventas nuevas van en el asiento de su caja y día
                . ' ORDER BY x.id LIMIT ' . (int) $limite;
            foreach ($this->db->query($sql, [$origen])->getResultArray() as $r) {
                $out[] = ['origen' => $origen, 'id' => (int) $r['id'], 'vigente' => (int) $r['vig'] === 1, 'huella' => (string) $r['huella'], 'fecha' => (string) $r['fecha'], 'asiento_id' => $r['asiento_id'] ? (int) $r['asiento_id'] : null];
            }
        }

        return [...$out, ...$this->candidatosCaja()];
    }

    /**
     * Ventas vigentes agrupadas por caja y día, listas para contabilizar: la caja está cerrada o el día ya pasó.
     * Excluye las facturas que conservan su asiento individual anterior. @return array<string, array{sid: int, fecha: string, huella: string}>
     */
    private function gruposCaja(): array
    {
        $sql = "SELECT COALESCE(v.sesion_caja_id, 0) AS sid, DATE(v.fecha_emision) AS fecha,
                    MD5(CONCAT(COUNT(*), '|', SUM(v.importe_total), '|', SUM(v.total_iva), '|', SUM(v.ediciones), '|', SUM(v.id))) AS huella
                FROM ventas v LEFT JOIN sesiones_caja s ON s.id = v.sesion_caja_id
                WHERE v.estado = 'EMITIDA'
                  AND NOT EXISTS (SELECT 1 FROM cont_asientos a WHERE a.origen_tipo = 'VENTA' AND a.origen_id = v.id AND a.origen_vigente = 1)
                  AND (s.estado = 'CERRADA' OR DATE(v.fecha_emision) < CURDATE())
                GROUP BY sid, fecha";
        $g = [];
        foreach ($this->db->query($sql)->getResultArray() as $r) {
            $g[$r['sid'] . '|' . $r['fecha']] = ['sid' => (int) $r['sid'], 'fecha' => $r['fecha'], 'huella' => (string) $r['huella']];
        }

        return $g;
    }

    /** Asientos de ventas por caja y día que faltan, cambiaron (factura anulada o editada) o quedaron sin ventas. */
    private function candidatosCaja(): array
    {
        $grupos = $this->gruposCaja();
        $out    = [];
        $prev   = $this->db->query("SELECT id, origen_tipo, origen_id, origen_hash FROM cont_asientos WHERE origen_tipo LIKE 'CAJA:%' AND origen_vigente = 1")->getResultArray();
        foreach ($prev as $a) {
            $fecha = substr($a['origen_tipo'], 5);
            $k     = $a['origen_id'] . '|' . $fecha;
            $g     = $grupos[$k] ?? null;
            if (! $g) { // ya no quedan facturas vigentes ese día en esa caja
                $out[] = ['origen' => 'CAJA', 'id' => (int) $a['origen_id'], 'clave' => $fecha, 'vigente' => false, 'huella' => '', 'fecha' => $fecha, 'asiento_id' => (int) $a['id']];
            } elseif ($g['huella'] !== $a['origen_hash']) {
                $out[] = ['origen' => 'CAJA', 'id' => $g['sid'], 'clave' => $fecha, 'vigente' => true, 'huella' => $g['huella'], 'fecha' => $fecha, 'asiento_id' => (int) $a['id']];
            }
            unset($grupos[$k]);
        }
        foreach ($grupos as $g) {
            $out[] = ['origen' => 'CAJA', 'id' => $g['sid'], 'clave' => $g['fecha'], 'vigente' => true, 'huella' => $g['huella'], 'fecha' => $g['fecha'], 'asiento_id' => null];
        }

        return $out;
    }

    /** Cuentas cuyas líneas se suman en el asiento del día (las de bancos quedan una por cobro, para conciliar con el extracto). */
    private function cuentasAgregables(): array
    {
        return array_map(fn ($k) => $this->cuenta($k), ['caja', 'tarjetas', 'clientes', 'anticipos_clientes', 'ventas', 'ventas_notas', 'iva_ventas', 'costo_ventas', 'inventario']);
    }

    /** Asiento único de las ventas de una caja en un día: reutiliza el armado por factura y suma las líneas iguales. */
    private function ventasCaja(int $sesionId, string $fecha): array
    {
        $b = $this->db->table('ventas v')->select('v.id, v.numero')->where('v.estado', 'EMITIDA')->where('DATE(v.fecha_emision) = ' . $this->db->escape($fecha), null, false)
            ->where("NOT EXISTS (SELECT 1 FROM cont_asientos a WHERE a.origen_tipo = 'VENTA' AND a.origen_id = v.id AND a.origen_vigente = 1)", null, false);
        $sesionId ? $b->where('v.sesion_caja_id', $sesionId) : $b->where('v.sesion_caja_id IS NULL', null, false);
        $ventas = $b->orderBy('v.id')->get()->getResultArray();
        if (! $ventas) {
            throw self::error('No hay ventas vigentes para contabilizar en esa caja y fecha.');
        }
        $agreg = array_flip($this->cuentasAgregables());
        $et = [
            $this->cuenta('caja') => 'Efectivo cobrado en ventas', $this->cuenta('tarjetas') => 'Cobros con tarjeta', $this->cuenta('clientes') => 'Ventas a crédito',
            $this->cuenta('anticipos_clientes') => 'Aplicación de anticipos de planes', $this->cuenta('ventas') => 'Ventas del día (facturas)', $this->cuenta('ventas_notas') => 'Ventas del día (notas de venta)', $this->cuenta('iva_ventas') => 'IVA en ventas',
            $this->cuenta('costo_ventas') => 'Costo de ventas', $this->cuenta('inventario') => 'Salida de inventario',
        ];
        $suma = [];
        $lineas = [];
        $estab = null;
        foreach ($ventas as $v) {
            $a = $this->venta((int) $v['id']);
            $estab ??= $a['estab'];
            foreach ($a['lineas'] as $l) {
                if (! isset($agreg[$l['cuenta_id']])) {
                    $lineas[] = $l; // cobros por banco, uno por factura
                    continue;
                }
                $k = $l['cuenta_id'] . '|' . ((float) $l['debe'] > 0 ? 'D' : 'H');
                $suma[$k] ??= ['cuenta_id' => $l['cuenta_id'], 'debe' => 0.0, 'haber' => 0.0, 'detalle' => $et[$l['cuenta_id']] ?? 'Ventas'];
                $suma[$k]['debe']  = self::r2($suma[$k]['debe'] + (float) $l['debe']);
                $suma[$k]['haber'] = self::r2($suma[$k]['haber'] + (float) $l['haber']);
            }
        }
        $caja = $sesionId ? $this->db->table('sesiones_caja s')->select('pe.codigo AS punto, e.codigo AS estab')->join('puntos_emision pe', 'pe.id = s.punto_emision_id')->join('establecimientos e', 'e.id = pe.establecimiento_id')->where('s.id', $sesionId)->get()->getRowArray() : null;
        $n = count($ventas);
        $concepto = sprintf('Ventas del día %s%s · %d comprobante%s (%s a %s)', date('d/m/Y', strtotime($fecha)), $caja ? " · caja #{$sesionId} ({$caja['estab']}-{$caja['punto']})" : '', $n, $n === 1 ? '' : 's', $ventas[0]['numero'], $ventas[$n - 1]['numero']);

        return ['fecha' => $fecha, 'concepto' => $concepto, 'estab' => $estab, 'lineas' => [...array_values($suma), ...$lineas]];
    }

    /** Huella (md5) actual del documento, la que se guarda en el asiento para detectar ediciones. */
    private function huellaCruda(string $origen, int $id): string
    {
        [$tabla, , , $huella] = self::FUENTES[$origen];

        return (string) $this->db->query("SELECT MD5({$huella}) AS h FROM {$tabla} t WHERE t.id = ?", [$id])->getRow('h');
    }

    /**
     * Contabiliza lo pendiente. Devuelve cuántos asientos se generaron y los documentos que no pudieron registrarse
     * (período cerrado o cuenta sin configurar) con su motivo.
     *
     * @return array{creados: int, reversados: int, errores: list<array>}
     */
    public function sincronizar(?int $usuarioId = null): array
    {
        $res = ['creados' => 0, 'reversados' => 0, 'errores' => []];
        foreach (array_slice($this->candidatos(self::MAX_POR_CORRIDA), 0, self::MAX_POR_CORRIDA) as $c) {
            try {
                $this->db->transException(true)->transStart();
                if ($c['asiento_id']) {
                    $doc = $c['origen'] === 'CAJA' ? "de ventas de la caja #{$c['id']} del {$c['clave']}" : 'del documento ' . $c['origen'] . ' #' . $c['id'];
                    $this->cont->reversar($this->cont->asiento($c['asiento_id']), date('Y-m-d'), ($c['vigente'] ? 'Corrección' : 'Anulación') . ' ' . $doc, $usuarioId);
                    $res['reversados']++;
                }
                if ($c['vigente']) {
                    $caja = $c['origen'] === 'CAJA';
                    $a = $caja ? $this->ventasCaja($c['id'], $c['clave']) : $this->armar($c['origen'], $c['id']);
                    $this->cont->crearAsiento([
                        'fecha' => $a['fecha'], 'concepto' => $a['concepto'], 'tipo' => 'AUTOMATICO', 'origen_tipo' => $caja ? 'CAJA:' . $c['clave'] : $c['origen'], 'origen_id' => $c['id'],
                        'origen_hash' => $caja ? $c['huella'] : $this->huellaCruda($c['origen'], $c['id']), 'establecimiento_id' => $a['estab'], 'usuario_id' => $usuarioId,
                    ], $a['lineas']);
                    $res['creados']++;
                }
                $this->db->transComplete();
            } catch (\Throwable $e) {
                $this->db->transRollback();
                $res['errores'][] = ['origen' => $c['origen'], 'id' => $c['id'], 'fecha' => $c['fecha'], 'motivo' => $e->getMessage()];
            }
        }

        return $res;
    }

    /** Documentos que siguen sin contabilizar (para el panel y para validar el cierre de un período). */
    public function pendientes(): array
    {
        return $this->candidatos(500);
    }
}
