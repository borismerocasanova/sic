<?php

namespace App\Services;

use App\Libraries\Auth;
use CodeIgniter\Database\BaseConnection;

/**
 * Control de entrega de una venta emitida (factura o nota de venta): número de serie de cada unidad y, si la necesita, su instalación.
 * Estados: sin registro (pendiente) → EN_PROCESO (avance guardado) → ENTREGADA.
 * Administración y supervisión global ven todas las agencias; el supervisor local y el cajero, solo las de la suya.
 */
class EntregaService
{
    /** Con más unidades que esto (o cantidades con decimales) la línea no se controla serie por serie. */
    private const MAX_UNIDADES = 200;

    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    private static function error(string $m, int $code = 422): \DomainException
    {
        return new \DomainException($m, $code);
    }

    private static function texto($v, int $max): ?string
    {
        return mb_substr(trim((string) $v), 0, $max) ?: null;
    }

    /** Agencia a la que se limita el usuario, o null si ve todas. */
    public static function alcance(array $u): ?int
    {
        if (($a = Auth::alcance($u)) !== null) {
            return $a;
        }

        return Auth::tiene($u, 'admin') || Auth::tiene($u, 'supervisor') || Auth::tiene($u, 'gerencia') ? null : InventarioService::establecimientoDe($u);
    }

