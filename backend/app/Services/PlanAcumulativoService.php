<?php

namespace App\Services;

use App\Libraries\Caja;
use App\Libraries\Precios;
use App\Libraries\Sri\CalculadoraVenta;
use App\Libraries\Sri\Identificacion;
use CodeIgniter\Database\BaseConnection;

/**
 * Planes acumulativos: el cliente acuerda llevarse uno o varios productos y los va pagando con abonos.
 * Con lo abonado el cliente puede ir retirando artículos: cada retiro es una factura distinta del plan cuyos pagos salen del saldo
 * acumulado (por orden de llegada de los abonos); si el saldo no alcanza, el resto se cobra al momento. El dinero abonado no se devuelve:
 * lo que no se usa sigue disponible en el plan.
 */
class PlanAcumulativoService
{
    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    public static function error(string $mensaje, int $codigo = 422): \DomainException
    {
        return new \DomainException($mensaje, $codigo);
    }

    /** @param array{cliente_id: int, items: list<array>, observaciones?: string, precio_congelado?: bool} $in */
    public function crear(array $in, array $usuario): int
    {
        $cliente = $this->db->table('clientes')->where(['id' => (int) ($in['cliente_id'] ?? 0), 'activo' => 1])->get()->getRowArray();
        if (! $cliente || $cliente['tipo_identificacion'] === Identificacion::CONSUMIDOR_FINAL) {
            throw self::error('Seleccione un cliente identificado (cédula o RUC): el plan se factura a su nombre.');
        }
        $cantidades = [];
        $descuentos = [];
        foreach ($in['items'] ?? [] as $i) {
            $pid = (int) ($i['producto_id'] ?? 0);
            $cant = round((float) ($i['cantidad'] ?? 0), 4);
            $pct = round((float) ($i['descuento_pct'] ?? 0), 4);
            if (! $pid || $cant <= 0) {
                throw self::error('Cada producto del plan necesita una cantidad mayor a cero.');
            }
            if ($pct < 0 || $pct > 100) {
                throw self::error('El descuento debe estar entre 0 y 100%.');
            }
            $cantidades[$pid] = round(($cantidades[$pid] ?? 0) + $cant, 4);
            $descuentos[$pid] = $pct; // si el producto se repite, rige el último descuento indicado
        }
        if (! $cantidades) {
            throw self::error('Agregue al menos un producto al plan.');
        }
        $productos = [];
        foreach ($this->db->table('productos p')->select('p.*, i.tarifa')->join('impuestos i', 'i.id = p.impuesto_id')
            ->whereIn('p.id', array_keys($cantidades))->where('p.activo', 1)->get()->getResultArray() as $p) {
            $productos[$p['id']] = $p;
        }
        // Vendedor que concreta el plan: mismas reglas que en una venta (modo EMPLEADO exige un empleado con cargo de vendedor)
        $vendedor = (new VentaService())->resolverVendedor($in, $usuario, $this->db->table('empresa')->where('id', 1)->get()->getRowArray());
        $this->db->transException(true)->transStart();
        try {
        $ahora = date('Y-m-d H:i:s');
        $this->db->table('planes_acumulativos')->insert([
            'cliente_id' => $cliente['id'], 'usuario_id' => $usuario['id'], 'vendedor_empleado_id' => $vendedor['empleado_id'], 'vendedor_nombre' => $vendedor['nombre'], 'establecimiento_id' => InventarioService::establecimientoDe($usuario) ?: null, 'fecha' => $ahora, 'estado' => 'ACTIVO',
            'precio_congelado' => array_key_exists('precio_congelado', $in) ? (int) (bool) $in['precio_congelado'] : 1,
            'observaciones' => ($o = trim((string) ($in['observaciones'] ?? ''))) !== '' ? mb_substr($o, 0, 300) : null, 'created_at' => $ahora, 'updated_at' => $ahora,
        ]);
        $id = (int) $this->db->insertID();
        $referencial = 0.0;
        foreach ($cantidades as $pid => $cant) {
            $p = $productos[$pid] ?? null;
            if (! $p) {
                throw self::error("Producto inexistente o inactivo (id {$pid}).");
            }
            $pct = $descuentos[$pid];
            $lista = Precios::conIva((float) $p['precio'], (float) $p['tarifa']);
            $pvp = CalculadoraVenta::r2($lista * (1 - $pct / 100));
            // Mismo control que una venta directa: el precio con descuento no puede bajar del mínimo del producto
            if ($pct > 0 && Precios::controlaMinimo() && $pvp < Precios::conIva(Precios::minimoEfectivo($p, Precios::margenMinimo()), (float) $p['tarifa']) - 0.005) {
                throw self::error("El precio de «{$p['nombre']}» con el descuento (" . number_format($pvp, 2) . ') es menor al mínimo permitido (' . number_format(Precios::conIva(Precios::minimoEfectivo($p, Precios::margenMinimo()), (float) $p['tarifa']), 2) . ').');
            }
            $this->db->table('plan_detalles')->insert(['plan_id' => $id, 'producto_id' => $pid, 'descripcion' => mb_substr($p['nombre'], 0, 300), 'cantidad' => $cant, 'precio_unitario' => $p['precio'], 'descuento_pct' => $pct, 'tarifa' => $p['tarifa']]);
            $referencial += CalculadoraVenta::r2($cant * $pvp);
        }
        $this->db->table('planes_acumulativos')->where('id', $id)->update(['numero' => 'PA-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT), 'total_referencial' => CalculadoraVenta::r2($referencial)]);
        $this->db->transComplete();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return $id;
    }

    private function plan(int $id, bool $bloquear = false): array
    {
        $p = $this->db->query('SELECT * FROM planes_acumulativos WHERE id = ?' . ($bloquear ? ' FOR UPDATE' : ''), [$id])->getRowArray();
        if (! $p) {
            throw self::error('Plan no encontrado.', 404);
        }

        return $p;
    }

    private function exigirActivo(array $plan): void
    {
        if ($plan['estado'] !== 'ACTIVO') {
            throw self::error("El plan {$plan['numero']} está " . strtolower($plan['estado']) . '.', 409);
        }
    }

    /** Abonos vigentes menos devoluciones (histórico: ya no se hacen devoluciones). */
    public function abonado(int $planId): float
    {
        $r = $this->db->query("SELECT COALESCE(SUM(CASE WHEN tipo = 'ABONO' THEN monto ELSE -monto END), 0) s FROM plan_movimientos WHERE plan_id = ? AND estado = 'REGISTRADO'", [$planId])->getRowArray();

        return round((float) $r['s'], 2);
    }

    /** Lo ya usado para pagar facturas del plan (facturas vigentes). */
    public function aplicado(int $planId): float
    {
        $r = $this->db->query("SELECT COALESCE(SUM(vp.total), 0) s FROM venta_pagos vp JOIN ventas v ON v.id = vp.venta_id WHERE v.plan_id = ? AND v.estado = 'EMITIDA' AND vp.plan_abono_id IS NOT NULL", [$planId])->getRowArray();

        return round((float) $r['s'], 2);
    }

    /** Saldo disponible para nuevas facturas: abonado menos aplicado. */
    public function saldo(int $planId): float
    {
        return round($this->abonado($planId) - $this->aplicado($planId), 2);
    }

    /** Abonos vigentes con el monto que aún no se ha usado en facturas (consumo por orden de llegada). Solo los que conservan saldo. */
    private function abonosDisponibles(int $planId): array
    {
        $abonos = $this->db->query("SELECT * FROM plan_movimientos WHERE plan_id = ? AND tipo = 'ABONO' AND estado = 'REGISTRADO' ORDER BY id FOR UPDATE", [$planId])->getResultArray();
        $usado = $this->aplicado($planId) + $this->devuelto($planId);
        $res = [];
        foreach ($abonos as $a) {
            $monto = (float) $a['monto'];
            $consumo = min($monto, $usado);
            $usado = round($usado - $consumo, 2);
            if ($monto - $consumo > 0.004) {
                $a['monto'] = round($monto - $consumo, 2);
                $res[] = $a;
            }
        }

        return $res;
    }

    private function devuelto(int $planId): float
    {
        $r = $this->db->query("SELECT COALESCE(SUM(monto), 0) s FROM plan_movimientos WHERE plan_id = ? AND tipo = 'DEVOLUCION' AND estado = 'REGISTRADO'", [$planId])->getRowArray();

        return round((float) $r['s'], 2);
    }

    private function sesionObligatoria(array $usuario): array
    {
        $sesion = Caja::sesion($usuario);
        if (! $sesion) {
            throw self::error(Caja::usa() ? 'Debe abrir la caja antes de recibir abonos.' : 'Seleccione la agencia donde va a operar.', 409);
        }

        return $sesion;
    }

    /** Registra un abono. `$in`: monto, forma_pago_codigo, documento?, tarjeta?, observaciones? */
    public function abonar(int $planId, array $in, array $usuario): array
    {
        $monto = CalculadoraVenta::r2((float) ($in['monto'] ?? 0));
        if ($monto <= 0) {
            throw self::error('El abono debe ser mayor a cero.');
        }
        if (! empty($in['credito'])) {
            throw self::error('Un abono no puede registrarse a crédito.');
        }
        $sesion = $this->sesionObligatoria($usuario);
        $this->db->transException(true)->transStart();
        try {
            $plan = $this->plan($planId, true);
            $this->exigirActivo($plan);
            $d = (new VentaService())->validarPagoSuelto($in);
            $ahora = date('Y-m-d H:i:s');
            $this->db->table('plan_movimientos')->insert([
                'plan_id' => $planId, 'tipo' => 'ABONO', 'estado' => 'REGISTRADO', 'fecha' => $ahora, 'monto' => $monto, 'forma_pago_codigo' => $d['forma']['codigo'],
                'sesion_caja_id' => $sesion['id'], 'establecimiento_id' => InventarioService::establecimientoDeSesion($sesion, $usuario), 'usuario_id' => $usuario['id'],
                'observaciones' => ($o = trim((string) ($in['observaciones'] ?? ''))) !== '' ? mb_substr($o, 0, 300) : null, 'created_at' => $ahora, 'updated_at' => $ahora,
            ] + ($d['documento'] ?? []) + ($d['tarjeta'] ?? []));
            $movId = (int) $this->db->insertID();
            $this->db->transComplete();
        } catch (\CodeIgniter\Database\Exceptions\DatabaseException $e) {
            $this->db->transRollback();
            throw $e;
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return ['id' => $movId, 'saldo' => $this->saldo($planId), 'requiere_documento' => $d['documento'] !== null];
    }

    public function anularAbono(int $planId, int $movId): array
    {
        $this->db->transException(true)->transStart();
        try {
            $plan = $this->plan($planId, true);
            $this->exigirActivo($plan);
            $m = $this->db->query('SELECT * FROM plan_movimientos WHERE id = ? AND plan_id = ? FOR UPDATE', [$movId, $planId])->getRowArray();
            if (! $m || $m['tipo'] !== 'ABONO' || $m['estado'] !== 'REGISTRADO') {
                throw self::error('El abono no existe o ya está anulado.', 404);
            }
            if ($this->saldo($planId) - (float) $m['monto'] < -0.004) {
                throw self::error('No se puede anular: ese dinero ya se usó en facturas del plan.', 409);
            }
            $this->db->table('plan_movimientos')->where('id', $movId)->update(['estado' => 'ANULADO', 'updated_at' => date('Y-m-d H:i:s')]);
            $this->db->transComplete();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return ['id' => $movId, 'saldo' => $this->saldo($planId)];
    }

    /**
     * Emite una factura contra el plan: el cliente se lleva los productos indicados y se descuentan del saldo acumulado.
     * `$in`: items [{producto_id, cantidad, descuento_pct?}], pagos (lo que falte por cobrar ahora si el saldo no alcanza), vendedor_*, observaciones, orden_compra.
     * Los productos del plan conservan su precio acordado (si el plan lo congela); cualquier otro producto se factura a su precio vigente.
     * El plan pasa a COMPLETADO cuando ya se retiró todo lo acordado y no queda saldo.
     */
    public function facturar(int $planId, array $in, array $usuario): array
    {
        $this->db->transException(true)->transStart();
        try {
            $plan = $this->plan($planId, true);
            $this->exigirActivo($plan);
            $abonos = $this->abonosDisponibles($planId);
            if (! $abonos) {
                throw self::error('El plan no tiene saldo disponible: registre un abono antes de facturar.', 409);
            }
            $detalles = [];
            foreach ($this->db->table('plan_detalles')->where('plan_id', $planId)->get()->getResultArray() as $d) {
                $detalles[(int) $d['producto_id']] = $d;
            }
            $items = [];
            foreach ($in['items'] ?? [] as $i) {
                $items[] = ['producto_id' => (int) ($i['producto_id'] ?? 0), 'cantidad' => (float) ($i['cantidad'] ?? 0), 'descuento_pct' => (float) ($i['descuento_pct'] ?? 0)];
            }
            if (! $items) {
                throw self::error('Seleccione los productos que se lleva el cliente.');
            }
            foreach ($items as &$it) { // el precio acordado se respeta en los productos del plan (el servidor lo decide, no el cliente)
                if ($plan['precio_congelado'] && isset($detalles[$it['producto_id']])) {
                    $it['precio_override'] = (float) $detalles[$it['producto_id']]['precio_unitario'];
                }
            }
            unset($it);

            $ventaIn = [
                'cliente_id' => (int) $plan['cliente_id'], 'items' => $items, 'pagos' => $in['pagos'] ?? [],
                'observaciones' => mb_substr(trim("Plan acumulativo {$plan['numero']}. " . (string) ($in['observaciones'] ?? '')), 0, 300),
                'orden_compra' => $in['orden_compra'] ?? null,
            // sin vendedor indicado, la factura conserva al que concretó el plan
            'vendedor_empleado_id' => ($in['vendedor_empleado_id'] ?? null) ?: (empty($in['vendedor_nombre']) ? $plan['vendedor_empleado_id'] : null),
            'vendedor_nombre' => ($in['vendedor_nombre'] ?? null) ?: (empty($in['vendedor_empleado_id']) ? $plan['vendedor_nombre'] : null),
            ];
            $venta = (new VentaService())->emitir($ventaIn, $usuario, ['id' => $planId, 'abonos' => $abonos]);

            $ahora = date('Y-m-d H:i:s');
            $completo = $this->saldo($planId) <= 0.004;
            $pendientes = 0;
            $retirado = $this->retirado($planId);
            foreach ($this->db->table('plan_detalles')->where('plan_id', $planId)->get()->getResultArray() as $d) {
                if (($retirado[(int) $d['producto_id']] ?? 0) < (float) $d['cantidad'] - 0.00005) {
                    $pendientes++;
                }
            }
            $this->db->table('planes_acumulativos')->where('id', $planId)->update(
                ($completo && $pendientes === 0 ? ['estado' => 'COMPLETADO', 'completado_at' => $ahora] : []) + ['venta_id' => $venta['id'], 'acumulado_aplicado' => $this->aplicado($planId), 'updated_at' => $ahora],
            );
            $this->db->transComplete();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
        $plan = $venta['plan'];
        unset($venta['plan']);

        return $venta + ['aplicado' => $plan['aplicado'], 'saldo' => $this->saldo($planId), 'plan_completado' => $completo && $pendientes === 0];
    }

    /** Unidades retiradas de cada producto con las facturas vigentes del plan. @return array<int, float> */
    private function retirado(int $planId): array
    {
        $r = [];
        foreach ($this->db->query("SELECT d.producto_id, SUM(d.cantidad) c FROM venta_detalles d JOIN ventas v ON v.id = d.venta_id WHERE v.plan_id = ? AND v.estado = 'EMITIDA' GROUP BY d.producto_id", [$planId])->getResultArray() as $f) {
            $r[(int) $f['producto_id']] = (float) $f['c'];
        }

        return $r;
    }

    /** Plan completo para la pantalla; null si no existe. */
    public function obtener(int $id): ?array
    {
        $p = $this->db->table('planes_acumulativos p')
            ->select('p.*, c.razon_social AS cliente, c.identificacion, c.tipo_identificacion, u.nombre AS usuario, p.vendedor_nombre AS vendedor')
            ->join('clientes c', 'c.id = p.cliente_id')->join('usuarios u', 'u.id = p.usuario_id')->where('p.id', $id)->get()->getRowArray();
        if (! $p) {
            return null;
        }
        $p['detalles'] = $this->db->table('plan_detalles d')
            ->select('d.*, pr.codigo, pr.precio AS precio_actual, i.tarifa AS tarifa_actual')
            ->join('productos pr', 'pr.id = d.producto_id')->join('impuestos i', 'i.id = pr.impuesto_id')->where('d.plan_id', $id)->orderBy('d.id')->get()->getResultArray();
        $p['movimientos'] = $this->db->table('plan_movimientos m')
            ->select('m.id, m.tipo, m.estado, m.fecha, m.monto, m.forma_pago_codigo, fp.nombre AS forma, m.tipo_documento, m.numero_documento, m.fecha_documento, m.tarjeta_tipo, m.numero_voucher, m.tarjeta_lote, m.observaciones, u.nombre AS usuario, (m.comprobante IS NOT NULL) AS tiene_comprobante, eo.nombre AS entidad_origen')
            ->join('formas_pago fp', 'fp.codigo = m.forma_pago_codigo')->join('usuarios u', 'u.id = m.usuario_id')->join('entidades_financieras eo', 'eo.id = m.entidad_origen_id', 'left')
            ->where('m.plan_id', $id)->orderBy('m.id')->get()->getResultArray();
        $retirado = $this->retirado($id);
        foreach ($p['detalles'] as &$d) {
            $d['retirado'] = round($retirado[(int) $d['producto_id']] ?? 0, 4);
            $prod = $this->db->table('productos')->where('id', (int) $d['producto_id'])->get()->getRowArray();
            $d['precio_minimo'] = $prod ? Precios::minimoEfectivo($prod, Precios::margenMinimo()) : null; // sin IVA
        }
        unset($d);
        $p['facturas'] = $this->db->query("SELECT v.id, v.numero, v.fecha_emision, v.importe_total, v.estado, v.usuario_id, v.vendedor_empleado_id, (SELECT e.id FROM establecimientos e WHERE e.codigo = v.establecimiento) AS establecimiento_id,
            (SELECT COALESCE(SUM(vp.total), 0) FROM venta_pagos vp WHERE vp.venta_id = v.id AND vp.plan_abono_id IS NOT NULL) AS pagado_con_plan
            FROM ventas v WHERE v.plan_id = ? ORDER BY v.id", [$id])->getResultArray();
        $p['acumulado']  = $this->abonado($id);
        $p['aplicado']   = $this->aplicado($id);
        $p['disponible'] = $this->saldo($id);
        $p['pendiente_referencial'] = max(0, round((float) $p['total_referencial'] - $p['acumulado'], 2));

        return $p;
    }
}
