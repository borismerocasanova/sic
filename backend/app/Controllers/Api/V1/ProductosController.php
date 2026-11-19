<?php

namespace App\Controllers\Api\V1;

use App\Libraries\HistorialProductos;
use App\Libraries\Precios;
use App\Services\InventarioService;
use App\Models\ProductoModel;

class ProductosController extends BaseApi
{
    public static function imagenUrl(int $id, ?string $imagen): ?string
    {
        return $imagen ? "/api/v1/productos/{$id}/imagen?v=" . substr(md5($imagen), 0, 8) : null;
    }

    private function reglas(?int $id = null): array
    {
        $uniq = fn (string $campo) => "is_unique[productos.$campo,id,$id]";

        return [
            'codigo'         => "required|max_length[25]|{$uniq('codigo')}",
            'codigo_barras'  => "permit_empty|max_length[50]|{$uniq('codigo_barras')}",
            'nombre'         => 'required|max_length[300]',
            'modelo'         => 'permit_empty|max_length[100]',
            'categoria_id'   => 'permit_empty|max_length[10]|is_not_unique[categorias.id]',
            'marca_id'       => 'permit_empty|max_length[10]|is_not_unique[marcas.id]',
            'tipo'           => 'required|in_list[BIEN,SERVICIO]',
            'precio'         => 'required|decimal|greater_than_equal_to[0]',
            'costo'          => 'permit_empty|decimal|greater_than_equal_to[0]',
            'precio_minimo'  => 'permit_empty|decimal|greater_than_equal_to[0]',
            'margen_minimo_pct' => 'permit_empty|decimal|greater_than_equal_to[0]|less_than[1000]',
            'impuesto_id'    => 'required|is_natural_no_zero|is_not_unique[impuestos.id]',
            'controla_stock' => 'permit_empty|in_list[0,1]',
            'stock_minimo'   => 'permit_empty|decimal|greater_than_equal_to[0]',
        ];
    }

    /** Establecimiento cuyo stock se muestra: ?establecimiento_id= (admin/supervisor) o el del usuario. */
    private function estab(): int
    {
        $u   = $this->usuario();
        $sol = (int) ($this->request->getGet('establecimiento_id') ?: ($this->datos()['establecimiento_id'] ?? 0));
        if (($a = \App\Libraries\Auth::alcance($u)) !== null) { // supervisor local: su agencia, o la bodega que fija el modo de Empresa (central / elegida)
            return $sol === $a ? $a : \App\Libraries\Bodega::resolver($sol ?: null, $a);
        }
        // Administración y supervisión consultan y ajustan el stock de cualquier agencia
        if ($sol && \App\Libraries\Auth::tiene($u, 'admin', 'supervisor') && db_connect()->table('establecimientos')->where('id', $sol)->countAllResults()) {
            return $sol;
        }

        // Los demás: la bodega que corresponde según el modo (la propia, la elegida o la central)
        return \App\Libraries\Bodega::resolver($sol ?: null, InventarioService::establecimientoDe($u));
    }

    /** `stock` pasa a ser el del establecimiento; `stock_total` es la suma de todos. */
    private function conStock(array $items, int $estab, bool $detalle = false): array
    {
        $ids = array_map(fn ($p) => (int) $p['id'], $items);
        $loc = InventarioService::disponibles($ids, $estab);
        $por = [];
        if ($detalle && $ids && \App\Libraries\Auth::tiene($this->usuario(), 'admin', 'supervisor')) {
            $ests = \App\Libraries\Auth::acotar(db_connect()->table('establecimientos')->select('id, codigo, nombre')->where('activo', 1), $this->usuario(), 'id')->orderBy('codigo')->get()->getResultArray();
            $filas = [];
            foreach (db_connect()->table('stock_establecimiento')->select('producto_id, establecimiento_id, stock')->whereIn('producto_id', $ids)->get()->getResultArray() as $r) {
                $filas[$r['producto_id']][$r['establecimiento_id']] = (float) $r['stock'];
            }
            foreach ($ids as $pid) {
                foreach ($ests as $e) {
                    $por[$pid][] = ['establecimiento_id' => (int) $e['id'], 'codigo' => $e['codigo'], 'agencia' => $e['nombre'], 'stock' => $filas[$pid][$e['id']] ?? 0.0];
                }
            }
        }

        return array_map(function ($p) use ($loc, $estab, $por) {
            $p['stock_total']        = $p['stock'];
            $p['stock']              = (string) ($loc[(int) $p['id']] ?? 0);
            $p['establecimiento_id'] = $estab;
            if ($por) {
                $p['stock_establecimientos'] = $por[$p['id']] ?? [];
            }

            return $p;
        }, $items);
    }

