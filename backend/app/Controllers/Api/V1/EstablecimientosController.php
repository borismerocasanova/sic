<?php

namespace App\Controllers\Api\V1;

use App\Services\EstructuraEmision;
use CodeIgniter\Database\BaseConnection;

/** Administración de establecimientos (agencias) y sus puntos de emisión. Solo rol admin, salvo el logo público. */
class EstablecimientosController extends BaseApi
{
    private const TIPO_FACTURA = EstructuraEmision::TIPO_FACTURA;

    /** Tipos de establecimiento (informativos). */
    public const TIPOS = [
        'MATRIZ' => 'Matriz', 'SUCURSAL' => 'Sucursal', 'BODEGA' => 'Bodega', 'PLANTA' => 'Planta o fábrica',
        'PUNTO_VIRTUAL' => 'Punto virtual', 'VENTA_CAMIONES' => 'Venta por camiones', 'OFICINA' => 'Oficina', 'OTRO' => 'Otro',
    ];

    public static function logoUrl(int $id, ?string $logo): ?string
    {
        return $logo ? "/api/v1/establecimientos/{$id}/logo?v=" . substr(md5($logo), 0, 8) : null;
    }

    private function db(): BaseConnection
    {
        return db_connect();
    }

    // ------------------------------------------------------------------ lectura
    public function index()
    {
        $db   = $this->db();
        $ests = $db->table('establecimientos')->orderBy('codigo')->get()->getResultArray();
        foreach ($ests as &$e) {
            $e['logo_url'] = self::logoUrl((int) $e['id'], $e['logo']);
            unset($e['logo']);
            $e['puntos'] = $db->query(
                "SELECT pe.id, pe.codigo, pe.descripcion, pe.activo,
                        COALESCE(s.ultimo, 0) AS ultimo_secuencial,
                        (SELECT COUNT(*) FROM ventas v WHERE v.punto_emision_id = pe.id) AS ventas,
                        (SELECT COUNT(*) FROM usuarios u WHERE u.punto_emision_id = pe.id AND u.activo = 1) AS usuarios
                   FROM puntos_emision pe
                   LEFT JOIN secuenciales s ON s.punto_emision_id = pe.id AND s.tipo_comprobante = ?
                  WHERE pe.establecimiento_id = ? ORDER BY pe.codigo",
                [self::TIPO_FACTURA, $e['id']]
            )->getResultArray();
            $e['ventas'] = array_sum(array_column($e['puntos'], 'ventas'));
        }

        return $this->respond(['items' => $ests, 'tipos' => self::TIPOS]);
    }

    // ------------------------------------------------------------ establecimientos
    private function reglasEstablecimiento(?int $id = null): array
    {
        return [
            'codigo'    => "required|exact_length[3]|numeric|is_unique[establecimientos.codigo,id,$id]",
            'nombre'    => 'required|max_length[150]',
            'nombre_comercial' => 'permit_empty|max_length[300]',
            'tipo'      => 'required|in_list[' . implode(',', array_keys(self::TIPOS)) . ']',
            'direccion' => 'required|max_length[300]',
            'telefono'  => 'permit_empty|max_length[60]',
            'email'     => 'permit_empty|valid_email|max_length[150]',
        ];
    }

    public function create()
    {
        $d = $this->datos();
        if (! $this->validateData($d, $this->reglasEstablecimiento())) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        if ((int) $d['codigo'] < 1) {
            return $this->errorValidacion(['codigo' => 'El código debe ser de 001 a 999.']);
        }
        $db    = $this->db();
        $ahora = date('Y-m-d H:i:s');
        $db->transStart();
        $db->table('establecimientos')->insert($this->campos($d) + ['activo' => 1, 'created_at' => $ahora, 'updated_at' => $ahora]);
        $id = (int) $db->insertID();
        EstructuraEmision::crearPunto($id, '001', 'Caja 1', 1); // todo establecimiento nace con su primer punto de emisión
        $db->transComplete();

        return $this->respondCreated(['id' => $id]);
    }

    public function update($id = null)
    {
        $db = $this->db();
        $e  = $db->table('establecimientos')->where('id', $id)->get()->getRowArray();
        if (! $e) {
            return $this->failNotFound('Establecimiento no encontrado.');
        }
        $d = $this->datos();
        if (! $this->validateData($d, $this->reglasEstablecimiento((int) $id))) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        if ($d['codigo'] !== $e['codigo'] && $db->table('ventas')->where('establecimiento', $e['codigo'])->countAllResults()) {
            return $this->errorValidacion(['codigo' => 'No se puede cambiar el código: ya tiene comprobantes emitidos.']);
        }
        $activo = (int) $e['activo']; // anular / reactivar tiene su propia acción (estadoEstablecimiento)
        $db->table('establecimientos')->where('id', $id)->update($this->campos($d) + ['activo' => $activo, 'updated_at' => date('Y-m-d H:i:s')]);

        return $this->respond(['id' => (int) $id]);
    }

