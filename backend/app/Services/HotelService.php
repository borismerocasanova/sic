<?php

namespace App\Services;

use App\Libraries\Auth;
use App\Libraries\Precios;
use App\Libraries\Sri\CalculadoraVenta;
use CodeIgniter\Database\BaseConnection;

/**
 * Administración hotelera: habitaciones, reservas, estancias (check-in / check-out), cargos de la cuenta y facturación al salir.
 * El hospedaje y los cargos se facturan con el flujo normal de ventas (caja abierta, SRI, formas de pago).
 */
class HotelService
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

    /** Agencia a la que se limita el usuario: supervisor local, o la agencia de quien atiende (cajero). Null = todas. */
    public static function agencia(array $u): ?int
    {
        if (($a = Auth::alcance($u)) !== null) {
            return $a;
        }
        if (Auth::tiene($u, 'admin', 'supervisor')) {
            return null;
        }

        return InventarioService::establecimientoDe($u) ?: null;
    }

    private function verificarAgencia(?int $estabId, array $u): void
    {
        $a = self::agencia($u);
        if ($a !== null && (int) $estabId !== $a) {
            throw self::error('Esa habitación o reserva pertenece a otra agencia.', 404);
        }
    }

    /** Noches de la estancia (mínimo 1). */
    public static function noches(string $entrada, string $salida): int
    {
        return max(1, (int) round((strtotime($salida) - strtotime($entrada)) / 86400));
    }

    private static function fecha(mixed $v, string $campo): string
    {
        $v = trim((string) $v);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || ! strtotime($v)) {
            throw self::error("La fecha de {$campo} no es válida.");
        }

        return $v;
    }

    // ------------------------------------------------------------------ tipos y habitaciones
    public function tipos(bool $soloActivos = false): array
    {
        $b = $this->db->table('hotel_tipos t')->select('t.*, p.nombre AS producto, p.codigo AS producto_codigo, (SELECT COUNT(*) FROM hotel_habitaciones h WHERE h.tipo_id = t.id AND h.activo = 1) AS habitaciones')
            ->join('productos p', 'p.id = t.producto_id');
        if ($soloActivos) {
            $b->where('t.activo', 1);
        }

        return $b->orderBy('t.nombre')->get()->getResultArray();
    }

    public function guardarTipo(array $in, ?int $id): array
    {
        $nombre = trim((string) ($in['nombre'] ?? ''));
        if ($nombre === '' || mb_strlen($nombre) > 80) {
            throw self::error('Indique el nombre del tipo de habitación (hasta 80 caracteres).');
        }
        $prod = $this->db->table('productos')->select('id, tipo')->where(['id' => (int) ($in['producto_id'] ?? 0), 'activo' => 1])->get()->getRowArray();
        if (! $prod) {
            throw self::error('Seleccione el servicio de hospedaje que se factura (un producto de tipo servicio).');
        }
        $fila = [
            'nombre' => $nombre, 'descripcion' => mb_substr(trim((string) ($in['descripcion'] ?? '')), 0, 300) ?: null, 'capacidad' => max(1, min(20, (int) ($in['capacidad'] ?? 2))),
            'tarifa_noche' => max(0, round((float) ($in['tarifa_noche'] ?? 0), 2)), 'producto_id' => $prod['id'], 'activo' => (int) filter_var($in['activo'] ?? true, FILTER_VALIDATE_BOOLEAN), 'updated_at' => date('Y-m-d H:i:s'),
        ];
        if ($id) {
            $this->db->table('hotel_tipos')->where('id', $id)->update($fila);
        } else {
            $this->db->table('hotel_tipos')->insert($fila + ['created_at' => date('Y-m-d H:i:s')]);
            $id = (int) $this->db->insertID();
        }

        return $this->db->table('hotel_tipos')->where('id', $id)->get()->getRowArray();
    }

    /** Habitaciones con su estado actual (ocupada si hay una estancia en curso). */
    public function habitaciones(?int $agencia, ?int $estabFiltro = null, bool $soloActivas = true): array
    {
        $b = $this->db->table('hotel_habitaciones h')
            ->select("h.*, t.nombre AS tipo, t.capacidad, t.tarifa_noche, e.nombre AS agencia, r.id AS reserva_id, r.numero AS reserva_numero, c.razon_social AS huesped, r.fecha_salida AS reserva_salida,
                CASE WHEN r.id IS NOT NULL THEN 'OCUPADA' ELSE h.estado END AS estado_actual", false)
            ->join('hotel_tipos t', 't.id = h.tipo_id')->join('establecimientos e', 'e.id = h.establecimiento_id')
            ->join("hotel_reservas r", "r.habitacion_id = h.id AND r.estado = 'EN_CASA'", 'left')->join('clientes c', 'c.id = r.cliente_id', 'left');
        if ($soloActivas) {
            $b->where('h.activo', 1);
        }
        if ($a = $agencia ?? $estabFiltro) {
            $b->where('h.establecimiento_id', $a);
        }

        return $b->orderBy('e.codigo')->orderBy('h.numero')->get()->getResultArray();
    }

    public function guardarHabitacion(array $in, ?int $id, array $u): array
    {
        $estab = (int) ($in['establecimiento_id'] ?? 0);
        if (($a = Auth::alcance($u)) !== null) {
            $estab = $a;
        }
        if (! $this->db->table('establecimientos')->where(['id' => $estab, 'activo' => 1])->countAllResults()) {
            throw self::error('Seleccione la agencia de la habitación.');
        }
        if (! $this->db->table('hotel_tipos')->where(['id' => (int) ($in['tipo_id'] ?? 0)])->countAllResults()) {
            throw self::error('Seleccione el tipo de habitación.');
        }
        $numero = trim((string) ($in['numero'] ?? ''));
        if ($numero === '' || mb_strlen($numero) > 20) {
            throw self::error('Indique el número o nombre de la habitación (hasta 20 caracteres).');
        }
        $dup = $this->db->table('hotel_habitaciones')->where(['establecimiento_id' => $estab, 'numero' => $numero]);
        if ($id) {
            $dup->where('id !=', $id);
            $act = $this->db->table('hotel_habitaciones')->where('id', $id)->get()->getRowArray();
            if (! $act) {
                throw self::error('Habitación no encontrada.', 404);
            }
            $this->verificarAgencia((int) $act['establecimiento_id'], $u);
        }
        if ($dup->countAllResults()) {
            throw self::error("Ya existe la habitación {$numero} en esa agencia.");
        }
        $fila = [
            'establecimiento_id' => $estab, 'tipo_id' => (int) $in['tipo_id'], 'numero' => $numero, 'piso' => mb_substr(trim((string) ($in['piso'] ?? '')), 0, 20) ?: null,
            'notas' => mb_substr(trim((string) ($in['notas'] ?? '')), 0, 300) ?: null, 'activo' => (int) filter_var($in['activo'] ?? true, FILTER_VALIDATE_BOOLEAN), 'updated_at' => date('Y-m-d H:i:s'),
        ];
        if ($id) {
            $this->db->table('hotel_habitaciones')->where('id', $id)->update($fila);
        } else {
            $this->db->table('hotel_habitaciones')->insert($fila + ['created_at' => date('Y-m-d H:i:s')]);
            $id = (int) $this->db->insertID();
        }

        return $this->db->table('hotel_habitaciones')->where('id', $id)->get()->getRowArray();
    }

    public function estadoHabitacion(int $id, string $estado, array $u): array
    {
        $h = $this->db->table('hotel_habitaciones')->where('id', $id)->get()->getRowArray();
        if (! $h) {
            throw self::error('Habitación no encontrada.', 404);
        }
        $this->verificarAgencia((int) $h['establecimiento_id'], $u);
        if (! in_array($estado, ['DISPONIBLE', 'LIMPIEZA', 'MANTENIMIENTO'], true)) {
            throw self::error('Estado no válido.');
        }
        if ($this->db->table('hotel_reservas')->where(['habitacion_id' => $id, 'estado' => 'EN_CASA'])->countAllResults()) {
            throw self::error('La habitación está ocupada: registre primero la salida del huésped.', 409);
        }
        $this->db->table('hotel_habitaciones')->where('id', $id)->update(['estado' => $estado, 'updated_at' => date('Y-m-d H:i:s')]);

        return ['id' => $id, 'estado' => $estado];
    }

    // ------------------------------------------------------------------ tablero y disponibilidad
    /** Habitaciones y estancias que se cruzan con el rango [desde, desde + dias). */
    public function tablero(string $desde, int $dias, ?int $agencia, ?int $estabFiltro): array
    {
        $hasta = date('Y-m-d', strtotime("{$desde} +{$dias} days"));
        $habs  = $this->habitaciones($agencia, $estabFiltro);
        $ids   = array_column($habs, 'id') ?: [0];
        $res   = $this->db->table('hotel_reservas r')->select('r.id, r.numero, r.habitacion_id, r.fecha_entrada, r.fecha_salida, r.estado, c.razon_social AS huesped')
            ->join('clientes c', 'c.id = r.cliente_id')->whereIn('r.habitacion_id', $ids)->whereIn('r.estado', ['RESERVADA', 'EN_CASA'])
            ->where('r.fecha_entrada <', $hasta)->where('r.fecha_salida >', $desde)->orderBy('r.fecha_entrada')->get()->getResultArray();

        $hoy = date('Y-m-d');
        $res_hoy = $this->db->table('hotel_reservas')->select('estado, COUNT(*) n')->whereIn('habitacion_id', $ids)->groupStart()->where('estado', 'EN_CASA')->orGroupStart()->where('estado', 'RESERVADA')->where('fecha_entrada', $hoy)->groupEnd()->groupEnd()->groupBy('estado')->get()->getResultArray();
        $c = array_column($res_hoy, 'n', 'estado');
        $salidas = $this->db->table('hotel_reservas')->whereIn('habitacion_id', $ids)->where(['estado' => 'EN_CASA', 'fecha_salida <=' => $hoy])->countAllResults();

        return [
            'desde' => $desde, 'dias' => $dias, 'habitaciones' => $habs, 'reservas' => $res,
            'resumen' => ['habitaciones' => count($habs), 'ocupadas' => (int) ($c['EN_CASA'] ?? 0), 'llegadas_hoy' => (int) ($c['RESERVADA'] ?? 0), 'salidas_hoy' => $salidas],
        ];
    }

    /** Habitaciones libres (sin estancias que se crucen) en un rango. */
    public function disponibilidad(string $entrada, string $salida, ?int $agencia, ?int $estabFiltro, ?int $tipoId, ?int $excluirReserva = null): array
    {
        $libres = [];
        foreach ($this->habitaciones($agencia, $estabFiltro) as $h) {
            if ($tipoId && (int) $h['tipo_id'] !== $tipoId) {
                continue;
            }
            if ($h['estado'] === 'MANTENIMIENTO' && $entrada <= date('Y-m-d')) {
                continue;
            }
            $q = $this->db->table('hotel_reservas')->where('habitacion_id', $h['id'])->whereIn('estado', ['RESERVADA', 'EN_CASA'])->where('fecha_entrada <', $salida)->where('fecha_salida >', $entrada);
            if ($excluirReserva) {
                $q->where('id !=', $excluirReserva);
            }
            if (! $q->countAllResults()) {
                $libres[] = $h;
            }
        }

        return $libres;
    }

    // ------------------------------------------------------------------ reservas
    public function listar(array $f, ?int $agencia): array
    {
        $b = $this->db->table('hotel_reservas r')
            ->select('r.id, r.numero, r.estado, r.fecha_entrada, r.fecha_salida, r.tarifa_noche, r.anticipo, r.venta_id, h.numero AS habitacion, t.nombre AS tipo, e.nombre AS agencia, c.razon_social AS huesped, c.identificacion')
            ->join('hotel_habitaciones h', 'h.id = r.habitacion_id')->join('hotel_tipos t', 't.id = h.tipo_id')->join('establecimientos e', 'e.id = r.establecimiento_id')->join('clientes c', 'c.id = r.cliente_id');
        if ($agencia) {
            $b->where('r.establecimiento_id', $agencia);
        } elseif (! empty($f['establecimiento_id'])) {
            $b->where('r.establecimiento_id', (int) $f['establecimiento_id']);
        }
        if (! empty($f['estado']) && in_array($f['estado'], ['RESERVADA', 'EN_CASA', 'FINALIZADA', 'CANCELADA'], true)) {
            $b->where('r.estado', $f['estado']);
        }
        if (! empty($f['desde'])) {
            $b->where('r.fecha_salida >=', $f['desde']);
        }
        if (! empty($f['hasta'])) {
            $b->where('r.fecha_entrada <=', $f['hasta']);
        }
        if ($q = trim((string) ($f['q'] ?? ''))) {
            $b->groupStart()->like('r.numero', $q)->orLike('c.razon_social', $q)->orLike('c.identificacion', $q)->orLike('h.numero', $q)->groupEnd();
        }
        $total = $b->countAllResults(false);
        $items = $b->orderBy('r.fecha_entrada', 'DESC')->orderBy('r.id', 'DESC')->limit((int) ($f['limit'] ?? 50), (int) ($f['offset'] ?? 0))->get()->getResultArray();

        return ['items' => $items, 'total' => $total];
    }

    public function obtener(int $id, array $u): array
    {
        $r = $this->db->table('hotel_reservas r')
            ->select('r.*, h.numero AS habitacion, h.piso, h.tipo_id, t.nombre AS tipo, t.capacidad, e.nombre AS agencia, c.razon_social AS huesped, c.identificacion, c.tipo_identificacion, c.email AS huesped_email, c.telefono AS huesped_telefono, p.nombre AS servicio, v.numero AS factura, us.nombre AS usuario, fp.nombre AS anticipo_forma_nombre')
            ->join('hotel_habitaciones h', 'h.id = r.habitacion_id')->join('hotel_tipos t', 't.id = h.tipo_id')->join('establecimientos e', 'e.id = r.establecimiento_id')->join('clientes c', 'c.id = r.cliente_id')
            ->join('productos p', 'p.id = r.producto_id')->join('ventas v', 'v.id = r.venta_id', 'left')->join('usuarios us', 'us.id = r.usuario_id')->join('formas_pago fp', 'fp.codigo = r.anticipo_forma', 'left')
            ->where('r.id', $id)->get()->getRowArray();
        if (! $r) {
            throw self::error('Reserva no encontrada.', 404);
        }
        $this->verificarAgencia((int) $r['establecimiento_id'], $u);
        $r['cargos'] = $this->db->table('hotel_cargos g')->select('g.*, us.nombre AS usuario')->join('usuarios us', 'us.id = g.usuario_id')->where('g.reserva_id', $id)->orderBy('g.id')->get()->getResultArray();
        $r['cuenta'] = $this->cuenta($r);

        return $r;
    }

    /** Hospedaje + cargos con IVA incluido (el SRI recalcula el IVA exacto al facturar). */
    private function cuenta(array $r): array
    {
        $n      = self::noches($r['fecha_entrada'], $r['fecha_salida']);
        $lineas = [['concepto' => 'Hospedaje', 'descripcion' => "Hospedaje hab. {$r['habitacion']} · {$n} noche(s)", 'cantidad' => $n, 'precio' => (float) $r['tarifa_noche'], 'total' => CalculadoraVenta::r2($n * (float) $r['tarifa_noche'])]];
        foreach ($r['cargos'] ?? $this->db->table('hotel_cargos')->where('reserva_id', $r['id'])->get()->getResultArray() as $g) {
            if ($g['estado'] === 'ACTIVO') {
                $lineas[] = ['concepto' => 'Cargo', 'descripcion' => $g['descripcion'], 'cantidad' => (float) $g['cantidad'], 'precio' => (float) $g['precio_unitario'], 'total' => CalculadoraVenta::r2((float) $g['cantidad'] * (float) $g['precio_unitario'])];
            }
        }
        $total = CalculadoraVenta::r2(array_sum(array_column($lineas, 'total')));

        return ['noches' => $n, 'lineas' => $lineas, 'total' => $total, 'anticipo' => (float) $r['anticipo'], 'por_cobrar' => max(0.0, CalculadoraVenta::r2($total - (float) $r['anticipo']))];
    }

    public function guardarReserva(array $in, ?int $id, array $u): array
    {
        $act = null;
        if ($id) {
            $act = $this->db->table('hotel_reservas')->where('id', $id)->get()->getRowArray();
            if (! $act) {
                throw self::error('Reserva no encontrada.', 404);
            }
            $this->verificarAgencia((int) $act['establecimiento_id'], $u);
            if (! in_array($act['estado'], ['RESERVADA', 'EN_CASA'], true)) {
                throw self::error('Solo se pueden modificar reservas vigentes.', 409);
            }
            if ($act['venta_id']) {
                throw self::error('La reserva ya está facturada: no se puede modificar.', 409);
            }
        }
        $hid = (int) ($in['habitacion_id'] ?? $act['habitacion_id'] ?? 0);
        if ($act && $act['estado'] === 'EN_CASA') {
            $hid = (int) $act['habitacion_id']; // en casa: no se cambia de habitación aquí
        }
        $h = $this->db->table('hotel_habitaciones h')->select('h.*, t.producto_id, t.tarifa_noche AS tarifa_tipo, t.capacidad')->join('hotel_tipos t', 't.id = h.tipo_id')->where(['h.id' => $hid, 'h.activo' => 1])->get()->getRowArray();
        if (! $h) {
            throw self::error('Seleccione una habitación.');
        }
        $this->verificarAgencia((int) $h['establecimiento_id'], $u);

        $entrada = self::fecha($in['fecha_entrada'] ?? $act['fecha_entrada'] ?? '', 'entrada');
        $salida  = self::fecha($in['fecha_salida'] ?? $act['fecha_salida'] ?? '', 'salida');
        if ($salida <= $entrada) {
            throw self::error('La fecha de salida debe ser posterior a la de entrada.');
        }
        if ((! $act || $act['estado'] === 'RESERVADA') && $entrada < date('Y-m-d')) {
            throw self::error('La fecha de entrada no puede ser anterior a hoy.');
        }
        $cliente = $this->db->table('clientes')->where(['id' => (int) ($in['cliente_id'] ?? $act['cliente_id'] ?? 0), 'activo' => 1])->get()->getRowArray();
        if (! $cliente || $cliente['tipo_identificacion'] === '07') {
            throw self::error('Seleccione un huésped identificado (cédula, RUC o pasaporte).');
        }
        $q = $this->db->table('hotel_reservas')->where('habitacion_id', $hid)->whereIn('estado', ['RESERVADA', 'EN_CASA'])->where('fecha_entrada <', $salida)->where('fecha_salida >', $entrada);
        if ($id) {
            $q->where('id !=', $id);
        }
        if ($q->countAllResults()) {
            throw self::error("La habitación {$h['numero']} ya está reservada u ocupada en esas fechas.", 409);
        }
        $tarifa = round((float) ($in['tarifa_noche'] ?? $act['tarifa_noche'] ?? $h['tarifa_tipo']), 2);
        if ($tarifa <= 0) {
            throw self::error('La tarifa por noche debe ser mayor a cero.');
        }
        $anticipo = max(0, round((float) ($in['anticipo'] ?? $act['anticipo'] ?? 0), 2));
        $forma = null;
        if ($anticipo > 0) {
            $forma = (string) ($in['anticipo_forma'] ?? $act['anticipo_forma'] ?? '');
            if (! $this->db->table('formas_pago')->where(['codigo' => $forma, 'activo' => 1])->countAllResults()) {
                throw self::error('Seleccione la forma de pago del anticipo.');
            }
        }
        $fila = [
            'establecimiento_id' => $h['establecimiento_id'], 'habitacion_id' => $hid, 'cliente_id' => $cliente['id'], 'producto_id' => $act['producto_id'] ?? $h['producto_id'],
            'fecha_entrada' => $entrada, 'fecha_salida' => $salida, 'adultos' => max(1, min(50, (int) ($in['adultos'] ?? $act['adultos'] ?? 1))), 'ninos' => max(0, min(50, (int) ($in['ninos'] ?? $act['ninos'] ?? 0))),
            'tarifa_noche' => $tarifa, 'anticipo' => $anticipo, 'anticipo_forma' => $forma, 'anticipo_referencia' => mb_substr(trim((string) ($in['anticipo_referencia'] ?? $act['anticipo_referencia'] ?? '')), 0, 100) ?: null,
            'observaciones' => mb_substr(trim((string) ($in['observaciones'] ?? $act['observaciones'] ?? '')), 0, 500) ?: null, 'updated_at' => date('Y-m-d H:i:s'),
        ];
        $this->db->transException(true)->transStart();
        if ($id) {
            $this->db->table('hotel_reservas')->where('id', $id)->update($fila);
        } else {
            $this->db->table('hotel_reservas')->insert($fila + ['estado' => 'RESERVADA', 'usuario_id' => $u['id'], 'created_at' => date('Y-m-d H:i:s')]);
            $id = (int) $this->db->insertID();
            $this->db->table('hotel_reservas')->where('id', $id)->update(['numero' => 'HT-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT)]);
        }
        $this->db->transComplete();

        return $this->obtener($id, $u);
    }

    private function reserva(int $id, array $u, bool $bloquear = false): array
    {
        $r = $this->db->query('SELECT * FROM hotel_reservas WHERE id = ?' . ($bloquear ? ' FOR UPDATE' : ''), [$id])->getRowArray();
        if (! $r) {
            throw self::error('Reserva no encontrada.', 404);
        }
        $this->verificarAgencia((int) $r['establecimiento_id'], $u);

        return $r;
    }

    public function checkin(int $id, array $u): array
    {
        $r = $this->reserva($id, $u);
        if ($r['estado'] !== 'RESERVADA') {
            throw self::error('Solo una reserva vigente puede registrar su ingreso.', 409);
        }
        if ($r['fecha_entrada'] > date('Y-m-d')) {
            throw self::error('La fecha de entrada es posterior a hoy: modifique la reserva para registrar el ingreso hoy.', 409);
        }
        $h = $this->db->table('hotel_habitaciones')->where('id', $r['habitacion_id'])->get()->getRowArray();
        if ($h['estado'] !== 'DISPONIBLE') {
            throw self::error("La habitación {$h['numero']} está en " . strtolower($h['estado']) . ': márquela como disponible para recibir al huésped.', 409);
        }
        if ($this->db->table('hotel_reservas')->where(['habitacion_id' => $r['habitacion_id'], 'estado' => 'EN_CASA'])->countAllResults()) {
            throw self::error('La habitación todavía está ocupada: registre primero la salida del huésped anterior.', 409);
        }
        $this->db->table('hotel_reservas')->where('id', $id)->update(['estado' => 'EN_CASA', 'checkin_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);

        return $this->obtener($id, $u);
    }

    public function cancelar(int $id, string $motivo, array $u): array
    {
        $r = $this->reserva($id, $u);
        if ($r['estado'] !== 'RESERVADA') {
            throw self::error('Solo se cancelan reservas que aún no ingresaron.', 409);
        }
        if ($r['venta_id']) {
            throw self::error('La reserva ya está facturada: anule la factura (nota de crédito) antes de cancelarla.', 409);
        }
        $this->db->table('hotel_reservas')->where('id', $id)->update(['estado' => 'CANCELADA', 'motivo_cancelacion' => mb_substr(trim($motivo), 0, 300) ?: null, 'updated_at' => date('Y-m-d H:i:s')]);

        return $this->obtener($id, $u);
    }

    // ------------------------------------------------------------------ cargos
    public function agregarCargo(int $id, array $in, array $u): array
    {
        $r = $this->reserva($id, $u);
        if ($r['estado'] !== 'EN_CASA') {
            throw self::error('Solo se cargan consumos a huéspedes que están en casa.', 409);
        }
        if ($r['venta_id']) {
            throw self::error('La reserva ya está facturada: no admite más cargos.', 409);
        }
        $p = $this->db->table('productos p')->select('p.id, p.nombre, p.precio, i.tarifa')->join('impuestos i', 'i.id = p.impuesto_id')->where(['p.id' => (int) ($in['producto_id'] ?? 0), 'p.activo' => 1])->get()->getRowArray();
        if (! $p) {
            throw self::error('Seleccione el producto o servicio.');
        }
        $cant = round((float) ($in['cantidad'] ?? 1), 4);
        if ($cant <= 0) {
            throw self::error('La cantidad debe ser mayor a cero.');
        }
        $precio = isset($in['precio_unitario']) && $in['precio_unitario'] !== '' ? round((float) $in['precio_unitario'], 4) : Precios::conIva((float) $p['precio'], (float) $p['tarifa']);
        if ($precio <= 0) {
            throw self::error('El precio debe ser mayor a cero.');
        }
        $this->db->table('hotel_cargos')->insert([
            'reserva_id' => $id, 'producto_id' => $p['id'], 'descripcion' => mb_substr(trim((string) ($in['descripcion'] ?? '')) ?: $p['nombre'], 0, 200), 'cantidad' => $cant,
            'precio_unitario' => $precio, 'fecha' => date('Y-m-d'), 'usuario_id' => $u['id'], 'estado' => 'ACTIVO', 'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $this->obtener($id, $u);
    }

    public function anularCargo(int $cargoId, array $u): array
    {
        $g = $this->db->table('hotel_cargos')->where('id', $cargoId)->get()->getRowArray();
        if (! $g) {
            throw self::error('Cargo no encontrado.', 404);
        }
        $r = $this->reserva((int) $g['reserva_id'], $u);
        if ($r['estado'] !== 'EN_CASA') {
            throw self::error('La cuenta ya fue cerrada.', 409);
        }
        if ($r['venta_id']) {
            throw self::error('La reserva ya está facturada: no se pueden anular cargos.', 409);
        }
        $this->db->table('hotel_cargos')->where('id', $cargoId)->update(['estado' => 'ANULADO']);

        return $this->obtener((int) $r['id'], $u);
    }

    // ------------------------------------------------------------------ salida y facturación
    /**
     * Cierra la estancia: factura el hospedaje y los cargos (caja abierta del usuario) y deja la habitación en limpieza.
     * `$in`: pagos (lo que se cobra ahora; incluya el anticipo si corresponde), fecha_salida?, observaciones?
     */
    public function checkout(int $id, array $in, array $u): array
    {
        $this->db->transException(true)->transStart();
        try {
            $r = $this->reserva($id, $u, true);
            if ($r['estado'] !== 'EN_CASA') {
                throw self::error('Solo se factura la salida de un huésped que está en casa.', 409);
            }
            if (! empty($in['fecha_salida'])) {
                $fs = self::fecha($in['fecha_salida'], 'salida');
                if ($fs <= $r['fecha_entrada']) {
                    throw self::error('La fecha de salida debe ser posterior a la de entrada.');
                }
                $r['fecha_salida'] = $fs;
            }
            $venta = $r['venta_id'] || ($in['facturar'] ?? true) === false || ($in['facturar'] ?? true) === 'false' || ($in['facturar'] ?? true) === 0 ? null : $this->emitirFactura($r, $in, $u);

            $ahora = date('Y-m-d H:i:s');
            $this->db->table('hotel_reservas')->where('id', $id)->update(['estado' => 'FINALIZADA', 'fecha_salida' => $r['fecha_salida'], 'checkout_at' => $ahora, 'venta_id' => $venta['id'] ?? null, 'updated_at' => $ahora]);
            $this->db->table('hotel_habitaciones')->where('id', $r['habitacion_id'])->update(['estado' => 'LIMPIEZA', 'updated_at' => $ahora]);
            $this->db->transComplete();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return ($venta ?? ['id' => null, 'numero' => null]) + ['reserva_id' => $id, 'facturada' => $venta !== null];
    }

    /** Factura una reserva en cualquier momento (sin ingreso ni salida) sin cambiar su estado. Después de facturada ya no admite cambios ni cargos. */
    public function facturar(int $id, array $in, array $u): array
    {
        $this->db->transException(true)->transStart();
        try {
            $r = $this->reserva($id, $u, true);
            if (! in_array($r['estado'], ['RESERVADA', 'EN_CASA', 'FINALIZADA'], true)) {
                throw self::error('No se puede facturar una reserva cancelada.', 409);
            }
            if ($r['venta_id']) {
                throw self::error('Esta reserva ya fue facturada.', 409);
            }
            $venta = $this->emitirFactura($r, $in, $u);
            $this->db->table('hotel_reservas')->where('id', $id)->update(['venta_id' => $venta['id'], 'updated_at' => date('Y-m-d H:i:s')]);
            $this->db->transComplete();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return $venta + ['reserva_id' => $id, 'facturada' => true];
    }

    /** Emite la factura del hospedaje y los cargos activos (precios del servidor). */
    private function emitirFactura(array $r, array $in, array $u): array
    {
        $id = (int) $r['id'];
            $noches = self::noches($r['fecha_entrada'], $r['fecha_salida']);
            $imp = fn (int $pid) => (float) ($this->db->table('productos p')->select('i.tarifa')->join('impuestos i', 'i.id = p.impuesto_id')->where('p.id', $pid)->get()->getRowArray()['tarifa'] ?? 0);
            $sinIva = static fn (float $pvp, float $t) => round($pvp / (1 + $t / 100), 6);

            $items = [['producto_id' => (int) $r['producto_id'], 'cantidad' => $noches, 'pvp' => (float) $r['tarifa_noche'], 'precio_override' => $sinIva((float) $r['tarifa_noche'], $imp((int) $r['producto_id']))]];
            foreach ($this->db->table('hotel_cargos')->where(['reserva_id' => $id, 'estado' => 'ACTIVO'])->orderBy('id')->get()->getResultArray() as $g) {
                $items[] = ['producto_id' => (int) $g['producto_id'], 'cantidad' => (float) $g['cantidad'], 'pvp' => (float) $g['precio_unitario'], 'precio_override' => $sinIva((float) $g['precio_unitario'], $imp((int) $g['producto_id']))];
            }
            $h = $this->db->table('hotel_habitaciones')->where('id', $r['habitacion_id'])->get()->getRowArray();
            $obs = trim("Hospedaje hab. {$h['numero']} del {$r['fecha_entrada']} al {$r['fecha_salida']}. " . (string) ($in['observaciones'] ?? ''));
            $venta = (new VentaService())->emitir([
                'cliente_id' => (int) $r['cliente_id'], 'items' => $items, 'pagos' => $in['pagos'] ?? [], 'observaciones' => mb_substr($obs, 0, 300),
                'vendedor_empleado_id' => $in['vendedor_empleado_id'] ?? null, 'vendedor_nombre' => $in['vendedor_nombre'] ?? null, 'autorizacion_credito' => $in['autorizacion_credito'] ?? null,
            ], $u, null, true);

        return $venta;
    }
}