    public function index()
    {
        [$limit, $offset, $pagina] = $this->paginar(200);
        $q = trim((string) $this->request->getGet('q'));
        $m = (new ProductoModel())->conImpuesto();

        if ($this->request->getGet('activos') !== '0') {
            $m->where('productos.activo', 1);
        }
        if (($cat = trim((string) $this->request->getGet('categoria_id'))) !== '') {
            $m->where('productos.categoria_id', $cat);
        }
        if (($marca = trim((string) $this->request->getGet('marca_id'))) !== '') {
            $m->where('productos.marca_id', $marca);
        }
        if ($q !== '') {
            $m->groupStart()->like('productos.nombre', $q)->orLike('m.nombre', $q)->orLike('productos.codigo', $q)->orWhere('productos.codigo_barras', $q)->groupEnd();
        }
        if ($this->request->getGet('bajo_minimo') === '1') {
            $m->where('productos.controla_stock', 1)->where('productos.stock <= productos.stock_minimo', null, false);
        }

        // Solo con existencias en la agencia del usuario (los servicios siempre se incluyen)
        if ($this->request->getGet('con_stock') === '1') {
            $estabStock = $this->estab();
            $m->groupStart()->where('productos.tipo', 'SERVICIO')
                ->orWhere('EXISTS (SELECT 1 FROM stock_establecimiento se WHERE se.producto_id = productos.id AND se.establecimiento_id = ' . (int) $estabStock . ' AND se.stock > 0)', null, false)
                ->groupEnd();
        }
        // Selección de ids (favoritos del punto de venta)
        if (($ids = trim((string) $this->request->getGet('ids'))) !== '') {
            $lista = array_values(array_filter(array_map('intval', explode(',', $ids))));
            $m->whereIn('productos.id', $lista ?: [0]);
        }
        // Más vendidos de los últimos 60 días (en cualquier agencia)
        $masVendidos = $this->request->getGet('mas_vendidos') === '1';
        if ($masVendidos) {
            $m->join("(SELECT vd.producto_id, SUM(vd.cantidad) AS q FROM venta_detalles vd JOIN ventas v ON v.id = vd.venta_id AND v.estado = 'EMITIDA'
                        WHERE v.fecha_emision >= '" . date('Y-m-d', strtotime('-60 days')) . "' GROUP BY vd.producto_id) mv", 'mv.producto_id = productos.id', 'inner', false);
        }

        $total  = $m->countAllResults(false);
        $margen = Precios::margenMinimo();
        $estab  = $this->estab();
        $m->orderBy($masVendidos ? 'mv.q' : 'productos.nombre', $masVendidos ? 'DESC' : 'ASC');
        $items  = array_map(fn ($p) => $this->visible($p, $margen), $this->conStock($m->findAll($limit, $offset), $estab));

        return $this->respond(['items' => $items, 'total' => $total, 'page' => $pagina, 'limit' => $limit]);
    }

    public function show($id = null)
    {
        $p = (new ProductoModel())->conImpuesto()->find($id);

        return $p ? $this->respond($this->visible($this->conStock([$p], $this->estab(), true)[0], Precios::margenMinimo())) : $this->failNotFound('Producto no encontrado.');
    }