    private function campos(array $d): array
    {
        return [
            'codigo' => $d['codigo'], 'nombre' => trim($d['nombre']), 'tipo' => $d['tipo'],
            'nombre_comercial' => trim((string) ($d['nombre_comercial'] ?? '')) ?: null, 'direccion' => trim($d['direccion']),
            'permite_venta_sin_stock' => (int) filter_var($d['permite_venta_sin_stock'] ?? 0, FILTER_VALIDATE_BOOLEAN),
            'telefono' => ($d['telefono'] ?? '') !== '' ? $d['telefono'] : null, 'email' => ($d['email'] ?? '') !== '' ? $d['email'] : null,
        ];
    }

    // ---------------------------------------------------------------------- logo
    /** Logo público: las etiquetas <img> no envían el token. */
    public function logo($id = null)
    {
        $e = $this->db()->table('establecimientos')->select('logo')->where('id', $id)->get()->getRowArray();
        $ruta = $e && $e['logo'] ? WRITEPATH . 'uploads/logos/' . basename($e['logo']) : null;
        if (! $ruta || ! is_file($ruta)) {
            return $this->failNotFound('Sin logo.');
        }

        return $this->response->setContentType(mime_content_type($ruta) ?: 'image/jpeg')
            ->setHeader('Cache-Control', 'public, max-age=86400')->setBody(file_get_contents($ruta));
    }

    public function subirLogo($id = null)
    {
        $db = $this->db();
        $e  = $db->table('establecimientos')->where('id', $id)->get()->getRowArray();
        if (! $e) {
            return $this->failNotFound('Establecimiento no encontrado.');
        }
        $f = $this->request->getFile('logo');
        if (! $f || ! $f->isValid() || $f->hasMoved()) {
            return $this->errorValidacion(['logo' => 'Seleccione una imagen.']);
        }
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$f->getMimeType()] ?? null;
        if (! $ext || $f->getSize() > 2 * 1024 * 1024) {
            return $this->errorValidacion(['logo' => 'El logo debe ser JPG, PNG o WebP de máximo 2 MB.']);
        }
        $nombre = "agencia{$e['codigo']}-" . time() . ".{$ext}";
        $f->move(WRITEPATH . 'uploads/logos', $nombre, true);
        if ($e['logo'] && basename($e['logo']) !== $nombre) {
            @unlink(WRITEPATH . 'uploads/logos/' . basename($e['logo']));
        }
        $db->table('establecimientos')->where('id', $id)->update(['logo' => $nombre, 'updated_at' => date('Y-m-d H:i:s')]);

