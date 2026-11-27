<?php

namespace App\Services;

use App\Libraries\HistorialProductos;
use App\Libraries\Sri\CalculadoraVenta;
use App\Libraries\Sri\ClaveAcceso;
use App\Libraries\Sri\Identificacion;
use CodeIgniter\Database\BaseConnection;

/**
 * Compras (ingreso de mercadería al inventario) y gastos a partir de facturas de proveedores.
 * La factura (documentos_proveedor) y la transacción (transacciones_proveedor) son cosas distintas: los pagos y la cuenta por pagar
 * pertenecen a la transacción, de modo que la factura puede reemplazarse conservando pagos e historial.
 */
class CompraService
{
    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    private static function error(string $m, int $code = 422): \DomainException
    {
        return new \DomainException($m, $code);
    }

    private function transaccion(callable $fn)
    {
        $this->db->transException(true)->transStart();
        try {
            $r = $fn();
            $this->db->transComplete();

            return $r;
        } catch (\CodeIgniter\Database\Exceptions\DatabaseException $e) {
            $this->db->transRollback();
            if (str_contains($e->getMessage(), 'uq_doc_vigente') || str_contains($e->getMessage(), 'Duplicate entry')) {
                throw self::error('Esa factura del proveedor ya está registrada y vigente.', 409);
            }
            throw $e;
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
    }

    // ---------------------------------------------------------------- registro
    /**
     * @param array $in tipo (COMPRA|GASTO), proveedor_id | proveedor{}, documento{...} | documento_id, lineas[], establecimiento_id,
     *                  categoria_gasto_id, concepto, plazo_dias
     *
     * @return array la transacción creada (obtener())
     */
    public function registrar(array $in, array $usuario): array
    {
        $tipo = $in['tipo'] ?? '';
        if (! in_array($tipo, ['COMPRA', 'GASTO'], true)) {
            throw self::error('Indique si es un ingreso de mercadería (COMPRA) o un GASTO.');
        }
        $id = $this->transaccion(function () use ($in, $tipo, $usuario) {
            $estab = $this->establecimiento($in['establecimiento_id'] ?? null, $usuario);
            if ($tipo === 'GASTO') {
                $this->categoriaGasto($in['categoria_gasto_id'] ?? null);
            }

            if (! empty($in['documento_id'])) { // factura liberada, disponible para otro destino
                $doc = $this->db->query('SELECT * FROM documentos_proveedor WHERE id = ? FOR UPDATE', [(int) $in['documento_id']])->getRowArray();
                if (! $doc || $doc['estado'] !== 'DISPONIBLE') {
                    throw self::error('La factura no está disponible (debe estar sin aplicar o liberada).', 409);
                }
                $docId     = (int) $doc['id'];
                $provId    = (int) $doc['proveedor_id'];
                $lineasDoc = $this->db->table('documento_proveedor_lineas')->where('documento_id', $docId)->orderBy('id')->get()->getResultArray();
                $map       = $in['lineas'] ?? []; // [{documento_linea_id, producto_id}]
                $lineasTrx = [];
                foreach ($lineasDoc as $l) {
                    $m = null;
                    foreach ($map as $x) {
                        if ((int) ($x['documento_linea_id'] ?? 0) === (int) $l['id']) {
                            $m = $x;
                        }
                    }
                    $lineasTrx[] = $l + ['producto_id' => $m['producto_id'] ?? null];
                }
                $docDatos = $doc;
            } else {
                $provId = $this->proveedor($in);
                [$docDatos, $lineasTrx] = $this->crearDocumento($in['documento'] ?? [], $in['lineas'] ?? [], $provId, null, $usuario);
                $docId = (int) $docDatos['id'];
            }

            $this->validarLineasTransaccion($tipo, $lineasTrx);
            $plazo = isset($in['plazo_dias']) && $in['plazo_dias'] !== '' ? (int) $in['plazo_dias'] : (int) ($this->db->table('proveedores')->select('plazo_dias')->where('id', $provId)->get()->getRowArray()['plazo_dias'] ?? 0);
            $ahora = date('Y-m-d H:i:s');
            $this->db->table('transacciones_proveedor')->insert([
                'tipo' => $tipo, 'proveedor_id' => $provId, 'documento_id' => $docId, 'establecimiento_id' => $estab,
                'categoria_gasto_id' => $tipo === 'GASTO' ? (int) $in['categoria_gasto_id'] : null,
                'concepto' => ($c = trim((string) ($in['concepto'] ?? ''))) !== '' ? mb_substr($c, 0, 300) : mb_substr((string) $lineasTrx[0]['descripcion'], 0, 300),
                'fecha' => $docDatos['fecha_emision'], 'vencimiento' => date('Y-m-d', strtotime($docDatos['fecha_emision'] . " +{$plazo} days")),
                'total_sin_impuestos' => $docDatos['total_sin_impuestos'], 'total_iva' => $docDatos['total_iva'], 'importe_total' => $docDatos['importe_total'],
                'usuario_id' => $usuario['id'], 'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
            $tid = (int) $this->db->insertID();
            $this->db->table('transacciones_proveedor')->where('id', $tid)->update(['numero' => ($tipo === 'COMPRA' ? 'CP-' : 'GA-') . str_pad((string) $tid, 6, '0', STR_PAD_LEFT)]);
            $this->insertarLineas($tid, $lineasTrx);
            $this->db->table('documentos_proveedor')->where('id', $docId)->update(['estado' => 'APLICADO', 'updated_at' => $ahora]);
            if ($tipo === 'COMPRA') {
                $this->aplicarInventario($tid, $estab, [], $lineasTrx, (int) $usuario['id']);
            }
            $this->evento($tid, $docId, 'REGISTRO', ($tipo === 'COMPRA' ? 'Ingreso de mercadería' : 'Gasto') . " con factura {$docDatos['numero']}", $usuario);

            return $tid;
        });

        return $this->obtener($id);
    }

    /** Cambia la factura de una transacción conservando pagos e historial; ajusta inventario por diferencias. */
    public function reemplazarFactura(int $transId, array $in, array $usuario): array
    {
        $motivo = trim((string) ($in['motivo'] ?? ''));
        if ($motivo === '') {
            throw self::error('Indique el motivo del reemplazo de la factura.');
        }
        $anuladas = [];
        $this->transaccion(function () use ($transId, $in, $usuario, $motivo, &$anuladas) {
            $t = $this->bloquear($transId);
            // La retención se emitió sobre la factura que se reemplaza: queda anulada y debe emitirse otra sobre la nueva factura
            $svcRet = new RetencionService();
            foreach ($this->db->table('retenciones')->where(['transaccion_id' => $transId, 'estado' => 'EMITIDA'])->get()->getResultArray() as $r) {
                $svcRet->anularInterno((int) $r['id'], "Factura reemplazada. {$motivo}", $usuario);
                $anuladas[] = (int) $r['id'];
            }
            $t = $this->bloquear($transId); // valores actualizados (retenido)
            $antes = $this->db->table('transaccion_proveedor_lineas')->where('transaccion_id', $transId)->get()->getResultArray();
            $this->db->table('documentos_proveedor')->where('id', $t['documento_id'])->update(['estado' => 'REEMPLAZADO', 'updated_at' => date('Y-m-d H:i:s')]);
            [$doc, $lineas] = $this->crearDocumento($in['documento'] ?? [], $in['lineas'] ?? [], (int) $t['proveedor_id'], (int) $t['documento_id'], $usuario, $motivo);
            $this->validarLineasTransaccion($t['tipo'], $lineas);
            $saldoPagado = (float) $t['pagado'] + (float) $t['retenido'];
            if ((float) $doc['importe_total'] + 0.001 < $saldoPagado) {
                throw self::error(sprintf('La nueva factura ($%.2f) es menor que lo ya pagado o retenido ($%.2f). Anule primero los pagos excedentes.', $doc['importe_total'], $saldoPagado));
            }
            $plazo = isset($in['plazo_dias']) && $in['plazo_dias'] !== '' ? (int) $in['plazo_dias'] : max(0, (int) round((strtotime($t['vencimiento'] ?? $t['fecha']) - strtotime($t['fecha'])) / 86400));
            $this->db->table('transaccion_proveedor_lineas')->where('transaccion_id', $transId)->delete();
            $this->insertarLineas($transId, $lineas);
            if ($t['tipo'] === 'COMPRA') {
                $this->aplicarInventario($transId, (int) $t['establecimiento_id'], $antes, $lineas, (int) $usuario['id']);
            }
            $this->db->table('transacciones_proveedor')->where('id', $transId)->update([
                'documento_id' => $doc['id'], 'fecha' => $doc['fecha_emision'], 'vencimiento' => date('Y-m-d', strtotime($doc['fecha_emision'] . " +{$plazo} days")),
                'total_sin_impuestos' => $doc['total_sin_impuestos'], 'total_iva' => $doc['total_iva'], 'importe_total' => $doc['importe_total'], 'updated_at' => date('Y-m-d H:i:s'),
            ]);
            $this->db->table('documentos_proveedor')->where('id', $doc['id'])->update(['estado' => 'APLICADO']);
            $this->evento($transId, (int) $doc['id'], 'REEMPLAZO', "Factura {$doc['numero']} reemplaza a la anterior. Motivo: {$motivo}", $usuario);
        });

        $r = $this->obtener($transId);
        $r['retenciones_anuladas'] = $anuladas;

        return $r;
    }

    /** Deja la factura DISPONIBLE (para usarla en otro destino) y anula la transacción. Requiere que no haya pagos vigentes. */
    public function liberar(int $transId, string $motivo, array $usuario): array
    {
        return $this->revertir($transId, $motivo, $usuario, 'LIBERACION', 'DISPONIBLE');
    }

    /** Anula la transacción y la factura. */
    public function anular(int $transId, string $motivo, array $usuario): array
    {
        return $this->revertir($transId, $motivo, $usuario, 'ANULACION', 'ANULADO');
    }

    private function revertir(int $transId, string $motivo, array $usuario, string $accion, string $estadoDoc): array
    {
        $motivo = trim($motivo);
        if ($motivo === '') {
            throw self::error('Indique el motivo.');
        }
        $this->transaccion(function () use ($transId, $motivo, $usuario, $accion, $estadoDoc) {
            $t = $this->bloquear($transId);
            if ((float) $t['pagado'] > 0.001 || (float) $t['retenido'] > 0.001) {
                throw self::error('La transacción tiene pagos o retenciones vigentes. Anule primero los pagos y la retención para ' . ($accion === 'LIBERACION' ? 'liberar la factura.' : 'anularla.'), 409);
            }
            if ($t['tipo'] === 'COMPRA') {
                $antes = $this->db->table('transaccion_proveedor_lineas')->where('transaccion_id', $transId)->get()->getResultArray();
                $this->aplicarInventario($transId, (int) $t['establecimiento_id'], $antes, [], (int) $usuario['id']);
            }
            $ahora = date('Y-m-d H:i:s');
            $this->db->table('transacciones_proveedor')->where('id', $transId)->update(['estado' => 'ANULADA', 'motivo_anulacion' => mb_substr(($accion === 'LIBERACION' ? 'Factura liberada: ' : '') . $motivo, 0, 300), 'updated_at' => $ahora]);
            $this->db->table('documentos_proveedor')->where('id', $t['documento_id'])->update(['estado' => $estadoDoc, 'updated_at' => $ahora]);
            $this->evento($transId, (int) $t['documento_id'], $accion, $accion === 'LIBERACION' ? "Factura liberada para otro uso. Motivo: {$motivo}" : "Transacción anulada. Motivo: {$motivo}", $usuario);
        });

        return $this->obtener($transId);
    }

    // ---------------------------------------------------------------- pagos
    /** Cheque de un pago directo al proveedor (los de un comprobante de egreso los emite Tesorería). */
    private function girarCheque(array $in, int $provId, float $monto, string $fecha, string $concepto, ?int $estab, array $usuario): int
    {
        $beneficiario = trim((string) ($in['beneficiario'] ?? '')) ?: (string) $this->db->table('proveedores')->select('razon_social')->where('id', $provId)->get()->getRow('razon_social');

        return (new ChequeService())->emitir([
            'cuenta_bancaria_id' => (int) ($in['cuenta_bancaria_id'] ?? 0), 'numero' => (string) ($in['cheque_numero'] ?? ''),
            'fecha' => (string) (($in['cheque_fecha'] ?? '') ?: date('Y-m-d', strtotime($fecha))), 'beneficiario' => $beneficiario,
            'monto' => $monto, 'concepto' => $concepto, 'establecimiento_id' => $estab,
        ], $usuario);
    }

    public function pagar(int $transId, array $in, array $usuario): array
    {
        $monto = round((float) ($in['monto'] ?? 0), 2);
        $forma = (string) ($in['forma_pago_codigo'] ?? '');
        if ($monto <= 0) {
            throw self::error('El monto del pago debe ser mayor a cero.');
        }
        if (! $this->db->table('formas_pago')->where('codigo', $forma)->countAllResults()) {
            throw self::error('Seleccione la forma de pago.');
        }
        $fecha = (string) ($in['fecha'] ?? date('Y-m-d'));
        if (! strtotime($fecha)) {
            throw self::error('Fecha de pago inválida.');
        }
        $chequeId = null;
        $this->transaccion(function () use ($transId, $monto, $forma, $fecha, $in, $usuario, &$chequeId) {
            $t = $this->bloquear($transId);
            $saldo = round((float) $t['importe_total'] - (float) $t['pagado'] - (float) $t['retenido'], 2);
            $reservado = ComprobanteBancoService::reservado($transId); // comprometido en egresos pendientes de pago
            if ($monto > $saldo - $reservado + 0.001) {
                throw self::error($reservado > 0.004
                    ? sprintf('El pago ($%.2f) supera el saldo disponible ($%.2f): $%.2f están comprometidos en comprobantes de egreso pendientes.', $monto, $saldo - $reservado, $reservado)
                    : sprintf('El pago ($%.2f) supera el saldo por pagar ($%.2f).', $monto, $saldo));
            }
            $ahora = date('Y-m-d H:i:s');
            $chequeId = $forma === ChequeService::FORMA
                ? $this->girarCheque($in, (int) $t['proveedor_id'], $monto, $fecha, 'Pago del documento ' . ($t['numero'] ?: "#{$transId}"), $t['establecimiento_id'] ? (int) $t['establecimiento_id'] : null, $usuario)
                : null;
            $this->db->table('pagos_proveedor')->insert([
                'transaccion_id' => $transId, 'cheque_id' => $chequeId, 'fecha' => date('Y-m-d', strtotime($fecha)), 'monto' => $monto, 'forma_pago_codigo' => $forma,
                'referencia' => $chequeId ? ChequeService::referencia(trim((string) $in['cheque_numero'])) : (mb_substr(trim((string) ($in['referencia'] ?? '')), 0, 100) ?: null), 'observaciones' => mb_substr(trim((string) ($in['observaciones'] ?? '')), 0, 300) ?: null,
                'usuario_id' => $usuario['id'], 'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
            $this->db->table('transacciones_proveedor')->where('id', $transId)->update(['pagado' => round((float) $t['pagado'] + $monto, 2), 'updated_at' => $ahora]);
            $this->evento($transId, (int) $t['documento_id'], 'PAGO', sprintf('Pago de $%.2f', $monto), $usuario);
        });

        return $this->obtener($transId) + ['cheque_id' => $chequeId];
    }

    /**
     * Un solo pago a un proveedor distribuido entre sus cuentas por pagar (las que vencen primero, o las indicadas en `transaccion_ids`).
     *
     * @return array{aplicados: list<array>, monto: float}
     */
    public function pagarProveedor(int $provId, array $in, array $usuario): array
    {
        $monto = round((float) ($in['monto'] ?? 0), 2);
        $forma = (string) ($in['forma_pago_codigo'] ?? '');
        if ($monto <= 0) {
            throw self::error('El monto del pago debe ser mayor a cero.');
        }
        if (! $this->db->table('formas_pago')->where('codigo', $forma)->countAllResults()) {
            throw self::error('Seleccione la forma de pago.');
        }
        $fecha = (string) ($in['fecha'] ?? date('Y-m-d'));
        if (! strtotime($fecha)) {
            throw self::error('Fecha de pago inválida.');
        }
        $ids = array_values(array_filter(array_map('intval', (array) ($in['transaccion_ids'] ?? []))));

        return $this->transaccion(function () use ($provId, $monto, $forma, $fecha, $in, $usuario, $ids) {
            $b = "SELECT * FROM transacciones_proveedor WHERE proveedor_id = ? AND estado = 'REGISTRADA' AND (importe_total - pagado - retenido) > 0.004";
            $p = [$provId];
            if (($a = \App\Libraries\Auth::alcance($usuario)) !== null) { // supervisor local: solo las cuentas de su agencia
                $b .= ' AND establecimiento_id = ' . $a;
            }
            if ($ids) {
                $b .= ' AND id IN (' . implode(',', $ids) . ')';
            }
            $filas = $this->db->query($b . ' ORDER BY COALESCE(vencimiento, fecha), id FOR UPDATE', $p)->getResultArray();
            $restante = $monto;
            $aplicados = [];
            $ahora = date('Y-m-d H:i:s');
            $chequeId = $forma === ChequeService::FORMA
                ? $this->girarCheque($in, $provId, $monto, $fecha, 'Pago de cuentas por pagar', \App\Libraries\Auth::alcance($usuario), $usuario)
                : null;
            foreach ($filas as $t) {
                if ($restante <= 0.004) {
                    break;
                }
                $saldo = round((float) $t['importe_total'] - (float) $t['pagado'] - (float) $t['retenido'] - ComprobanteBancoService::reservado((int) $t['id']), 2);
                if ($saldo <= 0.004) {
                    continue; // todo su saldo está comprometido en egresos pendientes
                }
                $x = round(min($saldo, $restante), 2);
                $this->db->table('pagos_proveedor')->insert([
                    'transaccion_id' => $t['id'], 'cheque_id' => $chequeId, 'fecha' => date('Y-m-d', strtotime($fecha)), 'monto' => $x, 'forma_pago_codigo' => $forma,
                    'referencia' => $chequeId ? ChequeService::referencia(trim((string) $in['cheque_numero'])) : (mb_substr(trim((string) ($in['referencia'] ?? '')), 0, 100) ?: null), 'observaciones' => mb_substr(trim((string) ($in['observaciones'] ?? '')), 0, 300) ?: null,
                    'usuario_id' => $usuario['id'], 'created_at' => $ahora, 'updated_at' => $ahora,
                ]);
                $this->db->table('transacciones_proveedor')->where('id', $t['id'])->update(['pagado' => round((float) $t['pagado'] + $x, 2), 'updated_at' => $ahora]);
                $this->evento((int) $t['id'], (int) $t['documento_id'], 'PAGO', sprintf('Pago de $%.2f (pago múltiple al proveedor)', $x), $usuario);
                $aplicados[] = ['transaccion_id' => (int) $t['id'], 'numero' => $t['numero'], 'monto' => $x];
                $restante = round($restante - $x, 2);
            }
            if ($restante > 0.004) {
                throw self::error(sprintf('El pago ($%.2f) supera lo que se debe al proveedor ($%.2f).', $monto, $monto - $restante));
            }

            return ['aplicados' => $aplicados, 'monto' => $monto, 'cheque_id' => $chequeId];
        });
    }

    public function anularPago(int $pagoId, array $usuario): array
    {
        $pago = $this->db->table('pagos_proveedor')->select('transaccion_id, comprobante_id, cheque_id')->where('id', $pagoId)->get()->getRowArray();
        if (! $pago) {
            throw self::error('Pago no encontrado.', 404);
        }
        if ($pago['comprobante_id']) { // se anula desde el egreso: si ya está pagado exige el código de baja
            $numero = $this->db->table('comprobantes_banco')->select('numero')->where('id', $pago['comprobante_id'])->get()->getRow('numero');
            throw self::error("Este pago pertenece al comprobante de egreso {$numero}: debe anularse desde Tesorería.", 409);
        }
        $transId = (int) $pago['transaccion_id'];
        $this->transaccion(function () use ($pagoId, $pago, $usuario) {
            // un cheque es indivisible: al anular uno de sus pagos se anulan todos y el cheque
            $ids = [$pagoId];
            if ($pago['cheque_id']) {
                $filas = $this->db->query("SELECT p.id, t.establecimiento_id FROM pagos_proveedor p JOIN transacciones_proveedor t ON t.id = p.transaccion_id WHERE p.cheque_id = ? AND p.estado = 'REGISTRADO'", [$pago['cheque_id']])->getResultArray();
                $alcance = \App\Libraries\Auth::alcance($usuario);
                if ($alcance !== null && array_filter($filas, fn ($f) => (int) $f['establecimiento_id'] !== $alcance)) {
                    throw self::error('El cheque de este pago cubre cuentas de otras agencias: debe anularlo administración.', 403);
                }
                $ids = array_values(array_unique(array_merge($ids, array_map('intval', array_column($filas, 'id')))));
            }
            $ahora = date('Y-m-d H:i:s');
            foreach ($ids as $id) {
                $fila = $this->db->table('pagos_proveedor')->select('transaccion_id')->where('id', $id)->get()->getRowArray();
                $t = $this->bloquear((int) $fila['transaccion_id']);
                $p = $this->db->query('SELECT * FROM pagos_proveedor WHERE id = ? FOR UPDATE', [$id])->getRowArray();
                if ($p['estado'] !== 'REGISTRADO') {
                    throw self::error('El pago ya está anulado.', 409);
                }
                $this->db->table('pagos_proveedor')->where('id', $id)->update(['estado' => 'ANULADO', 'updated_at' => $ahora]);
                $this->db->table('transacciones_proveedor')->where('id', $t['id'])->update(['pagado' => max(0, round((float) $t['pagado'] - (float) $p['monto'], 2)), 'updated_at' => $ahora]);
                $this->evento((int) $t['id'], (int) $t['documento_id'], 'PAGO_ANULADO', sprintf('Pago de $%.2f anulado', $p['monto']), $usuario);
            }
            if ($pago['cheque_id']) {
                (new ChequeService())->anular(['id' => $pago['cheque_id']]);
            }
        });

        return $this->obtener($transId);
    }

    // ---------------------------------------------------------------- consulta
    public function obtener(int $id): ?array
    {
        $t = $this->db->table('transacciones_proveedor t')
            ->select('t.*, p.razon_social AS proveedor, p.identificacion AS proveedor_identificacion, e.nombre AS agencia, cg.nombre AS categoria_gasto, d.numero AS factura, d.estado AS factura_estado, d.clave_acceso, d.fecha_emision AS factura_fecha, u.nombre AS usuario')
            ->join('proveedores p', 'p.id = t.proveedor_id')->join('establecimientos e', 'e.id = t.establecimiento_id')->join('categorias_gasto cg', 'cg.id = t.categoria_gasto_id', 'left')
            ->join('documentos_proveedor d', 'd.id = t.documento_id', 'left')->join('usuarios u', 'u.id = t.usuario_id')->where('t.id', $id)->get()->getRowArray();
        if (! $t) {
            return null;
        }
        $t['saldo']    = round((float) $t['importe_total'] - (float) $t['pagado'] - (float) $t['retenido'], 2);
        $t['lineas']   = $this->db->table('transaccion_proveedor_lineas l')->select('l.*, pr.codigo AS producto_codigo, pr.nombre AS producto')->join('productos pr', 'pr.id = l.producto_id', 'left')->where('l.transaccion_id', $id)->orderBy('l.id')->get()->getResultArray();
        $t['pagos']    = $this->db->table('pagos_proveedor pg')->select('pg.*, fp.nombre AS forma_pago')->join('formas_pago fp', 'fp.codigo = pg.forma_pago_codigo')->where('pg.transaccion_id', $id)->orderBy('pg.id')->get()->getResultArray();
        $t['historial'] = $this->db->table('transaccion_eventos ev')->select('ev.*, u.nombre AS usuario, d.numero AS factura')->join('usuarios u', 'u.id = ev.usuario_id', 'left')->join('documentos_proveedor d', 'd.id = ev.documento_id', 'left')->where('ev.transaccion_id', $id)->orderBy('ev.id')->get()->getResultArray();
        $t['retenciones'] = $this->db->table('retenciones r')->select('r.id, r.numero, r.fecha_emision, r.total_retenido, r.estado, r.motivo_anulacion, d.numero AS factura, ce.estado AS estado_sri, ce.id AS comprobante_id')
            ->join('documentos_proveedor d', 'd.id = r.documento_id')->join('comprobantes_electronicos ce', 'ce.retencion_id = r.id', 'left')->where('r.transaccion_id', $id)->orderBy('r.id')->get()->getResultArray();
        // Cadena de facturas (la vigente y las que reemplazó)
        $cadena = [];
        $doc = $t['documento_id'] ? (int) $t['documento_id'] : null;
        while ($doc) {
            $d = $this->db->table('documentos_proveedor')->select('id, numero, estado, fecha_emision, importe_total, motivo, reemplaza_a_id, created_at')->where('id', $doc)->get()->getRowArray();
            if (! $d) {
                break;
            }
            $cadena[] = $d;
            $doc = $d['reemplaza_a_id'] ? (int) $d['reemplaza_a_id'] : null;
        }
        $t['facturas'] = $cadena;

        return $t;
    }

    // ---------------------------------------------------------------- internos
    private function bloquear(int $transId): array
    {
        $t = $this->db->query('SELECT * FROM transacciones_proveedor WHERE id = ? FOR UPDATE', [$transId])->getRowArray();
        if (! $t) {
            throw self::error('Transacción no encontrada.', 404);
        }
        if ($t['estado'] !== 'REGISTRADA') {
            throw self::error('La transacción está anulada.', 409);
        }

        return $t;
    }

    private function establecimiento($id, array $usuario): int
    {
        $id = (int) $id ?: InventarioService::establecimientoDe($usuario);
        if (($a = \App\Libraries\Auth::alcance($usuario)) !== null) { // supervisor local: solo registra en su agencia
            if ($id !== $a) {
                throw self::error('Su usuario es supervisor de una sola agencia: solo puede registrar en ella.', 403);
            }
        }
        if (! $this->db->table('establecimientos')->where(['id' => $id, 'activo' => 1])->countAllResults()) {
            throw self::error('Seleccione la agencia.');
        }

        return $id;
    }

    private function categoriaGasto($id): void
    {
        if (! $id || ! $this->db->table('categorias_gasto')->where(['id' => (int) $id, 'activo' => 1])->countAllResults()) {
            throw self::error('Seleccione la categoría del gasto.');
        }
    }

    /** Proveedor existente (proveedor_id) o se crea/actualiza por identificación (datos del XML o del formulario). */
    private function proveedor(array $in): int
    {
        if (! empty($in['proveedor_id'])) {
            $p = $this->db->table('proveedores')->where(['id' => (int) $in['proveedor_id'], 'activo' => 1])->get()->getRowArray();
            if (! $p) {
                throw self::error('Proveedor no encontrado.');
            }

            return (int) $p['id'];
        }
        $p    = $in['proveedor'] ?? [];
        $tipo = (string) ($p['tipo_identificacion'] ?? '');
        $ident = trim((string) ($p['identificacion'] ?? ''));
        if ($msg = Identificacion::validar($tipo, $ident)) {
            throw self::error('Proveedor: ' . $msg);
        }
        if ($tipo === Identificacion::CONSUMIDOR_FINAL) {
            throw self::error('Proveedor: no puede ser consumidor final.');
        }
        $razon = trim((string) ($p['razon_social'] ?? ''));
        if ($razon === '') {
            throw self::error('Proveedor: la razón social es obligatoria.');
        }
        $ex = $this->db->table('proveedores')->where('identificacion', $ident)->get()->getRowArray();
        if ($ex) {
            return (int) $ex['id'];
        }
        $ahora = date('Y-m-d H:i:s');
        $this->db->table('proveedores')->insert([
            'tipo_identificacion' => $tipo, 'identificacion' => $ident, 'razon_social' => mb_substr($razon, 0, 300),
            'nombre_comercial' => mb_substr((string) ($p['nombre_comercial'] ?? ''), 0, 300) ?: null, 'direccion' => mb_substr((string) ($p['direccion'] ?? ''), 0, 300) ?: null,
            'email' => $p['email'] ?? null, 'telefono' => $p['telefono'] ?? null, 'plazo_dias' => (int) ($p['plazo_dias'] ?? 0), 'activo' => 1, 'created_at' => $ahora, 'updated_at' => $ahora,
        ]);

        return (int) $this->db->insertID();
    }

    /**
     * Valida y guarda la factura del proveedor con sus líneas.
     *
     * @return array{0: array, 1: list<array>} documento (fila) y líneas con `producto_id` para la transacción
     */
    private function crearDocumento(array $d, array $lineasIn, int $provId, ?int $reemplazaA, array $usuario, ?string $motivo = null): array
    {
        $numero = trim((string) ($d['numero'] ?? ''));
        if (! preg_match('/^\d{3}-\d{3}-\d{9}$/', $numero)) {
            throw self::error('El número de la factura debe tener el formato 001-001-000000123.');
        }
        $tipoDoc = (string) ($d['tipo_documento'] ?? '01');
        if (! in_array($tipoDoc, ['01', '02', '03', '99'], true)) {
            throw self::error('Tipo de documento no válido.');
        }
        $clave = trim((string) ($d['clave_acceso'] ?? ''));
        $autFisica = trim((string) ($d['numero_autorizacion'] ?? ''));
        if ($clave === '' && $autFisica !== '' && ! preg_match('/^\d{1,10}$/', $autFisica) && ! preg_match('/^\d{37}$|^\d{49}$/', $autFisica)) {
            throw self::error('El número de autorización de una factura física tiene hasta 10 dígitos.');
        }
        if ($clave !== '') {
            if (! ClaveAcceso::esValida($clave)) {
                throw self::error('La clave de acceso no es válida (49 dígitos y dígito verificador).');
            }
            // La clave debe corresponder a la factura: serie (estab+punto+secuencial) y RUC del proveedor
            if (substr($clave, 24, 15) !== str_replace('-', '', $numero)) {
                throw self::error('La serie de la clave de acceso no coincide con el número de la factura.');
            }
            $pv = $this->db->table('proveedores')->select('tipo_identificacion, identificacion')->where('id', $provId)->get()->getRowArray();
            if ($pv && $pv['tipo_identificacion'] === '04' && substr($clave, 10, 13) !== $pv['identificacion']) {
                throw self::error('El RUC de la clave de acceso no coincide con el del proveedor.');
            }
            $dup = $this->db->table('documentos_proveedor')->select('numero')->where('clave_acceso', $clave)->whereIn('estado', ['DISPONIBLE', 'APLICADO'])->get()->getRowArray();
            if ($dup) {
                throw self::error("Esa clave de acceso ya está registrada en la factura {$dup['numero']}.", 409);
            }
        }
        $f = (string) ($d['fecha_emision'] ?? '');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) || ! strtotime($f)) {
            throw self::error('La fecha de emisión de la factura es obligatoria.');
        }
        if ($f > date('Y-m-d')) {
            throw self::error('La fecha de emisión no puede ser futura.');
        }

        $calc = [];
        $totalSin = $totalDesc = $totalIva = 0.0;
        foreach ($lineasIn as $i => $l) {
            $n = $i + 1;
            $desc = trim((string) ($l['descripcion'] ?? ''));
            $cant = round((float) ($l['cantidad'] ?? 0), 4);
            $pu   = round((float) ($l['precio_unitario'] ?? 0), 6);
            $dto  = round((float) ($l['descuento'] ?? 0), 2);
            if ($desc === '' || mb_strlen($desc) > 300) {
                throw self::error("Línea {$n}: la descripción es obligatoria (máx. 300).");
            }
            if ($cant <= 0 || $pu < 0) {
                throw self::error("Línea {$n}: cantidad y precio deben ser válidos.");
            }
            $bruto = CalculadoraVenta::r2($cant * $pu);
            if ($dto < 0 || $dto > $bruto + 0.001) {
                throw self::error("Línea {$n}: el descuento no puede superar el valor de la línea.");
            }
            $imp  = $this->impuesto((float) ($l['tarifa_iva'] ?? 15));
            $base = CalculadoraVenta::r2($bruto - $dto);
            $iva  = CalculadoraVenta::r2($base * (float) $imp['tarifa'] / 100);
            $calc[] = [
                'codigo' => mb_substr((string) ($l['codigo'] ?? ''), 0, 50) ?: null, 'descripcion' => $desc, 'cantidad' => $cant, 'precio_unitario' => $pu, 'descuento' => $dto,
                'base_imponible' => $base, 'codigo_impuesto' => $imp['codigo_impuesto'], 'codigo_porcentaje' => $imp['codigo_porcentaje'], 'tarifa' => (float) $imp['tarifa'], 'valor_iva' => $iva,
                'producto_id' => ! empty($l['producto_id']) ? (int) $l['producto_id'] : null,
            ];
            $totalSin  = CalculadoraVenta::r2($totalSin + $base);
            $totalDesc = CalculadoraVenta::r2($totalDesc + $dto);
            $totalIva  = CalculadoraVenta::r2($totalIva + $iva);
        }
        if (! $calc) {
            throw self::error('La factura no tiene líneas.');
        }
        $total = CalculadoraVenta::r2($totalSin + $totalIva);
        // Total declarado por el proveedor (p. ej. del XML): se respeta si difiere solo por redondeo
        if (isset($d['importe_total']) && abs((float) $d['importe_total'] - $total) <= 0.05 && abs((float) $d['importe_total'] - $total) > 0.0001) {
            $total    = round((float) $d['importe_total'], 2);
            $totalIva = CalculadoraVenta::r2($total - $totalSin);
        } elseif (isset($d['importe_total']) && abs((float) $d['importe_total'] - $total) > 0.05 && ($d['origen'] ?? '') === 'XML') {
            throw self::error(sprintf('El total del XML ($%.2f) no coincide con la suma de sus líneas ($%.2f).', $d['importe_total'], $total));
        }

        $ahora = date('Y-m-d H:i:s');
        $fila = [
            'proveedor_id' => $provId, 'tipo_documento' => $tipoDoc, 'numero' => $numero, 'clave_acceso' => $clave ?: null,
            'numero_autorizacion' => mb_substr(trim((string) ($d['numero_autorizacion'] ?? '')), 0, 49) ?: null, 'fecha_emision' => $f,
            'total_sin_impuestos' => $totalSin, 'total_descuento' => $totalDesc, 'total_iva' => $totalIva, 'importe_total' => $total,
            'estado' => 'DISPONIBLE', 'reemplaza_a_id' => $reemplazaA, 'motivo' => $motivo ? mb_substr($motivo, 0, 300) : null,
            'origen' => ($d['origen'] ?? '') === 'XML' ? 'XML' : 'MANUAL', 'xml_origen' => ($d['origen'] ?? '') === 'XML' ? ($d['xml_origen'] ?? null) : null,
            'usuario_id' => $usuario['id'], 'created_at' => $ahora, 'updated_at' => $ahora,
        ];
        $this->db->table('documentos_proveedor')->insert($fila);
        $docId = (int) $this->db->insertID();
        foreach ($calc as $k => $l) {
            $this->db->table('documento_proveedor_lineas')->insert(['documento_id' => $docId] + array_diff_key($l, ['producto_id' => 1]));
            $calc[$k]['documento_linea_id'] = (int) $this->db->insertID();
        }

        return [['id' => $docId] + $fila, $calc];
    }

    private function impuesto(float $tarifa): array
    {
        $b = $this->db->table('impuestos')->where(['codigo_impuesto' => '2', 'tarifa' => $tarifa, 'activo' => 1]);
        $r = ($tarifa == 0.0 ? $b->where('codigo_porcentaje', '0') : $b)->get()->getRowArray();
        if (! $r) {
            throw self::error("La tarifa de IVA {$tarifa}% no existe o está inactiva.");
        }

        return $r;
    }

    /** COMPRA: cada línea debe estar asociada a un bien del catálogo. GASTO: no usa productos. */
    private function validarLineasTransaccion(string $tipo, array $lineas): void
    {
        if ($tipo !== 'COMPRA') {
            return;
        }
        foreach ($lineas as $i => $l) {
            $n = $i + 1;
            if (empty($l['producto_id'])) {
                throw self::error("Línea {$n} («{$l['descripcion']}»): seleccione el producto del inventario al que ingresa.");
            }
            $p = $this->db->table('productos')->select('tipo, nombre')->where('id', (int) $l['producto_id'])->get()->getRowArray();
            if (! $p) {
                throw self::error("Línea {$n}: el producto no existe.");
            }
            if ($p['tipo'] !== 'BIEN') {
                throw self::error("Línea {$n}: «{$p['nombre']}» es un servicio y no maneja inventario. Registre esa factura como gasto.");
            }
        }
    }

    private function insertarLineas(int $transId, array $lineas): void
    {
        foreach ($lineas as $l) {
            $cant = (float) $l['cantidad'];
            $this->db->table('transaccion_proveedor_lineas')->insert([
                'transaccion_id' => $transId, 'producto_id' => $l['producto_id'] ?: null, 'descripcion' => $l['descripcion'], 'cantidad' => $cant,
                'costo_unitario' => $cant > 0 ? round((float) $l['base_imponible'] / $cant, 6) : 0, 'base_imponible' => $l['base_imponible'],
                'tarifa' => $l['tarifa'], 'valor_iva' => $l['valor_iva'],
            ]);
        }
    }

    /**
     * Ajusta inventario por la diferencia entre las líneas anteriores y las nuevas (por producto) y actualiza el costo con el último costo de compra.
     */
    private function aplicarInventario(int $transId, int $estab, array $antes, array $despues, int $usuarioId): void
    {
        $suma = static function (array $ls): array {
            $o = [];
            foreach ($ls as $l) {
                if (! empty($l['producto_id'])) {
                    $o[(int) $l['producto_id']] = ($o[(int) $l['producto_id']] ?? 0) + (float) $l['cantidad'];
                }
            }

            return $o;
        };
        $a = $suma($antes);
        $d = $suma($despues);
        $ids = array_unique(array_merge(array_keys($a), array_keys($d)));
        sort($ids);
        foreach ($ids as $pid) { // orden estable: evita bloqueos cruzados
            $p = $this->db->query('SELECT id, nombre, costo FROM productos WHERE id = ? FOR UPDATE', [$pid])->getRowArray();
            $delta = round(($d[$pid] ?? 0) - ($a[$pid] ?? 0), 4);
            if ($delta > 0) {
                InventarioService::ingresar($pid, $estab, $delta, 'COMPRA', $transId, $usuarioId);
            } elseif ($delta < 0) {
                InventarioService::egresar($pid, $estab, -$delta, 'AJUSTE_COMPRA', $transId, $usuarioId, (string) ($p['nombre'] ?? ''));
            }
        }
        // Último costo de compra (sin IVA, neto de descuento) de cada producto de la nueva factura
        foreach ($despues as $l) {
            if (empty($l['producto_id']) || (float) $l['cantidad'] <= 0) {
                continue;
            }
            $costo = round((float) $l['base_imponible'] / (float) $l['cantidad'], 6);
            $p     = $this->db->table('productos')->select('costo')->where('id', (int) $l['producto_id'])->get()->getRowArray();
            if ($p && abs((float) $p['costo'] - $costo) > 0.0000005) {
                $this->db->table('productos')->where('id', (int) $l['producto_id'])->update(['costo' => $costo, 'updated_at' => date('Y-m-d H:i:s')]);
                HistorialProductos::registrar((int) $l['producto_id'], ['costo' => $p['costo']], ['costo' => $costo], 'compra:' . $transId);
            }
        }
    }

    private function evento(int $transId, ?int $docId, string $accion, string $detalle, array $usuario): void
    {
        $this->db->table('transaccion_eventos')->insert([
            'transaccion_id' => $transId, 'documento_id' => $docId, 'accion' => $accion, 'detalle' => mb_substr($detalle, 0, 500),
            'usuario_id' => $usuario['id'] ?? null, 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }
}
