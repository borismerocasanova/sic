<?php

namespace App\Controllers\Api\V1;

use App\Libraries\Auth;
use App\Libraries\Precios;
use App\Services\ProductoSyncService;

/**
 * API para aplicaciones externas (autenticada con la cabecera X-API-Key). Ver docs/API-SINCRONIZACION.md.
 */
class SyncController extends BaseApi
{
    private const MAX_LOTE = 500;

    /** Catálogos de apoyo para mapear datos: tarifas de IVA, categorías y marcas. */
    public function catalogos()
    {
        $db = db_connect();

        return $this->respond([
            'tarifas_iva' => $db->table('impuestos')->select('tarifa, nombre')->where(['codigo_impuesto' => '2', 'activo' => 1])->orderBy('tarifa', 'DESC')->get()->getResultArray(),
            'categorias'  => $db->table('categorias')->select('id, nombre')->where('activo', 1)->orderBy('nombre')->get()->getResultArray(),
            'establecimientos' => $db->table('establecimientos')->select('codigo, nombre')->where('activo', 1)->orderBy('codigo')->get()->getResultArray(),
            'marcas'      => $db->table('marcas')->select('id, nombre')->where('activo', 1)->orderBy('nombre')->get()->getResultArray(),
            'margen_minimo_general_pct' => Precios::margenMinimo(),
        ]);
    }

    private function formato(array $p, float $margenGeneral, array $stocks = []): array
    {
        $t = (float) $p['tarifa'];
        $efectivo = Precios::minimoEfectivo($p, $margenGeneral);

        return [
            'codigo' => $p['codigo'], 'codigo_barras' => $p['codigo_barras'], 'nombre' => $p['nombre'], 'modelo' => $p['modelo'], 'tipo' => $p['tipo'],
            'categoria_id' => $p['categoria_id'], 'categoria' => $p['categoria'], 'marca_id' => $p['marca_id'], 'marca' => $p['marca'], 'tarifa_iva' => $t,
            'precio' => (float) $p['precio'], 'pvp' => Precios::conIva((float) $p['precio'], $t),
            'precio_minimo' => $p['precio_minimo'] !== null ? (float) $p['precio_minimo'] : null,
            'precio_minimo_pvp' => $p['precio_minimo'] !== null ? Precios::conIva((float) $p['precio_minimo'], $t) : null,
            'precio_minimo_efectivo_pvp' => Precios::conIva($efectivo, $t),
            'costo' => (float) $p['costo'],
            'margen_minimo_pct' => $p['margen_minimo_pct'] !== null ? (float) $p['margen_minimo_pct'] : null,
            'margen_minimo_efectivo_pct' => Precios::margenDe($p, $margenGeneral),
            'stock' => (float) $p['stock'], 'stock_establecimientos' => $stocks[$p['id']] ?? [], 'stock_minimo' => (float) $p['stock_minimo'], 'activo' => (bool) $p['activo'], 'actualizado' => $p['updated_at'],
        ];
    }

    private ?array $cacheStocks = null;

    /** [producto_id => [{establecimiento, stock}, …]] */
    private function stocks(array $ids): array
    {
        if ($this->cacheStocks === null) {
            $this->cacheStocks = [];
            if ($ids) {
                foreach (db_connect()->table('stock_establecimiento se')->select('se.producto_id, e.codigo, se.stock')->join('establecimientos e', 'e.id = se.establecimiento_id')->whereIn('se.producto_id', $ids)->orderBy('e.codigo')->get()->getResultArray() as $r) {
                    $this->cacheStocks[$r['producto_id']][] = ['establecimiento' => $r['codigo'], 'stock' => (float) $r['stock']];
                }
            }
        }

        return $this->cacheStocks;
    }

    private function consulta()
    {
        return db_connect()->table('productos p')
            ->select('p.*, i.tarifa, c.nombre AS categoria, m.nombre AS marca')
            ->join('impuestos i', 'i.id = p.impuesto_id')->join('categorias c', 'c.id = p.categoria_id', 'left')->join('marcas m', 'm.id = p.marca_id', 'left');
    }

    /** Exportación incremental: ?desde=2026-10-01 10:00:00 &activos=1|0 &page= &limit= (máx. 500). */
    public function productos()
    {
        [$limit, $offset, $pagina] = $this->paginar(self::MAX_LOTE);
        $b = $this->consulta();
        if ($desde = trim((string) $this->request->getGet('desde'))) {
            if (! strtotime($desde)) {
                return $this->errorValidacion(['desde' => 'Fecha inválida (use AAAA-MM-DD o AAAA-MM-DD HH:MM:SS).']);
            }
            $b->where('p.updated_at >=', date('Y-m-d H:i:s', strtotime($desde)));
        }
        if (($a = $this->request->getGet('activos')) !== null && $a !== '') {
            $b->where('p.activo', (int) (bool) $a);
        }
        $total  = $b->countAllResults(false);
        $margen = Precios::margenMinimo();
        $filas  = $b->orderBy('p.id')->limit($limit, $offset)->get()->getResultArray();
        $items  = array_map(fn ($p) => $this->formato($p, $margen, $this->stocks(array_column($filas, 'id'))), $filas);

        return $this->respond(['items' => $items, 'total' => $total, 'page' => $pagina, 'limit' => $limit]);
    }

