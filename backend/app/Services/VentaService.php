<?php

namespace App\Services;

use App\Libraries\Bodega;
use App\Libraries\Precios;
use App\Libraries\Sri\CalculadoraVenta;
use App\Libraries\Sri\ClaveAcceso;
use App\Libraries\Sri\FacturaXml;
use App\Libraries\Sri\Identificacion;
use CodeIgniter\Database\BaseConnection;

/** Emisión de una factura desde el punto de venta (venta + inventario + comprobante electrónico). */
class VentaService
{
    private BaseConnection $db;
    private ?int $planIgnorado = null; // plan cuyos abonos no cuentan como documentos duplicados (se están facturando)

    /** Tipo de comprobante de una nota de venta (la factura electrónica es '01'). */
    public const TIPO_NOTA_VENTA = 'NV';

    public function __construct()
    {
        $this->db = db_connect();
    }

    /** Excepción de negocio: se traduce a HTTP 4xx con el mensaje. */
    public static function error(string $mensaje, int $codigo = 422): \DomainException
    {
        return new \DomainException($mensaje, $codigo);
    }

    /**
     * @param array{cliente_id?: int, items: list<array>, pagos: list<array>, observaciones?: string} $in
     *
     * @return array venta emitida (cabecera + detalles + pagos + comprobante)
     */
    public function emitir(array $in, array $usuario, ?array $plan = null, bool $preciosDelServidor = false): array
    {
        $this->planIgnorado = $plan['id'] ?? null;
        $nv = ($in['tipo_documento'] ?? '') === 'NOTA_VENTA'; // nota de venta: documento interno, sin comprobante electrónico ni envío al SRI
        if ($nv && ! \App\Libraries\Modulos::activo('notas_venta')) {
            throw self::error('Las notas de venta están desactivadas: actívelas en Configuración › Módulos del sistema.', 409);
        }
        if ($nv && ($plan || ! empty($in['proforma_id']))) {
            throw self::error('Las notas de venta no se emiten desde órdenes de venta ni planes acumulativos: use una factura.');
        }
        $sesion = \App\Libraries\Caja::sesion($usuario);
        if (! $sesion) {
            throw self::error(\App\Libraries\Caja::usa() ? 'Debe abrir la caja antes de vender.' : 'Seleccione la agencia donde va a vender.', 409);
        }

        $empresa = $this->db->table('empresa')->where('id', 1)->get()->getRowArray();
        if (! $empresa || str_starts_with($empresa['razon_social'], '[') || ! Identificacion::rucValido($empresa['ruc'])) {
            throw self::error('Configure los datos de la empresa (RUC válido, razón social y dirección) antes de facturar.', 409);
        }

        // Venta a partir de una proforma: los productos y precios negociados salen de la proforma, no del cliente HTTP
        $items = $in['items'] ?? [];
        if (empty($in['proforma_id']) && ! $plan && ! $preciosDelServidor) { // en una venta directa el precio sale del producto: no se aceptan precios impuestos por el cliente HTTP
            $items = array_map(static fn ($i) => is_array($i) ? array_diff_key($i, ['precio_override' => 1, 'pvp' => 1]) : $i, $items);
        }
        if (! empty($in['proforma_id'])) {
            $pf = $this->db->table('proformas')->where('id', (int) $in['proforma_id'])->get()->getRowArray();
            if (! $pf) {
                throw self::error('Proforma no encontrada.', 404);
            }
            $in['cliente_id'] = $pf['cliente_id']; // la orden fija el cliente: el cajero no puede cambiarlo
            $items = array_map(
                fn ($d) => [
                    'producto_id' => $d['producto_id'], 'cantidad' => $d['cantidad'],
                    // Precio de lista de la proforma y el % de descuento acordado (el XML del SRI lleva el descuento en dólares)
                    'precio_override' => $d['precio_lista'],
                    'pvp'             => Precios::conIva((float) $d['precio_unitario'], (float) $d['tarifa']), // precio final acordado, con IVA
                    'descuento_pct'   => (float) $d['descuento_pct'] > 0 ? (float) $d['descuento_pct'] : ((float) $d['precio_lista'] > 0 ? max(0.0, round((1 - (float) $d['precio_unitario'] / (float) $d['precio_lista']) * 100, 4)) : 0.0),
                ],
                $this->db->table('proforma_detalles')->where('proforma_id', $pf['id'])->get()->getResultArray()
            );
        }

        $cliente = $this->db->table('clientes')->where(['id' => $in['cliente_id'] ?? 1, 'activo' => 1])->get()->getRowArray();
        if (! $cliente) {
            throw self::error('Cliente no encontrado.');
        }
        if (! empty($empresa['exigir_cliente']) && $cliente['tipo_identificacion'] === Identificacion::CONSUMIDOR_FINAL) {
            throw self::error('Seleccione un cliente identificado (cédula o RUC): no se admite consumidor final.');
        }
        if (! $items) {
            throw self::error('La venta no tiene productos.');
        }

        $this->db->transException(true)->transStart();
        try {
            $resultado = $this->persistir($in, $items, $usuario, $sesion, $empresa, $cliente, null, $plan, $nv);
            unset($resultado['_comprobantes_conservados']);
            $this->db->transComplete();
        } catch (\CodeIgniter\Database\Exceptions\DatabaseException $e) {
            $this->db->transRollback();
            // Dos cajeros registrando el mismo documento a la vez: lo frena el índice único (anio, numero_documento)
            if (str_contains($e->getMessage(), 'Duplicate entry') && str_contains($e->getMessage(), 'numero_documento')) {
                throw self::error('Ese número de documento acaba de ser registrado en otra venta.', 409);
            }
            throw $e;
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return $resultado;
    }

    // ------------------------------------------------------------------ edición y anulación (administrador)

    /** Venta con el estado del comprobante electrónico, o null. */
    private function ventaConComprobante(int $id, bool $bloquear = false): ?array
    {
        $sql = 'SELECT v.*, ce.id AS comprobante_id, ce.estado AS estado_sri FROM ventas v LEFT JOIN comprobantes_electronicos ce ON ce.venta_id = v.id WHERE v.id = ?' . ($bloquear ? ' FOR UPDATE' : '');

        return $this->db->query($sql, [$id])->getRowArray() ?: null;
    }

    /** Motivo por el que la factura no puede editarse (o anularse), o null si puede. Los datos de `$v` salen de ventaConComprobante(). */
    public function impedimento(array $v, bool $edicion): ?string
    {
        $accion = $edicion ? 'editar' : 'anular';
        if ($edicion && ($v['tipo_comprobante'] ?? '') === self::TIPO_NOTA_VENTA) {
            return 'Las notas de venta no se editan: anúlela y emita otra.';
        }
        if ($v['estado'] !== 'EMITIDA') {
            return 'La factura ya está anulada.';
        }
        if (! empty($v['plan_id'])) {
            return 'La factura deriva de un plan acumulativo (sus pagos son abonos del plan): no se puede ' . ($edicion ? 'editar' : 'anular') . '. Si ya está autorizada, emita una nota de crédito.';
        }
        if ($edicion && $v['estado_sri'] === 'AUTORIZADO') {
            return 'La factura ya está autorizada por el SRI: no se puede editar. Anúlela y emita una nueva (o emita una nota de crédito).';
        }
        if ($v['estado_sri'] === 'RECIBIDO') {
            return "El SRI tiene la factura en proceso. Consulte su autorización desde Comprobantes electrónicos antes de {$accion}la.";
        }
        if ($this->db->table('notas_credito')->where('venta_id', $v['id'])->countAllResults()) {
            return "La factura tiene notas de crédito: no se puede {$accion}.";
        }
        if ($this->db->table('guias_remision')->where(['venta_id' => $v['id'], 'estado' => 'EMITIDA'])->countAllResults()) {
            return "La factura tiene una guía de remisión vigente: anule primero la guía para {$accion}la.";
        }
        $cta = $this->db->table('cuentas_por_cobrar')->select('id')->where('venta_id', $v['id'])->where('estado <>', 'ANULADA')->get()->getRowArray();
        if ($cta && $this->db->table('cobros_cliente')->where(['cuenta_id' => $cta['id'], 'estado' => 'REGISTRADO'])->countAllResults()) {
            return "La factura a crédito ya tiene cobros registrados: anúlelos primero para {$accion}la.";
        }

        return null;
    }

    /** Devuelve al inventario lo vendido y marca anulada la cuenta por cobrar de la factura. */
    private function revertirEfectos(array $v, string $referencia, array $usuario): void
    {
        $bodega = (int) $v['bodega_id'] ?: (int) ($this->db->table('puntos_emision')->select('establecimiento_id')->where('id', $v['punto_emision_id'])->get()->getRowArray()['establecimiento_id'] ?? 0);
        foreach ($this->db->query(
            "SELECT vd.producto_id, SUM(vd.cantidad) AS cant FROM venta_detalles vd JOIN productos p ON p.id = vd.producto_id
              WHERE vd.venta_id = ? AND (p.tipo = 'BIEN' OR p.controla_stock = 1) GROUP BY vd.producto_id",
            [$v['id']]
        )->getResultArray() as $r) {
            InventarioService::ingresar((int) $r['producto_id'], $bodega, (float) $r['cant'], $referencia, (int) $v['id'], (int) $usuario['id']);
        }
        $this->db->table('cuentas_por_cobrar')->where('venta_id', $v['id'])->where('estado <>', 'ANULADA')->set(['estado' => 'ANULADA', 'updated_at' => date('Y-m-d H:i:s')])->update();
    }

    /**
     * Corrige una factura que el SRI aún no ha autorizado. Conserva el número, la fecha, la caja y el emisor; vuelve a calcular totales,
     * stock, pagos y XML, y genera una nueva clave de acceso (el comprobante queda pendiente de firma y envío).
     */
    public function editar(int $id, array $in, array $usuario): array
    {
        $motivo = trim((string) ($in['motivo_edicion'] ?? ''));
        if (mb_strlen($motivo) < 5) {
            throw self::error('Indique el motivo de la edición (mínimo 5 caracteres).');
        }
        $empresa = $this->db->table('empresa')->where('id', 1)->get()->getRowArray();
        if (! $empresa || str_starts_with($empresa['razon_social'], '[') || ! Identificacion::rucValido($empresa['ruc'])) {
            throw self::error('Configure los datos de la empresa (RUC válido, razón social y dirección) antes de facturar.', 409);
        }
        $cliente = $this->db->table('clientes')->where(['id' => $in['cliente_id'] ?? 1, 'activo' => 1])->get()->getRowArray();
        if (! $cliente) {
            throw self::error('Cliente no encontrado.');
        }
        if (! empty($empresa['exigir_cliente']) && $cliente['tipo_identificacion'] === Identificacion::CONSUMIDOR_FINAL) {
            throw self::error('Seleccione un cliente identificado (cédula o RUC): no se admite consumidor final.');
        }
        $items = $in['items'] ?? [];
        if (! $items) {
            throw self::error('La factura no tiene productos.');
        }
        unset($in['proforma_id'], $in['orden_id']); // la factura conserva su vínculo original; los precios se controlan como en una venta directa

        $archivosViejos = [];
        $this->db->transException(true)->transStart();
        try {
            $v = $this->ventaConComprobante($id, true);
            if (! $v) {
                throw self::error('Factura no encontrada.', 404);
            }
            if ($m = $this->impedimento($v, true)) {
                throw self::error($m, 409);
            }
            $antes = [
                'venta'    => array_diff_key($v, ['comprobante_id' => 1]),
                'clave'    => $this->db->table('comprobantes_electronicos')->select('clave_acceso, estado')->where('venta_id', $id)->get()->getRowArray(),
                'detalles' => $this->db->table('venta_detalles')->where('venta_id', $id)->get()->getResultArray(),
                'pagos'    => $this->db->table('venta_pagos')->where('venta_id', $id)->get()->getResultArray(),
            ];
            // Comprobantes bancarios que el cliente pide conservar (por id del pago anterior)
            $v['_comprobantes'] = [];
            foreach ($antes['pagos'] as $pg) {
                if ($pg['comprobante']) {
                    $v['_comprobantes'][(int) $pg['id']] = $pg['comprobante'];
                }
            }
            $this->revertirEfectos($v, 'EDICION_VENTA', $usuario);
            $this->db->table('cuentas_por_cobrar')->where('venta_id', $id)->delete(); // sin cobros (validado): se vuelve a crear si sigue a crédito
            $this->db->table('venta_detalles')->where('venta_id', $id)->delete();
            $this->db->table('venta_pagos')->where('venta_id', $id)->delete();

            // Por defecto se conservan el vendedor y la orden de compra de la factura
            if (empty($in['vendedor_empleado_id']) && empty($in['vendedor_nombre'])) {
                $in['vendedor_empleado_id'] = $v['vendedor_empleado_id'];
                $in['vendedor_nombre']      = $v['vendedor_nombre'];
            }
            if (! array_key_exists('orden_compra', $in)) {
                $in['orden_compra'] = $v['orden_compra_numero'];
            }
            $sesion = ['id' => $v['sesion_caja_id'], 'punto_emision_id' => $v['punto_emision_id']];
            $res    = $this->persistir($in, $items, $usuario, $sesion, $empresa, $cliente, $v);

            $this->db->table('venta_ediciones')->insert(['venta_id' => $id, 'usuario_id' => $usuario['id'], 'motivo' => mb_substr($motivo, 0, 300), 'antes' => json_encode($antes, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR), 'created_at' => date('Y-m-d H:i:s')]);
            // Archivos de comprobantes que ya no están asociados a ningún pago
            $conservados = $res['_comprobantes_conservados'] ?? [];
            foreach ($v['_comprobantes'] as $rutaVieja) {
                if (! in_array($rutaVieja, $conservados, true)) {
                    $archivosViejos[] = $rutaVieja;
                }
            }
            unset($res['_comprobantes_conservados']);
            $this->db->transComplete();
        } catch (\CodeIgniter\Database\Exceptions\DatabaseException $e) {
            $this->db->transRollback();
            if (str_contains($e->getMessage(), 'Duplicate entry') && str_contains($e->getMessage(), 'numero_documento')) {
                throw self::error('Ese número de documento ya fue registrado en otra venta.', 409);
            }
            throw $e;
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }
        foreach ($archivosViejos as $ruta) {
            if (! str_contains($ruta, '..')) {
                @unlink(WRITEPATH . 'uploads/' . $ruta);
            }
        }

        return $res;
    }

    /**
     * Anula una factura: devuelve el stock y deja de ser enviable. Si el SRI ya la había autorizada, queda
     * pendiente de confirmar que se anuló también en el portal del SRI (`anular_en_sri`).
     */
    public function anular(int $id, string $motivo, array $usuario): array
    {
        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 5) {
            throw self::error('Indique el motivo de la anulación (mínimo 5 caracteres).');
        }
        $this->db->transException(true)->transStart();
        try {
            $v = $this->ventaConComprobante($id, true);
            if (! $v) {
                throw self::error('Factura no encontrada.', 404);
            }
            if ($m = $this->impedimento($v, false)) {
                throw self::error($m, 409);
            }
            $this->revertirEfectos($v, 'ANULACION_VENTA', $usuario);
            $ahora = date('Y-m-d H:i:s');
            $this->db->table('ventas')->where('id', $id)->update(['estado' => 'ANULADA', 'motivo_anulacion' => mb_substr($motivo, 0, 300), 'anulada_por' => $usuario['id'], 'anulada_at' => $ahora, 'updated_at' => $ahora]);
            $this->db->transComplete();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return ['id' => $id, 'numero' => $v['numero'], 'anular_en_sri' => $v['estado_sri'] === 'AUTORIZADO'];
    }

    /** El administrador confirma que ya anuló en el portal del SRI una factura que estaba autorizada. */
    public function confirmarAnulacionSri(int $id, array $usuario): array
    {
        $v = $this->ventaConComprobante($id);
        if (! $v || $v['estado'] !== 'ANULADA' || $v['estado_sri'] !== 'AUTORIZADO') {
            throw self::error('Solo las facturas anuladas que estaban autorizadas por el SRI requieren esta confirmación.', 409);
        }
        if ($v['anulacion_sri_confirmada_at']) {
            throw self::error('La anulación en el SRI ya fue confirmada.', 409);
        }
        $ahora = date('Y-m-d H:i:s');
        $this->db->table('ventas')->where('id', $id)->update(['anulacion_sri_confirmada_por' => $usuario['id'], 'anulacion_sri_confirmada_at' => $ahora, 'updated_at' => $ahora]);

        return ['id' => $id, 'anulacion_sri_confirmada_at' => $ahora];
    }

    /**
     * @param ?array $edicion venta existente que se está corrigiendo (se conserva su número, fecha, caja y emisor; se regenera la clave de acceso)
     * @param ?array $plan    plan acumulativo que se liquida: ['id' => int, 'abonos' => filas de plan_movimientos]; los abonos pagan la factura
     */
    private function persistir(array $in, array $items, array $usuario, array $sesion, array $empresa, array $cliente, ?array $edicion = null, ?array $plan = null, bool $nv = false): array
    {
        // --- Proforma: se bloquea para que dos cajas no la facturen a la vez
        if (! empty($in['proforma_id'])) {
            $pf = $this->db->query('SELECT estado, numero FROM proformas WHERE id = ? FOR UPDATE', [(int) $in['proforma_id']])->getRowArray();
            $or = $this->db->query("SELECT id, numero FROM ordenes_venta WHERE proforma_id = ? AND estado = 'PENDIENTE' FOR UPDATE", [(int) $in['proforma_id']])->getRowArray();
            if (! $pf || $pf['estado'] !== 'CON_ORDEN' || ! $or) {
                throw self::error('Solo se puede facturar una orden de venta pendiente' . ($pf ? " (proforma {$pf['numero']}: {$pf['estado']})" : '') . '.', 409);
            }
            $in['orden_id'] = (int) $or['id'];
        }

        // --- Productos bloqueados para evitar sobreventa concurrente
        $ids       = array_values(array_unique(array_map(fn ($i) => (int) ($i['producto_id'] ?? 0), $items)));
        $marcas    = implode(',', array_fill(0, count($ids), '?'));
        $productos = [];
        foreach ($this->db->query(
            "SELECT p.*, i.codigo_impuesto, i.codigo_porcentaje, i.tarifa, m.nombre AS marca_nombre
               FROM productos p JOIN impuestos i ON i.id = p.impuesto_id LEFT JOIN marcas m ON m.id = p.marca_id
              WHERE p.id IN ($marcas) AND p.activo = 1 FOR UPDATE",
            $ids
        )->getResultArray() as $p) {
            $productos[$p['id']] = $p;
        }

        $lineasIn = [];
        $pedido   = []; // cantidad total por producto, para stock
        foreach ($items as $i) {
            $p = $productos[(int) ($i['producto_id'] ?? 0)] ?? null;
            if (! $p) {
                throw self::error('Producto inexistente o inactivo (id ' . ($i['producto_id'] ?? '?') . ').');
            }
            $cant = round((float) ($i['cantidad'] ?? 0), 4);
            if ($cant <= 0) {
                throw self::error("Cantidad inválida para {$p['nombre']}.");
            }
            $precio = isset($i['precio_override']) ? (float) $i['precio_override'] : (float) $p['precio']; // precio negociado de la proforma
            $tarifaOrig = (float) $p['tarifa'];
            if ($nv) { // nota de venta: el precio es el PVP final del producto (con IVA incluido), sin desglose de IVA
                $precio = Precios::conIva($precio, $tarifaOrig);
            }
            $pct    = isset($i['descuento_pct']) ? (float) $i['descuento_pct'] : null;
            $desc   = $pct !== null ? CalculadoraVenta::r2(CalculadoraVenta::r2($cant * $precio) * $pct / 100) : max(0.0, (float) ($i['descuento'] ?? 0));
            if ($desc > CalculadoraVenta::r2($cant * $precio)) {
                throw self::error("El descuento excede el valor de {$p['nombre']}.");
            }
            // Venta directa (sin orden): el precio final no puede bajar del mínimo del producto, para ningún rol.
            // En las órdenes el mínimo ya se validó al armar la proforma.
            if (empty($in['proforma_id']) && $desc > 0 && Precios::controlaMinimo()) {
                $neto   = ($cant * $precio - $desc) / $cant;
                $netoCon = $nv ? $neto : Precios::conIva($neto, $tarifaOrig); // precio final con IVA por unidad
                $minimo = Precios::minimoEfectivo($p, Precios::margenMinimo());
                if ($netoCon < Precios::conIva($minimo, (float) $p['tarifa']) - 0.005) {
                    throw self::error("El precio de «{$p['nombre']}» con el descuento (" . number_format($netoCon, 2) . ') es menor al mínimo permitido (' . number_format(Precios::conIva($minimo, (float) $p['tarifa']), 2) . ').', 422);
                }
            }
            $pedido[$p['id']] = ($pedido[$p['id']] ?? 0) + $cant;
            // Precio final con IVA por unidad: el acordado en la orden, o el de lista menos el % de descuento
            $pvpLista = $nv ? $precio : Precios::conIva($precio, $tarifaOrig);
            $pvp      = isset($i['pvp']) ? (float) $i['pvp'] : ($pct !== null ? CalculadoraVenta::r2($pvpLista * (1 - $pct / 100)) : ($desc <= 0 ? $pvpLista : null));
            $lineasIn[]       = ['producto' => $nv ? ['tarifa' => 0, 'codigo_impuesto' => '2', 'codigo_porcentaje' => '0'] + $p : $p, 'cantidad' => $cant, 'precio_unitario' => $precio, 'descuento' => $desc] + ($pct !== null ? ['descuento_pct' => $pct] : []) + ($pvp !== null ? ['pvp' => $pvp] : []);
        }

        // El stock es del establecimiento donde se factura (el del punto de emisión de la caja)
        $propia  = (int) ($this->db->table('puntos_emision')->select('establecimiento_id')->where('id', $sesion['punto_emision_id'])->get()->getRowArray()['establecimiento_id'] ?? 0);
        // Bodega de la que se descuenta el stock: la de la orden de venta, o la elegida / central / propia según la configuración
        $deOrden = $edicion ? 0 : (! empty($in['proforma_id']) ? (int) ($this->db->table('proformas')->select('bodega_id')->where('id', (int) $in['proforma_id'])->get()->getRowArray()['bodega_id'] ?? 0) : 0);
        $estabId = $edicion && (int) $edicion['bodega_id'] ? (int) $edicion['bodega_id'] // la edición descuenta de la misma bodega de la que salió la mercadería
            : ($deOrden && Bodega::activa($deOrden) ? $deOrden : Bodega::resolver(! empty($in['bodega_id']) ? (int) $in['bodega_id'] : null, $propia));
        $disp    = InventarioService::disponibles(array_keys($pedido), $estabId);
        $sinStockOk = Bodega::permiteSinStock($estabId); // la bodega admite vender sin existencias (el stock queda negativo)
        foreach ($pedido as $pid => $cant) {
            $p     = $productos[$pid];
            $stock = $disp[$pid] ?? 0.0;
            // Un bien no se vende sin existencias (aunque el producto no tenga la marca de control de stock)
            if (! $sinStockOk && ($p['tipo'] === 'BIEN' || $p['controla_stock']) && $cant > $stock) {
                throw self::error($stock <= 0
                    ? "«{$p['nombre']}» no tiene stock disponible en la bodega de despacho."
                    : "Stock insuficiente de «{$p['nombre']}» en la bodega de despacho (disponible: {$stock}, solicitado: {$cant}).", 409);
            }
        }

        $calculo = CalculadoraVenta::calcular($lineasIn);
        $total   = $calculo['importe_total'];
        if ($total <= 0) {
            throw self::error('El total de la venta debe ser mayor a cero.');
        }

        // Consumidor final: tope normativo
        if (! $nv && $cliente['tipo_identificacion'] === Identificacion::CONSUMIDOR_FINAL && $total > Identificacion::LIMITE_CONSUMIDOR_FINAL) {
            throw self::error(sprintf(
                'Las ventas a consumidor final no pueden superar $%.2f. Identifique al cliente con cédula o RUC.',
                Identificacion::LIMITE_CONSUMIDOR_FINAL
            ));
        }

        // --- Pagos: la suma de pagos del comprobante debe ser igual al importe total
        $umbral = $nv ? 0.0 : (float) ($empresa['monto_sistema_financiero'] ?? 500); // la exigencia de pagar por el sistema financiero es de las facturas
        $aplicado = 0.0;
        $abonoPagos = [];
        if ($plan) { // los abonos del plan pagan primero (por orden de llegada); lo que falte se cobra ahora
            if (array_filter($in['pagos'] ?? [], fn ($p) => ! empty($p['credito']))) {
                throw self::error('Una factura derivada de un plan acumulativo no puede quedar a crédito.');
            }
            [$abonoPagos, $aplicado] = $this->pagosDeAbonos($plan['abonos'], $total);
        }
        $resto = CalculadoraVenta::r2($total - $aplicado);
        if ($resto > 0.004 || ! $plan) {
            [$pagos, $recibido, $vuelto, $credito] = $this->normalizarPagos($in['pagos'] ?? [], $resto, $umbral, $cliente, $in['autorizacion_credito'] ?? null, (int) $usuario['id'], $total);
        } else {
            [$pagos, $recibido, $vuelto, $credito] = [[], 0.0, 0.0, null];
        }
        if ($plan) {
            $pagos    = array_merge($abonoPagos, $pagos);
            $recibido = CalculadoraVenta::r2($recibido + $aplicado);
        }

        // --- Secuencial con bloqueo de fila
        $pe = $this->db->table('puntos_emision pe')->select('pe.*, e.codigo AS estab, e.direccion AS estab_dir, e.nombre_comercial AS estab_nombre_comercial')
            ->join('establecimientos e', 'e.id = pe.establecimiento_id')->where('pe.id', $sesion['punto_emision_id'])->get()->getRowArray();
        if ($edicion) { // se conserva el número de la factura
            $secuencial = $edicion['secuencial'];
            $ahora      = $edicion['fecha_emision'];
        } else {
            $sec = $this->db->query(
                'SELECT id, ultimo FROM secuenciales WHERE punto_emision_id = ? AND tipo_comprobante = ? FOR UPDATE',
                [$pe['id'], $nv ? self::TIPO_NOTA_VENTA : FacturaXml::TIPO]
            )->getRowArray();
            if (! $sec) {
                $this->db->table('secuenciales')->insert(['punto_emision_id' => $pe['id'], 'tipo_comprobante' => $nv ? self::TIPO_NOTA_VENTA : FacturaXml::TIPO, 'ultimo' => 0]);
                $sec = ['id' => $this->db->insertID(), 'ultimo' => 0];
            }
            $nuevo      = (int) $sec['ultimo'] + 1;
            $this->db->table('secuenciales')->where('id', $sec['id'])->update(['ultimo' => $nuevo]);
            $secuencial = str_pad((string) $nuevo, 9, '0', STR_PAD_LEFT);
            $ahora      = date('Y-m-d H:i:s');
        }

        $vendedor = $this->resolverVendedor($in, $usuario, $empresa);
        $ordenCompra = trim((string) ($in['orden_compra'] ?? ''));
        if ($ordenCompra !== '' && ! preg_match('/^[A-Za-z0-9]{1,20}$/', $ordenCompra)) {
            throw self::error('El número de orden de compra debe ser alfanumérico, de hasta 20 caracteres.');
        }
        $ordenCompra = $ordenCompra !== '' ? strtoupper($ordenCompra) : null;

        $cab = [
            'sesion_caja_id' => $sesion['id'], 'usuario_id' => $edicion['usuario_id'] ?? $usuario['id'], 'cliente_id' => $cliente['id'],
            'punto_emision_id' => $pe['id'], 'tipo_comprobante' => $nv ? self::TIPO_NOTA_VENTA : FacturaXml::TIPO,
            'establecimiento' => $pe['estab'], 'punto_emision' => $pe['codigo'], 'secuencial' => $secuencial,
            'numero' => ($nv ? 'NV-' : '') . "{$pe['estab']}-{$pe['codigo']}-{$secuencial}", 'fecha_emision' => $ahora,
            'total_sin_impuestos' => $calculo['total_sin_impuestos'], 'total_descuento' => $calculo['total_descuento'],
            'total_iva' => $calculo['total_iva'], 'importe_total' => $total, 'pagado' => $recibido, 'vuelto' => $vuelto,
            'bodega_id' => $estabId, 'vendedor_empleado_id' => $vendedor['empleado_id'], 'vendedor_nombre' => $vendedor['nombre'], 'orden_compra_numero' => $ordenCompra,
            'plan_id' => $plan['id'] ?? null, 'estado' => 'EMITIDA', 'observaciones' => ($o = trim((string) ($in['observaciones'] ?? ''))) !== '' ? mb_substr($o, 0, 300) : null, 'proforma_id' => $edicion ? $edicion['proforma_id'] : (! empty($in['proforma_id']) ? (int) $in['proforma_id'] : null), 'orden_id' => $edicion ? $edicion['orden_id'] : ($in['orden_id'] ?? null),
            'created_at' => $edicion['created_at'] ?? $ahora, 'updated_at' => date('Y-m-d H:i:s'),
        ];
        if ($edicion) {
            $this->db->table('ventas')->where('id', $edicion['id'])->update($cab + ['editada_por' => $usuario['id'], 'editada_at' => date('Y-m-d H:i:s'), 'ediciones' => (int) $edicion['ediciones'] + 1]);
            $ventaId = (int) $edicion['id'];
        } else {
            $this->db->table('ventas')->insert($cab);
            $ventaId = (int) $this->db->insertID();
        }
        if (! empty($in['proforma_id'])) {
            $this->db->table('proformas')->where('id', (int) $in['proforma_id'])->update(['estado' => 'CONVERTIDA', 'venta_id' => $ventaId, 'updated_at' => $ahora]);
            $this->db->table('ordenes_venta')->where('id', (int) $in['orden_id'])->update(['estado' => 'FACTURADA', 'venta_id' => $ventaId, 'updated_at' => $ahora]);
        }

        foreach ($calculo['lineas'] as $l) {
            $this->db->table('venta_detalles')->insert(['venta_id' => $ventaId] + $l);
        }
        $pagosOut = [];
        $conservados = [];
        foreach ($pagos as $pg) {
            $conservado = $edicion['_comprobantes'][(int) ($pg['conserva'] ?? 0)] ?? null; // comprobante bancario que se mantiene al editar
            $this->db->table('venta_pagos')->insert(['venta_id' => $ventaId, 'forma_pago_codigo' => $pg['forma_pago_codigo'], 'total' => $pg['total']]
                + (! empty($pg['credito']) ? ['credito' => 1, 'plazo' => $pg['plazo'], 'unidad_tiempo' => 'dias'] : []) + ($pg['documento'] ?? []) + ($pg['tarjeta'] ?? [])
                + ($conservado ? ['comprobante' => $conservado] : []) + (! empty($pg['plan_abono_id']) ? ['plan_abono_id' => $pg['plan_abono_id'], 'comprobante' => $pg['comprobante'] ?? null] : []));
            if ($conservado) {
                $conservados[] = $conservado;
            }
            $pagosOut[] = ['id' => (int) $this->db->insertID(), 'forma_pago_codigo' => $pg['forma_pago_codigo'], 'requiere_documento' => $pg['documento'] !== null];
        }

        // --- Cuenta por cobrar de la parte a crédito
        if ($credito) {
            (new CreditoService())->crearCuenta($ventaId, (int) $cliente['id'], $credito['monto'], $credito['plazo'], $credito['autorizado_por']);
        }

        // --- Inventario
        foreach ($pedido as $pid => $cant) {
            $p = $productos[$pid];
            if ($p['tipo'] !== 'BIEN' && ! $p['controla_stock']) {
                continue;
            }
            InventarioService::descontar((int) $pid, $estabId, $cant, $ventaId, (int) $usuario['id']);
        }

        // --- Comprobante electrónico (XML sin firmar; la firma y el envío al SRI son asíncronos). La nota de venta no lo genera.
        $clave = null;
        if (! $nv) {
            $clave = ClaveAcceso::generar(
                new \DateTimeImmutable($ahora), FacturaXml::TIPO, $empresa['ruc'], (int) $empresa['ambiente'],
                $pe['estab'], $pe['codigo'], $secuencial, (int) $empresa['tipo_emision']
            );
            $xml = (new FacturaXml())->generar($empresa, $cab, $cliente, $calculo, $this->pagosSri($pagos), $clave, $pe['estab_dir'], $pe['estab_nombre_comercial']);
            if ($edicion) { // nueva clave de acceso: el comprobante vuelve a quedar pendiente de firma y envío
                $this->db->table('comprobantes_electronicos')->where('venta_id', $ventaId)->update([
                    'clave_acceso' => $clave, 'ambiente' => $empresa['ambiente'], 'estado' => 'PENDIENTE', 'xml_generado' => $xml, 'xml_firmado' => null, 'xml_autorizado' => null,
                    'numero_autorizacion' => null, 'fecha_autorizacion' => null, 'mensajes' => null, 'intentos' => 0, 'ultimo_envio' => null, 'updated_at' => date('Y-m-d H:i:s'),
                ]);
            } else {
                $this->db->table('comprobantes_electronicos')->insert([
                    'venta_id' => $ventaId, 'clave_acceso' => $clave, 'ambiente' => $empresa['ambiente'],
                    'estado' => 'PENDIENTE', 'xml_generado' => $xml, 'created_at' => $ahora, 'updated_at' => $ahora,
                ]);
            }

        }

        return ['id' => $ventaId, 'numero' => $cab['numero'], 'clave_acceso' => $clave, 'importe_total' => $total, 'vuelto' => $vuelto, 'pagos' => $pagosOut, '_comprobantes_conservados' => $conservados]
            + ($plan ? ['plan' => ['aplicado' => $aplicado, 'sobrante' => CalculadoraVenta::r2(array_sum(array_column($plan['abonos'], 'monto')) - $aplicado)]] : []);
    }

    /**
     * Ajusta los pagos para que sumen exactamente el total: el exceso (vuelto) solo puede
     * provenir de pagos en efectivo.
     *
     * @return array{0: list<array{forma_pago_codigo: string, total: float}>, 1: float, 2: float} [pagos, recibido, vuelto]
     */
    /**
     * Vendedor de la venta. Modo EMPLEADO: debe elegirse un empleado con cargo de vendedor (comisiones).
     * Modo USUARIO: por defecto el empleado vinculado al usuario (o el propio usuario), y puede cambiarse por otro empleado o un nombre.
     * En ventas desde una orden, el predeterminado es el vendedor que hizo la proforma.
     *
     * @return array{empleado_id: ?int, nombre: string}
     */
    public function resolverVendedor(array $in, array $usuario, array $empresa): array
    {
        $empleado = function (int $id, bool $soloVendedor): ?array {
            $q = $this->db->table('empleados e')->select('e.id, e.nombre')->where(['e.id' => $id, 'e.activo' => 1]);
            if ($soloVendedor) {
                $q->where('EXISTS (SELECT 1 FROM empleado_cargos ec JOIN cargos c ON c.id = ec.cargo_id WHERE ec.empleado_id = e.id AND c.es_vendedor = 1 AND c.activo = 1)', null, false);
            }

            return $q->get()->getRowArray();
        };
        $modo = $empresa['vendedor_modo'] ?? 'USUARIO';
        $idIn = (int) ($in['vendedor_empleado_id'] ?? 0);

        if ($modo === 'EMPLEADO') {
            if (! $idIn && ! empty($in['proforma_id'])) { // la orden trae su vendedor
                $pf   = $this->db->table('proformas')->select('usuario_id, vendedor_empleado_id')->where('id', (int) $in['proforma_id'])->get()->getRowArray();
                $idIn = (int) ($pf['vendedor_empleado_id'] ?? 0) ?: (int) ($this->db->table('usuarios')->select('empleado_id')->where('id', $pf['usuario_id'] ?? 0)->get()->getRowArray()['empleado_id'] ?? 0);
            }
            if (! $idIn && ! empty($usuario['empleado_id'])) {
                $idIn = (int) $usuario['empleado_id'];
            }
            $e = $idIn ? $empleado($idIn, true) : null;
            if (! $e) {
                throw self::error('Seleccione el empleado vendedor (necesario para las comisiones).');
            }

            return ['empleado_id' => (int) $e['id'], 'nombre' => mb_substr($e['nombre'], 0, 150)];
        }

        // Modo USUARIO
        if ($idIn && ($e = $empleado($idIn, false))) {
            return ['empleado_id' => (int) $e['id'], 'nombre' => mb_substr($e['nombre'], 0, 150)];
        }
        $texto = trim((string) ($in['vendedor_nombre'] ?? ''));
        if ($texto !== '') {
            return ['empleado_id' => null, 'nombre' => mb_substr($texto, 0, 150)];
        }
        $uid = (int) $usuario['id'];
        if (! empty($in['proforma_id']) && ($pe = (int) ($this->db->table('proformas')->select('vendedor_empleado_id')->where('id', (int) $in['proforma_id'])->get()->getRowArray()['vendedor_empleado_id'] ?? 0)) && ($e = $empleado($pe, false))) {
            return ['empleado_id' => (int) $e['id'], 'nombre' => mb_substr($e['nombre'], 0, 150)]; // el vendedor elegido en la proforma
        }
        if (! empty($in['proforma_id'])) {
            $uid = (int) ($this->db->table('proformas')->select('usuario_id')->where('id', (int) $in['proforma_id'])->get()->getRowArray()['usuario_id'] ?? $uid);
        }
        $u = $this->db->table('usuarios u')->select('u.nombre, u.empleado_id, e.nombre AS empleado')->join('empleados e', 'e.id = u.empleado_id', 'left')->where('u.id', $uid)->get()->getRowArray();

        return ['empleado_id' => $u && $u['empleado_id'] ? (int) $u['empleado_id'] : null, 'nombre' => mb_substr((string) ($u['empleado'] ?? $u['nombre'] ?? $usuario['nombre']), 0, 150)];
    }

    private function normalizarPagos(array $pagosIn, float $total, float $umbralFinanciero, array $cliente, ?string $tokenCredito, int $cajeroId, ?float $totalFactura = null): array
    {
        if (! $pagosIn) {
            throw self::error('Indique al menos una forma de pago.');
        }
        $formas = [];
        foreach ($this->db->table('formas_pago')->where('activo', 1)->get()->getResultArray() as $f) {
            $formas[$f['codigo']] = $f;
        }

        // Ventas de monto alto: solo se admiten pagos por el sistema financiero (transferencia, depósito, tarjeta...)
        $exigeFinanciero = $umbralFinanciero > 0 && ($totalFactura ?? $total) >= $umbralFinanciero;
        $pagos = [];
        $docsUsados = [];
        $recibido = 0.0;
        $creditoMonto = 0.0;
        foreach ($pagosIn as $p) {
            $monto  = CalculadoraVenta::r2((float) ($p['total'] ?? 0));
            if (! empty($p['credito'])) { // venta a crédito: se declara en el SRI como forma 20 con plazo en días
                if ($creditoMonto > 0 || $monto <= 0 || ! isset($formas['20'])) {
                    throw self::error('Crédito: indique un solo pago a crédito con monto válido.');
                }
                $creditoMonto = $monto;
                $pagos[] = ['forma_pago_codigo' => '20', 'total' => $monto, 'efectivo' => false, 'documento' => null, 'credito' => true];
                $recibido = CalculadoraVenta::r2($recibido + $monto);
                continue;
            }
            $codigo = (string) ($p['forma_pago_codigo'] ?? '');
            if (! isset($formas[$codigo]) || $monto <= 0) {
                throw self::error('Forma de pago o monto inválido.');
            }
            if ($exigeFinanciero && ! $formas[$codigo]['sistema_financiero']) {
                throw self::error(sprintf(
                    'Las ventas de $%s o más deben pagarse por el sistema financiero (transferencia, depósito u otros); no se admite «%s».',
                    number_format($umbralFinanciero, 2), $formas[$codigo]['nombre']
                ));
            }
            [$doc, $tarjeta] = $this->detallePago($p, $formas[$codigo], $docsUsados);
            $pagos[]  = ['forma_pago_codigo' => $codigo, 'total' => $monto, 'efectivo' => (bool) $formas[$codigo]['es_efectivo'], 'documento' => $doc, 'tarjeta' => $tarjeta, 'conserva' => $doc ? (int) ($p['conservar_comprobante_de'] ?? 0) : 0];
            $recibido = CalculadoraVenta::r2($recibido + $monto);
        }

        $credito = null;
        if ($creditoMonto > 0) {
            $aut = (new CreditoService())->validarVenta($cliente, $creditoMonto, $tokenCredito, $cajeroId);
            $credito = ['monto' => $creditoMonto, 'plazo' => max(0, (int) ($cliente['plazo_credito_dias'] ?? 30)), 'autorizado_por' => $aut];
        }

        if ($recibido < $total) {
            throw self::error(sprintf('El pago ($%.2f) es menor al total ($%.2f).', $recibido, $total));
        }

        $vuelto = CalculadoraVenta::r2($recibido - $total);
        $efectivo = array_sum(array_map(fn ($p) => $p['efectivo'] ? $p['total'] : 0, $pagos));
        if ($vuelto > $efectivo) {
            throw self::error('El excedente solo puede entregarse como vuelto de pagos en efectivo.');
        }
        // Descontar el vuelto de los pagos en efectivo (de último a primero)
        $resto = $vuelto;
        for ($i = count($pagos) - 1; $i >= 0 && $resto > 0; $i--) {
            if (! $pagos[$i]['efectivo']) {
                continue;
            }
            $quitar = min($resto, $pagos[$i]['total']);
            $pagos[$i]['total'] = CalculadoraVenta::r2($pagos[$i]['total'] - $quitar);
            $resto = CalculadoraVenta::r2($resto - $quitar);
        }
        $pagos = array_values(array_filter($pagos, fn ($p) => $p['total'] > 0));

        $plazo = $credito['plazo'] ?? null;

        return [array_map(fn ($p) => ['forma_pago_codigo' => $p['forma_pago_codigo'], 'total' => $p['total'], 'documento' => $p['documento'], 'tarjeta' => $p['tarjeta'] ?? null, 'conserva' => $p['conserva'] ?? 0]
            + (! empty($p['credito']) ? ['credito' => true, 'plazo' => $plazo] : []), $pagos), $recibido, $vuelto, $credito];
    }

    /**
     * Documento bancario y datos de tarjeta de un pago, validados.
     *
     * @param array<string, bool> $docsUsados
     *
     * @return array{0: ?array, 1: ?array} [columnas del documento, columnas de la tarjeta]
     */
    private function detallePago(array $p, array $forma, array &$docsUsados): array
    {
        $doc = $forma['requiere_documento'] ? $this->validarDocumento($p['documento'] ?? null, $docsUsados, $forma['codigo'] === 'CH') : null;
        $tarjeta = null;
        if (! empty($forma['es_tarjeta'])) {
            $obligatorio = ! empty($forma['tarjeta_datos_obligatorios']); // tarjeta de crédito: todos los datos
            $t = $p['tarjeta'] ?? [];
            $marca = strtoupper(trim((string) ($t['tipo'] ?? '')));
            if (! $this->db->table('tipos_tarjeta')->where(['nombre' => $marca, 'activo' => 1])->countAllResults()) {
                throw self::error('Seleccione la marca de la tarjeta con la que se pagó.');
            }
            $voucher = strtoupper(trim((string) ($t['voucher'] ?? '')));
            if ($voucher !== '' && ! preg_match('/^[A-Z0-9\-\/.]{1,40}$/', $voucher)) {
                throw self::error('El número de voucher solo admite letras, números y guion (máx. 40).');
            }
            $lote = strtoupper(trim((string) ($t['lote'] ?? '')));
            if ($lote !== '' && ! preg_match('/^[A-Z0-9\-\/.]{1,20}$/', $lote)) {
                throw self::error('El lote solo admite letras, números y guion (máx. 20).');
            }
            $bancoId = (int) ($t['banco_id'] ?? 0);
            if ($bancoId && ! $this->db->table('entidades_financieras')->where(['id' => $bancoId, 'activo' => 1])->countAllResults()) {
                throw self::error('El banco emisor de la tarjeta no es válido.');
            }
            if ($obligatorio) {
                foreach ([[$voucher, 'el número de voucher'], [$lote, 'el lote'], [$bancoId, 'el banco emisor de la tarjeta']] as [$v, $nombre]) {
                    if (! $v) {
                        throw self::error("Indique {$nombre} (obligatorio en {$forma['nombre']}).");
                    }
                }
            }
            $tarjeta = ['tarjeta_tipo' => $marca, 'numero_voucher' => $voucher !== '' ? $voucher : null, 'tarjeta_lote' => $lote !== '' ? $lote : null, 'banco_tarjeta_id' => $bancoId ?: null];
        }

        return [$doc, $tarjeta];
    }

    /** Valida un pago suelto (abono de un plan acumulativo) con las mismas reglas que un pago de venta. @return array{forma: array, documento: ?array, tarjeta: ?array} */
    public function validarPagoSuelto(array $p, ?int $planIgnorado = null): array
    {
        $this->planIgnorado = $planIgnorado;
        $forma = $this->db->table('formas_pago')->where(['codigo' => (string) ($p['forma_pago_codigo'] ?? ''), 'activo' => 1])->get()->getRowArray();
        if (! $forma) {
            throw self::error('Forma de pago inválida.');
        }
        $usados = [];
        [$doc, $tarjeta] = $this->detallePago($p, $forma, $usados);

        return ['forma' => $forma, 'documento' => $doc, 'tarjeta' => $tarjeta];
    }

    /**
     * Pagos de la factura que salen de los abonos de un plan: por orden de llegada hasta cubrir el total; el último puede aplicarse en parte.
     * Los abonos en efectivo/sin documento de una misma forma se agrupan en una sola línea.
     *
     * @return array{0: list<array>, 1: float} [pagos, total aplicado]
     */
    private function pagosDeAbonos(array $abonos, float $total): array
    {
        $falta = $total;
        $pagos = [];
        $grupos = [];
        foreach ($abonos as $a) {
            if ($falta <= 0.004) {
                break;
            }
            $monto = CalculadoraVenta::r2(min((float) $a['monto'], $falta));
            $falta = CalculadoraVenta::r2($falta - $monto);
            $conDetalle = $a['numero_documento'] !== null || $a['tarjeta_tipo'] !== null;
            if (! $conDetalle && isset($grupos[$a['forma_pago_codigo']])) {
                $pagos[$grupos[$a['forma_pago_codigo']]]['total'] = CalculadoraVenta::r2($pagos[$grupos[$a['forma_pago_codigo']]]['total'] + $monto);
                continue;
            }
            $doc = $a['numero_documento'] !== null ? array_intersect_key($a, array_flip(['tipo_documento', 'numero_documento', 'fecha_documento', 'anio', 'doc_banco_ref', 'entidad_origen_id', 'cuenta_empresa_id'])) : null;
            $tar = $a['tarjeta_tipo'] !== null ? array_intersect_key($a, array_flip(['tarjeta_tipo', 'numero_voucher', 'tarjeta_lote', 'banco_tarjeta_id'])) : null;
            $pagos[] = ['forma_pago_codigo' => $a['forma_pago_codigo'], 'total' => $monto, 'documento' => $doc, 'tarjeta' => $tar, 'plan_abono_id' => (int) $a['id'], 'comprobante' => $a['comprobante']];
            if (! $conDetalle) {
                $grupos[$a['forma_pago_codigo']] = array_key_last($pagos);
            }
        }

        return [$pagos, CalculadoraVenta::r2($total - $falta)];
    }

    /**
     * Valida y normaliza los datos de una transferencia/depósito. El número de documento no puede repetirse
     * dentro del mismo año (sí entre años).
     *
     * @param array<string, bool> $usados claves anio|numero ya presentes en esta misma venta
     *
     * @return array columnas de venta_pagos
     */
    /** Pagos con el código de forma de pago que se declara al SRI (p. ej. el cheque va como 20). */
    private function pagosSri(array $pagos): array
    {
        $map = [];
        foreach ($this->db->table('formas_pago')->select('codigo, codigo_sri')->where('codigo_sri IS NOT NULL', null, false)->get()->getResultArray() as $f) {
            $map[$f['codigo']] = $f['codigo_sri'];
        }

        return array_map(fn ($p) => ['forma_pago_codigo' => $map[$p['forma_pago_codigo']] ?? $p['forma_pago_codigo']] + $p, $pagos);
    }

    private function validarDocumento(?array $d, array &$usados, bool $cheque = false): array
    {
        $d ??= [];
        $tipo = $cheque ? 'CHEQUE' : strtoupper((string) ($d['tipo'] ?? ''));
        if (! in_array($tipo, ['TRANSFERENCIA', 'DEPOSITO', 'CHEQUE'], true)) {
            throw self::error('Indique si el pago es transferencia o depósito.');
        }
        $numero = strtoupper(trim((string) ($d['numero'] ?? '')));
        if (! preg_match('/^[A-Z0-9\-\/.]{3,40}$/', $numero)) {
            throw self::error($cheque ? 'El número del cheque es obligatorio (3 a 40 caracteres: letras, números, guion).' : 'El número del documento es obligatorio (3 a 40 caracteres: letras, números, guion).');
        }
        $fecha = (string) ($d['fecha'] ?? '');
        $ts    = strtotime($fecha);
        if (! $ts || date('Y-m-d', $ts) !== $fecha) {
            throw self::error('La fecha del documento no es válida.');
        }
        if (! $cheque && $fecha > date('Y-m-d')) {
            throw self::error('La fecha del documento no puede ser futura.');
        }
        $entidad = $this->db->table('entidades_financieras')->where(['id' => (int) ($d['entidad_origen_id'] ?? 0), 'activo' => 1])->countAllResults();
        $cuenta  = $cheque ? 1 : $this->db->table('cuentas_bancarias')->where(['id' => (int) ($d['cuenta_empresa_id'] ?? 0), 'activo' => 1])->countAllResults();
        if (! $entidad) {
            throw self::error($cheque ? 'Seleccione el banco emisor del cheque.' : 'Seleccione la entidad financiera de origen del pago.');
        }
        if (! $cuenta) {
            throw self::error('Seleccione la cuenta de la empresa que recibe el pago.');
        }

        $anio  = (int) date('Y', $ts);
        $bancoRef = $cheque ? (int) $d['entidad_origen_id'] : 0; // el mismo N° de cheque puede existir en bancos distintos
        $clave = "{$anio}|{$numero}|{$bancoRef}";
        $previo = $this->db->table('venta_pagos vp')->select('v.numero')->join('ventas v', 'v.id = vp.venta_id')
            ->where(['vp.anio' => $anio, 'vp.numero_documento' => $numero, 'vp.doc_banco_ref' => $bancoRef])->get()->getRowArray();
        $abonoPrevio = $this->db->table('plan_movimientos pm')->select('p.numero')->join('planes_acumulativos p', 'p.id = pm.plan_id')
            ->where(['pm.anio' => $anio, 'pm.numero_documento' => $numero, 'pm.doc_banco_ref' => $bancoRef, 'pm.estado' => 'REGISTRADO', 'pm.tipo' => 'ABONO'])
            ->where('pm.plan_id <>', (int) $this->planIgnorado)->get()->getRowArray();
        $cobroPrevio = $this->db->table('cobros_cliente cc')->select('cc.numero_documento')->where(['cc.anio' => $anio, 'cc.numero_documento' => $numero, 'cc.doc_banco_ref' => $bancoRef, 'cc.estado' => 'REGISTRADO', 'cc.tipo' => 'COBRO'])->get()->getRowArray();
        if ($cobroPrevio && ! $previo && ! $abonoPrevio) {
            throw self::error("El documento N° {$numero} ya fue registrado en {$anio} (cobro de crédito).", 409);
        }
        if ($abonoPrevio && ! $previo) {
            throw self::error("El documento N° {$numero} ya fue registrado en {$anio} (abono del plan {$abonoPrevio['numero']}).", 409);
        }
        if (isset($usados[$clave]) || $previo) {
            throw self::error("El documento N° {$numero} ya fue registrado en {$anio}" . ($previo ? " (factura {$previo['numero']})" : '') . '.', 409);
        }
        $usados[$clave] = true;

        return [
            'tipo_documento' => $tipo, 'numero_documento' => $numero, 'fecha_documento' => $fecha, 'anio' => $anio, 'doc_banco_ref' => $bancoRef,
            'entidad_origen_id' => (int) $d['entidad_origen_id'], 'cuenta_empresa_id' => $cheque ? null : (int) $d['cuenta_empresa_id'],
        ];
    }
}
