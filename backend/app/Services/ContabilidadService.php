<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/** Contabilidad básica: plan de cuentas, asientos, períodos, estados financieros y conciliación bancaria. */
class ContabilidadService
{
    private BaseConnection $db;

    /** Tipos con saldo natural deudor. */
    private const DEUDORAS = ['ACTIVO', 'COSTO', 'GASTO'];

    public function __construct()
    {
        $this->db = db_connect();
    }

    private static function error(string $m, int $c = 422): \DomainException
    {
        return new \DomainException($m, $c);
    }

    private static function r2(float $v): float
    {
        return round($v + 1e-9 * ($v <=> 0), 2);
    }

    private static function fecha(mixed $v, string $campo = 'fecha'): string
    {
        $v = trim((string) $v);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || ! strtotime($v)) {
            throw self::error("La {$campo} no es válida (AAAA-MM-DD).");
        }

        return $v;
    }

    // ------------------------------------------------------------------ plan de cuentas
    public function cuentas(bool $soloActivas = false): array
    {
        $b = $this->db->table('cont_cuentas');
        if ($soloActivas) {
            $b->where('activo', 1);
        }

        return $b->orderBy('codigo')->get()->getResultArray();
    }

    public function guardarCuenta(array $in, ?int $id): array
    {
        $codigo = trim((string) ($in['codigo'] ?? ''));
        if (! preg_match('/^\d+(\.\d+)*$/', $codigo) || strlen($codigo) > 30) {
            throw self::error('El código debe ser numérico con puntos (p. ej. 1.1.01.03).');
        }
        $nombre = trim((string) ($in['nombre'] ?? ''));
        if ($nombre === '' || mb_strlen($nombre) > 150) {
            throw self::error('Indique el nombre de la cuenta (hasta 150 caracteres).');
        }
        $dup = $this->db->table('cont_cuentas')->where('codigo', $codigo);
        if ($id) {
            $dup->where('id !=', $id);
        }
        if ($dup->countAllResults()) {
            throw self::error("Ya existe la cuenta {$codigo}.");
        }
        $partes = explode('.', $codigo);
        array_pop($partes);
        $padre = null;
        if ($partes) {
            $padre = $this->db->table('cont_cuentas')->where('codigo', implode('.', $partes))->get()->getRowArray();
            if (! $padre) {
                throw self::error('Cree primero la cuenta superior ' . implode('.', $partes) . '.');
            }
            if ((int) $padre['acepta_movimiento'] === 1 && $this->tieneMovimientos((int) $padre['id'])) {
                throw self::error("La cuenta superior {$padre['codigo']} ya tiene movimientos y no puede agrupar cuentas.");
            }
        }
        $tipo = $padre['tipo'] ?? (string) ($in['tipo'] ?? '');
        if (! in_array($tipo, ['ACTIVO', 'PASIVO', 'PATRIMONIO', 'INGRESO', 'COSTO', 'GASTO'], true)) {
            throw self::error('Seleccione el tipo de cuenta.');
        }
        $acepta = (int) filter_var($in['acepta_movimiento'] ?? true, FILTER_VALIDATE_BOOLEAN);
        if ($id) {
            $act = $this->db->table('cont_cuentas')->where('id', $id)->get()->getRowArray();
            if (! $act) {
                throw self::error('Cuenta no encontrada.', 404);
            }
            if ($acepta === 0 && $this->tieneMovimientos($id)) {
                throw self::error('La cuenta tiene movimientos: no puede convertirse en cuenta de grupo.');
            }
            if ($act['codigo'] !== $codigo && ($this->tieneMovimientos($id) || $this->db->table('cont_cuentas')->where('padre_id', $id)->countAllResults())) {
                throw self::error('No se cambia el código de una cuenta con movimientos o subcuentas.');
            }
        }
        $fila = [
            'codigo' => $codigo, 'nombre' => $nombre, 'tipo' => $tipo, 'padre_id' => $padre['id'] ?? null, 'nivel' => count(explode('.', $codigo)), 'acepta_movimiento' => $acepta,
            'es_banco' => (int) filter_var($in['es_banco'] ?? false, FILTER_VALIDATE_BOOLEAN), 'activo' => (int) filter_var($in['activo'] ?? true, FILTER_VALIDATE_BOOLEAN), 'updated_at' => date('Y-m-d H:i:s'),
        ];
        if ($id) {
            $this->db->table('cont_cuentas')->where('id', $id)->update($fila);
        } else {
            $this->db->table('cont_cuentas')->insert($fila + ['created_at' => date('Y-m-d H:i:s')]);
            $id = (int) $this->db->insertID();
        }

        return $this->db->table('cont_cuentas')->where('id', $id)->get()->getRowArray();
    }

    private function tieneMovimientos(int $cuentaId): bool
    {
        return $this->db->table('cont_asiento_lineas')->where('cuenta_id', $cuentaId)->countAllResults() > 0;
    }

    // ------------------------------------------------------------------ parámetros
    public function parametros(): array
    {
        $p = array_column($this->db->table('cont_parametros')->get()->getResultArray(), 'cuenta_id', 'clave');

        return [
            'cuentas' => array_map(static fn ($v) => $v ? (int) $v : null, $p),
            'bancarias' => $this->db->query('SELECT cb.id, cb.alias, cb.numero, ef.nombre AS entidad, cb.cuenta_contable_id FROM cuentas_bancarias cb JOIN entidades_financieras ef ON ef.id = cb.entidad_id WHERE cb.activo = 1 ORDER BY ef.nombre, cb.numero')->getResultArray(),
            'categorias_gasto' => $this->db->table('categorias_gasto')->select('id, nombre, cuenta_contable_id')->where('activo', 1)->orderBy('nombre')->get()->getResultArray(),
        ];
    }

    public function guardarParametros(array $in): array
    {
        $validas = array_column($this->db->table('cont_cuentas')->select('id')->where(['activo' => 1, 'acepta_movimiento' => 1])->get()->getResultArray(), 'id');
        $ok = static fn ($v) => $v === null || $v === '' ? null : (in_array((int) $v, $validas, true) ? (int) $v : throw new \DomainException('Una de las cuentas elegidas no existe o no acepta movimientos.'));
        $this->db->transException(true)->transStart();
        foreach ((array) ($in['cuentas'] ?? []) as $clave => $cuenta) {
            if ($this->db->table('cont_parametros')->where('clave', $clave)->countAllResults()) {
                $this->db->table('cont_parametros')->where('clave', $clave)->update(['cuenta_id' => $ok($cuenta)]);
            }
        }
        foreach ((array) ($in['bancarias'] ?? []) as $b) {
            $this->db->table('cuentas_bancarias')->where('id', (int) ($b['id'] ?? 0))->update(['cuenta_contable_id' => $ok($b['cuenta_contable_id'] ?? null)]);
        }
        foreach ((array) ($in['categorias_gasto'] ?? []) as $c) {
            $this->db->table('categorias_gasto')->where('id', (int) ($c['id'] ?? 0))->update(['cuenta_contable_id' => $ok($c['cuenta_contable_id'] ?? null)]);
        }
        $this->db->transComplete();

        return $this->parametros();
    }

    // ------------------------------------------------------------------ períodos
    public function periodo(string $fecha): array
    {
        $anio = (int) substr($fecha, 0, 4);
        $mes  = (int) substr($fecha, 5, 2);
        $p = $this->db->table('cont_periodos')->where(['anio' => $anio, 'mes' => $mes])->get()->getRowArray();
        if (! $p) {
            $this->db->table('cont_periodos')->insert(['anio' => $anio, 'mes' => $mes, 'estado' => 'ABIERTO']);
            $p = $this->db->table('cont_periodos')->where('id', $this->db->insertID())->get()->getRowArray();
        }

        return $p;
    }

    public function periodos(int $anio): array
    {
        for ($m = 1; $m <= 12; $m++) {
            $this->periodo(sprintf('%04d-%02d-01', $anio, $m));
        }

        return $this->db->query('SELECT p.*, (SELECT COUNT(*) FROM cont_asientos a WHERE a.periodo_id = p.id) AS asientos FROM cont_periodos p WHERE p.anio = ? ORDER BY p.mes', [$anio])->getResultArray();
    }

    public function cerrarPeriodo(int $id, array $u): array
    {
        $p = $this->db->table('cont_periodos')->where('id', $id)->get()->getRowArray();
        if (! $p) {
            throw self::error('Período no encontrado.', 404);
        }
        (new ContabilizacionService())->sincronizar();
        $pend = (new ContabilizacionService())->pendientes();
        $ini = sprintf('%04d-%02d-01', $p['anio'], $p['mes']);
        $fin = date('Y-m-t', strtotime($ini));
        foreach ($pend as $d) {
            if ($d['fecha'] >= $ini && $d['fecha'] <= $fin) {
                throw self::error('Hay documentos de ese mes que no se pudieron contabilizar (revise el panel de contabilidad) antes de cerrarlo.', 409);
            }
        }
        $this->db->table('cont_periodos')->where('id', $id)->update(['estado' => 'CERRADO', 'cerrado_at' => date('Y-m-d H:i:s'), 'cerrado_por' => $u['id']]);

        return $this->db->table('cont_periodos')->where('id', $id)->get()->getRowArray();
    }

    public function reabrirPeriodo(int $id): array
    {
        $p = $this->db->table('cont_periodos')->where('id', $id)->get()->getRowArray();
        if (! $p) {
            throw self::error('Período no encontrado.', 404);
        }
        $cierre = $this->db->query("SELECT COUNT(*) n FROM cont_asientos a JOIN cont_periodos pp ON pp.id = a.periodo_id WHERE a.tipo = 'CIERRE' AND a.estado = 'REGISTRADO' AND pp.anio = ?", [$p['anio']])->getRow('n');
        if ((int) $cierre > 0) {
            throw self::error('El ejercicio ' . $p['anio'] . ' tiene su asiento de cierre: anúlelo para reabrir períodos.', 409);
        }
        $this->db->table('cont_periodos')->where('id', $id)->update(['estado' => 'ABIERTO', 'cerrado_at' => null, 'cerrado_por' => null]);

        return $this->db->table('cont_periodos')->where('id', $id)->get()->getRowArray();
    }

    /** @throws \DomainException si el período de la fecha está cerrado */
    public function exigirAbierto(string $fecha): array
    {
        $p = $this->periodo($fecha);
        if ($p['estado'] === 'CERRADO') {
            throw self::error(sprintf('El período %02d/%04d está cerrado: no se pueden registrar asientos en esa fecha.', $p['mes'], $p['anio']), 409);
        }

        return $p;
    }

    // ------------------------------------------------------------------ asientos
    /**
     * Inserta un asiento balanceado. `$cab`: fecha, concepto, tipo?, origen_tipo?, origen_id?, origen_hash?, reversa_de?, establecimiento_id?, usuario_id?
     * `$lineas`: [{cuenta_id, debe, haber, detalle?, centro_id?}] (se descartan las líneas en cero).
     */
    public function crearAsiento(array $cab, array $lineas): int
    {
        $fecha = self::fecha($cab['fecha'] ?? '');
        $per   = $this->exigirAbierto($fecha);
        $limpias = [];
        $d = $h = 0.0;
        foreach ($lineas as $l) {
            $debe = self::r2((float) ($l['debe'] ?? 0));
            $haber = self::r2((float) ($l['haber'] ?? 0));
            if ($debe < 0 || $haber < 0 || ($debe > 0 && $haber > 0)) {
                throw self::error('Cada línea lleva un valor en el debe o en el haber, nunca negativo ni en ambos.');
            }
            if ($debe == 0.0 && $haber == 0.0) {
                continue;
            }
            $limpias[] = ['cuenta_id' => (int) $l['cuenta_id'], 'debe' => $debe, 'haber' => $haber, 'detalle' => mb_substr((string) ($l['detalle'] ?? ''), 0, 200) ?: null, 'centro_id' => ! empty($l['centro_id']) ? (int) $l['centro_id'] : null];
            $d += $debe;
            $h += $haber;
        }
        if (count($limpias) < 2) {
            throw self::error('El asiento necesita al menos dos líneas con valor.');
        }
        if (abs($d - $h) > 0.004) {
            throw self::error(sprintf('El asiento no cuadra: debe %.2f, haber %.2f.', $d, $h));
        }
        $ids = array_unique(array_column($limpias, 'cuenta_id'));
        $ok  = $this->db->table('cont_cuentas')->select('id')->whereIn('id', $ids)->where(['activo' => 1, 'acepta_movimiento' => 1])->countAllResults();
        if ($ok !== count($ids)) {
            throw self::error('Hay cuentas inexistentes, inactivas o que no aceptan movimientos.');
        }
        $this->db->table('cont_asientos')->insert([
            'fecha' => $fecha, 'periodo_id' => $per['id'], 'tipo' => $cab['tipo'] ?? 'MANUAL', 'concepto' => mb_substr((string) $cab['concepto'], 0, 300),
            'origen_tipo' => $cab['origen_tipo'] ?? null, 'origen_id' => $cab['origen_id'] ?? null, 'origen_hash' => $cab['origen_hash'] ?? null,
            'origen_vigente' => isset($cab['origen_tipo']) && ($cab['vigente'] ?? true) ? 1 : null, 'reversa_de' => $cab['reversa_de'] ?? null,
            'establecimiento_id' => $cab['establecimiento_id'] ?? null, 'usuario_id' => $cab['usuario_id'] ?? null, 'created_at' => date('Y-m-d H:i:s'),
        ]);
        $id = (int) $this->db->insertID();
        $this->db->table('cont_asientos')->where('id', $id)->update(['numero' => 'AS-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT)]);
        foreach ($limpias as $l) {
            $this->db->table('cont_asiento_lineas')->insert(['asiento_id' => $id] + $l);
        }

        return $id;
    }

    public function asientoManual(array $in, array $u): array
    {
        $concepto = trim((string) ($in['concepto'] ?? ''));
        if ($concepto === '') {
            throw self::error('Indique el concepto del asiento.');
        }
        $this->db->transException(true)->transStart();
        $id = $this->crearAsiento(['fecha' => $in['fecha'] ?? date('Y-m-d'), 'concepto' => $concepto, 'tipo' => 'MANUAL', 'usuario_id' => $u['id']], (array) ($in['lineas'] ?? []));
        $this->db->transComplete();

        return $this->asiento($id);
    }

    public function asiento(int $id): array
    {
        $a = $this->db->table('cont_asientos a')->select('a.*, p.anio, p.mes, p.estado AS periodo_estado, u.nombre AS usuario')->join('cont_periodos p', 'p.id = a.periodo_id')->join('usuarios u', 'u.id = a.usuario_id', 'left')->where('a.id', $id)->get()->getRowArray();
        if (! $a) {
            throw self::error('Asiento no encontrado.', 404);
        }
        $a['lineas'] = $this->db->table('cont_asiento_lineas l')->select('l.*, c.codigo, c.nombre AS cuenta, ce.nombre AS centro')->join('cont_cuentas c', 'c.id = l.cuenta_id')->join('cont_centros ce', 'ce.id = l.centro_id', 'left')->where('l.asiento_id', $id)->orderBy('l.id')->get()->getResultArray();

        return $a;
    }

    public function listarAsientos(array $f): array
    {
        $b = $this->db->table('cont_asientos a')->select('a.id, a.numero, a.fecha, a.tipo, a.concepto, a.estado, a.origen_tipo, (SELECT COALESCE(SUM(debe),0) FROM cont_asiento_lineas l WHERE l.asiento_id = a.id) AS total');
        if (! empty($f['desde'])) {
            $b->where('a.fecha >=', $f['desde']);
        }
        if (! empty($f['hasta'])) {
            $b->where('a.fecha <=', $f['hasta']);
        }
        if (! empty($f['tipo']) && in_array($f['tipo'], ['MANUAL', 'AUTOMATICO', 'REVERSO', 'CIERRE'], true)) {
            $b->where('a.tipo', $f['tipo']);
        }
        if ($q = trim((string) ($f['q'] ?? ''))) {
            $b->groupStart()->like('a.numero', $q)->orLike('a.concepto', $q)->groupEnd();
        }
        $total = $b->countAllResults(false);

        return ['items' => $b->orderBy('a.fecha', 'DESC')->orderBy('a.id', 'DESC')->limit((int) ($f['limit'] ?? 50), (int) ($f['offset'] ?? 0))->get()->getResultArray(), 'total' => $total];
    }

    /** Reversa un asiento (contra-asiento con las líneas invertidas). El original queda marcado como anulado. */
    public function anularAsiento(int $id, array $u, ?string $fecha = null, ?string $motivo = null): array
    {
        $this->db->transException(true)->transStart();
        $a = $this->asiento($id);
        if ($a['estado'] === 'ANULADO' || $a['tipo'] === 'REVERSO') {
            throw self::error('Ese asiento ya está anulado o es un reverso.', 409);
        }
        if ($a['tipo'] === 'AUTOMATICO') {
            throw self::error('Los asientos automáticos se corrigen en su documento de origen (anulándolo o editándolo).', 409);
        }
        $rid = $this->reversar($a, $fecha ?: date('Y-m-d'), 'Reverso de ' . $a['numero'] . ($motivo ? ": {$motivo}" : ''), (int) $u['id']);
        $this->db->transComplete();

        return $this->asiento($rid);
    }

    /** Uso interno: crea el contra-asiento y marca el original. */
    public function reversar(array $a, string $fecha, string $concepto, ?int $usuarioId): int
    {
        $lineas = array_map(static fn ($l) => ['cuenta_id' => $l['cuenta_id'], 'debe' => $l['haber'], 'haber' => $l['debe'], 'detalle' => $l['detalle'], 'centro_id' => $l['centro_id']], $a['lineas']);
        $rid = $this->crearAsiento(['fecha' => $fecha, 'concepto' => $concepto, 'tipo' => 'REVERSO', 'reversa_de' => $a['id'], 'establecimiento_id' => $a['establecimiento_id'], 'usuario_id' => $usuarioId], $lineas);
        $this->db->table('cont_asientos')->where('id', $a['id'])->update(['estado' => 'ANULADO', 'origen_vigente' => null]);

        return $rid;
    }

    // ------------------------------------------------------------------ reportes
    private function signo(string $tipo): int
    {
        return in_array($tipo, self::DEUDORAS, true) ? 1 : -1;
    }

    /** Libro diario: asientos del rango con sus líneas. */
    public function diario(string $desde, string $hasta): array
    {
        $as = $this->db->table('cont_asientos')->where(['fecha >=' => $desde, 'fecha <=' => $hasta])->orderBy('fecha')->orderBy('id')->get()->getResultArray();
        $ids = array_column($as, 'id') ?: [0];
        $ls = [];
        foreach ($this->db->table('cont_asiento_lineas l')->select('l.*, c.codigo, c.nombre AS cuenta')->join('cont_cuentas c', 'c.id = l.cuenta_id')->whereIn('l.asiento_id', $ids)->orderBy('l.id')->get()->getResultArray() as $l) {
            $ls[$l['asiento_id']][] = $l;
        }
        $td = $th = 0.0;
        foreach ($as as &$a) {
            $a['lineas'] = $ls[$a['id']] ?? [];
            $td += array_sum(array_column($a['lineas'], 'debe'));
            $th += array_sum(array_column($a['lineas'], 'haber'));
        }

        return ['desde' => $desde, 'hasta' => $hasta, 'asientos' => $as, 'total_debe' => self::r2($td), 'total_haber' => self::r2($th)];
    }

    /** Libro mayor de una cuenta con saldo corrido. */
    public function mayor(int $cuentaId, string $desde, string $hasta, ?int $centro = null): array
    {
        $c = $this->db->table('cont_cuentas')->where('id', $cuentaId)->get()->getRowArray();
        if (! $c) {
            throw self::error('Cuenta no encontrada.', 404);
        }
        $s = $this->signo($c['tipo']);
        $cc = $centro ? ' AND l.centro_id = ' . (int) $centro : '';
        $ini = (float) $this->db->query("SELECT COALESCE(SUM(l.debe - l.haber), 0) s FROM cont_asiento_lineas l JOIN cont_asientos a ON a.id = l.asiento_id WHERE l.cuenta_id = ? AND a.fecha < ?{$cc}", [$cuentaId, $desde])->getRow('s') * $s;
        $filas = $this->db->query("SELECT a.id AS asiento_id, a.numero, a.fecha, a.concepto, l.detalle, l.debe, l.haber FROM cont_asiento_lineas l JOIN cont_asientos a ON a.id = l.asiento_id WHERE l.cuenta_id = ? AND a.fecha BETWEEN ? AND ?{$cc} ORDER BY a.fecha, a.id, l.id", [$cuentaId, $desde, $hasta])->getResultArray();
        $saldo = $ini;
        $td = $th = 0.0;
        foreach ($filas as &$f) {
            $saldo = self::r2($saldo + $s * ((float) $f['debe'] - (float) $f['haber']));
            $f['saldo'] = $saldo;
            $td += (float) $f['debe'];
            $th += (float) $f['haber'];
        }

        return ['cuenta' => $c, 'desde' => $desde, 'hasta' => $hasta, 'saldo_inicial' => self::r2($ini), 'movimientos' => $filas, 'total_debe' => self::r2($td), 'total_haber' => self::r2($th), 'saldo_final' => $saldo];
    }

    /** Balance de comprobación: saldo inicial, movimientos y saldo final por cuenta con movimiento. */
    public function comprobacion(string $desde, string $hasta): array
    {
        $rows = $this->db->query("SELECT c.id, c.codigo, c.nombre, c.tipo,
                COALESCE(SUM(CASE WHEN a.fecha < ? THEN l.debe - l.haber END), 0) AS ini,
                COALESCE(SUM(CASE WHEN a.fecha BETWEEN ? AND ? THEN l.debe END), 0) AS debe,
                COALESCE(SUM(CASE WHEN a.fecha BETWEEN ? AND ? THEN l.haber END), 0) AS haber
            FROM cont_cuentas c JOIN cont_asiento_lineas l ON l.cuenta_id = c.id JOIN cont_asientos a ON a.id = l.asiento_id AND a.fecha <= ?
            GROUP BY c.id, c.codigo, c.nombre, c.tipo ORDER BY c.codigo", [$desde, $desde, $hasta, $desde, $hasta, $hasta])->getResultArray();
        $out = [];
        $t = ['ini_d' => 0, 'ini_h' => 0, 'debe' => 0, 'haber' => 0, 'fin_d' => 0, 'fin_h' => 0];
        foreach ($rows as $r) {
            $ini = (float) $r['ini'];
            $fin = $ini + (float) $r['debe'] - (float) $r['haber'];
            if (abs($ini) < 0.005 && (float) $r['debe'] == 0.0 && (float) $r['haber'] == 0.0) {
                continue;
            }
            $f = ['codigo' => $r['codigo'], 'nombre' => $r['nombre'], 'tipo' => $r['tipo'], 'ini_d' => $ini > 0 ? self::r2($ini) : 0.0, 'ini_h' => $ini < 0 ? self::r2(-$ini) : 0.0, 'debe' => self::r2((float) $r['debe']), 'haber' => self::r2((float) $r['haber']),
                'fin_d' => $fin > 0 ? self::r2($fin) : 0.0, 'fin_h' => $fin < 0 ? self::r2(-$fin) : 0.0];
            foreach ($t as $k => $_) {
                $t[$k] += $f[$k];
            }
            $out[] = $f;
        }

        return ['desde' => $desde, 'hasta' => $hasta, 'cuentas' => $out, 'totales' => array_map([self::class, 'r2'], $t)];
    }

    /** Suma los saldos de las cuentas hijas en sus agrupadoras y devuelve la lista plana (solo con saldo). */
    private function arbol(array $saldos, string $tipo): array
    {
        $cuentas = $this->db->table('cont_cuentas')->where('tipo', $tipo)->orderBy('codigo')->get()->getResultArray();
        $acum = [];
        foreach ($cuentas as $c) {
            $acum[$c['id']] = (float) ($saldos[$c['id']] ?? 0);
        }
        $porId = array_column($cuentas, null, 'id');
        foreach (array_reverse($cuentas) as $c) { // hijas primero (códigos mayores)
            if ($c['padre_id'] && isset($acum[$c['padre_id']])) {
                $acum[$c['padre_id']] += $acum[$c['id']];
            }
        }
        $out = [];
        foreach ($cuentas as $c) {
            if (abs($acum[$c['id']]) >= 0.005 || ($saldos[$c['id']] ?? null) !== null) {
                $out[] = ['id' => (int) $c['id'], 'codigo' => $c['codigo'], 'nombre' => $c['nombre'], 'nivel' => (int) $c['nivel'], 'grupo' => (int) $c['acepta_movimiento'] === 0, 'saldo' => self::r2($acum[$c['id']])];
            }
        }
        unset($porId);

        return $out;
    }

    /** Saldo (según su naturaleza) por cuenta de un tipo, en un rango o hasta una fecha. */
    private function saldosPorTipo(string $tipo, ?string $desde, string $hasta, bool $sinCierre, ?int $centro = null): array
    {
        $where = 'c.tipo = ? AND a.fecha <= ?';
        $par = [$tipo, $hasta];
        if ($desde) {
            $where .= ' AND a.fecha >= ?';
            $par[] = $desde;
        }
        if ($sinCierre) {
            $where .= " AND a.tipo <> 'CIERRE'";
        }
        if ($centro) {
            $where .= ' AND l.centro_id = ' . (int) $centro;
        }
        $s = $this->signo($tipo);
        $r = [];
        foreach ($this->db->query("SELECT l.cuenta_id, SUM(l.debe - l.haber) AS s FROM cont_asiento_lineas l JOIN cont_asientos a ON a.id = l.asiento_id JOIN cont_cuentas c ON c.id = l.cuenta_id WHERE {$where} GROUP BY l.cuenta_id", $par)->getResultArray() as $x) {
            $r[(int) $x['cuenta_id']] = self::r2($s * (float) $x['s']);
        }

        return $r;
    }

    public function resultados(string $desde, string $hasta, ?int $centro = null): array
    {
        $ing = $this->arbol($this->saldosPorTipo('INGRESO', $desde, $hasta, true, $centro), 'INGRESO');
        $cos = $this->arbol($this->saldosPorTipo('COSTO', $desde, $hasta, true, $centro), 'COSTO');
        $gas = $this->arbol($this->saldosPorTipo('GASTO', $desde, $hasta, true, $centro), 'GASTO');
        $tot = static fn (array $l) => self::r2(array_sum(array_map(static fn ($x) => $x['nivel'] === 1 ? $x['saldo'] : 0, $l)));
        $i = $tot($ing);
        $c = $tot($cos);
        $g = $tot($gas);

        return ['desde' => $desde, 'hasta' => $hasta, 'ingresos' => $ing, 'costos' => $cos, 'gastos' => $gas, 'total_ingresos' => $i, 'total_costos' => $c, 'utilidad_bruta' => self::r2($i - $c), 'total_gastos' => $g, 'utilidad_neta' => self::r2($i - $c - $g)];
    }

    public function balance(string $al): array
    {
        $act = $this->arbol($this->saldosPorTipo('ACTIVO', null, $al, false), 'ACTIVO');
        $pas = $this->arbol($this->saldosPorTipo('PASIVO', null, $al, false), 'PASIVO');
        $pat = $this->arbol($this->saldosPorTipo('PATRIMONIO', null, $al, false), 'PATRIMONIO');
        $res = array_sum($this->saldosPorTipo('INGRESO', null, $al, false)) - array_sum($this->saldosPorTipo('COSTO', null, $al, false)) - array_sum($this->saldosPorTipo('GASTO', null, $al, false));
        $tot = static fn (array $l) => self::r2(array_sum(array_map(static fn ($x) => $x['nivel'] === 1 ? $x['saldo'] : 0, $l)));
        $a = $tot($act);
        $p = $tot($pas);
        $pt = self::r2($tot($pat) + $res);

        return ['al' => $al, 'activo' => $act, 'pasivo' => $pas, 'patrimonio' => $pat, 'resultado_ejercicio' => self::r2($res), 'total_activo' => $a, 'total_pasivo' => $p, 'total_patrimonio' => $pt, 'diferencia' => self::r2($a - $p - $pt)];
    }

    // ------------------------------------------------------------------ cierre del ejercicio
    public function cerrarEjercicio(int $anio, array $u): array
    {
        $dest = (int) ($this->db->table('cont_parametros')->where('clave', 'resultado_ejercicio')->get()->getRow('cuenta_id') ?? 0);
        if (! $dest) {
            throw self::error('Configure la cuenta «Resultado del ejercicio» en Configuración contable.');
        }
        if ($this->db->query("SELECT COUNT(*) n FROM cont_asientos a JOIN cont_periodos p ON p.id = a.periodo_id WHERE a.tipo = 'CIERRE' AND a.estado = 'REGISTRADO' AND p.anio = ?", [$anio])->getRow('n') > 0) {
            throw self::error("El ejercicio {$anio} ya está cerrado.", 409);
        }
        (new ContabilizacionService())->sincronizar();
        $desde = "{$anio}-01-01";
        $hasta = "{$anio}-12-31";
        $lineas = [];
        $neto = 0.0;
        foreach (['INGRESO', 'COSTO', 'GASTO'] as $tipo) {
            foreach ($this->saldosPorTipo($tipo, $desde, $hasta, true) as $cid => $saldo) {
                if (abs($saldo) < 0.005) {
                    continue;
                }
                $lineas[] = ['cuenta_id' => $cid, 'debe' => $tipo === 'INGRESO' ? $saldo : 0, 'haber' => $tipo === 'INGRESO' ? 0 : $saldo, 'detalle' => 'Cierre del ejercicio'];
                $neto += $tipo === 'INGRESO' ? $saldo : -$saldo;
            }
        }
        if (! $lineas) {
            throw self::error("El ejercicio {$anio} no tiene ingresos, costos ni gastos que cerrar.");
        }
        $lineas[] = ['cuenta_id' => $dest, 'debe' => $neto < 0 ? -$neto : 0, 'haber' => $neto > 0 ? $neto : 0, 'detalle' => 'Resultado del ejercicio ' . $anio];
        $this->db->transException(true)->transStart();
        $id = $this->crearAsiento(['fecha' => $hasta, 'concepto' => "Cierre del ejercicio {$anio}", 'tipo' => 'CIERRE', 'usuario_id' => $u['id']], $lineas);
        $this->db->table('cont_periodos')->where('anio', $anio)->update(['estado' => 'CERRADO', 'cerrado_at' => date('Y-m-d H:i:s'), 'cerrado_por' => $u['id']]);
        $this->db->transComplete();

        return ['asiento' => $this->asiento($id), 'resultado' => self::r2($neto)];
    }

    /** Anula el asiento de cierre de un ejercicio (permite reabrir sus períodos). */
    public function anularCierre(int $anio, array $u): array
    {
        $a = $this->db->query("SELECT a.id FROM cont_asientos a JOIN cont_periodos p ON p.id = a.periodo_id WHERE a.tipo = 'CIERRE' AND a.estado = 'REGISTRADO' AND p.anio = ?", [$anio])->getRowArray();
        if (! $a) {
            throw self::error("El ejercicio {$anio} no tiene asiento de cierre.", 404);
        }
        $this->db->transException(true)->transStart();
        $this->db->table('cont_periodos')->where('anio', $anio)->update(['estado' => 'ABIERTO', 'cerrado_at' => null, 'cerrado_por' => null]);
        $orig = $this->asiento((int) $a['id']);
        $this->db->table('cont_asientos')->where('id', $a['id'])->update(['estado' => 'ANULADO']);
        $lineas = array_map(static fn ($l) => ['cuenta_id' => $l['cuenta_id'], 'debe' => $l['haber'], 'haber' => $l['debe'], 'detalle' => 'Reverso del cierre'], $orig['lineas']);
        $this->crearAsiento(['fecha' => "{$anio}-12-31", 'concepto' => "Reverso del cierre del ejercicio {$anio}", 'tipo' => 'REVERSO', 'reversa_de' => $a['id'], 'usuario_id' => $u['id']], $lineas);
        $this->db->transComplete();

        return ['anio' => $anio];
    }

    // ------------------------------------------------------------------ conciliación bancaria
    /** Movimientos de la cuenta aún sin conciliar hasta la fecha, y el saldo ya conciliado. */
    public function conciliacionPendiente(int $cuentaId, string $hasta): array
    {
        $c = $this->db->table('cont_cuentas')->where(['id' => $cuentaId, 'es_banco' => 1])->get()->getRowArray();
        if (! $c) {
            throw self::error('Seleccione una cuenta contable de banco (marque «Se concilia» en el plan de cuentas).');
        }
        $s = $this->signo($c['tipo']);
        $conc = (float) $this->db->query('SELECT COALESCE(SUM(l.debe - l.haber), 0) s FROM cont_asiento_lineas l WHERE l.cuenta_id = ? AND l.conciliacion_id IS NOT NULL', [$cuentaId])->getRow('s') * $s;
        $libros = (float) $this->db->query('SELECT COALESCE(SUM(l.debe - l.haber), 0) s FROM cont_asiento_lineas l JOIN cont_asientos a ON a.id = l.asiento_id WHERE l.cuenta_id = ? AND a.fecha <= ?', [$cuentaId, $hasta])->getRow('s') * $s;
        $lineas = $this->db->query('SELECT l.id, a.numero, a.fecha, a.concepto, l.detalle, l.debe, l.haber FROM cont_asiento_lineas l JOIN cont_asientos a ON a.id = l.asiento_id WHERE l.cuenta_id = ? AND l.conciliacion_id IS NULL AND a.fecha <= ? ORDER BY a.fecha, l.id', [$cuentaId, $hasta])->getResultArray();

        return ['cuenta' => $c, 'hasta' => $hasta, 'saldo_conciliado' => self::r2($conc), 'saldo_libros' => self::r2($libros), 'lineas' => $lineas, 'signo' => $s];
    }

    public function conciliar(array $in, array $u): array
    {
        $cuentaId = (int) ($in['cuenta_id'] ?? 0);
        $corte = self::fecha($in['fecha_corte'] ?? '', 'fecha de corte');
        $p = $this->conciliacionPendiente($cuentaId, $corte);
        $ids = array_values(array_unique(array_map('intval', (array) ($in['lineas'] ?? []))));
        $validas = array_column($p['lineas'], null, 'id');
        $marcado = 0.0;
        foreach ($ids as $lid) {
            if (! isset($validas[$lid])) {
                throw self::error('Hay movimientos que ya no están disponibles para conciliar: recargue la pantalla.', 409);
            }
            $marcado += $p['signo'] * ((float) $validas[$lid]['debe'] - (float) $validas[$lid]['haber']);
        }
        $extracto = round((float) ($in['saldo_extracto'] ?? 0), 2);
        $dif = self::r2($extracto - ($p['saldo_conciliado'] + $marcado));
        if (abs($dif) > 0.004) {
            throw self::error(sprintf('La conciliación no cuadra: faltan %.2f entre el extracto (%.2f) y lo conciliado (%.2f).', $dif, $extracto, $p['saldo_conciliado'] + $marcado));
        }
        if (! $ids) {
            throw self::error('Marque al menos un movimiento que aparece en el extracto.');
        }
        $this->db->transException(true)->transStart();
        $this->db->table('cont_conciliaciones')->insert(['cuenta_id' => $cuentaId, 'fecha_corte' => $corte, 'saldo_extracto' => $extracto, 'saldo_libros' => $p['saldo_libros'], 'estado' => 'CERRADA',
            'observaciones' => mb_substr(trim((string) ($in['observaciones'] ?? '')), 0, 300) ?: null, 'usuario_id' => $u['id'], 'created_at' => date('Y-m-d H:i:s')]);
        $cid = (int) $this->db->insertID();
        $this->db->table('cont_asiento_lineas')->whereIn('id', $ids)->update(['conciliacion_id' => $cid]);
        $this->db->transComplete();

        return ['id' => $cid, 'lineas' => count($ids), 'saldo_extracto' => $extracto];
    }

    public function conciliaciones(?int $cuentaId): array
    {
        $b = $this->db->table('cont_conciliaciones k')->select('k.*, c.codigo, c.nombre AS cuenta, u.nombre AS usuario, (SELECT COUNT(*) FROM cont_asiento_lineas l WHERE l.conciliacion_id = k.id) AS movimientos')
            ->join('cont_cuentas c', 'c.id = k.cuenta_id')->join('usuarios u', 'u.id = k.usuario_id');
        if ($cuentaId) {
            $b->where('k.cuenta_id', $cuentaId);
        }

        return $b->orderBy('k.id', 'DESC')->limit(100)->get()->getResultArray();
    }

    public function anularConciliacion(int $id): array
    {
        $k = $this->db->table('cont_conciliaciones')->where('id', $id)->get()->getRowArray();
        if (! $k || $k['estado'] !== 'CERRADA') {
            throw self::error('Conciliación no encontrada.', 404);
        }
        $ultima = (int) $this->db->table('cont_conciliaciones')->selectMax('id')->where(['cuenta_id' => $k['cuenta_id'], 'estado' => 'CERRADA'])->get()->getRow('id');
        if ($ultima !== $id) {
            throw self::error('Solo se anula la última conciliación de la cuenta.', 409);
        }
        $this->db->transException(true)->transStart();
        $this->db->table('cont_asiento_lineas')->where('conciliacion_id', $id)->update(['conciliacion_id' => null]);
        $this->db->table('cont_conciliaciones')->where('id', $id)->update(['estado' => 'ANULADA']);
        $this->db->transComplete();

        return ['id' => $id];
    }

    // ------------------------------------------------------------------ centros de costo
    public function centros(): array
    {
        return $this->db->table('cont_centros')->orderBy('codigo')->get()->getResultArray();
    }

    public function guardarCentro(array $in, ?int $id): array
    {
        $codigo = strtoupper(trim((string) ($in['codigo'] ?? '')));
        $nombre = trim((string) ($in['nombre'] ?? ''));
        if ($codigo === '' || mb_strlen($codigo) > 20 || $nombre === '' || mb_strlen($nombre) > 100) {
            throw self::error('Indique el código (hasta 20) y el nombre (hasta 100) del centro de costo.');
        }
        $dup = $this->db->table('cont_centros')->where('codigo', $codigo);
        if ($id) {
            $dup->where('id !=', $id);
        }
        if ($dup->countAllResults()) {
            throw self::error("Ya existe el centro {$codigo}.");
        }
        $fila = ['codigo' => $codigo, 'nombre' => $nombre, 'activo' => (int) filter_var($in['activo'] ?? true, FILTER_VALIDATE_BOOLEAN)];
        if ($id) {
            $this->db->table('cont_centros')->where('id', $id)->update($fila);
        } else {
            $this->db->table('cont_centros')->insert($fila);
            $id = (int) $this->db->insertID();
        }

        return $this->db->table('cont_centros')->where('id', $id)->get()->getRowArray();
    }
}