    public function create()
    {
        $d = $this->datos();
        if (! $this->validateData($d, $this->reglas())) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        if ($e = $this->validarMinimo($d)) {
            return $this->errorValidacion($e);
        }
        $m = new ProductoModel();
        $stockInicial = (float) ($d['stock'] ?? 0);
        $d = $this->limpiar($d);
        $d['stock'] = 0;
        $id = $m->insert($d, true);
        HistorialProductos::alta($id, 'usuario:' . $this->usuario()['username'], "{$d['nombre']} · precio {$d['precio']}");
        if ($stockInicial > 0 && $d['controla_stock']) {
            InventarioService::ajustar($id, $this->estab(), $stockInicial, 'STOCK_INICIAL', (int) $this->usuario()['id']);
        }

        return $this->respondCreated($this->visible($this->conStock([(new ProductoModel())->conImpuesto()->find($id)], $this->estab(), true)[0], Precios::margenMinimo()));
    }

    public function update($id = null)
    {
        $m = new ProductoModel();
        $antes = $m->find($id);
        if (! $antes) {
            return $this->failNotFound('Producto no encontrado.');
        }
        $d = $this->datos();
        if (! $this->validateData($d, $this->reglas((int) $id))) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        if ($e = $this->validarMinimo($d)) {
            return $this->errorValidacion($e);
        }
        $d = $this->limpiar($d);
        unset($d['stock']); // el stock solo cambia por movimientos
        if (isset($this->datos()['activo'])) {
            $d['activo'] = (int) (bool) $this->datos()['activo'];
        }
        $m->update($id, $d);
        HistorialProductos::registrar((int) $id, $antes, $d, 'usuario:' . $this->usuario()['username']);

        return $this->respond($this->visible($this->conStock([$m->conImpuesto()->find($id)], $this->estab(), true)[0], Precios::margenMinimo()));
    }

    public function delete($id = null)
    {
        $m = new ProductoModel();
        if (! $m->find($id)) {
            return $this->failNotFound('Producto no encontrado.');
        }
        $m->update($id, ['activo' => 0]); // baja lógica: el producto sigue en comprobantes emitidos

        return $this->respondDeleted(['mensaje' => 'Producto desactivado.']);
    }

    private function limpiar(array $d): array
    {
        $campos = ['codigo', 'codigo_barras', 'nombre', 'modelo', 'marca_id', 'categoria_id', 'tipo', 'precio', 'precio_minimo', 'margen_minimo_pct', 'costo', 'impuesto_id', 'stock_minimo'];
        $out = array_intersect_key($d, array_flip($campos));
        $out['codigo_barras']  = ($out['codigo_barras'] ?? '') !== '' ? $out['codigo_barras'] : null;
        $out['categoria_id']   = ($out['categoria_id'] ?? '') !== '' ? $out['categoria_id'] : null;
        $out['marca_id']       = ($out['marca_id'] ?? '') !== '' ? $out['marca_id'] : null;
        $out['modelo']         = ($out['modelo'] ?? '') !== '' ? $out['modelo'] : null;
        $out['precio_minimo']  = ($out['precio_minimo'] ?? '') !== '' && (float) $out['precio_minimo'] > 0 ? $out['precio_minimo'] : null;
        $out['controla_stock'] = $out['tipo'] === 'SERVICIO' ? 0 : 1; // todo bien controla stock: no se vende sin existencias
        $out['margen_minimo_pct'] = ($out['margen_minimo_pct'] ?? '') !== '' ? $out['margen_minimo_pct'] : null;

        return $out;
    }

