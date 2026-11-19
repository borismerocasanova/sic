<?php

namespace App\Services;

use App\Libraries\Precios;
use App\Libraries\Sri\CalculadoraVenta;
use CodeIgniter\Database\BaseConnection;

/**
 * Proformas (cotizaciones). El vendedor negocia el precio de cada producto sin bajar del mínimo
 * (precio mínimo del producto, o costo + margen mínimo). El mínimo rige para todos los roles: nadie puede guardar una proforma por debajo de él.
 */
class ProformaService
{
    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    private static function error(string $m, int $c = 422): \DomainException
    {
        return new \DomainException($m, $c);
    }

    /**
     * @param array{cliente_id?: int, items: list<array{producto_id: int, cantidad: float, pvp?: float}>, dias?: int, observaciones?: string} $in
     * `pvp` es el precio unitario CON IVA acordado con el cliente (lo que ve el vendedor).
     */
    public function guardar(array $in, array $usuario, ?int $id = null): array
    {
        $empresa = $this->db->table('empresa')->where('id', 1)->get()->getRowArray();
        $margen  = (float) ($empresa['margen_minimo_pct'] ?? 10);

        if ($id !== null) {
            $actual = $this->db->table('proformas')->where('id', $id)->get()->getRowArray();
            if (! $actual) {
                throw self::error('Proforma no encontrada.', 404);
            }
            $this->verificarAcceso($actual, $usuario);
            if ($actual['estado'] !== 'ABIERTA') {
                throw self::error($actual['estado'] === 'CON_ORDEN' ? 'La proforma ya tiene una orden de venta y no se puede modificar.' : 'Solo se pueden modificar proformas abiertas.', 409);
            }
        }

        $cliente = $this->db->table('clientes')->where(['id' => $in['cliente_id'] ?? 1, 'activo' => 1])->get()->getRowArray();
        if (! $cliente) {
            throw self::error('Cliente no encontrado.');
        }
        self::verificarCliente($cliente);
        $items = $in['items'] ?? [];
        if (! $items || count($items) > 200) {
            throw self::error('La proforma debe tener entre 1 y 200 productos.');
        }

        $ids = array_values(array_unique(array_map(fn ($i) => (int) ($i['producto_id'] ?? 0), $items)));
        $productos = [];
        foreach ($this->db->table('productos p')->select('p.*, i.codigo_impuesto, i.codigo_porcentaje, i.tarifa')
            ->join('impuestos i', 'i.id = p.impuesto_id')->whereIn('p.id', $ids)->where('p.activo', 1)->get()->getResultArray() as $p) {
            $productos[$p['id']] = $p;
        }

        $lineasIn = [];
        $snap     = [];
        foreach ($items as $i) {
            $p = $productos[(int) ($i['producto_id'] ?? 0)] ?? null;
            if (! $p) {
                throw self::error('Producto inexistente o inactivo (id ' . ($i['producto_id'] ?? '?') . ').');
            }
            $cant = round((float) ($i['cantidad'] ?? 0), 4);
            if ($cant <= 0) {
                throw self::error("Cantidad inválida para {$p['nombre']}.");
            }
            $t        = (float) $p['tarifa'];
            $lista    = (float) $p['precio'];
            $minimo   = Precios::minimoEfectivo($p, $margen);
            $pvpMin   = Precios::conIva($minimo, $t);
            $pvp      = isset($i['pvp']) && $i['pvp'] !== '' ? round((float) $i['pvp'], 2) : Precios::conIva($lista, $t);
            if ($pvp <= 0) {
                throw self::error("Indique un precio válido para {$p['nombre']}.");
            }
            // El precio mínimo es un piso para todos los roles (vendedor, supervisor y administrador)
            if ($pvp < $pvpMin - 0.004 && Precios::controlaMinimo()) {
                throw self::error(sprintf('El precio de «%s» ($%.2f) es menor al mínimo permitido ($%.2f).', $p['nombre'], $pvp, $pvpMin));
            }
            $unit = round($pvp / (1 + $t / 100), 6);
            if ($unit > $lista + 0.000001) {
                throw self::error(sprintf('El precio de «%s» ($%.2f) no puede superar el precio de lista ($%.2f).', $p['nombre'], $pvp, Precios::conIva($lista, $t)));
            }
            // El precio acordado se expresa como % de descuento sobre la lista: es lo que se guarda y se factura
            $bruto = CalculadoraVenta::r2($cant * $lista);
            $pct   = $bruto > 0 ? max(0.0, round(($bruto - CalculadoraVenta::r2($cant * $unit)) / $bruto * 100, 4)) : 0.0;
            $lineasIn[] = ['producto' => $p, 'cantidad' => $cant, 'precio_unitario' => $lista, 'descuento' => CalculadoraVenta::r2($bruto * $pct / 100), 'descuento_pct' => $pct, 'pvp' => $pvp];
            $snap[]     = ['lista' => $lista, 'minimo' => $minimo, 'unit' => $unit];
        }
        $calculo = CalculadoraVenta::calcular($lineasIn);

        $estab = InventarioService::establecimientoDe($usuario) ?: null; // agencia de la caja abierta o asignada
        // Bodega de la que se descontará el stock (según la configuración: la propia, la que elija el vendedor o la central)
        $pedida = isset($in['bodega_id']) ? (int) $in['bodega_id'] : (int) ($actual['bodega_id'] ?? 0);
        $bodega = \App\Libraries\Bodega::resolver($pedida ?: null, (int) $estab);

        // Vendedor: el elegido (empleado) o, si no se indica, el que ya tenía / el del usuario que registra
        $vendedorId = $actual['vendedor_empleado_id'] ?? null;
        if (array_key_exists('vendedor_empleado_id', $in)) {
            $vid = (int) $in['vendedor_empleado_id'];
            $e   = $vid ? $this->db->table('empleados e')->select('e.id')->where(['e.id' => $vid, 'e.activo' => 1])->get()->getRowArray() : null;
            if ($vid && ! $e) {
                throw self::error('El vendedor seleccionado no existe o está inactivo.');
            }
            $vendedorId = $e ? (int) $e['id'] : null;
        }
        if ($id === null && ($empresa['vendedor_modo'] ?? 'USUARIO') === 'EMPLEADO' && ! $vendedorId && empty($usuario['empleado_id'])) {
            throw self::error('Seleccione el empleado vendedor de esta proforma.');
        }

        $dias   = max(1, min(365, (int) ($in['dias'] ?? $empresa['proforma_dias'] ?? 15)));
        $ahora  = date('Y-m-d H:i:s');
        $cab = [
            'cliente_id' => $cliente['id'], 'establecimiento_id' => $estab, 'bodega_id' => $bodega, 'vendedor_empleado_id' => $vendedorId, 'valida_hasta' => date('Y-m-d', strtotime("+{$dias} days")),
            'total_sin_impuestos' => $calculo['total_sin_impuestos'], 'total_iva' => $calculo['total_iva'], 'importe_total' => $calculo['importe_total'],
            'observaciones' => trim((string) ($in['observaciones'] ?? '')) ?: null, 'updated_at' => $ahora,
        ];

        $this->db->transException(true)->transStart();
        if ($id === null) {
            $this->db->table('proformas')->insert($cab + ['usuario_id' => $usuario['id'], 'fecha' => date('Y-m-d'), 'estado' => 'ABIERTA', 'created_at' => $ahora]);
            $id = (int) $this->db->insertID();
            $this->db->table('proformas')->where('id', $id)->update(['numero' => 'PF-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT)]);
        } else {
            $this->db->table('proformas')->where('id', $id)->update($cab);
            $this->db->table('proforma_detalles')->where('proforma_id', $id)->delete();
        }
        foreach ($calculo['lineas'] as $k => $l) {
            $this->db->table('proforma_detalles')->insert([
                'proforma_id' => $id, 'producto_id' => $l['producto_id'], 'codigo' => $l['codigo'], 'descripcion' => $l['descripcion'],
                'cantidad' => $l['cantidad'], 'precio_lista' => $snap[$k]['lista'], 'precio_minimo' => $snap[$k]['minimo'],
                'precio_unitario' => $snap[$k]['unit'], 'descuento_pct' => $l['descuento_pct'], 'base_imponible' => $l['base_imponible'],
                'codigo_impuesto' => $l['codigo_impuesto'], 'codigo_porcentaje' => $l['codigo_porcentaje'], 'tarifa' => $l['tarifa'], 'valor_iva' => $l['valor_iva'],
            ]);
        }
        $this->db->transComplete();

        return $this->obtener($id);
    }

    /** Las proformas requieren un cliente identificado (no consumidor final). */
    private static function verificarCliente(array $cliente): void
    {
        if (($cliente['tipo_identificacion'] ?? '') === '07') {
            throw self::error('Seleccione un cliente identificado: no se emiten proformas a consumidor final.', 422);
        }
    }

    public function anular(int $id, array $usuario): array
    {
        $p = $this->db->table('proformas')->where('id', $id)->get()->getRowArray();
        if (! $p) {
            throw self::error('Proforma no encontrada.', 404);
        }
        $this->verificarAcceso($p, $usuario);
        if ($p['estado'] !== 'ABIERTA') {
            throw self::error('Solo se pueden anular proformas abiertas.', 409);
        }
        $this->db->table('proformas')->where('id', $id)->update(['estado' => 'ANULADA', 'updated_at' => date('Y-m-d H:i:s')]);

        return $this->obtener($id);
    }

    /**
     * Cierra la proforma con una orden de venta: desde ese momento no se puede modificar ni anular por el vendedor,
     * y la orden es el documento que se factura en el POS.
     */
    public function generarOrden(int $id, array $usuario, ?string $observaciones = null): array
    {
        $this->db->transException(true)->transStart();
        $pf = $this->db->query('SELECT * FROM proformas WHERE id = ? FOR UPDATE', [$id])->getRowArray();
        if (! $pf) {
            $this->db->transRollback();
            throw self::error('Proforma no encontrada.', 404);
        }
        try {
            $this->verificarAcceso($pf, $usuario);
            self::verificarCliente($this->db->table('clientes')->where('id', $pf['cliente_id'])->get()->getRowArray() ?? []);
            if ($pf['estado'] === 'CON_ORDEN') {
                throw self::error('La proforma ya tiene una orden de venta.', 409);
            }
            if ($pf['estado'] !== 'ABIERTA') {
                throw self::error('Solo una proforma abierta puede generar una orden.', 409);
            }
            if ($pf['valida_hasta'] < date('Y-m-d')) {
                throw self::error('La proforma está vencida. Actualícela (guárdela de nuevo) antes de generar la orden.', 409);
            }
            $this->verificarMinimos($id);
            $this->verificarStock($id);
            $ahora = date('Y-m-d H:i:s');
            $this->db->table('ordenes_venta')->insert([
                'proforma_id' => $id, 'usuario_id' => $usuario['id'], 'estado' => 'PENDIENTE',
                'observaciones' => trim((string) $observaciones) ?: null, 'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
            $oid = (int) $this->db->insertID();
            $this->db->table('ordenes_venta')->where('id', $oid)->update(['numero' => 'OV-' . str_pad((string) $oid, 6, '0', STR_PAD_LEFT)]);
            $this->db->table('proformas')->where('id', $id)->update(['estado' => 'CON_ORDEN', 'updated_at' => $ahora]);
            $this->db->transComplete();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return $this->obtener($id);
    }

    /** No se genera una orden de bienes sin existencias suficientes en el establecimiento de la proforma. */
    private function verificarStock(int $proformaId): void
    {
        $pf = $this->db->table('proformas')->select('establecimiento_id, bodega_id')->where('id', $proformaId)->get()->getRowArray();
        $estab = (int) (($pf['bodega_id'] ?? 0) ?: ($pf['establecimiento_id'] ?? 0)); // bodega de despacho
        if (\App\Libraries\Bodega::permiteSinStock($estab)) {
            return;
        }
        $filas = $this->db->query(
            "SELECT p.nombre, COALESCE(se.stock, 0) AS stock, SUM(d.cantidad) AS pedido FROM proforma_detalles d JOIN productos p ON p.id = d.producto_id
               LEFT JOIN stock_establecimiento se ON se.producto_id = p.id AND se.establecimiento_id = ?
              WHERE d.proforma_id = ? AND p.tipo = 'BIEN' GROUP BY p.id, p.nombre, se.stock HAVING SUM(d.cantidad) > COALESCE(se.stock, 0)",
            [$estab, $proformaId]
        )->getResultArray();
        if ($filas) {
            $txt = implode('; ', array_map(fn ($f) => sprintf('«%s» (pedido %s, disponible %s)', $f['nombre'], (float) $f['pedido'], (float) $f['stock']), $filas));
            throw self::error("No hay stock suficiente en la bodega de despacho para generar la orden: {$txt}.", 409);
        }
    }

    /** Antes de cerrar con una orden se revalida cada precio contra el mínimo vigente (el costo o el mínimo pueden haber cambiado). */
    private function verificarMinimos(int $proformaId): void
    {
        if (! Precios::controlaMinimo()) {
            return;
        }
        $margen = Precios::margenMinimo();
        $lineas = $this->db->table('proforma_detalles d')->select('d.descripcion, d.precio_unitario, p.precio, p.precio_minimo, p.margen_minimo_pct, p.costo, i.tarifa')
            ->join('productos p', 'p.id = d.producto_id')->join('impuestos i', 'i.id = p.impuesto_id')->where('d.proforma_id', $proformaId)->get()->getResultArray();
        foreach ($lineas as $l) {
            $min = Precios::conIva(Precios::minimoEfectivo($l, $margen), (float) $l['tarifa']);
            $act = Precios::conIva((float) $l['precio_unitario'], (float) $l['tarifa']);
            if ($act < $min - 0.004) {
                throw self::error(sprintf('El precio de «%s» ($%.2f) está por debajo del mínimo vigente ($%.2f). Ajuste la proforma antes de generar la orden.', $l['descripcion'], $act, $min), 409);
            }
        }
    }

    /** Anula una orden pendiente (y con ella la proforma). Solo supervisión y administración. */
    public function anularOrden(int $ordenId, array $usuario): array
    {
        if (! \App\Libraries\Auth::tiene($usuario, 'admin', 'supervisor')) {
            throw self::error('Solo un supervisor o administrador puede anular una orden.', 403);
        }
        $o = $this->db->table('ordenes_venta')->where('id', $ordenId)->get()->getRowArray();
        if (! $o) {
            throw self::error('Orden no encontrada.', 404);
        }
        if (\App\Libraries\Auth::fueraDeAlcanceDoc($usuario, 'proformas', $o['proforma_id'], 'establecimiento_id', true)) {
            throw self::error('Orden no encontrada.', 404);
        }
        if ($o['estado'] !== 'PENDIENTE') {
            throw self::error('Solo se puede anular una orden pendiente de facturar.', 409);
        }
        $ahora = date('Y-m-d H:i:s');
        $this->db->transStart();
        $this->db->table('ordenes_venta')->where('id', $ordenId)->update(['estado' => 'ANULADA', 'anulada_por' => $usuario['id'], 'updated_at' => $ahora]);
        $this->db->table('proformas')->where('id', $o['proforma_id'])->update(['estado' => 'ANULADA', 'updated_at' => $ahora]);
        $this->db->transComplete();

        return $this->obtener((int) $o['proforma_id']);
    }

    /** El vendedor solo accede a sus proformas. */
    public function verificarAcceso(array $proforma, array $usuario): void
    {
        if ((\App\Libraries\Auth::limitadoAPropias($usuario, 'vendedor') && (int) $proforma['usuario_id'] !== (int) $usuario['id']) || \App\Libraries\Auth::fueraDeAlcance($usuario, $proforma['establecimiento_id'] ?? 0)) { // el supervisor local solo ve las de su agencia
            throw self::error('Proforma no encontrada.', 404);
        }
    }

    /** Proforma con cliente, vendedor, agencia y líneas (con precios con IVA y datos del producto para el POS). */
    public function obtener(int $id): ?array
    {
        $p = $this->db->table('proformas pf')
            ->select('pf.*, o.id AS orden_id, o.numero AS orden_numero, o.estado AS orden_estado, o.created_at AS orden_fecha, c.razon_social AS cliente, c.identificacion, c.tipo_identificacion, c.email AS cliente_email, c.telefono AS cliente_telefono, u.nombre AS vendedor, u.empleado_id AS usuario_empleado_id, u.telefono AS vendedor_telefono, u.email AS vendedor_email, e.nombre AS agencia, bo.nombre AS bodega, v.numero AS venta_numero')
            ->join('clientes c', 'c.id = pf.cliente_id')->join('usuarios u', 'u.id = pf.usuario_id')
            ->join('establecimientos e', 'e.id = pf.establecimiento_id', 'left')->join('establecimientos bo', 'bo.id = COALESCE(pf.bodega_id, pf.establecimiento_id)', 'left')->join('ventas v', 'v.id = pf.venta_id', 'left')
            ->join('ordenes_venta o', 'o.proforma_id = pf.id', 'left')
            ->where('pf.id', $id)->get()->getRowArray();
        if (! $p) {
            return null;
        }
        $p['vencida'] = $p['estado'] === 'ABIERTA' && $p['valida_hasta'] < date('Y-m-d');
        // Vendedor efectivo: el empleado elegido, o el vinculado al usuario que registró la proforma (con sus datos de contacto)
        $empId = (int) ($p['vendedor_empleado_id'] ?: $p['usuario_empleado_id']);
        if ($empId && ($e = $this->db->table('empleados')->select('nombre, telefono, email')->where('id', $empId)->get()->getRowArray())) {
            $p['vendedor']          = $e['nombre'];
            $p['vendedor_telefono'] = $e['telefono'] ?: $p['vendedor_telefono'];
            $p['vendedor_email']    = $e['email'] ?: $p['vendedor_email'];
        }
        $p['vendedor_seleccionado_id'] = $p['vendedor_empleado_id'] ? (int) $p['vendedor_empleado_id'] : null;
        $p['vendedor_empleado_id']     = $empId ?: null;

        $p['detalles'] = array_map(function ($d) {
            $t = (float) $d['tarifa'];
            $d['precio_con_iva']        = Precios::conIva((float) $d['precio_unitario'], $t);
            $d['precio_lista_con_iva']  = Precios::conIva((float) $d['precio_lista'], $t);
            $d['precio_minimo_con_iva'] = $d['precio_minimo'] !== null ? Precios::conIva((float) $d['precio_minimo'], $t) : null;
            $d['total_linea']           = round((float) $d['base_imponible'] + (float) $d['valor_iva'], 2);
            $d['producto'] = [
                'id' => (int) $d['producto_id'], 'codigo' => $d['codigo'], 'nombre' => $d['descripcion'], 'precio' => $d['precio_lista'], 'tarifa' => $d['tarifa'],
                'controla_stock' => $d['controla_stock'], 'stock' => $d['stock'], 'stock_minimo' => $d['stock_minimo'], 'marca' => $d['marca'],
            ];
            unset($d['controla_stock'], $d['stock'], $d['stock_minimo'], $d['marca']);

            return $d;
        }, $this->db->table('proforma_detalles d')->select('d.*, pr.controla_stock, COALESCE(se.stock, 0) AS stock, pr.stock_minimo, m.nombre AS marca')
            ->join('productos pr', 'pr.id = d.producto_id')->join('stock_establecimiento se', 'se.producto_id = pr.id AND se.establecimiento_id = ' . (int) ($p['bodega_id'] ?: $p['establecimiento_id']), 'left')->join('marcas m', 'm.id = pr.marca_id', 'left')
            ->where('d.proforma_id', $id)->orderBy('d.id')->get()->getResultArray());

        return $p;
    }
}
