<?php

namespace App\Controllers\Api\V1;

use App\Libraries\Sri\XmlProveedor;
use App\Services\CompraService;

/** Compras (ingreso de mercadería) y gastos con facturas de proveedores. Administración y supervisión. */
class ComprasController extends BaseApi
{
    private function ejecutar(callable $fn)
    {
        try {
            return $this->respond($fn());
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], $e->getCode() ?: 422);
        }
    }

    public function categorias()
    {
        return $this->respond(db_connect()->table('categorias_gasto')->where('activo', 1)->orderBy('nombre')->get()->getResultArray());
    }

    public function crearCategoria()
    {
        $n = trim((string) ($this->datos()['nombre'] ?? ''));
        $db = db_connect();
        if ($n === '' || mb_strlen($n) > 100) {
            return $this->errorValidacion(['nombre' => 'El nombre es obligatorio (máx. 100).']);
        }
        if ($db->table('categorias_gasto')->where('nombre', $n)->countAllResults()) {
            return $this->errorValidacion(['nombre' => 'Esa categoría ya existe.']);
        }
        $db->table('categorias_gasto')->insert(['nombre' => $n, 'activo' => 1]);

        return $this->respondCreated(['id' => (int) $db->insertID(), 'nombre' => $n]);
    }

    /** ?tipo=COMPRA|GASTO &estado= &proveedor_id= &con_saldo=1 &q= */
    public function index()
    {
        [$limit, $offset, $pagina] = $this->paginar(100);
        $b = db_connect()->table('transacciones_proveedor t')
            ->select('t.id, t.numero, t.tipo, t.fecha, t.vencimiento, t.importe_total, t.pagado, t.retenido, t.estado, t.concepto, p.razon_social AS proveedor, d.numero AS factura, e.nombre AS agencia, cg.nombre AS categoria_gasto, (t.importe_total - t.pagado - t.retenido) AS saldo', false)
            ->join('proveedores p', 'p.id = t.proveedor_id')->join('documentos_proveedor d', 'd.id = t.documento_id', 'left')->join('establecimientos e', 'e.id = t.establecimiento_id')->join('categorias_gasto cg', 'cg.id = t.categoria_gasto_id', 'left');
        if (in_array($t = $this->request->getGet('tipo'), ['COMPRA', 'GASTO'], true)) {
            $b->where('t.tipo', $t);
        }
        if (in_array($e = $this->request->getGet('estado'), ['REGISTRADA', 'ANULADA'], true)) {
            $b->where('t.estado', $e);
        }
        if ($p = (int) $this->request->getGet('proveedor_id')) {
            $b->where('t.proveedor_id', $p);
        }
        if ($this->request->getGet('con_saldo') === '1') {
            $b->where('t.estado', 'REGISTRADA')->where('(t.importe_total - t.pagado - t.retenido) > 0.004', null, false);
        }
        if ($q = trim((string) $this->request->getGet('q'))) {
            $b->groupStart()->like('p.razon_social', $q)->orLike('d.numero', $q)->orLike('t.numero', $q)->orLike('t.concepto', $q)->groupEnd();
        }
        \App\Libraries\Auth::acotar($b, $this->usuario(), 't.establecimiento_id'); // supervisor local: solo su agencia
        $total = $b->countAllResults(false);

        return $this->respond(['items' => $b->orderBy('t.id', 'DESC')->limit($limit, $offset)->get()->getResultArray(), 'total' => $total, 'page' => $pagina, 'limit' => $limit]);
    }

    public function show($id = null)
    {
        $t = (new CompraService())->obtener((int) $id);

        return $t && ! \App\Libraries\Auth::fueraDeAlcance($this->usuario(), $t['establecimiento_id'] ?? 0) ? $this->respond($t) : $this->failNotFound('Transacción no encontrada.');
    }

    /** Facturas de proveedor liberadas (disponibles para otro destino). */
    public function facturasDisponibles()
    {
        $db = db_connect();
        $f  = $db->table('documentos_proveedor d')->select('d.id, d.numero, d.fecha_emision, d.importe_total, d.motivo, p.razon_social AS proveedor')
            ->join('proveedores p', 'p.id = d.proveedor_id')->where('d.estado', 'DISPONIBLE')->orderBy('d.id', 'DESC')->get()->getResultArray();

        return $this->respond($f);
    }

    public function factura($id = null)
    {
        $db = db_connect();
        $d  = $db->table('documentos_proveedor d')->select('d.*, p.razon_social AS proveedor, p.identificacion AS proveedor_identificacion')->join('proveedores p', 'p.id = d.proveedor_id')->where('d.id', $id)->get()->getRowArray();
        if (! $d) {
            return $this->failNotFound('Factura no encontrada.');
        }
        unset($d['xml_origen']);
        $d['lineas'] = $db->table('documento_proveedor_lineas')->where('documento_id', $id)->orderBy('id')->get()->getResultArray();

        return $this->respond($d);
    }

    /** Lee un XML de factura de proveedor y devuelve el borrador (no guarda): proveedor, factura, líneas y productos sugeridos. */
    public function leerXml()
    {
        $f = $this->request->getFile('xml');
        if (! $f || ! $f->isValid()) {
            return $this->errorValidacion(['xml' => 'Adjunte el archivo XML de la factura.']);
        }
        try {
            $r = XmlProveedor::leer((string) file_get_contents($f->getTempName()));
        } catch (\DomainException $e) {
            return $this->errorValidacion(['xml' => $e->getMessage()]);
        }
        $db = db_connect();
        $r['documento']['origen']     = 'XML';
        $r['documento']['xml_origen'] = (string) file_get_contents($f->getTempName());
        $prov = $db->table('proveedores')->where('identificacion', $r['proveedor']['identificacion'])->get()->getRowArray();
        $r['proveedor_existente'] = $prov ? ['id' => (int) $prov['id'], 'razon_social' => $prov['razon_social'], 'plazo_dias' => (int) $prov['plazo_dias']] : null;
        $dup = $db->table('documentos_proveedor')->select('id, numero, estado')->whereIn('estado', ['DISPONIBLE', 'APLICADO'])
            ->groupStart()->where('clave_acceso', $r['documento']['clave_acceso'] ?? '-')->orGroupStart()->where('proveedor_id', $prov['id'] ?? 0)->where('numero', $r['documento']['numero'])->groupEnd()->groupEnd()->get()->getRowArray();
        $r['duplicado'] = $dup ?: null;
        foreach ($r['lineas'] as &$l) { // producto sugerido por código o código de barras
            $c = array_values(array_filter([$l['codigo'] ?? null, $l['codigo_auxiliar'] ?? null]));
            $p = $c ? $db->table('productos')->select('id, codigo, nombre')->where('tipo', 'BIEN')->groupStart()->whereIn('codigo', $c)->orWhereIn('codigo_barras', $c)->groupEnd()->get()->getRowArray() : null;
            $l['producto'] = $p ?: null;
        }

        return $this->respond($r);
    }

    public function create()
    {
        return $this->ejecutar(fn () => (new CompraService())->registrar($this->datos(), $this->usuario()));
    }

    public function reemplazar($id = null)
    {
        if (\App\Libraries\Auth::fueraDeAlcanceDoc($this->usuario(), 'transacciones_proveedor', $id, 'establecimiento_id', true)) {
            return $this->failNotFound('Transacción no encontrada.');
        }
        return $this->ejecutar(fn () => (new CompraService())->reemplazarFactura((int) $id, $this->datos(), $this->usuario()));
    }

    public function liberar($id = null)
    {
        if (\App\Libraries\Auth::fueraDeAlcanceDoc($this->usuario(), 'transacciones_proveedor', $id, 'establecimiento_id', true)) {
            return $this->failNotFound('Transacción no encontrada.');
        }
        return $this->ejecutar(fn () => (new CompraService())->liberar((int) $id, (string) ($this->datos()['motivo'] ?? ''), $this->usuario()));
    }

    public function anular($id = null)
    {
        if (\App\Libraries\Auth::fueraDeAlcanceDoc($this->usuario(), 'transacciones_proveedor', $id, 'establecimiento_id', true)) {
            return $this->failNotFound('Transacción no encontrada.');
        }
        return $this->ejecutar(fn () => (new CompraService())->anular((int) $id, (string) ($this->datos()['motivo'] ?? ''), $this->usuario()));
    }

    public function pagar($id = null)
    {
        if (\App\Libraries\Auth::fueraDeAlcanceDoc($this->usuario(), 'transacciones_proveedor', $id, 'establecimiento_id', true)) {
            return $this->failNotFound('Transacción no encontrada.');
        }
        return $this->ejecutar(fn () => (new CompraService())->pagar((int) $id, $this->datos(), $this->usuario()));
    }

    public function anularPago($id = null)
    {
        if (\App\Libraries\Auth::fueraDeAlcance($this->usuario(), (db_connect()->query('SELECT t.establecimiento_id FROM pagos_proveedor pg JOIN transacciones_proveedor t ON t.id = pg.transaccion_id WHERE pg.id = ?', [(int) $id])->getRowArray()['establecimiento_id'] ?? null) ?? 0) && \App\Libraries\Auth::alcance($this->usuario()) !== null) {
            return $this->failNotFound('Pago no encontrado.');
        }
        return $this->ejecutar(fn () => (new CompraService())->anularPago((int) $id, $this->usuario()));
    }
}