    public function producto($codigo = null)
    {
        $p = $this->consulta()->where('p.codigo', urldecode((string) $codigo))->get()->getRowArray();

        return $p ? $this->respond($this->formato($p, Precios::margenMinimo(), $this->stocks([$p['id']]))) : $this->failNotFound('Producto no encontrado.');
    }

    /**
     * Alta/actualización por lote. Body: {"productos": [ {...}, ... ], "simular": false}
     * Cada producto se procesa de forma independiente: uno con error no impide los demás.
     */
    public function guardarProductos()
    {
        $d     = $this->datos();
        $items = $d['productos'] ?? null;
        if (! is_array($items) || ! array_is_list($items) || ! $items) {
            return $this->errorValidacion(['productos' => 'Envíe «productos»: una lista con al menos un producto.']);
        }
        if (count($items) > self::MAX_LOTE) {
            return $this->errorValidacion(['productos' => 'Máximo ' . self::MAX_LOTE . ' productos por llamada.']);
        }
        $simular = ! empty($d['simular']);
        $api     = Auth::api();
        $origen  = 'api:' . $api['nombre'];

        $svc = new ProductoSyncService();
        $res = ['creado' => 0, 'actualizado' => 0, 'sin_cambios' => 0, 'error' => 0];
        $out = [];
        foreach ($items as $i => $it) {
            $r = is_array($it) ? $svc->procesar($it, $origen, $simular) : ['codigo' => '', 'resultado' => 'error', 'mensaje' => 'El ítem debe ser un objeto JSON.'];
            $res[$r['resultado']]++;
            $out[] = ['indice' => $i] + $r;
        }

        db_connect()->table('sync_log')->insert([
            'api_cliente_id' => $api['id'], 'recibidos' => count($items), 'creados' => $res['creado'], 'actualizados' => $res['actualizado'],
            'errores' => $res['error'], 'simulacion' => (int) $simular, 'ip' => $this->request->getIPAddress(), 'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $this->respond(['simulacion' => $simular, 'resumen' => $res, 'resultados' => $out]);
    }

    /**
     * Carga de cartera: POST /sync/cuentas-por-cobrar {"cuentas": [...], "simular": false}
     * y POST /sync/creditos-clientes {"clientes": [...], "simular": false}. Ver docs/API-SINCRONIZACION.md.
     */
    public function guardarCuentasPorCobrar()
    {
        return $this->cargarCartera('cuentas', 'cuenta');
    }

    public function guardarCreditosClientes()
    {
        return $this->cargarCartera('clientes', 'cupo');
    }

    private function cargarCartera(string $campo, string $metodo)
    {
        $d     = $this->datos();
        $items = $d[$campo] ?? null;
        if (! is_array($items) || ! array_is_list($items) || ! $items) {
            return $this->errorValidacion([$campo => "Envíe «{$campo}»: una lista con al menos un elemento."]);
        }
        if (count($items) > self::MAX_LOTE) {
            return $this->errorValidacion([$campo => 'Máximo ' . self::MAX_LOTE . ' elementos por llamada.']);
        }
        $simular = ! empty($d['simular']);
        $api     = Auth::api();
        $svc     = new \App\Services\CarteraSyncService();
        $res     = ['creado' => 0, 'actualizado' => 0, 'sin_cambios' => 0, 'error' => 0];
        $out     = [];
        foreach ($items as $i => $it) {
            $r = is_array($it) ? $svc->$metodo($it, $simular) : ['referencia' => '', 'resultado' => 'error', 'mensaje' => 'El elemento debe ser un objeto JSON.'];
            $res[$r['resultado']]++;
            $out[] = ['indice' => $i] + $r;
        }
        db_connect()->table('sync_log')->insert([
            'api_cliente_id' => $api['id'], 'recibidos' => count($items), 'creados' => $res['creado'], 'actualizados' => $res['actualizado'],
            'errores' => $res['error'], 'simulacion' => (int) $simular, 'ip' => $this->request->getIPAddress(), 'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $this->respond(['simulacion' => $simular, 'resumen' => $res, 'resultados' => $out]);
    }

    /**
     * Facturas AUTORIZADAS por el SRI con cambios desde una fecha (autorización, anulación, etc.).
     * ?desde=AAAA-MM-DD HH:MM:SS &page= &limit= (máx. 100) &xml=1 (incluye el XML autorizado).
     * Guarde `servidor_hora` de la primera página y úselo como `desde` en la siguiente sincronización.
     */
    public function facturas()
    {
        $hora = date('Y-m-d H:i:s'); // se toma antes de consultar: nada queda sin ver entre sincronizaciones
        [$limit, $offset, $pagina] = $this->paginar(100);
        $cambio = 'GREATEST(v.updated_at, ce.updated_at)';
        $db = db_connect();
        $b = $db->table('ventas v')
            ->select("v.*, ce.clave_acceso, ce.ambiente, ce.numero_autorizacion, ce.fecha_autorizacion, ce.xml_autorizado, {$cambio} AS cambio", false)
            ->select('c.tipo_identificacion, c.identificacion, c.razon_social, c.direccion, c.email, c.telefono, u.username AS usuario_login, u.nombre AS usuario_nombre, pa.numero AS plan_numero')
            ->join('comprobantes_electronicos ce', 'ce.venta_id = v.id')
            ->join('usuarios u', 'u.id = v.usuario_id', 'left')
            ->join('planes_acumulativos pa', 'pa.id = v.plan_id', 'left')
            ->join('clientes c', 'c.id = v.cliente_id')
            ->where('ce.estado', 'AUTORIZADO')->where('v.tipo_comprobante', '01');
        if ($desde = trim((string) $this->request->getGet('desde'))) {
            if (! strtotime($desde)) {
                return $this->errorValidacion(['desde' => 'Fecha inválida (use AAAA-MM-DD o AAAA-MM-DD HH:MM:SS).']);
            }
            $b->where("{$cambio} >= " . $db->escape(date('Y-m-d H:i:s', strtotime($desde))), null, false);
        }
        $total = $b->countAllResults(false);
        $filas = $b->orderBy('cambio')->orderBy('v.id')->limit($limit, $offset)->get()->getResultArray();

        return $this->respond([
            'servidor_hora' => $hora,
            'items' => $this->armarFacturas($filas, $this->request->getGet('xml') === '1'),
            'total' => $total, 'page' => $pagina, 'limit' => $limit,
        ]);
    }

    public function factura($clave = null)
    {
        $b = db_connect()->table('ventas v')
            ->select('v.*, ce.clave_acceso, ce.ambiente, ce.numero_autorizacion, ce.fecha_autorizacion, ce.xml_autorizado, GREATEST(v.updated_at, ce.updated_at) AS cambio', false)
            ->select('c.tipo_identificacion, c.identificacion, c.razon_social, c.direccion, c.email, c.telefono, u.username AS usuario_login, u.nombre AS usuario_nombre, pa.numero AS plan_numero')
            ->join('comprobantes_electronicos ce', 'ce.venta_id = v.id')->join('clientes c', 'c.id = v.cliente_id')->join('usuarios u', 'u.id = v.usuario_id', 'left')->join('planes_acumulativos pa', 'pa.id = v.plan_id', 'left')
            ->where('ce.estado', 'AUTORIZADO');
        $b->groupStart()->where('ce.clave_acceso', (string) $clave)->orWhere('v.numero', (string) $clave)->groupEnd();
        $f = $b->get()->getRowArray();

        return $f ? $this->respond($this->armarFacturas([$f], $this->request->getGet('xml') !== '0')[0]) : $this->failNotFound('Factura autorizada no encontrada.');
    }

    /** Busca la venta de una factura AUTORIZADA por clave de acceso o número (001-001-000000001). */
    private function autorizada(string $clave): ?array
    {
        return db_connect()->table('comprobantes_electronicos ce')->select('ce.*, v.id AS venta_id_real, v.numero')
            ->join('ventas v', 'v.id = ce.venta_id')->where('ce.estado', 'AUTORIZADO')
            ->groupStart()->where('ce.clave_acceso', $clave)->orWhere('v.numero', $clave)->groupEnd()->get()->getRowArray();
    }

    /** Descarga el XML autorizado como archivo: GET /sync/facturas/{clave|número}/xml */
    public function facturaXml($clave = null)
    {
        $ce = $this->autorizada(urldecode((string) $clave));
        if (! $ce || ! $ce['xml_autorizado']) {
            return $this->failNotFound('Factura autorizada no encontrada.');
        }

        return $this->response->setContentType('application/xml')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $ce['clave_acceso'] . '.xml"')->setBody($ce['xml_autorizado']);
    }

    /** Descarga el RIDE (PDF) de una factura autorizada: GET /sync/facturas/{clave|número}/ride */
    public function facturaRide($clave = null)
    {
        $ce  = $this->autorizada(urldecode((string) $clave));
        $doc = $ce ? \App\Services\DocumentoVenta::cargar((int) $ce['venta_id']) : null;
        if (! $doc) {
            return $this->failNotFound('Factura autorizada no encontrada.');
        }

        return $this->response->setContentType('application/pdf')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $ce['clave_acceso'] . '.pdf"')->setBody(\App\Services\DocumentoVenta::ridePdf($doc));
    }

    /** Notas de crédito AUTORIZADAS con cambios desde una fecha: ?desde= &page= &limit= (máx. 100) &xml=1 */
    public function notasCredito()
    {
        $hora = date('Y-m-d H:i:s');
        [$limit, $offset, $pagina] = $this->paginar(100);
        $db = db_connect();
        $b  = $db->table('notas_credito n')
            ->select('n.*, v.numero AS factura, v.fecha_emision AS factura_fecha, ce.clave_acceso, ce.ambiente, ce.numero_autorizacion, ce.fecha_autorizacion, ce.xml_autorizado, ce.updated_at AS cambio')
            ->select('c.tipo_identificacion, c.identificacion, c.razon_social, c.email, v.vendedor_empleado_id AS vendedor_id')
            ->select("COALESCE((SELECT pe.establecimiento_id FROM sesiones_caja sc JOIN puntos_emision pe ON pe.id = sc.punto_emision_id WHERE sc.id = n.sesion_caja_id), (SELECT ev.id FROM establecimientos ev WHERE ev.codigo = v.establecimiento)) AS establecimiento_id", false)
            ->join('comprobantes_electronicos ce', 'ce.nota_credito_id = n.id')->join('ventas v', 'v.id = n.venta_id')->join('clientes c', 'c.id = n.cliente_id')
            ->where('ce.estado', 'AUTORIZADO');
        if ($desde = trim((string) $this->request->getGet('desde'))) {
            if (! strtotime($desde)) {
                return $this->errorValidacion(['desde' => 'Fecha inválida (use AAAA-MM-DD o AAAA-MM-DD HH:MM:SS).']);
            }
            $b->where('ce.updated_at >=', date('Y-m-d H:i:s', strtotime($desde)));
        }
        $total = $b->countAllResults(false);
        $filas = $b->orderBy('ce.updated_at')->orderBy('n.id')->limit($limit, $offset)->get()->getResultArray();
        $xml   = $this->request->getGet('xml') === '1';
        $det   = [];
        if ($filas) {
            foreach ($db->table('nota_credito_detalles')->whereIn('nota_credito_id', array_column($filas, 'id'))->orderBy('id')->get()->getResultArray() as $d) {
                $det[$d['nota_credito_id']][] = [
                    'codigo' => $d['codigo'], 'descripcion' => $d['descripcion'], 'cantidad' => (float) $d['cantidad'], 'precio_unitario' => (float) $d['precio_unitario'],
                    'descuento' => (float) $d['descuento'], 'base_imponible' => (float) $d['base_imponible'], 'tarifa_iva' => (float) $d['tarifa'], 'valor_iva' => (float) $d['valor_iva'],
                ];
            }
        }
        $items = array_map(static fn ($n) => [
            'numero' => $n['numero'], 'clave_acceso' => $n['clave_acceso'], 'ambiente' => (int) $n['ambiente'], 'numero_autorizacion' => $n['numero_autorizacion'],
            'fecha_autorizacion' => $n['fecha_autorizacion'], 'fecha_emision' => $n['fecha_emision'], 'tipo' => $n['tipo'], 'motivo' => $n['motivo'],
            'factura_modificada' => ['numero' => $n['factura'], 'fecha_emision' => $n['factura_fecha']],
            'cliente' => ['tipo_identificacion' => $n['tipo_identificacion'], 'identificacion' => $n['identificacion'], 'razon_social' => $n['razon_social'], 'email' => $n['email']],
            'total_sin_impuestos' => (float) $n['total_sin_impuestos'], 'total_iva' => (float) $n['total_iva'], 'importe_total' => (float) $n['importe_total'],
            'establecimiento_id' => $n['establecimiento_id'] !== null ? (int) $n['establecimiento_id'] : null, 'usuario_id' => (int) $n['usuario_id'], 'vendedor_id' => $n['vendedor_id'] !== null ? (int) $n['vendedor_id'] : null, // vendedor de la factura modificada
            'detalles' => $det[$n['id']] ?? [], 'modificado' => $n['cambio'],
        ] + ($xml ? ['xml_autorizado' => $n['xml_autorizado']] : []), $filas);

        return $this->respond(['servidor_hora' => $hora, 'items' => $items, 'total' => $total, 'page' => $pagina, 'limit' => $limit]);
    }

    /** Cierres y arqueos de caja con cambios desde una fecha: ?desde= &page= &limit= (máx. 100). */
    public function cierresCaja()
    {
        $hora = date('Y-m-d H:i:s');
        [$limit, $offset, $pagina] = $this->paginar(100);
        $b = db_connect()->table('sesiones_caja')->where('estado', 'CERRADA');
        if ($desde = trim((string) $this->request->getGet('desde'))) {
            if (! strtotime($desde)) {
                return $this->errorValidacion(['desde' => 'Fecha inválida (use AAAA-MM-DD o AAAA-MM-DD HH:MM:SS).']);
            }
            $b->where('updated_at >=', date('Y-m-d H:i:s', strtotime($desde)));
        }
        $total = $b->countAllResults(false);
        $filas = $b->orderBy('updated_at')->orderBy('id')->limit($limit, $offset)->get()->getResultArray();

        return $this->respond(['servidor_hora' => $hora, 'items' => array_map([\App\Libraries\CierreCaja::class, 'armar'], $filas), 'total' => $total, 'page' => $pagina, 'limit' => $limit]);
    }

    /**
     * Pagos recibidos sobre cuentas por cobrar (cobros, retenciones, notas de crédito aplicadas) con cambios desde una fecha:
     * ?desde= (cambios, AAAA-MM-DD [HH:MM:SS]) &fecha_desde= &fecha_hasta= (fecha del pago) &identificacion= &page= &limit= (máx. 100).
     * Los pagos anulados llegan con estado ANULADO para que el sistema externo los reverse.
     */
    public function cobrosCredito()
    {
        $hora = date('Y-m-d H:i:s');
        [$limit, $offset, $pagina] = $this->paginar(100);
        $f = [];
        if ($desde = trim((string) $this->request->getGet('desde'))) {
            if (! strtotime($desde)) {
                return $this->errorValidacion(['desde' => 'Fecha inválida (use AAAA-MM-DD o AAAA-MM-DD HH:MM:SS).']);
            }
            $f['cambios_desde'] = date('Y-m-d H:i:s', strtotime($desde));
        }
        foreach (['fecha_desde' => 'desde', 'fecha_hasta' => 'hasta'] as $q => $k) {
            if ($v = trim((string) $this->request->getGet($q))) {
                if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                    return $this->errorValidacion([$q => 'Fecha inválida (use AAAA-MM-DD).']);
                }
                $f[$k] = $v;
            }
        }
        $b = \App\Libraries\CobrosCredito::consulta($f);
        if ($id = trim((string) $this->request->getGet('identificacion'))) {
            $b->where('cl.identificacion', $id);
        }
        $total = $b->countAllResults(false);
        $filas = $b->orderBy('m.updated_at')->orderBy('m.id')->limit($limit, $offset)->get()->getResultArray();
        $items = array_map(static fn ($r) => [
            'id' => (int) $r['id'], 'lote' => $r['lote'], 'tipo' => $r['tipo'], 'estado' => $r['estado'], 'fecha' => $r['fecha'], 'monto' => round((float) $r['monto'], 2),
            'cliente' => ['identificacion' => $r['identificacion'], 'razon_social' => $r['cliente']],
            'factura' => ['numero' => $r['factura'], 'clave_acceso' => $r['clave_acceso'], 'vencimiento' => $r['vencimiento'], 'cuenta_id' => (int) $r['cuenta_id'], 'migrada' => $r['origen_cuenta'] === 'MIGRADA',
                'total_factura' => (float) $r['total_factura'], 'total_credito' => (float) $r['cuenta_total'], 'cobrado' => (float) $r['cuenta_cobrado'], 'saldo' => round((float) $r['cuenta_total'] - (float) $r['cuenta_cobrado'], 2), 'estado' => $r['cuenta_estado']],
            'forma_pago' => ['codigo' => $r['forma_pago_codigo'], 'codigo_sri' => $r['codigo_sri'], 'nombre' => $r['forma_pago']], 'referencia' => $r['referencia'], 'observaciones' => $r['observaciones'],
            'documento' => $r['numero_documento'] !== null ? ['tipo' => $r['tipo_documento'], 'numero' => $r['numero_documento'], 'fecha' => $r['fecha_documento'], 'entidad_origen_id' => $r['entidad_origen_id'] !== null ? (int) $r['entidad_origen_id'] : null,
                'entidad_origen' => $r['entidad_origen'], 'cuenta_destino_id' => $r['cuenta_empresa_id'] !== null ? (int) $r['cuenta_empresa_id'] : null, 'cuenta_destino' => $r['cuenta_destino']] : null,
            'tarjeta' => $r['tarjeta_tipo'] !== null ? ['tarjeta_id' => $r['tarjeta_id'] !== null ? (int) $r['tarjeta_id'] : null, 'tipo' => $r['tarjeta_tipo'], 'voucher' => $r['numero_voucher'], 'lote' => $r['tarjeta_lote'],
                'banco_emisor_id' => $r['banco_tarjeta_id'] !== null ? (int) $r['banco_tarjeta_id'] : null, 'banco_emisor' => $r['banco_tarjeta']] : null,
            'comprobante_imagen' => (bool) $r['tiene_comprobante'] ? "/sync/pagos/COBRO/{$r['id']}/comprobante" : null,
            'documento_tipo' => ($r['venta_tipo'] ?? null) === 'NV' ? 'NOTA_VENTA' : 'FACTURA', // una nota de venta a crédito no es una factura del SRI
            'nota_credito' => $r['nota_credito'],
            'retencion' => $r['tipo'] === 'RETENCION' ? ['numero' => $r['ret_numero'], 'autorizacion' => $r['ret_autorizacion'], 'renta' => (float) $r['ret_renta'], 'iva' => (float) $r['ret_iva']] : null,
            'cierre_caja' => $r['sesion_caja_id'] ? 'CC-' . str_pad((string) $r['sesion_caja_id'], 6, '0', STR_PAD_LEFT) : null,
            'establecimiento_id' => $r['establecimiento_id'] !== null ? (int) $r['establecimiento_id'] : null, // agencia donde se recibió el pago
            'usuario_id' => (int) $r['usuario_id'], 'usuario' => $r['usuario'], 'vendedor_id' => $r['vendedor_id'] !== null ? (int) $r['vendedor_id'] : null, // vendedor de la factura que se paga
            'registrado' => $r['created_at'], 'modificado' => $r['updated_at'],
        ], $filas);

        return $this->respond(['servidor_hora' => $hora, 'items' => $items, 'total' => $total, 'page' => $pagina, 'limit' => $limit]);
    }

    /** Planes acumulativos con cambios (del plan, de sus abonos o de sus facturas) desde una fecha: ?desde= &page= &limit= (máx. 100). */
    public function planes()
    {
        $hora = date('Y-m-d H:i:s');
        [$limit, $offset, $pagina] = $this->paginar(100);
        $cambio = 'GREATEST(COALESCE(p.updated_at, p.created_at), COALESCE((SELECT MAX(m.updated_at) FROM plan_movimientos m WHERE m.plan_id = p.id), 0), COALESCE((SELECT MAX(v.updated_at) FROM ventas v WHERE v.plan_id = p.id), 0))';
        $b = db_connect()->table('planes_acumulativos p')->select("p.id, {$cambio} AS cambio", false);
        if ($desde = trim((string) $this->request->getGet('desde'))) {
            if (! strtotime($desde)) {
                return $this->errorValidacion(['desde' => 'Fecha inválida (use AAAA-MM-DD o AAAA-MM-DD HH:MM:SS).']);
            }
            $b->where("{$cambio} >= " . db_connect()->escape(date('Y-m-d H:i:s', strtotime($desde))), null, false);
        }
        $total = $b->countAllResults(false);
        $ids   = array_column($b->orderBy('cambio')->orderBy('p.id')->limit($limit, $offset)->get()->getResultArray(), 'id');
        $svc   = new \App\Services\PlanAcumulativoService();
        $items = array_values(array_filter(array_map(fn ($id) => $this->armarPlan($svc->obtener((int) $id)), $ids)));

        return $this->respond(['servidor_hora' => $hora, 'items' => $items, 'total' => $total, 'page' => $pagina, 'limit' => $limit]);
    }

    /** Un plan acumulativo: GET /sync/planes/{número PA-000001} */
    public function plan($numero = null)
    {
        $f = db_connect()->table('planes_acumulativos')->select('id')->where('numero', urldecode((string) $numero))->get()->getRowArray();
        $p = $f ? $this->armarPlan((new \App\Services\PlanAcumulativoService())->obtener((int) $f['id'])) : null;

        return $p ? $this->respond($p) : $this->failNotFound('Plan no encontrado.');
    }

    /** Abonos y devoluciones de un plan con todos sus datos de pago (forma, documento bancario, tarjeta, comprobante, caja). */
    private function abonosPlan(int $planId): array
    {
        $filas = db_connect()->query("SELECT m.*, fp.codigo_sri, eo.nombre AS entidad_origen, bt.nombre AS banco_tarjeta, tt.id AS tarjeta_id, cb.numero AS cuenta_destino, u.nombre AS usuario, m.usuario_id, es.id AS establecimiento_id, es.codigo AS establecimiento
            FROM plan_movimientos m LEFT JOIN planes_acumulativos pl ON pl.id = m.plan_id
            LEFT JOIN establecimientos es ON es.id = COALESCE(m.establecimiento_id, (SELECT pe.establecimiento_id FROM sesiones_caja sc JOIN puntos_emision pe ON pe.id = sc.punto_emision_id WHERE sc.id = m.sesion_caja_id), pl.establecimiento_id) LEFT JOIN formas_pago fp ON fp.codigo = m.forma_pago_codigo LEFT JOIN entidades_financieras eo ON eo.id = m.entidad_origen_id LEFT JOIN entidades_financieras bt ON bt.id = m.banco_tarjeta_id
            LEFT JOIN tipos_tarjeta tt ON tt.nombre = m.tarjeta_tipo LEFT JOIN cuentas_bancarias cb ON cb.id = m.cuenta_empresa_id LEFT JOIN usuarios u ON u.id = m.usuario_id WHERE m.plan_id = ? ORDER BY m.id", [$planId])->getResultArray();

        return array_map(static fn ($m) => [
            'id' => (int) $m['id'], 'tipo' => $m['tipo'], 'anulado' => $m['estado'] === 'ANULADO', 'fecha' => $m['fecha'], 'monto' => (float) $m['monto'],
            'forma_pago' => $m['codigo_sri'] ?? $m['forma_pago_codigo'], 'forma_pago_interna' => $m['forma_pago_codigo'],
            'tipo_documento' => $m['tipo_documento'], 'numero_documento' => $m['numero_documento'], 'fecha_documento' => $m['fecha_documento'],
            'entidad_origen_id' => $m['entidad_origen_id'] !== null ? (int) $m['entidad_origen_id'] : null, 'entidad_origen' => $m['entidad_origen'],
            'cuenta_destino_id' => $m['cuenta_empresa_id'] !== null ? (int) $m['cuenta_empresa_id'] : null, 'cuenta_destino' => $m['cuenta_destino'],
            'tarjeta_id' => $m['tarjeta_id'] !== null ? (int) $m['tarjeta_id'] : null, 'tarjeta' => $m['tarjeta_tipo'], 'voucher' => $m['numero_voucher'], 'lote' => $m['tarjeta_lote'],
            'banco_emisor_tarjeta_id' => $m['banco_tarjeta_id'] !== null ? (int) $m['banco_tarjeta_id'] : null, 'banco_emisor_tarjeta' => $m['banco_tarjeta'],
            'comprobante_imagen' => $m['comprobante'] ? "/sync/pagos/PLAN/{$m['id']}/comprobante" : null,
            'cierre_caja' => $m['sesion_caja_id'] ? 'CC-' . str_pad((string) $m['sesion_caja_id'], 6, '0', STR_PAD_LEFT) : null,
            'establecimiento_id' => $m['establecimiento_id'] !== null ? (int) $m['establecimiento_id'] : null, 'establecimiento' => $m['establecimiento'], // agencia donde se recibió el abono
            'observaciones' => $m['observaciones'], 'usuario_id' => (int) $m['usuario_id'], 'usuario' => $m['usuario'], 'registrado' => $m['created_at'], 'modificado' => $m['updated_at'],
        ], $filas);
    }

    /** Imagen del comprobante bancario de un pago: GET /sync/pagos/{VENTA|PLAN|COBRO}/{id}/comprobante */
    public function comprobantePago($origen = null, $id = null)
    {
        $p = \App\Libraries\PagosBancarios::pago((string) $origen, (int) $id);
        if (! $p || ! $p['comprobante'] || str_contains($p['comprobante'], '..') || ! is_file($ruta = WRITEPATH . 'uploads/' . $p['comprobante'])) {
            return $this->failNotFound('Sin comprobante.');
        }

        return $this->response->setContentType(mime_content_type($ruta) ?: 'application/octet-stream')->setHeader('Content-Disposition', 'inline; filename="' . basename($ruta) . '"')->setBody(file_get_contents($ruta));
    }

    private function armarPlan(?array $p): ?array
    {
        if (! $p) {
            return null;
        }
        $db  = db_connect();
        $cli = $db->table('clientes')->where('id', $p['cliente_id'])->get()->getRowArray() ?? [];
        $claves = [];
        foreach ($db->table('comprobantes_electronicos')->select('venta_id, clave_acceso, estado')->whereIn('venta_id', array_column($p['facturas'], 'id') ?: [0])->get()->getResultArray() as $c) {
            $claves[$c['venta_id']] = $c;
        }
        $formas = array_column($db->table('formas_pago')->select('codigo, codigo_sri')->get()->getResultArray(), 'codigo_sri', 'codigo');

        return [
            'numero' => $p['numero'], 'estado' => $p['estado'], 'fecha' => $p['fecha'], 'completado' => $p['completado_at'], 'establecimiento_id' => $p['establecimiento_id'] !== null ? (int) $p['establecimiento_id'] : null, 'usuario_id' => (int) $p['usuario_id'], 'usuario' => $p['usuario'], 'vendedor_id' => ($p['vendedor_empleado_id'] ?? null) !== null ? (int) $p['vendedor_empleado_id'] : null, 'vendedor' => $p['vendedor_nombre'] ?? null,
            'observaciones' => $p['observaciones'], 'precio_congelado' => (int) $p['precio_congelado'] === 1,
            'cliente' => ['tipo_identificacion' => $p['tipo_identificacion'], 'identificacion' => $p['identificacion'], 'razon_social' => $p['cliente'], 'direccion' => $cli['direccion'] ?? null, 'email' => $cli['email'] ?? null, 'telefono' => $cli['telefono'] ?? null],
            'total_referencial' => (float) $p['total_referencial'], 'abonado' => (float) $p['acumulado'], 'aplicado' => (float) $p['aplicado'], 'saldo' => (float) $p['disponible'],
            'detalles' => array_map(static fn ($d) => [
                'codigo' => $d['codigo'], 'descripcion' => $d['descripcion'], 'cantidad' => (float) $d['cantidad'], 'retirado' => (float) $d['retirado'],
                'precio_lista' => (float) $d['precio_unitario'], 'descuento_pct' => (float) $d['descuento_pct'], 'tarifa_iva' => (float) $d['tarifa'],
            ], $p['detalles']),
            'abonos' => $this->abonosPlan((int) $p['id']),
            'facturas' => array_map(static fn ($f) => [
                'numero' => $f['numero'], 'clave_acceso' => $claves[$f['id']]['clave_acceso'] ?? null, 'estado_sri' => $claves[$f['id']]['estado'] ?? null, 'fecha_emision' => $f['fecha_emision'],
                'importe_total' => (float) $f['importe_total'], 'pagado_con_plan' => (float) $f['pagado_con_plan'], 'anulada' => $f['estado'] === 'ANULADA',
                'establecimiento_id' => $f['establecimiento_id'] !== null ? (int) $f['establecimiento_id'] : null, 'usuario_id' => (int) $f['usuario_id'], 'vendedor_id' => $f['vendedor_empleado_id'] !== null ? (int) $f['vendedor_empleado_id'] : null,
            ], $p['facturas']),
        ];
    }

    /** XML autorizado de una nota de crédito: GET /sync/notas-credito/{clave|número}/xml */
    public function notaCreditoXml($clave = null)
    {
        $c  = urldecode((string) $clave);
        $ce = db_connect()->table('comprobantes_electronicos ce')->select('ce.clave_acceso, ce.xml_autorizado')->join('notas_credito n', 'n.id = ce.nota_credito_id')
            ->where('ce.estado', 'AUTORIZADO')->groupStart()->where('ce.clave_acceso', $c)->orWhere('n.numero', $c)->groupEnd()->get()->getRowArray();
        if (! $ce || ! $ce['xml_autorizado']) {
            return $this->failNotFound('Nota de crédito autorizada no encontrada.');
        }

        return $this->response->setContentType('application/xml')->setHeader('Content-Disposition', 'attachment; filename="' . $ce['clave_acceso'] . '.xml"')->setBody($ce['xml_autorizado']);
    }

    private function armarFacturas(array $filas, bool $xml): array
    {
        if (! $filas) {
            return [];
        }
        $db  = db_connect();
        $ids = array_column($filas, 'id');
        $det = $pag = [];
        foreach ($db->table('venta_detalles vd')->select('vd.*, pr.costo AS costo_producto')->join('productos pr', 'pr.id = vd.producto_id', 'left')->whereIn('vd.venta_id', $ids)->orderBy('vd.id')->get()->getResultArray() as $d) {
            $det[$d['venta_id']][] = [
                'costo' => (float) ($d['costo_producto'] ?? 0), 'codigo' => $d['codigo'], 'marca' => $d['marca'] ?? null, 'modelo' => $d['modelo'] ?? null, 'descripcion' => $d['descripcion'], 'cantidad' => (float) $d['cantidad'],
                'precio_unitario' => (float) $d['precio_unitario'], 'descuento' => (float) $d['descuento'], 'descuento_pct' => (float) ($d['descuento_pct'] ?? 0),
                'base_imponible' => (float) $d['base_imponible'], 'tarifa_iva' => (float) $d['tarifa'], 'valor_iva' => (float) $d['valor_iva'],
            ];
        }
        $estId = array_column($db->table('establecimientos')->select('id, codigo')->get()->getResultArray(), 'id', 'codigo'); // código SRI => id
        $estDe = [];
        foreach ($filas as $f) {
            $estDe[$f['id']] = isset($estId[$f['establecimiento']]) ? (int) $estId[$f['establecimiento']] : null;
        }
        $sql = 'SELECT p.*, fp.codigo_sri, bt.nombre AS banco_tarjeta, tt.id AS tarjeta_id, e.nombre AS entidad, cb.numero AS numero_cuenta FROM venta_pagos p LEFT JOIN formas_pago fp ON fp.codigo = p.forma_pago_codigo LEFT JOIN entidades_financieras bt ON bt.id = p.banco_tarjeta_id LEFT JOIN tipos_tarjeta tt ON tt.nombre = p.tarjeta_tipo LEFT JOIN entidades_financieras e ON e.id = p.entidad_origen_id LEFT JOIN cuentas_bancarias cb ON cb.id = p.cuenta_empresa_id WHERE p.venta_id IN (' . implode(',', array_map('intval', $ids)) . ')';
        foreach ($db->query($sql)->getResultArray() as $p) {
            $pag[$p['venta_id']][] = ['establecimiento_id' => $estDe[$p['venta_id']] ?? null] + [
                'forma_pago' => $p['codigo_sri'] ?? $p['forma_pago_codigo'], 'forma_pago_interna' => $p['forma_pago_codigo'], 'tarjeta_id' => $p['tarjeta_id'] !== null ? (int) $p['tarjeta_id'] : null, 'tarjeta' => $p['tarjeta_tipo'], 'voucher' => $p['numero_voucher'], 'lote' => $p['tarjeta_lote'], 'banco_emisor_tarjeta_id' => $p['banco_tarjeta_id'] !== null ? (int) $p['banco_tarjeta_id'] : null, 'banco_emisor_tarjeta' => $p['banco_tarjeta'], 'total' => (float) $p['total'], 'tipo_documento' => $p['tipo_documento'],
                'numero_documento' => $p['numero_documento'], 'fecha_documento' => $p['fecha_documento'], 'entidad_origen_id' => $p['entidad_origen_id'] !== null ? (int) $p['entidad_origen_id'] : null, 'entidad_origen' => $p['entidad'], 'cuenta_destino_id' => $p['cuenta_empresa_id'] !== null ? (int) $p['cuenta_empresa_id'] : null, 'cuenta_destino' => $p['numero_cuenta'] ?? null,
                'credito' => (int) ($p['credito'] ?? 0) === 1, 'plazo' => $p['plazo'] !== null ? (int) $p['plazo'] : null,
            ];
        }

        return array_map(static function ($f) use ($det, $pag, $xml, $estDe) {
            $o = [
                'numero' => $f['numero'], 'establecimiento_id' => $estDe[$f['id']] ?? null, 'establecimiento' => $f['establecimiento'], 'punto_emision' => $f['punto_emision'], 'secuencial' => $f['secuencial'],
                'clave_acceso' => $f['clave_acceso'], 'ambiente' => (int) $f['ambiente'],
                'plan_acumulativo' => $f['plan_numero'] ?? null, // código del plan (PA-000001) si la factura se emitió desde un plan acumulativo
                'vendedor_id' => isset($f['vendedor_empleado_id']) ? (int) $f['vendedor_empleado_id'] : null, 'usuario_id' => isset($f['usuario_id']) ? (int) $f['usuario_id'] : null, 'usuario' => $f['usuario_login'] ?? null, 'usuario_nombre' => $f['usuario_nombre'] ?? null, 'vendedor' => $f['vendedor_nombre'] ?? null, 'observaciones' => $f['observaciones'] ?? null, 'orden_compra' => $f['orden_compra_numero'] ?? null,
                'numero_autorizacion' => $f['numero_autorizacion'], 'fecha_autorizacion' => $f['fecha_autorizacion'], 'fecha_emision' => $f['fecha_emision'],
                'anulada' => $f['estado'] === 'ANULADA',
                'cliente' => ['tipo_identificacion' => $f['tipo_identificacion'], 'identificacion' => $f['identificacion'], 'razon_social' => $f['razon_social'], 'direccion' => $f['direccion'], 'email' => $f['email'], 'telefono' => $f['telefono']],
                'total_sin_impuestos' => (float) $f['total_sin_impuestos'], 'total_descuento' => (float) $f['total_descuento'], 'total_iva' => (float) $f['total_iva'], 'importe_total' => (float) $f['importe_total'],
                'detalles' => $det[$f['id']] ?? [], 'pagos' => $pag[$f['id']] ?? [], 'modificado' => $f['cambio'],
            ];
            if ($xml) {
                $o['xml_autorizado'] = $f['xml_autorizado'];
            }

            return $o;
        }, $filas);
    }
}