    /**
     * Fija el stock de un bien en una o varias agencias (conteo físico, ingreso inicial…). Queda en el kardex.
     * Body: {"stocks": [{"establecimiento_id": 1, "stock": 10}, …], "motivo": "conteo"}  (o «stock» para una sola agencia).
     */
    public function ajustarStock($id = null)
    {
        $d = $this->datos();
        $lista = $d['stocks'] ?? [['establecimiento_id' => $this->estab(), 'stock' => $d['stock'] ?? null]];
        if (! is_array($lista) || ! $lista || ! $this->validateData($d, ['motivo' => 'permit_empty|max_length[20]'])) {
            return $this->errorValidacion(['stocks' => 'Indique el stock de al menos una agencia.']);
        }
        foreach ($lista as $x) {
            if (\App\Libraries\Auth::fueraDeAlcance($this->usuario(), (int) ($x['establecimiento_id'] ?? 0))) {
                return $this->respond(['mensaje' => 'Su usuario es supervisor de una sola agencia: solo puede ajustar el stock de ella.'], 403);
            }
            if (! is_numeric($x['stock'] ?? null) || (float) $x['stock'] < 0 || ! db_connect()->table('establecimientos')->where('id', (int) ($x['establecimiento_id'] ?? 0))->countAllResults()) {
                return $this->errorValidacion(['stocks' => 'Cada agencia requiere «establecimiento_id» válido y un stock numérico mayor o igual a 0.']);
            }
        }
        $db = db_connect();
        $db->transStart();
        $p = $db->query('SELECT id, tipo, stock FROM productos WHERE id = ? FOR UPDATE', [(int) $id])->getRowArray();
        if (! $p || $p['tipo'] !== 'BIEN') {
            $db->transRollback();

            return $this->failNotFound('Producto no encontrado o es un servicio (no maneja stock).');
        }
        foreach ($lista as $x) {
            $e = (int) $x['establecimiento_id'];
            $n = round((float) $x['stock'], 4);
            if (abs($n - InventarioService::disponible((int) $id, $e)) > 0.00005) {
                InventarioService::ajustar((int) $id, $e, $n, 'AJUSTE ' . ($d['motivo'] ?? 'manual'), (int) $this->usuario()['id']);
            }
        }
        $db->transComplete();

        return $this->respond($this->visible($this->conStock([(new ProductoModel())->conImpuesto()->find($id)], $this->estab(), true)[0], Precios::margenMinimo()));
    }

    /** El precio mínimo negociable no puede superar el precio de venta. */
    private function validarMinimo(array $d): array
    {
        if (($d['precio_minimo'] ?? '') !== '' && (float) $d['precio_minimo'] > (float) $d['precio'] + 0.000001) {
            return ['precio_minimo' => 'El precio mínimo no puede ser mayor al precio de venta.'];
        }

        return [];
    }

    /**
     * Qué ve cada rol: el costo y el cálculo por margen solo administración y supervisión;
     * vendedor y cajero ven el precio mínimo al que pueden negociar, nunca el costo.
     */
    private function visible(array $p, float $margen): array
    {
        $p['imagen_url'] = self::imagenUrl((int) $p['id'], $p['imagen'] ?? null);
        unset($p['imagen']);
        $p['precio_minimo_efectivo'] = Precios::minimoEfectivo($p, $margen);
        if (\App\Libraries\Auth::tiene($this->usuario(), 'admin', 'supervisor')) {
            $p['precio_minimo_costo'] = Precios::porCosto($p, $margen);

            return $p;
        }
        unset($p['costo'], $p['precio_minimo']); // el precio mínimo efectivo sí se conoce: es hasta dónde se puede negociar

        return $p;
    }

    // ------------------------------------------------------------------ imagen (opcional)
    private const IMG_MAX = 1536 * 1024;
    private const IMG_LADO = 640;

