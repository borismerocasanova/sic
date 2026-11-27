<?php

namespace App\Services;

use App\Libraries\Caja;
use App\Libraries\Sri\CalculadoraVenta;
use App\Libraries\Sri\ClaveAcceso;
use App\Libraries\Sri\Identificacion;
use App\Libraries\Sri\NotaCreditoXml;
use CodeIgniter\Database\BaseConnection;

/**
 * Notas de crédito (devoluciones) sobre facturas AUTORIZADAS de clientes identificados:
 *  - PRODUCTOS: devuelve cantidades de las líneas de la factura (con su descuento proporcional) y puede reingresar stock.
 *  - VALOR: descuentos o conceptos sin devolución de producto; se indica concepto, valor con IVA y tarifa.
 * La suma de las notas de una factura nunca supera su total.
 */
class NotaCreditoService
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

    /** Datos para la pantalla: líneas con lo ya devuelto y el saldo disponible, más las notas existentes. */
    public function disponible(int $ventaId): array
    {
        $v = $this->db->table('ventas v')->select('v.*, c.tipo_identificacion, c.razon_social AS cliente, c.identificacion, ce.estado AS estado_sri')
            ->join('clientes c', 'c.id = v.cliente_id')->join('comprobantes_electronicos ce', 'ce.venta_id = v.id', 'left')->where('v.id', $ventaId)->get()->getRowArray();
        if (! $v) {
            throw self::error('Venta no encontrada.', 404);
        }
        $dev = [];
        foreach ($this->db->query('SELECT d.venta_detalle_id, SUM(d.cantidad) cant FROM nota_credito_detalles d JOIN notas_credito n ON n.id = d.nota_credito_id WHERE n.venta_id = ? AND d.venta_detalle_id IS NOT NULL GROUP BY d.venta_detalle_id', [$ventaId])->getResultArray() as $r) {
            $dev[$r['venta_detalle_id']] = (float) $r['cant'];
        }
        $lineas = [];
        foreach ($this->db->table('venta_detalles')->where('venta_id', $ventaId)->orderBy('id')->get()->getResultArray() as $d) {
            $ya = $dev[$d['id']] ?? 0.0;
            $lineas[] = [
                'id' => (int) $d['id'], 'producto_id' => (int) $d['producto_id'], 'codigo' => $d['codigo'], 'descripcion' => $d['descripcion'],
                'cantidad' => (float) $d['cantidad'], 'devuelta' => $ya, 'disponible' => max(0.0, round((float) $d['cantidad'] - $ya, 4)),
                'precio_unitario' => (float) $d['precio_unitario'], 'descuento' => (float) $d['descuento'], 'tarifa' => (float) $d['tarifa'],
            ];
        }
        $notas = $this->db->table('notas_credito n')->select('n.id, n.numero, n.fecha_emision, n.tipo, n.motivo, n.importe_total, ce.estado AS estado_sri')
            ->join('comprobantes_electronicos ce', 'ce.nota_credito_id = n.id', 'left')->where('n.venta_id', $ventaId)->orderBy('n.id')->get()->getResultArray();
        $acreditado = array_sum(array_column($notas, 'importe_total'));

        return [
            'venta' => ['id' => (int) $v['id'], 'numero' => $v['numero'], 'cliente' => $v['cliente'], 'identificacion' => $v['identificacion'], 'importe_total' => (float) $v['importe_total'], 'estado_sri' => $v['estado_sri'], 'estado' => $v['estado']],
            'permitida' => $v['tipo_comprobante'] !== VentaService::TIPO_NOTA_VENTA && $v['estado'] === 'EMITIDA' && $v['estado_sri'] === 'AUTORIZADO' && $v['tipo_identificacion'] !== Identificacion::CONSUMIDOR_FINAL,
            'motivo_no_permitida' => $v['tipo_comprobante'] === VentaService::TIPO_NOTA_VENTA ? 'Una nota de venta no admite nota de crédito: anúlela y emita otra.' : ($v['tipo_identificacion'] === Identificacion::CONSUMIDOR_FINAL ? 'Las notas de crédito solo se emiten a clientes identificados, no a consumidor final.'
                : ($v['estado'] !== 'EMITIDA' ? 'La factura está anulada.' : ($v['estado_sri'] !== 'AUTORIZADO' ? 'La factura aún no está autorizada por el SRI. Envíela desde Comprobantes electrónicos.' : null))),
            'lineas' => $lineas, 'notas' => $notas,
            'acreditado' => round($acreditado, 2), 'saldo' => max(0.0, round((float) $v['importe_total'] - $acreditado, 2)),
        ];
    }

    /**
     * @param array{venta_id: int, tipo: string, motivo: string, items: list<array>, reingresa_stock?: bool, efectivo_devuelto?: float} $in
     *
     * @return array{id: int, numero: string, clave_acceso: string, importe_total: float}
     */
    public function emitir(array $in, array $usuario): array
    {
        $tipo   = $in['tipo'] ?? '';
        $motivo = trim((string) ($in['motivo'] ?? ''));
        if (! in_array($tipo, ['PRODUCTOS', 'VALOR'], true)) {
            throw self::error('Indique si la nota es por productos o por valor.');
        }
        if ($motivo === '' || mb_strlen($motivo) > 300) {
            throw self::error('El motivo es obligatorio (máx. 300 caracteres).');
        }
        if (empty($in['items']) || ! is_array($in['items'])) {
            throw self::error('La nota de crédito no tiene líneas.');
        }

        $this->db->transException(true)->transStart();
        try {
            $r = $this->persistir($in, $tipo, $motivo, $usuario);
            $this->db->transComplete();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return $r;
    }

    private function persistir(array $in, string $tipo, string $motivo, array $usuario): array
    {
        $ventaId = (int) ($in['venta_id'] ?? 0);
        $v = $this->db->query('SELECT * FROM ventas WHERE id = ? FOR UPDATE', [$ventaId])->getRowArray(); // serializa devoluciones de una misma factura
        if (! $v) {
            throw self::error('Factura no encontrada.', 404);
        }
        if ($v['tipo_comprobante'] === VentaService::TIPO_NOTA_VENTA) {
            throw self::error('Una nota de venta no admite nota de crédito: anúlela y emita otra.', 409);
        }
        $cliente = $this->db->table('clientes')->where('id', $v['cliente_id'])->get()->getRowArray();
        if ($cliente['tipo_identificacion'] === Identificacion::CONSUMIDOR_FINAL) {
            throw self::error('Las notas de crédito solo se emiten a clientes identificados, no a consumidor final.');
        }
        if ($v['estado'] !== 'EMITIDA') {
            throw self::error('La factura está anulada.');
        }
        $fe = $this->db->table('comprobantes_electronicos')->where('venta_id', $ventaId)->get()->getRowArray();
        if (! $fe || $fe['estado'] !== 'AUTORIZADO') {
            throw self::error('La factura aún no está autorizada por el SRI: no se puede emitir una nota de crédito sobre ella.', 409);
        }
        $empresa = $this->db->table('empresa')->where('id', 1)->get()->getRowArray();

        // --- Líneas
        $lineasIn = [];
        if ($tipo === 'PRODUCTOS') {
            $disp = $this->disponible($ventaId);
            $mapa = array_column($disp['lineas'], null, 'id');
            $det  = $this->db->table('venta_detalles')->where('venta_id', $ventaId)->get()->getResultArray();
            $det  = array_column($det, null, 'id');
            $vistos = [];
            foreach ($in['items'] as $it) {
                $did  = (int) ($it['venta_detalle_id'] ?? 0);
                $cant = round((float) ($it['cantidad'] ?? 0), 4);
                if (! isset($mapa[$did])) {
                    throw self::error('Una línea no pertenece a la factura.');
                }
                if (isset($vistos[$did])) {
                    throw self::error('Una línea de la factura está repetida.');
                }
                $vistos[$did] = true;
                if ($cant <= 0) {
                    continue;
                }
                $m = $mapa[$did];
                if ($cant > $m['disponible'] + 0.00005) {
                    throw self::error("«{$m['descripcion']}»: solo quedan {$m['disponible']} por devolver (vendidas {$m['cantidad']}, ya devueltas {$m['devuelta']}).");
                }
                $d      = $det[$did];
                $total  = (float) $d['cantidad'];
                // Descuento proporcional; al devolver todo lo que queda, se usa el descuento restante para no dejar centavos sueltos
                $yaDesc = $this->db->query('SELECT COALESCE(SUM(descuento),0) s FROM nota_credito_detalles WHERE venta_detalle_id = ?', [$did])->getRowArray()['s'];
                $desc   = abs($cant - $m['disponible']) < 0.00005
                    ? max(0.0, round((float) $d['descuento'] - (float) $yaDesc, 2))
                    : CalculadoraVenta::r2((float) $d['descuento'] * $cant / $total);
                $lineasIn[] = [
                    'producto' => [
                        'id' => (int) $d['producto_id'], 'codigo' => $d['codigo'], 'nombre' => $d['descripcion'], 'codigo_impuesto' => $d['codigo_impuesto'],
                        'codigo_porcentaje' => $d['codigo_porcentaje'], 'tarifa' => (float) $d['tarifa'],
                    ],
                    'cantidad' => $cant, 'precio_unitario' => (float) $d['precio_unitario'], 'descuento' => $desc, '_detalle_id' => $did,
                ];
            }
        } else {
            foreach ($in['items'] as $it) {
                $concepto = trim((string) ($it['concepto'] ?? ''));
                $valor    = round((float) ($it['valor'] ?? 0), 2); // con IVA
                if ($concepto === '' || mb_strlen($concepto) > 300) {
                    throw self::error('Cada concepto requiere una descripción (máx. 300 caracteres).');
                }
                if ($valor <= 0) {
                    throw self::error("El valor de «{$concepto}» debe ser mayor a cero.");
                }
                $imp = $this->impuestoPorTarifa((float) ($it['tarifa_iva'] ?? 15));
                $base = CalculadoraVenta::r2($valor / (1 + (float) $imp['tarifa'] / 100));
                $lineasIn[] = [
                    'producto' => ['id' => 0, 'codigo' => 'DEV', 'nombre' => $concepto, 'codigo_impuesto' => $imp['codigo_impuesto'], 'codigo_porcentaje' => $imp['codigo_porcentaje'], 'tarifa' => (float) $imp['tarifa']],
                    'cantidad' => 1.0, 'precio_unitario' => $base, 'descuento' => 0.0, 'pvp' => $valor, '_detalle_id' => null,
                ];
            }
        }
        if (! $lineasIn) {
            throw self::error('Indique al menos una línea con cantidad o valor mayor a cero.');
        }

        $calculo = CalculadoraVenta::calcular($lineasIn);
        $total   = $calculo['importe_total'];
        if ($total <= 0) {
            throw self::error('El total de la nota de crédito debe ser mayor a cero.');
        }
        $acreditado = (float) $this->db->query('SELECT COALESCE(SUM(importe_total),0) s FROM notas_credito WHERE venta_id = ?', [$ventaId])->getRowArray()['s'];
        $saldo      = round((float) $v['importe_total'] - $acreditado, 2);
        if ($total > $saldo + 0.001) {
            throw self::error(sprintf('La nota ($%.2f) supera el saldo acreditable de la factura ($%.2f).', $total, max(0, $saldo)));
        }

        // --- Efectivo devuelto desde la caja
        $efectivo = round((float) ($in['efectivo_devuelto'] ?? 0), 2);
        if ($efectivo < 0 || $efectivo > $total + 0.001) {
            throw self::error('El efectivo devuelto no puede superar el total de la nota.');
        }
        $sesion = $efectivo > 0 ? Caja::sesion($usuario) : null;
        if ($efectivo > 0 && ! $sesion) {
            throw self::error('Para devolver efectivo debe tener una caja abierta.', 409);
        }

        // --- Numeración: mismo punto de emisión de la factura
        $pe = $this->db->table('puntos_emision pe')->select('pe.*, e.codigo AS estab, e.id AS estab_id, e.direccion AS estab_dir, e.nombre_comercial AS estab_nombre_comercial')
            ->join('establecimientos e', 'e.id = pe.establecimiento_id')->where('pe.id', $v['punto_emision_id'])->get()->getRowArray();
        $sec = $this->db->query('SELECT id, ultimo FROM secuenciales WHERE punto_emision_id = ? AND tipo_comprobante = ? FOR UPDATE', [$pe['id'], NotaCreditoXml::TIPO])->getRowArray();
        if (! $sec) {
            $this->db->table('secuenciales')->insert(['punto_emision_id' => $pe['id'], 'tipo_comprobante' => NotaCreditoXml::TIPO, 'ultimo' => 0]);
            $sec = ['id' => $this->db->insertID(), 'ultimo' => 0];
        }
        $nuevo = (int) $sec['ultimo'] + 1;
        $this->db->table('secuenciales')->where('id', $sec['id'])->update(['ultimo' => $nuevo]);
        $secuencial = str_pad((string) $nuevo, 9, '0', STR_PAD_LEFT);
        $ahora      = date('Y-m-d H:i:s');

        $cab = [
            'venta_id' => $ventaId, 'cliente_id' => $v['cliente_id'], 'usuario_id' => $usuario['id'], 'punto_emision_id' => $pe['id'],
            'sesion_caja_id' => $sesion['id'] ?? null, 'tipo' => $tipo, 'motivo' => $motivo,
            'establecimiento' => $pe['estab'], 'punto_emision' => $pe['codigo'], 'secuencial' => $secuencial, 'numero' => "{$pe['estab']}-{$pe['codigo']}-{$secuencial}",
            'fecha_emision' => $ahora, 'total_sin_impuestos' => $calculo['total_sin_impuestos'], 'total_iva' => $calculo['total_iva'], 'importe_total' => $total,
            'reingresa_stock' => $tipo === 'PRODUCTOS' && ! empty($in['reingresa_stock']) ? 1 : 0, 'efectivo_devuelto' => $efectivo,
            'estado' => 'EMITIDA', 'created_at' => $ahora, 'updated_at' => $ahora,
        ];
        $this->db->table('notas_credito')->insert($cab);
        $notaId = (int) $this->db->insertID();

        foreach ($calculo['lineas'] as $i => $l) {
            $this->db->table('nota_credito_detalles')->insert([
                'nota_credito_id' => $notaId, 'venta_detalle_id' => $lineasIn[$i]['_detalle_id'], 'producto_id' => $l['producto_id'] ?: null,
                'codigo' => $l['codigo'], 'descripcion' => $l['descripcion'], 'cantidad' => $l['cantidad'], 'precio_unitario' => $l['precio_unitario'],
                'descuento' => $l['descuento'], 'base_imponible' => $l['base_imponible'], 'codigo_impuesto' => $l['codigo_impuesto'],
                'codigo_porcentaje' => $l['codigo_porcentaje'], 'tarifa' => $l['tarifa'], 'valor_iva' => $l['valor_iva'],
            ]);
        }

        // --- Reingreso de stock a la agencia donde se vendió
        if ($cab['reingresa_stock']) {
            $agregado = [];
            foreach ($calculo['lineas'] as $l) {
                $agregado[$l['producto_id']] = ($agregado[$l['producto_id']] ?? 0) + (float) $l['cantidad'];
            }
            foreach ($agregado as $pid => $cant) {
                $p = $this->db->query('SELECT id, tipo FROM productos WHERE id = ? FOR UPDATE', [$pid])->getRowArray();
                if ($p && $p['tipo'] === 'BIEN') {
                    InventarioService::ingresar((int) $pid, (int) ($v['bodega_id'] ?: $pe['estab_id']), $cant, 'NOTA_CREDITO', $notaId, (int) $usuario['id']);
                }
            }
        }

        // --- Comprobante electrónico (sin firmar; se firma y envía desde Comprobantes electrónicos)
        $clave = ClaveAcceso::generar(new \DateTimeImmutable($ahora), NotaCreditoXml::TIPO, $empresa['ruc'], (int) $empresa['ambiente'], $pe['estab'], $pe['codigo'], $secuencial, (int) $empresa['tipo_emision']);
        $xml = (new NotaCreditoXml())->generar($empresa, $cab, ['numero' => $v['numero'], 'fecha_emision' => $v['fecha_emision']], $cliente, $calculo, $clave, $pe['estab_dir'], $pe['estab_nombre_comercial']);
        $this->db->table('comprobantes_electronicos')->insert([
            'venta_id' => null, 'tipo_comprobante' => NotaCreditoXml::TIPO, 'nota_credito_id' => $notaId, 'clave_acceso' => $clave,
            'ambiente' => $empresa['ambiente'], 'estado' => 'PENDIENTE', 'xml_generado' => $xml, 'created_at' => $ahora, 'updated_at' => $ahora,
        ]);

        // Si la factura fue a crédito, la nota reduce el saldo por cobrar
        (new CreditoService())->aplicarNotaCredito($ventaId, $notaId, $total, (int) $usuario['id']);

        return ['id' => $notaId, 'numero' => $cab['numero'], 'clave_acceso' => $clave, 'importe_total' => $total];
    }

    private function impuestoPorTarifa(float $t): array
    {
        $b = $this->db->table('impuestos')->where(['codigo_impuesto' => '2', 'tarifa' => $t, 'activo' => 1]);
        $r = ($t == 0.0 ? $b->where('codigo_porcentaje', '0') : $b)->get()->getRowArray();
        if (! $r) {
            throw self::error('La tarifa de IVA indicada no existe o está inactiva.');
        }

        return $r;
    }
}