        return $this->respond(['logo_url' => self::logoUrl((int) $id, $nombre)]);
    }

    // ------------------------------------------------------------ puntos de emisión
    public function crearPuntoEmision()
    {
        $d = $this->datos();
        if (! $this->validateData($d, [
            'establecimiento_id' => 'required|is_natural_no_zero|is_not_unique[establecimientos.id]',
            'codigo'             => 'required|exact_length[3]|numeric',
            'descripcion'        => 'required|max_length[150]',
            'secuencial_inicial' => 'permit_empty|is_natural_no_zero|less_than[1000000000]',
        ])) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        if ((int) $d['codigo'] < 1) {
            return $this->errorValidacion(['codigo' => 'El código debe ser de 001 a 999.']);
        }
        if ($this->db()->table('puntos_emision')->where(['establecimiento_id' => $d['establecimiento_id'], 'codigo' => $d['codigo']])->countAllResults()) {
            return $this->errorValidacion(['codigo' => 'Ese punto de emisión ya existe en el establecimiento.']);
        }
        $id = EstructuraEmision::crearPunto((int) $d['establecimiento_id'], $d['codigo'], trim($d['descripcion']), (int) ($d['secuencial_inicial'] ?? 1));

        return $this->respondCreated(['id' => $id]);
    }

    public function actualizarPuntoEmision($id = null)
    {
        $db = $this->db();
        $p  = $db->table('puntos_emision')->where('id', $id)->get()->getRowArray();
        if (! $p) {
            return $this->failNotFound('Punto de emisión no encontrado.');
        }
        $d = $this->datos();
        if (! $this->validateData($d, [
            'codigo'             => 'required|exact_length[3]|numeric',
            'descripcion'        => 'required|max_length[150]',
            'secuencial_inicial' => 'permit_empty|is_natural_no_zero|less_than[1000000000]',
        ])) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        $conVentas = $db->table('ventas')->where('punto_emision_id', $id)->countAllResults() > 0;

        if ($d['codigo'] !== $p['codigo']) {
            if ($conVentas) {
                return $this->errorValidacion(['codigo' => 'No se puede cambiar el código: ya tiene comprobantes emitidos.']);
            }
            if ($db->table('puntos_emision')->where(['establecimiento_id' => $p['establecimiento_id'], 'codigo' => $d['codigo']])->countAllResults()) {
                return $this->errorValidacion(['codigo' => 'Ese punto de emisión ya existe en el establecimiento.']);
            }
        }
        $activo = (int) $p['activo']; // anular / reactivar tiene su propia acción (estadoPunto)

        $db->transStart();
        $db->table('puntos_emision')->where('id', $id)->update([
            'codigo' => $d['codigo'], 'descripcion' => trim($d['descripcion']), 'activo' => $activo, 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        // El secuencial solo se fija antes de emitir; después lo controla el sistema (evita duplicados ante el SRI)
        if (! empty($d['secuencial_inicial']) && ! $conVentas) {
            $db->table('secuenciales')->where(['punto_emision_id' => $id, 'tipo_comprobante' => self::TIPO_FACTURA])->update(['ultimo' => (int) $d['secuencial_inicial'] - 1]);
        }
        $db->transComplete();

        return $this->respond(['id' => (int) $id]);
    }

    // ------------------------------------------------------------ anular / reactivar
    /** Anula (activo=false) o reactiva un establecimiento. Al anularlo se anulan también sus puntos de emisión. */
    public function estadoEstablecimiento($id = null)
    {
        $db = $this->db();
        $e  = $db->table('establecimientos')->where('id', $id)->get()->getRowArray();
        if (! $e) {
            return $this->failNotFound('Establecimiento no encontrado.');
        }
        $activo = (int) (bool) ($this->datos()['activo'] ?? false);
        if ($activo === (int) $e['activo']) {
            return $this->respond(['id' => (int) $id, 'activo' => $activo]);
        }
        if (! $activo) {
            if ($db->table('establecimientos')->where(['activo' => 1, 'id !=' => $id])->countAllResults() === 0) {
                return $this->respond(['mensaje' => 'No se puede anular: es el único establecimiento activo.'], 409);
            }
            if ($m = $this->cajaAbierta('pe.establecimiento_id', (int) $id)) {
                return $this->respond(['mensaje' => $m], 409);
            }
            $stock = (float) ($db->query('SELECT COALESCE(SUM(stock), 0) AS s FROM stock_establecimiento WHERE establecimiento_id = ? AND stock > 0', [$id])->getRow()->s ?? 0);
            if ($stock > 0) {
                return $this->respond(['mensaje' => 'No se puede anular: aún tiene existencias en inventario. Transfiéralas o ajústelas antes.'], 409);
            }
        }
        $db->transStart();
        $ahora = date('Y-m-d H:i:s');
        $db->table('establecimientos')->where('id', $id)->update(['activo' => $activo, 'updated_at' => $ahora]);
        if (! $activo) {
            $db->table('puntos_emision')->where('establecimiento_id', $id)->update(['activo' => 0, 'updated_at' => $ahora]);
        }
        $db->transComplete();

        return $this->respond(['id' => (int) $id, 'activo' => $activo]);
    }

    /** Anula o reactiva un punto de emisión (la numeración y los comprobantes emitidos se conservan). */
    public function estadoPunto($id = null)
    {
        $db = $this->db();
        $p  = $db->table('puntos_emision pe')->select('pe.*, e.activo AS est_activo')->join('establecimientos e', 'e.id = pe.establecimiento_id')->where('pe.id', $id)->get()->getRowArray();
        if (! $p) {
            return $this->failNotFound('Punto de emisión no encontrado.');
        }
        $activo = (int) (bool) ($this->datos()['activo'] ?? false);
        if ($activo === (int) $p['activo']) {
            return $this->respond(['id' => (int) $id, 'activo' => $activo]);
        }
        if ($activo && ! (int) $p['est_activo']) {
            return $this->respond(['mensaje' => 'El establecimiento está anulado: reactívelo primero.'], 409);
        }
        if (! $activo) {
            if ($db->table('puntos_emision')->where(['activo' => 1, 'id !=' => $id])->countAllResults() === 0) {
                return $this->respond(['mensaje' => 'No se puede anular: es el único punto de emisión activo.'], 409);
            }
            if ($m = $this->cajaAbierta('pe.id', (int) $id)) {
                return $this->respond(['mensaje' => $m], 409);
            }
        }
        $db->table('puntos_emision')->where('id', $id)->update(['activo' => $activo, 'updated_at' => date('Y-m-d H:i:s')]);

        return $this->respond(['id' => (int) $id, 'activo' => $activo]);
    }

    /** Mensaje de error si hay cajas abiertas que dependen del registro que se quiere desactivar. */
    private function cajaAbierta(string $columna, int $valor): ?string
    {
        $n = $this->db()->table('sesiones_caja sc')->join('puntos_emision pe', 'pe.id = sc.punto_emision_id')
            ->where('sc.estado', 'ABIERTA')->where($columna, $valor)->countAllResults();

        return $n ? "Hay {$n} caja(s) abierta(s); ciérrelas antes de anular." : null;
    }
}