    /** Sube o reemplaza la imagen del producto (JPG, PNG o WebP). Si el servidor tiene GD se reduce a 640 px. */
    public function subirImagen($id = null)
    {
        $db = db_connect();
        $p  = $db->table('productos')->select('id, codigo, imagen')->where('id', $id)->get()->getRowArray();
        if (! $p) {
            return $this->failNotFound('Producto no encontrado.');
        }
        $f = $this->request->getFile('imagen');
        if (! $f || ! $f->isValid() || $f->hasMoved()) {
            return $this->errorValidacion(['imagen' => 'Seleccione una imagen.']);
        }
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$f->getMimeType()] ?? null;
        if (! $ext || $f->getSize() > 6 * 1024 * 1024) {
            return $this->errorValidacion(['imagen' => 'La imagen debe ser JPG, PNG o WebP de máximo 6 MB.']);
        }
        $dir = WRITEPATH . 'uploads/productos';
        if (! is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        $nombre = 'p' . (int) $p['id'] . '-' . bin2hex(random_bytes(4)) . '.' . $ext;
        $destino = $dir . '/' . $nombre;
        if (! $this->reducir($f->getTempName(), $f->getMimeType(), $destino, $nombre)) {
            if ($f->getSize() > self::IMG_MAX) {
                return $this->errorValidacion(['imagen' => 'La imagen supera 1,5 MB y el servidor no puede reducirla. Use una más liviana.']);
            }
            $f->move($dir, $nombre, true);
        }
        if (! empty($p['imagen']) && $p['imagen'] !== $nombre) {
            @unlink($dir . '/' . basename($p['imagen']));
        }
        $db->table('productos')->where('id', $id)->update(['imagen' => $nombre, 'updated_at' => date('Y-m-d H:i:s')]);

        return $this->respond(['imagen_url' => self::imagenUrl((int) $id, $nombre)]);
    }

    public function quitarImagen($id = null)
    {
        $db = db_connect();
        $p  = $db->table('productos')->select('id, imagen')->where('id', $id)->get()->getRowArray();
        if (! $p) {
            return $this->failNotFound('Producto no encontrado.');
        }
        if ($p['imagen']) {
            @unlink(WRITEPATH . 'uploads/productos/' . basename($p['imagen']));
            $db->table('productos')->where('id', $id)->update(['imagen' => null, 'updated_at' => date('Y-m-d H:i:s')]);
        }

        return $this->respond(['imagen_url' => null]);
    }

    /** Sirve la imagen (ruta pública: <img> no envía el token). */
    public function imagen($id = null)
    {
        $p = db_connect()->table('productos')->select('imagen')->where('id', $id)->get()->getRowArray();
        $ruta = $p && $p['imagen'] ? WRITEPATH . 'uploads/productos/' . basename($p['imagen']) : null;
        if (! $ruta || ! is_file($ruta)) {
            return $this->failNotFound();
        }

        return $this->response->setContentType(mime_content_type($ruta) ?: 'image/jpeg')
            ->setHeader('Cache-Control', 'public, max-age=31536000, immutable')->setBody(file_get_contents($ruta));
    }

    /** Reduce el lado mayor a IMG_LADO con GD (si existe). Devuelve false si no pudo y debe guardarse tal cual. */
    private function reducir(string $origen, string $mime, string $destino, string &$nombre): bool
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagescale')) {
            return false;
        }
        $img = @imagecreatefromstring((string) file_get_contents($origen));
        if (! $img) {
            return false;
        }
        $w = imagesx($img);
        $h = imagesy($img);
        if (max($w, $h) > self::IMG_LADO) {
            $esc = $w >= $h ? imagescale($img, self::IMG_LADO) : imagescale($img, (int) round($w * self::IMG_LADO / $h), self::IMG_LADO);
            if ($esc) {
                $img = $esc;
            }
        }
        imagealphablending($img, true);
        imagesavealpha($img, true);
        $ok = function_exists('imagewebp') ? imagewebp($img, preg_replace('/\.\w+$/', '.webp', $destino), 82) : imagejpeg($img, preg_replace('/\.\w+$/', '.jpg', $destino), 85);
        if ($ok) {
            $nombre = preg_replace('/\.\w+$/', function_exists('imagewebp') ? '.webp' : '.jpg', $nombre);
        }
        imagedestroy($img);

        return (bool) $ok;
    }
}