    private function venta(int $ventaId, array $usuario, bool $bloquear = false): array
    {
        $v = $this->db->query('SELECT v.id, v.numero, v.tipo_comprobante, v.fecha_emision, v.importe_total, v.estado, v.cliente_id, pe.establecimiento_id,
                c.razon_social AS cliente, c.identificacion AS cliente_identificacion, c.direccion AS cliente_direccion, c.telefono AS cliente_telefono
            FROM ventas v JOIN clientes c ON c.id = v.cliente_id LEFT JOIN puntos_emision pe ON pe.id = v.punto_emision_id WHERE v.id = ?' . ($bloquear ? ' FOR UPDATE' : ''), [$ventaId])->getRowArray();
        $a = self::alcance($usuario);
        if (! $v || ($a !== null && (int) $v['establecimiento_id'] !== $a)) {
            throw self::error('Venta no encontrada.', 404);
        }

        return $v;
    }

    /** Artículos vendidos agrupados por producto, con una casilla por unidad. */
    private function articulos(int $ventaId, ?int $entregaId): array
    {
        $lineas = $this->db->query('SELECT producto_id, MIN(codigo) AS codigo, MIN(descripcion) AS descripcion, SUM(cantidad) AS cantidad FROM venta_detalles WHERE venta_id = ? GROUP BY producto_id ORDER BY MIN(id)', [$ventaId])->getResultArray();
        $guardadas = [];
        if ($entregaId) {
            foreach ($this->db->table('entrega_unidades')->where('entrega_id', $entregaId)->get()->getResultArray() as $u) {
                $guardadas[$u['producto_id']][$u['orden']] = $u;
            }
        }

        return array_map(function ($l) use ($guardadas) {
            $cant     = (float) $l['cantidad'];
            $porLote  = floor($cant) !== $cant || $cant > self::MAX_UNIDADES;
            $unidades = [];
            for ($n = 1; $n <= ($porLote ? 1 : (int) $cant); $n++) {
                $g          = $guardadas[$l['producto_id']][$n] ?? null;
                $unidades[] = ['orden' => $n, 'serie' => $g['serie'] ?? '', 'sin_serie' => $porLote || (bool) ($g['sin_serie'] ?? false)];
            }

            return ['producto_id' => (int) $l['producto_id'], 'codigo' => $l['codigo'], 'descripcion' => $l['descripcion'], 'cantidad' => $cant, 'por_lote' => $porLote, 'unidades' => $unidades];
        }, $lineas);
    }

    private static function faltan(array $articulos): int
    {
        $n = 0;
        foreach ($articulos as $a) {
            foreach ($a['unidades'] as $u) {
                $n += (! $u['sin_serie'] && trim($u['serie']) === '') ? 1 : 0;
            }
        }

        return $n;
    }

    public function obtener(int $ventaId, array $usuario): array
    {
        $v = $this->venta($ventaId, $usuario);
        $e = $this->db->table('entregas e')->select('e.*, u.nombre AS entregada_por_nombre')->join('usuarios u', 'u.id = e.entregada_por', 'left')->where('e.venta_id', $ventaId)->get()->getRowArray();
        $articulos = $this->articulos($ventaId, $e ? (int) $e['id'] : null);

        return [
            'venta' => $v, 'entrega' => $e, 'articulos' => $articulos, 'faltan' => self::faltan($articulos),
            'notas_credito' => array_column($this->db->table('notas_credito')->select('numero')->where('venta_id', $ventaId)->get()->getResultArray(), 'numero'),
            'instalaciones' => $e ? $this->db->table('instalaciones i')->select('i.*, em.nombre AS instalador, em.telefono AS instalador_telefono, em.identificacion AS instalador_identificacion')->join('instaladores em', 'em.id = i.instalador_id')->where('i.entrega_id', $e['id'])->orderBy('i.id', 'DESC')->get()->getResultArray() : [],
            'empresa' => $this->db->table('empresa')->select('razon_social, ruc, direccion_matriz, telefono')->where('id', 1)->get()->getRowArray(),
        ];
    }

    /**
     * Guarda las series y datos de la entrega; con `confirmar` la deja ENTREGADA.
     *
     * @param array $in articulos: [{producto_id, unidades: [{orden, serie, sin_serie}]}], requiere_instalacion, recibe_identificacion?, recibe_nombre?, observaciones?, confirmar?
     */
    public function guardar(int $ventaId, array $in, array $usuario): array
    {
        $this->db->transException(true)->transStart();
        try {
            $v = $this->venta($ventaId, $usuario, true);
            if ($v['estado'] !== 'EMITIDA') {
                throw self::error('La venta está anulada: no se puede registrar su entrega.', 409);
            }
            $e = $this->db->table('entregas')->where('venta_id', $ventaId)->get()->getRowArray();
            $yaEntregada = $e && $e['estado'] === 'ENTREGADA';
            if ($yaEntregada && ! Auth::tiene($usuario, 'admin') && ! Auth::tiene($usuario, 'supervisor')) {
                throw self::error('La entrega ya fue confirmada: solo un administrador o supervisor puede corregirla.', 403);
            }
            $recibidas = [];
            foreach ((array) ($in['articulos'] ?? []) as $a) {
                foreach ((array) ($a['unidades'] ?? []) as $u) {
                    $recibidas[(int) ($a['producto_id'] ?? 0)][(int) ($u['orden'] ?? 0)] = $u;
                }
            }
            $articulos = $this->articulos($ventaId, $e ? (int) $e['id'] : null);
            $vistas    = [];
            foreach ($articulos as &$a) {
                foreach ($a['unidades'] as &$u) {
                    $r = $recibidas[$a['producto_id']][$u['orden']] ?? null;
                    if ($r !== null) {
                        $u['sin_serie'] = $a['por_lote'] || ! empty($r['sin_serie']);
                        $u['serie']     = $u['sin_serie'] ? '' : mb_strtoupper(mb_substr(trim((string) ($r['serie'] ?? '')), 0, 100));
                    }
                    if ($u['serie'] === '') {
                        continue;
                    }
                    $clave = $a['producto_id'] . '|' . mb_strtoupper($u['serie']);
                    if (isset($vistas[$clave])) {
                        throw self::error("La serie {$u['serie']} está repetida en {$a['descripcion']}.");
                    }
                    $vistas[$clave] = true;
                    if ($otra = $this->serieEntregada($a['producto_id'], $u['serie'], $ventaId)) {
                        throw self::error("La serie {$u['serie']} de {$a['descripcion']} ya consta en la venta {$otra}.", 409);
                    }
                }
                unset($u);
            }
            unset($a);

            $confirmar = $yaEntregada || ! empty($in['confirmar']);
            if ($confirmar && ($n = self::faltan($articulos))) {
                throw self::error($n === 1 ? 'Falta 1 número de serie: ingréselo o marque el artículo como sin serie.' : "Faltan {$n} números de serie: ingréselos o marque los artículos como sin serie.");
            }
            $requiere = ! empty($in['requiere_instalacion']);
            if (! $requiere && $e && $this->db->table('instalaciones')->where(['entrega_id' => $e['id'], 'estado' => 'PROGRAMADA'])->countAllResults()) {
                throw self::error('Hay una instalación programada: cancélela antes de indicar que la venta no requiere instalación.', 409);
            }
            $ahora = date('Y-m-d H:i:s');
            $fila  = [
                'estado' => $confirmar ? 'ENTREGADA' : 'EN_PROCESO', 'requiere_instalacion' => (int) $requiere,
                'recibe_identificacion' => self::texto($in['recibe_identificacion'] ?? '', 20), 'recibe_nombre' => self::texto($in['recibe_nombre'] ?? '', 200),
                'observaciones' => self::texto($in['observaciones'] ?? '', 500), 'updated_at' => $ahora,
            ] + ($confirmar && ! $yaEntregada ? ['entregada_at' => $ahora, 'entregada_por' => $usuario['id']] : []);
            if ($e) {
                $this->db->table('entregas')->where('id', $e['id'])->update($fila);
                $id = (int) $e['id'];
            } else {
                $this->db->table('entregas')->insert($fila + ['venta_id' => $ventaId, 'usuario_id' => $usuario['id'], 'created_at' => $ahora]);
                $id = (int) $this->db->insertID();
            }
            $this->db->table('entrega_unidades')->where('entrega_id', $id)->delete();
            foreach ($articulos as $a) {
                foreach ($a['unidades'] as $u) {
                    $this->db->table('entrega_unidades')->insert(['entrega_id' => $id, 'producto_id' => $a['producto_id'], 'orden' => $u['orden'], 'serie' => $u['serie'] ?: null, 'sin_serie' => (int) $u['sin_serie']]);
                }
            }
            $this->db->transComplete();
        } catch (\Throwable $ex) {
            $this->db->transRollback();
            throw $ex;
        }

        return $this->obtener($ventaId, $usuario);
    }

    /** Número de la otra venta vigente en la que ya está esa serie. Si se devolvió con nota de crédito, queda libre. */
    private function serieEntregada(int $productoId, string $serie, int $ventaId): ?string
    {
        return $this->db->query("SELECT v.numero FROM entrega_unidades u JOIN entregas e ON e.id = u.entrega_id JOIN ventas v ON v.id = e.venta_id
            WHERE u.serie = ? AND u.producto_id = ? AND e.venta_id <> ? AND v.estado = 'EMITIDA'
              AND NOT EXISTS (SELECT 1 FROM notas_credito n JOIN nota_credito_detalles d ON d.nota_credito_id = n.id WHERE n.venta_id = v.id AND d.producto_id = u.producto_id)
            LIMIT 1 FOR UPDATE", [$serie, $productoId, $ventaId])->getRow('numero');
    }

    /** Agenda una instalación o reprograma la existente (`instalacion_id`). */
    public function agendar(int $ventaId, array $in, array $usuario): array
    {
        $this->db->transException(true)->transStart();
        try {
            $v = $this->venta($ventaId, $usuario, true);
            if ($v['estado'] !== 'EMITIDA') {
                throw self::error('La venta está anulada.', 409);
            }
            $e = $this->db->table('entregas')->where('venta_id', $ventaId)->get()->getRowArray();
            if (! $e || ! $e['requiere_instalacion']) {
                throw self::error('Primero guarde la entrega indicando que requiere instalación.', 409);
            }
            $id     = (int) ($in['instalacion_id'] ?? 0) ?: null;
            $actual = $this->db->table('instalaciones')->where(['entrega_id' => $e['id'], 'estado' => 'PROGRAMADA'])->get()->getRowArray();
            if (($actual && (int) $actual['id'] !== $id) || ($id && ! $actual)) {
                throw self::error($actual ? 'La venta ya tiene una instalación programada: reprográmela o cancélela.' : 'La instalación ya no está programada.', 409);
            }
            $inicio = AgendaService::fechaHora((string) ($in['inicio'] ?? ''), 'Inicio');
            $fin    = AgendaService::fechaHora((string) ($in['fin'] ?? ''), 'Fin');
            if ($fin <= $inicio || substr($fin, 0, 10) !== substr($inicio, 0, 10)) {
                throw self::error('La instalación debe terminar después de empezar, el mismo día.');
            }
            if (substr($inicio, 0, 10) < date('Y-m-d')) {
                throw self::error('No se puede agendar en una fecha pasada.');
            }
            $instalador = (int) ($in['instalador_id'] ?? 0);
            (new AgendaService())->exigirLibre($instalador, $inicio, $fin, $id);
            $direccion = self::texto($in['direccion'] ?? '', 300);
            if (! $direccion) {
                throw self::error('Indique la dirección de la instalación.');
            }
            $ahora = date('Y-m-d H:i:s');
            $fila  = ['instalador_id' => $instalador, 'inicio' => $inicio, 'fin' => $fin, 'direccion' => $direccion, 'contacto' => self::texto($in['contacto'] ?? '', 200),
                'telefono' => self::texto($in['telefono'] ?? '', 30), 'notas' => self::texto($in['notas'] ?? '', 500), 'updated_at' => $ahora];
            if ($id) {
                $this->db->table('instalaciones')->where('id', $id)->update($fila);
            } else {
                $this->db->table('instalaciones')->insert($fila + ['entrega_id' => $e['id'], 'usuario_id' => $usuario['id'], 'created_at' => $ahora]);
            }
            $this->db->transComplete();
        } catch (\Throwable $ex) {
            $this->db->transRollback();
            throw $ex;
        }

        return $this->obtener($ventaId, $usuario);
    }

    /** Marca una instalación como realizada o la cancela (la cancelación pide el motivo). */
    public function cerrarInstalacion(int $id, string $estado, string $notas, array $usuario): array
    {
        $i = $this->db->query('SELECT i.*, e.venta_id FROM instalaciones i JOIN entregas e ON e.id = i.entrega_id WHERE i.id = ?', [$id])->getRowArray();
        if (! $i) {
            throw self::error('Instalación no encontrada.', 404);
        }
        $v = $this->venta((int) $i['venta_id'], $usuario);
        if (! in_array($estado, ['REALIZADA', 'CANCELADA'], true)) {
            throw self::error('Estado inválido.');
        }
        if ($i['estado'] !== 'PROGRAMADA') {
            throw self::error('La instalación ya fue cerrada.', 409);
        }
        if ($estado === 'REALIZADA' && ($v['estado'] !== 'EMITIDA' || substr($i['inicio'], 0, 10) > date('Y-m-d'))) {
            throw self::error($v['estado'] !== 'EMITIDA' ? 'La venta está anulada: cancele la instalación.' : 'Aún no llega la fecha de la instalación.', 409);
        }
        if ($estado === 'CANCELADA' && trim($notas) === '') {
            throw self::error('Indique el motivo de la cancelación.');
        }
        $ahora = date('Y-m-d H:i:s');
        $this->db->table('instalaciones')->where(['id' => $id, 'estado' => 'PROGRAMADA'])->update(['estado' => $estado, 'cierre_notas' => self::texto($notas, 500), 'cerrada_at' => $ahora, 'cerrada_por' => $usuario['id'], 'updated_at' => $ahora]);

        return $this->obtener((int) $i['venta_id'], $usuario);
    }

    /** ?vista=pendientes|entregadas|por_agendar|todas &desde= &hasta= &q= (venta, cliente, identificación o número de serie) */
    public function listar(array $f, int $limit, int $offset, array $usuario): array
    {
        $sinAgendar = "(e.requiere_instalacion = 1 AND NOT EXISTS (SELECT 1 FROM instalaciones i WHERE i.entrega_id = e.id AND i.estado IN ('PROGRAMADA','REALIZADA')))";
        $b = $this->db->table('ventas v')
            ->select("v.id AS venta_id, v.numero, v.tipo_comprobante, v.fecha_emision, v.importe_total, v.estado AS venta_estado, c.razon_social AS cliente, c.identificacion,
                e.estado AS entrega_estado, e.entregada_at, e.requiere_instalacion, {$sinAgendar} AS sin_agendar,
                (SELECT CONCAT(i.estado, '|', i.inicio, '|', em.nombre) FROM instalaciones i JOIN instaladores em ON em.id = i.instalador_id WHERE i.entrega_id = e.id AND i.estado <> 'CANCELADA' ORDER BY i.id DESC LIMIT 1) AS instalacion", false)
            ->join('clientes c', 'c.id = v.cliente_id')->join('puntos_emision pe', 'pe.id = v.punto_emision_id', 'left')->join('entregas e', 'e.venta_id = v.id', 'left')
            ->where('v.estado', 'EMITIDA');
        if (($a = self::alcance($usuario)) !== null) {
            $b->where('pe.establecimiento_id', $a);
        }
        match ($f['vista'] ?? 'pendientes') {
            'pendientes'  => $b->where("(e.id IS NULL OR e.estado = 'EN_PROCESO')", null, false),
            'entregadas'  => $b->where('e.estado', 'ENTREGADA'),
            'por_agendar' => $b->where($sinAgendar, null, false),
            default       => null,
        };
        $q = trim((string) ($f['q'] ?? ''));
        if ($q !== '') { // al buscar no se limita por fecha: sirve para ubicar una serie vendida hace tiempo (garantías)
            $serie = $this->db->escapeLikeString($q);
            $b->groupStart()->like('v.numero', $q)->orLike('c.razon_social', $q)->orLike('c.identificacion', $q)
                ->orWhere("EXISTS (SELECT 1 FROM entrega_unidades u WHERE u.entrega_id = e.id AND u.serie LIKE '%{$serie}%' ESCAPE '!')", null, false)->groupEnd();
        } else {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($f['desde'] ?? ''))) {
                $b->where('v.fecha_emision >=', $f['desde'] . ' 00:00:00');
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($f['hasta'] ?? ''))) {
                $b->where('v.fecha_emision <=', $f['hasta'] . ' 23:59:59');
            }
        }
        $total = $b->countAllResults(false);

        return ['items' => $b->orderBy('v.id', 'DESC')->limit($limit, $offset)->get()->getResultArray(), 'total' => $total];
    }
}
