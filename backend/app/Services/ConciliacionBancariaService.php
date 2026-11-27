<?php

namespace App\Services;

use App\Libraries\PagosBancarios;
use CodeIgniter\Database\BaseConnection;

/**
 * Conciliación de comprobantes bancarios (transferencias, depósitos, cheques) contra los movimientos del extracto del banco.
 * Un movimiento del extracto puede cubrir varios comprobantes (p. ej. un depósito de varios cheques): la suma debe coincidir.
 */
class ConciliacionBancariaService
{
    private const DIAS_VENTANA = 5;
    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    private static function error(string $m, int $c = 422): \DomainException
    {
        return new \DomainException($m, $c);
    }

    // ------------------------------------------------------------------ extractos
    public function extractos(?int $cuentaId): array
    {
        $b = $this->db->table('extractos_bancarios x')->select("x.*, cb.numero AS cuenta_numero, cb.alias AS cuenta_alias, e.nombre AS entidad, u.nombre AS usuario,
            (SELECT COUNT(*) FROM extracto_movimientos m WHERE m.extracto_id = x.id) AS movimientos,
            (SELECT COUNT(*) FROM extracto_movimientos m WHERE m.extracto_id = x.id AND m.estado = 'CONCILIADO') AS conciliados,
            (SELECT COUNT(*) FROM extracto_movimientos m WHERE m.extracto_id = x.id AND m.estado = 'PENDIENTE' AND m.monto > 0) AS pendientes", false)
            ->join('cuentas_bancarias cb', 'cb.id = x.cuenta_empresa_id')->join('entidades_financieras e', 'e.id = cb.entidad_id')->join('usuarios u', 'u.id = x.usuario_id')->orderBy('x.id', 'DESC');
        if ($cuentaId) {
            $b->where('x.cuenta_empresa_id', $cuentaId);
        }

        return $b->get()->getResultArray();
    }

    /**
     * Importa los movimientos de un extracto. `$mov`: lista de {fecha AAAA-MM-DD, descripcion?, referencia?, monto (+crédito/−débito), saldo?}.
     * Los movimientos ya importados (misma huella) se omiten. Con $simular solo valida.
     */
    public function importar(int $cuentaId, ?string $nombre, array $mov, int $usuarioId, bool $simular = false): array
    {
        if (! $this->db->table('cuentas_bancarias')->where(['id' => $cuentaId, 'activo' => 1])->countAllResults()) {
            throw self::error('Seleccione la cuenta bancaria de la empresa a la que pertenece el extracto.');
        }
        if (! $mov) {
            throw self::error('El extracto no tiene movimientos.');
        }
        if (count($mov) > 5000) {
            throw self::error('Importe el extracto en partes de máximo 5000 movimientos.');
        }
        $filas = [];
        $errores = [];
        $vistos = [];
        foreach ($mov as $i => $m) {
            $n = $i + 1;
            $fecha = (string) ($m['fecha'] ?? '');
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) || ! strtotime($fecha)) {
                $errores[] = "Fila {$n}: fecha inválida.";
                continue;
            }
            if (! is_numeric($m['monto'] ?? null) || abs((float) $m['monto']) < 0.005) {
                $errores[] = "Fila {$n}: monto inválido.";
                continue;
            }
            $monto = round((float) $m['monto'], 2);
            $desc  = mb_substr(trim((string) ($m['descripcion'] ?? '')), 0, 300);
            $ref   = mb_substr(strtoupper(trim((string) ($m['referencia'] ?? ''))), 0, 60);
            $saldo = is_numeric($m['saldo'] ?? null) ? round((float) $m['saldo'], 2) : null;
            $base  = "{$cuentaId}|{$fecha}|{$monto}|{$ref}|{$desc}|" . ($saldo ?? '');
            $vistos[$base] = ($vistos[$base] ?? 0) + 1; // dos movimientos idénticos el mismo día son válidos: se distinguen por su orden
            $filas[] = ['fecha' => $fecha, 'descripcion' => $desc ?: null, 'referencia' => $ref ?: null, 'monto' => $monto, 'saldo' => $saldo, 'huella' => md5($base . '|' . $vistos[$base])];
        }
        if ($errores) {
            throw self::error('El extracto tiene errores: ' . implode(' ', array_slice($errores, 0, 5)) . (count($errores) > 5 ? ' …' : ''));
        }
        $existentes = array_column($this->db->table('extracto_movimientos')->select('huella')->where('cuenta_empresa_id', $cuentaId)->whereIn('huella', array_column($filas, 'huella'))->get()->getResultArray(), 'huella', 'huella');
        $nuevos = array_values(array_filter($filas, static fn ($f) => ! isset($existentes[$f['huella']])));
        $res = ['simulacion' => $simular, 'leidos' => count($filas), 'nuevos' => count($nuevos), 'duplicados' => count($filas) - count($nuevos),
            'creditos' => round(array_sum(array_map(static fn ($f) => $f['monto'] > 0 ? $f['monto'] : 0, $nuevos)), 2), 'debitos' => round(-array_sum(array_map(static fn ($f) => $f['monto'] < 0 ? $f['monto'] : 0, $nuevos)), 2)];
        if ($simular || ! $nuevos) {
            return $res + ['extracto_id' => null];
        }
        $ahora = date('Y-m-d H:i:s');
        $fechas = array_column($nuevos, 'fecha');
        $this->db->transException(true)->transStart();
        $this->db->table('extractos_bancarios')->insert(['cuenta_empresa_id' => $cuentaId, 'nombre' => mb_substr(trim((string) $nombre), 0, 150) ?: null, 'fecha_desde' => min($fechas), 'fecha_hasta' => max($fechas), 'usuario_id' => $usuarioId, 'created_at' => $ahora]);
        $id = (int) $this->db->insertID();
        foreach (array_chunk($nuevos, 500) as $lote) {
            $this->db->table('extracto_movimientos')->insertBatch(array_map(static fn ($f) => $f + ['extracto_id' => $id, 'cuenta_empresa_id' => $cuentaId, 'created_at' => $ahora], $lote));
        }
        $this->db->transComplete();

        return $res + ['extracto_id' => $id];
    }

    public function anularExtracto(int $id): array
    {
        $x = $this->db->table('extractos_bancarios')->where('id', $id)->get()->getRowArray();
        if (! $x || $x['estado'] !== 'ACTIVO') {
            throw self::error('Extracto no encontrado.', 404);
        }
        if ($this->db->table('extracto_movimientos')->where('extracto_id', $id)->where('estado', 'CONCILIADO')->countAllResults()) {
            throw self::error('El extracto tiene movimientos conciliados: deshaga esas conciliaciones antes de eliminarlo.', 409);
        }
        $this->db->transStart();
        $this->db->table('extracto_movimientos')->where('extracto_id', $id)->delete();
        $this->db->table('extractos_bancarios')->where('id', $id)->update(['estado' => 'ANULADO']);
        $this->db->transComplete();

        return ['id' => $id];
    }

    // ------------------------------------------------------------------ movimientos
    /** Filtros: cuenta_empresa_id, extracto_id, estado, tipo (CREDITO|DEBITO), desde, hasta, q. */
    public function movimientos(array $f, int $limit, int $offset): array
    {
        $b = $this->db->table('extracto_movimientos m')->select("m.*, cb.numero AS cuenta_numero, (SELECT COUNT(*) FROM extracto_conciliados c WHERE c.movimiento_id = m.id) AS comprobantes, (SELECT COUNT(*) FROM extracto_libro el WHERE el.movimiento_id = m.id) AS libro, u.nombre AS conciliado_por_nombre", false)
            ->join('cuentas_bancarias cb', 'cb.id = m.cuenta_empresa_id')->join('extractos_bancarios x', "x.id = m.extracto_id AND x.estado = 'ACTIVO'")->join('usuarios u', 'u.id = m.conciliado_por', 'left');
        foreach (['cuenta_empresa_id' => 'm.cuenta_empresa_id', 'extracto_id' => 'm.extracto_id'] as $k => $col) {
            if (! empty($f[$k])) {
                $b->where($col, (int) $f[$k]);
            }
        }
        if (! empty($f['estado']) && in_array($f['estado'], ['PENDIENTE', 'CONCILIADO', 'IGNORADO'], true)) {
            $b->where('m.estado', $f['estado']);
        }
        if (($f['tipo'] ?? '') === 'CREDITO') {
            $b->where('m.monto >', 0);
        } elseif (($f['tipo'] ?? '') === 'DEBITO') {
            $b->where('m.monto <', 0);
        }
        if (! empty($f['desde'])) {
            $b->where('m.fecha >=', $f['desde']);
        }
        if (! empty($f['hasta'])) {
            $b->where('m.fecha <=', $f['hasta']);
        }
        if (($q = trim((string) ($f['q'] ?? ''))) !== '') {
            $b->groupStart()->like('m.descripcion', $q)->orLike('m.referencia', $q)->groupEnd();
        }
        $total = $b->countAllResults(false);
        $resumen = $this->db->query('SELECT COALESCE(SUM(t.estado = \'PENDIENTE\' AND t.monto > 0), 0) pendientes, COALESCE(SUM(t.estado = \'CONCILIADO\'), 0) conciliados, COALESCE(SUM(t.estado = \'IGNORADO\'), 0) ignorados,
            COALESCE(SUM(CASE WHEN t.estado = \'PENDIENTE\' AND t.monto > 0 THEN t.monto ELSE 0 END), 0) monto_pendiente FROM (' . $b->getCompiledSelect(false) . ') t')->getRowArray();
        $items = $b->orderBy('m.fecha', 'DESC')->orderBy('m.id', 'DESC')->limit($limit, $offset)->get()->getResultArray();

        return ['items' => $items, 'total' => $total, 'resumen' => array_map(static fn ($v) => is_numeric($v) ? round((float) $v, 2) : $v, $resumen)];
    }

    private function movimiento(int $id, bool $bloquear = false): array
    {
        $m = $this->db->query('SELECT m.* FROM extracto_movimientos m JOIN extractos_bancarios x ON x.id = m.extracto_id AND x.estado = \'ACTIVO\' WHERE m.id = ?' . ($bloquear ? ' FOR UPDATE' : ''), [$id])->getRowArray();
        if (! $m) {
            throw self::error('Movimiento del extracto no encontrado.', 404);
        }

        return $m;
    }

    /** Comprobantes sin conciliar de la cuenta (los cheques no tienen cuenta y sirven para cualquiera). */
    private function candidatos(array $m, ?string $q = null): array
    {
        $f = ['estado' => 'REGISTRADO', 'clase' => 'DOCUMENTO', 'desde' => date('Y-m-d', strtotime($m['fecha'] . ' -60 days')), 'hasta' => date('Y-m-d', strtotime($m['fecha'] . ' +15 days')), 'q' => $q];
        [$sql, $arg] = PagosBancarios::sql($f);
        $filas = $this->db->query("SELECT x.* FROM ({$sql}) x WHERE x.conciliado_at IS NULL AND x.clave NOT LIKE 'X|%' AND (x.cuenta_empresa_id = ? OR x.cuenta_empresa_id IS NULL) ORDER BY x.fecha DESC LIMIT 400", array_merge($arg, [(int) $m['cuenta_empresa_id']]))->getResultArray();
        $ref = strtoupper((string) $m['referencia'] . ' ' . (string) $m['descripcion']);
        foreach ($filas as &$c) {
            $num = strtoupper((string) $c['numero_documento']);
            $c['coincide_numero'] = $num !== '' && strlen($num) >= 3 && str_contains($ref, $num);
            $c['coincide_monto'] = abs((float) $c['monto'] - (float) $m['monto']) < 0.005;
            $dias = abs((strtotime((string) ($c['fecha_documento'] ?: substr($c['fecha'], 0, 10))) - strtotime($m['fecha'])) / 86400);
            $c['dias'] = (int) round($dias);
            $c['puntaje'] = ($c['coincide_numero'] ? 4 : 0) + ($c['coincide_monto'] ? 3 : 0) + ($dias <= self::DIAS_VENTANA ? 1 : 0);
        }
        unset($c);
        usort($filas, static fn ($a, $b) => [$b['puntaje'], $a['dias']] <=> [$a['puntaje'], $b['dias']]);

        return $filas;
    }

    /** Comprobantes que podrían corresponder al movimiento, mejores primero; con ?q se busca entre los pendientes de la cuenta. */
    public function sugerencias(int $movId, ?string $q = null): array
    {
        $m = $this->movimiento($movId);
        $c = $this->candidatos($m, $q);
        if (! $q) { // sin búsqueda: solo lo razonable (coincide en número, monto o cercanía de fecha)
            $c = array_values(array_filter($c, static fn ($x) => $x['puntaje'] >= 1 && ($x['coincide_numero'] || $x['coincide_monto'] || $x['dias'] <= self::DIAS_VENTANA)));
        }

        return ['movimiento' => $m, 'comprobantes' => array_slice($c, 0, 60)];
    }

    /** Concilia el movimiento con los comprobantes indicados (la suma debe coincidir con el monto del extracto). */
    public function conciliar(int $movId, array $claves, int $usuarioId): array
    {
        $claves = array_values(array_unique(array_filter(array_map('strval', $claves))));
        if (! $claves) {
            throw self::error('Seleccione los comprobantes que cubre este movimiento.');
        }
        $this->db->transException(true)->transStart();
        $m = $this->movimiento($movId, true);
        if ($m['estado'] !== 'PENDIENTE') {
            throw self::error('El movimiento ya fue conciliado o ignorado.', 409);
        }
        if ((float) $m['monto'] <= 0) {
            throw self::error('Solo los créditos (ingresos) del extracto se concilian con comprobantes.');
        }
        [$sql, $arg] = PagosBancarios::sql(['estado' => 'REGISTRADO']);
        $marks = implode(',', array_fill(0, count($claves), '?'));
        $filas = $this->db->query("SELECT x.clave, x.monto, x.cuenta_empresa_id, x.numero_documento, x.conciliado_at, x.origen, x.origen_id FROM ({$sql}) x WHERE x.clave IN ({$marks})", array_merge($arg, $claves))->getResultArray();
        if (count($filas) !== count($claves)) {
            throw self::error('Alguno de los comprobantes no existe o fue anulado.', 409);
        }
        $suma = 0.0;
        foreach ($filas as $c) {
            if ($c['conciliado_at'] !== null || $this->db->table('extracto_conciliados')->where('clave', $c['clave'])->countAllResults()) {
                throw self::error("El comprobante {$c['numero_documento']} ya está conciliado.", 409);
            }
            if ($c['cuenta_empresa_id'] !== null && (int) $c['cuenta_empresa_id'] !== (int) $m['cuenta_empresa_id']) {
                throw self::error("El comprobante {$c['numero_documento']} fue registrado en otra cuenta de la empresa.", 409);
            }
            $suma += (float) $c['monto'];
        }
        $suma = round($suma, 2);
        if (abs($suma - (float) $m['monto']) > 0.004) {
            throw self::error(sprintf('La suma de los comprobantes ($%.2f) no coincide con el movimiento del extracto ($%.2f).', $suma, $m['monto']));
        }
        $ahora = date('Y-m-d H:i:s');
        foreach ($filas as $c) {
            $this->db->table('extracto_conciliados')->insert(['movimiento_id' => $movId, 'clave' => $c['clave'], 'monto' => round((float) $c['monto'], 2)]);
            $rev = $this->db->table('pagos_bancarios_rev')->where('clave', $c['clave'])->get()->getRowArray();
            $datos = ['conciliacion_ref' => "EM-{$movId}", 'conciliado_at' => $ahora, 'updated_at' => $ahora];
            if ($rev) {
                $this->db->table('pagos_bancarios_rev')->where('id', $rev['id'])->update($datos + ($rev['estado'] === 'OBSERVADO' ? [] : ['estado' => 'REVISADO']));
            } else { // conciliar con el extracto equivale a revisarlo
                $this->db->table('pagos_bancarios_rev')->insert($datos + ['clave' => $c['clave'], 'estado' => 'REVISADO', 'revisado_por' => $usuarioId, 'revisado_at' => $ahora, 'created_at' => $ahora]);
            }
        }
        $this->db->table('extracto_movimientos')->where('id', $movId)->update(['estado' => 'CONCILIADO', 'conciliado_por' => $usuarioId, 'conciliado_at' => $ahora]);
        $libro = $this->enlazarLibroDeComprobantes($m, $filas, $usuarioId);
        $this->db->transComplete();

        return ['id' => $movId, 'comprobantes' => count($filas), 'monto' => $suma, 'libro' => $libro];
    }

    public function deshacer(int $movId): array
    {
        $this->db->transException(true)->transStart();
        $m = $this->movimiento($movId, true);
        if ($m['estado'] !== 'CONCILIADO') {
            throw self::error('El movimiento no está conciliado.', 409);
        }
        if ($this->db->query('SELECT COUNT(*) n FROM extracto_libro el JOIN cont_asiento_lineas l ON l.id = el.linea_id WHERE el.movimiento_id = ? AND l.conciliacion_id IS NOT NULL', [$movId])->getRow('n') > 0) {
            throw self::error('El movimiento pertenece a un período cerrado: anule primero el cierre de la conciliación.', 409);
        }
        $this->db->table('extracto_libro')->where('movimiento_id', $movId)->delete();
        $claves = array_column($this->db->table('extracto_conciliados')->select('clave')->where('movimiento_id', $movId)->get()->getResultArray(), 'clave');
        if ($claves) {
            $this->db->table('pagos_bancarios_rev')->whereIn('clave', $claves)->update(['conciliacion_ref' => null, 'conciliado_at' => null, 'updated_at' => date('Y-m-d H:i:s')]);
        }
        $this->db->table('extracto_conciliados')->where('movimiento_id', $movId)->delete();
        $this->db->table('extracto_movimientos')->where('id', $movId)->update(['estado' => 'PENDIENTE', 'conciliado_por' => null, 'conciliado_at' => null]);
        $this->db->transComplete();

        return ['id' => $movId];
    }

    /** Ignora un movimiento que no corresponde a ventas (comisiones, intereses, traspasos…) o lo reabre. */
    public function ignorar(int $movId, bool $ignorar, ?string $nota): array
    {
        $m = $this->movimiento($movId, false);
        if ($ignorar && $m['estado'] !== 'PENDIENTE') {
            throw self::error('Solo se ignoran movimientos pendientes.', 409);
        }
        if (! $ignorar && $m['estado'] !== 'IGNORADO') {
            throw self::error('El movimiento no está ignorado.', 409);
        }
        $this->db->table('extracto_movimientos')->where('id', $movId)->update(['estado' => $ignorar ? 'IGNORADO' : 'PENDIENTE', 'nota' => $ignorar ? (mb_substr(trim((string) $nota), 0, 300) ?: null) : null]);

        return ['id' => $movId];
    }

    /**
     * Concilia solos los créditos pendientes que tienen UN único candidato inequívoco: mismo número de documento (que figura en la
     * referencia o descripción del banco) y mismo monto. Lo dudoso queda para revisión manual.
     */
    public function automatica(array $f, int $usuarioId): array
    {
        $r = $this->movimientos($f + ['estado' => 'PENDIENTE', 'tipo' => 'CREDITO'], 5000, 0);
        $hechos = 0;
        $dudosos = 0;
        foreach ($r['items'] as $m) {
            $c = array_values(array_filter($this->candidatos($m), static fn ($x) => $x['coincide_numero'] && $x['coincide_monto']));
            if (count($c) === 1) {
                try {
                    $this->conciliar((int) $m['id'], [$c[0]['clave']], $usuarioId);
                    $hechos++;
                } catch (\DomainException) {
                    $dudosos++;
                }
            } elseif (count($c) > 1) {
                $dudosos++;
            }
        }

        return ['revisados' => count($r['items']), 'conciliados' => $hechos, 'dudosos' => $dudosos];
    }

    // ------------------------------------------------------------------ libro contable
    /** Cuenta contable de banco que corresponde a una cuenta bancaria de la empresa. */
    private function cuentaContable(int $cuentaEmpresaId): array
    {
        $id = (int) ($this->db->table('cuentas_bancarias')->select('cuenta_contable_id')->where('id', $cuentaEmpresaId)->get()->getRow('cuenta_contable_id') ?? 0);
        $id = $id ?: (int) ($this->db->table('cont_parametros')->select('cuenta_id')->where('clave', 'bancos')->get()->getRow('cuenta_id') ?? 0);
        $c = $id ? $this->db->table('cont_cuentas')->where('id', $id)->get()->getRowArray() : null;
        if (! $c) {
            throw self::error('Falta la cuenta contable del banco: asígnela a la cuenta bancaria o configure «bancos» en Contabilidad › Configuración.');
        }
        $c['signo'] = in_array($c['tipo'], ['ACTIVO', 'COSTO', 'GASTO'], true) ? 1 : -1;

        return $c;
    }

    /** Pone al día los asientos automáticos (si la contabilidad no está lista, se trabaja con lo que haya). */
    private function alDia(?int $usuarioId): void
    {
        try {
            (new ContabilizacionService())->sincronizar((int) $usuarioId);
        } catch (\Throwable) {
        }
    }

    /** Líneas del libro de la cuenta que aún no se cruzaron con el extracto (sin asientos anulados ni sus reversos, que se compensan solos). */
    private function lineasLibre(int $cuentaContableId, ?string $hasta = null, ?string $desde = null, ?string $q = null, int $limite = 500): array
    {
        $b = $this->db->table('cont_asiento_lineas l')->select('l.id, a.numero, a.fecha, a.concepto, l.detalle, l.debe, l.haber, a.origen_tipo, a.origen_id, a.tipo')
            ->join('cont_asientos a', 'a.id = l.asiento_id')->join('extracto_libro el', 'el.linea_id = l.id', 'left')
            ->where('l.cuenta_id', $cuentaContableId)->where('el.id IS NULL', null, false)->where('l.conciliacion_id IS NULL', null, false)
            ->where('a.estado', 'REGISTRADO')->where('a.tipo <>', 'REVERSO');
        if ($hasta) {
            $b->where('a.fecha <=', $hasta);
        }
        if ($desde) {
            $b->where('a.fecha >=', $desde);
        }
        if ($q) {
            $b->groupStart()->like('a.concepto', $q)->orLike('l.detalle', $q)->orLike('a.numero', $q)->groupEnd();
        }

        return $b->orderBy('a.fecha')->orderBy('l.id')->limit($limite)->get()->getResultArray();
    }

    /** Efecto de una línea sobre el banco: positivo = ingreso. */
    private static function efecto(array $l, int $signo): float
    {
        return round($signo * ((float) $l['debe'] - (float) $l['haber']), 2);
    }

    /** Líneas del libro que podrían corresponder a un movimiento del extracto (monto igual, fechas cercanas, texto). */
    public function libroSugerencias(int $movId, ?string $q, ?int $usuarioId = null): array
    {
        $m  = $this->movimiento($movId);
        $cc = $this->cuentaContable((int) $m['cuenta_empresa_id']);
        $this->alDia($usuarioId);
        $lineas = $this->lineasLibre((int) $cc['id'], date('Y-m-d', strtotime($m['fecha'] . ' +10 days')), date('Y-m-d', strtotime($m['fecha'] . ' -90 days')), $q ?: null, 400);
        $ref = strtoupper((string) $m['referencia'] . ' ' . (string) $m['descripcion']);
        foreach ($lineas as &$l) {
            $l['efecto'] = self::efecto($l, $cc['signo']);
            $l['coincide_monto'] = abs($l['efecto'] - (float) $m['monto']) < 0.005;
            $l['mismo_sentido'] = ($l['efecto'] > 0) === ((float) $m['monto'] > 0);
            $l['dias'] = (int) round(abs(strtotime($l['fecha']) - strtotime($m['fecha'])) / 86400);
            $texto = strtoupper($l['concepto'] . ' ' . $l['detalle']);
            $tokens = array_filter(preg_split('/[^A-Z0-9\-]+/', strtoupper((string) $m['referencia'] . ' ' . (string) $m['descripcion'])), static fn ($t) => strlen($t) >= 4);
            $l['coincide_texto'] = (bool) array_filter($tokens, static fn ($t) => str_contains($texto, $t));
            $l['puntaje'] = ($l['coincide_monto'] ? 4 : 0) + ($l['coincide_texto'] ? 2 : 0) + ($l['dias'] <= self::DIAS_VENTANA ? 1 : 0) + ($l['mismo_sentido'] ? 1 : 0);
        }
        unset($l);
        if (! $q) {
            $lineas = array_values(array_filter($lineas, static fn ($l) => $l['mismo_sentido'] && ($l['coincide_monto'] || $l['coincide_texto'])));
        }
        usort($lineas, static fn ($a, $b) => [$b['puntaje'], $a['dias']] <=> [$a['puntaje'], $b['dias']]);

        return ['movimiento' => $m, 'cuenta_contable' => ['id' => (int) $cc['id'], 'codigo' => $cc['codigo'], 'nombre' => $cc['nombre']], 'lineas' => array_slice($lineas, 0, 60)];
    }

    private function tieneLibro(int $movId): bool
    {
        return $this->db->table('extracto_libro')->where('movimiento_id', $movId)->countAllResults() > 0;
    }

    /** Cruza el movimiento con líneas del libro (la suma de su efecto en el banco debe ser igual al monto del extracto). */
    public function conciliarLibro(int $movId, array $lineaIds, int $usuarioId): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $lineaIds))));
        if (! $ids) {
            throw self::error('Seleccione las líneas del libro que corresponden a este movimiento.');
        }
        $this->db->transException(true)->transStart();
        $m = $this->movimiento($movId, true);
        if ($this->tieneLibro($movId)) {
            throw self::error('El movimiento ya está cruzado con el libro.', 409);
        }
        $cc = $this->cuentaContable((int) $m['cuenta_empresa_id']);
        $libres = array_column($this->lineasLibre((int) $cc['id'], null, null, null, 100000), null, 'id');
        $suma = 0.0;
        foreach ($ids as $lid) {
            if (! isset($libres[$lid])) {
                throw self::error('Alguna línea del libro ya no está disponible: recargue la lista.', 409);
            }
            $suma += self::efecto($libres[$lid], $cc['signo']);
        }
        $suma = round($suma, 2);
        if (abs($suma - (float) $m['monto']) > 0.004) {
            throw self::error(sprintf('El libro suma $%.2f y el movimiento del extracto es $%.2f: no coinciden.', $suma, $m['monto']));
        }
        $ahora = date('Y-m-d H:i:s');
        foreach ($ids as $lid) {
            $this->db->table('extracto_libro')->insert(['movimiento_id' => $movId, 'linea_id' => $lid, 'monto' => self::efecto($libres[$lid], $cc['signo']), 'usuario_id' => $usuarioId, 'created_at' => $ahora]);
        }
        if ($m['estado'] !== 'CONCILIADO') {
            $this->db->table('extracto_movimientos')->where('id', $movId)->update(['estado' => 'CONCILIADO', 'conciliado_por' => $usuarioId, 'conciliado_at' => $ahora]);
        }
        $this->db->transComplete();

        return ['id' => $movId, 'lineas' => count($ids), 'monto' => $suma];
    }

    /** Registra en el libro un movimiento del banco que no tiene asiento (comisión, interés, impuesto…) y lo deja cruzado. */
    public function registrarAsiento(int $movId, array $in, int $usuarioId): array
    {
        $this->db->transException(true)->transStart();
        $m = $this->movimiento($movId, true);
        if ($this->tieneLibro($movId)) {
            throw self::error('El movimiento ya está cruzado con el libro.', 409);
        }
        $cc = $this->cuentaContable((int) $m['cuenta_empresa_id']);
        $contra = (int) ($in['cuenta_id'] ?? 0);
        if (! $contra || $contra === (int) $cc['id']) {
            throw self::error('Seleccione la cuenta contable contra la que se registra el movimiento (gasto, ingreso, otra cuenta).');
        }
        $concepto = mb_substr(trim((string) ($in['concepto'] ?? '')) ?: ('Banco: ' . (string) ($m['descripcion'] ?: 'movimiento del extracto')), 0, 300);
        $monto = abs((float) $m['monto']);
        $ingreso = (float) $m['monto'] > 0;
        // En una cuenta de banco deudora un ingreso va al debe; si fuera acreedora (sobregiro) se invierte
        $bancoDebe = $ingreso === ($cc['signo'] === 1);
        $cont = new ContabilidadService();
        $asientoId = $cont->crearAsiento(['fecha' => $m['fecha'], 'concepto' => $concepto, 'tipo' => 'MANUAL', 'usuario_id' => $usuarioId], [
            ['cuenta_id' => (int) $cc['id'], 'debe' => $bancoDebe ? $monto : 0, 'haber' => $bancoDebe ? 0 : $monto, 'detalle' => $m['referencia']],
            ['cuenta_id' => $contra, 'debe' => $bancoDebe ? 0 : $monto, 'haber' => $bancoDebe ? $monto : 0, 'detalle' => $m['referencia']],
        ]);
        $linea = $this->db->table('cont_asiento_lineas')->where(['asiento_id' => $asientoId, 'cuenta_id' => (int) $cc['id']])->get()->getRowArray();
        $ahora = date('Y-m-d H:i:s');
        $this->db->table('extracto_libro')->insert(['movimiento_id' => $movId, 'linea_id' => $linea['id'], 'monto' => (float) $m['monto'], 'usuario_id' => $usuarioId, 'created_at' => $ahora]);
        $this->db->table('extracto_movimientos')->where('id', $movId)->update(['estado' => 'CONCILIADO', 'conciliado_por' => $usuarioId, 'conciliado_at' => $ahora, 'nota' => null]);
        $this->db->transComplete();

        return ['id' => $movId, 'asiento_id' => $asientoId];
    }

    /** Marca una línea del libro como saldo inicial / ya conciliada antes de usar el extracto (no tiene movimiento). */
    public function marcarInicial(int $lineaId, bool $marcar, int $usuarioId): array
    {
        $l = $this->db->table('cont_asiento_lineas l')->select('l.*, c.tipo AS cuenta_tipo, c.es_banco')->join('cont_cuentas c', 'c.id = l.cuenta_id')->where('l.id', $lineaId)->get()->getRowArray();
        if (! $l || ! $l['es_banco']) {
            throw self::error('Línea no encontrada o de una cuenta que no se concilia.', 404);
        }
        $signo = in_array($l['cuenta_tipo'], ['ACTIVO', 'COSTO', 'GASTO'], true) ? 1 : -1;
        if ($marcar) {
            if ($l['conciliacion_id'] || $this->db->table('extracto_libro')->where('linea_id', $lineaId)->countAllResults()) {
                throw self::error('La línea ya está conciliada.', 409);
            }
            $this->db->table('extracto_libro')->insert(['movimiento_id' => null, 'linea_id' => $lineaId, 'monto' => self::efecto($l, $signo), 'usuario_id' => $usuarioId, 'created_at' => date('Y-m-d H:i:s')]);
        } else {
            if ($l['conciliacion_id']) {
                throw self::error('La línea pertenece a un período cerrado.', 409);
            }
            $this->db->table('extracto_libro')->where(['linea_id' => $lineaId, 'movimiento_id' => null])->delete();
        }

        return ['linea_id' => $lineaId];
    }

    /** Intenta cruzar con el libro las líneas de los asientos de los comprobantes recién conciliados (solo si la suma coincide exactamente). */
    private function enlazarLibroDeComprobantes(array $m, array $filas, int $usuarioId): int
    {
        try {
            $this->alDia($usuarioId);
            $cc = $this->cuentaContable((int) $m['cuenta_empresa_id']);
            $porOrigen = ['VENTA' => [], 'PLAN' => [], 'COBRO' => []];
            $detallesVenta = []; // las ventas nuevas van en el asiento de su caja y día: sus cobros por banco se reconocen por el detalle de la línea
            foreach ($filas as $c) {
                if ($c['origen'] === 'VENTA') {
                    $v = $this->db->table('venta_pagos')->select('venta_id')->where('id', (int) $c['origen_id'])->get()->getRow('venta_id');
                    if ($v) {
                        $porOrigen['VENTA'][] = (int) $v;
                        $detallesVenta[] = 'Cobro factura ' . $this->db->table('ventas')->select('numero')->where('id', (int) $v)->get()->getRow('numero');
                    }
                } elseif ($c['origen'] === 'PLAN') {
                    $porOrigen['PLAN'][] = (int) $c['origen_id'];
                } else {
                    $lote = $this->db->table('cobros_cliente')->select('lote')->where('id', (int) $c['origen_id'])->get()->getRow('lote');
                    $ids = $lote ? array_column($this->db->table('cobros_cliente')->select('id')->where('lote', $lote)->get()->getResultArray(), 'id') : [(int) $c['origen_id']];
                    array_push($porOrigen['COBRO'], ...array_map('intval', $ids));
                }
            }
            $libres = $this->lineasLibre((int) $cc['id'], null, null, null, 100000);
            $propias = [];
            foreach ($libres as $l) {
                if ($l['tipo'] !== 'AUTOMATICO') {
                    continue;
                }
                if (in_array((int) $l['origen_id'], $porOrigen[$l['origen_tipo']] ?? [], true) || (str_starts_with((string) $l['origen_tipo'], 'CAJA:') && in_array($l['detalle'], $detallesVenta, true))) {
                    $propias[] = $l;
                }
            }
            $suma = round(array_sum(array_map(fn ($l) => self::efecto($l, $cc['signo']), $propias)), 2);
            if (! $propias || abs($suma - (float) $m['monto']) > 0.004) {
                return 0;
            }
            $ahora = date('Y-m-d H:i:s');
            foreach ($propias as $l) {
                $this->db->table('extracto_libro')->insert(['movimiento_id' => (int) $m['id'], 'linea_id' => $l['id'], 'monto' => self::efecto($l, $cc['signo']), 'usuario_id' => $usuarioId, 'created_at' => $ahora]);
            }

            return count($propias);
        } catch (\DomainException) {
            return 0;
        }
    }

    /** Cruce automático con el libro: un solo candidato inequívoco (mismo monto y sentido, fecha a ±5 días) y que ningún otro movimiento pueda reclamar. */
    public function automaticaLibro(array $f, int $usuarioId): array
    {
        $this->alDia($usuarioId);
        $movs = $this->movimientos($f + ['estado' => ''], 5000, 0)['items'];
        $movs = array_values(array_filter($movs, fn ($m) => (int) $m['libro'] === 0 && $m['estado'] !== 'IGNORADO'));
        $porCuenta = [];
        $hechos = 0;
        foreach ($movs as $m) {
            $cid = (int) $m['cuenta_empresa_id'];
            try {
                $porCuenta[$cid] ??= [$cc = $this->cuentaContable($cid), $this->lineasLibre((int) $cc['id'], null, null, null, 100000)];
            } catch (\DomainException) {
                continue;
            }
            [$cc, $lineas] = $porCuenta[$cid];
            $cand = array_values(array_filter($lineas, fn ($l) => abs(self::efecto($l, $cc['signo']) - (float) $m['monto']) < 0.005 && abs(strtotime($l['fecha']) - strtotime($m['fecha'])) <= self::DIAS_VENTANA * 86400));
            $rivales = array_filter($movs, fn ($o) => $o['id'] !== $m['id'] && (int) $o['cuenta_empresa_id'] === $cid && abs((float) $o['monto'] - (float) $m['monto']) < 0.005 && abs(strtotime($o['fecha']) - strtotime($m['fecha'])) <= 2 * self::DIAS_VENTANA * 86400);
            if (count($cand) === 1 && ! $rivales) {
                try {
                    $this->conciliarLibro((int) $m['id'], [$cand[0]['id']], $usuarioId);
                    $porCuenta[$cid][1] = array_values(array_filter($lineas, static fn ($l) => $l['id'] !== $cand[0]['id']));
                    $hechos++;
                } catch (\DomainException) {
                }
            }
        }

        return ['revisados' => count($movs), 'cruzados' => $hechos];
    }

    // ------------------------------------------------------------------ cierre del período
    /** Resumen de conciliación al corte: lo que está en el libro y no en el banco, y viceversa. */
    public function cierre(int $cuentaEmpresaId, string $corte, ?float $saldoExtracto, ?int $usuarioId = null): array
    {
        $cc = $this->cuentaContable($cuentaEmpresaId);
        $this->alDia($usuarioId);
        $signo = $cc['signo'];
        $libros = round($signo * (float) $this->db->query('SELECT COALESCE(SUM(l.debe - l.haber), 0) s FROM cont_asiento_lineas l JOIN cont_asientos a ON a.id = l.asiento_id WHERE l.cuenta_id = ? AND a.fecha <= ?', [(int) $cc['id'], $corte])->getRow('s'), 2);
        $enLibroSinBanco = $this->lineasLibre((int) $cc['id'], $corte, null, null, 2000);
        foreach ($enLibroSinBanco as &$l) {
            $l['efecto'] = self::efecto($l, $signo);
        }
        unset($l);
        $sinLibro = $this->db->query("SELECT m.id, m.fecha, m.descripcion, m.referencia, m.monto, m.estado FROM extracto_movimientos m JOIN extractos_bancarios x ON x.id = m.extracto_id AND x.estado = 'ACTIVO'
            WHERE m.cuenta_empresa_id = ? AND m.fecha <= ? AND NOT EXISTS (SELECT 1 FROM extracto_libro el WHERE el.movimiento_id = m.id) ORDER BY m.fecha, m.id", [$cuentaEmpresaId, $corte])->getResultArray();
        // Saldo del extracto al corte: el de la última fila de la fecha más reciente (la que no es seguida por otra del mismo día)
        $dia = $this->db->query("SELECT m.id, m.saldo, m.monto, m.fecha FROM extracto_movimientos m JOIN extractos_bancarios x ON x.id = m.extracto_id AND x.estado = 'ACTIVO' WHERE m.cuenta_empresa_id = ? AND m.saldo IS NOT NULL AND m.fecha = (SELECT MAX(m2.fecha) FROM extracto_movimientos m2 JOIN extractos_bancarios x2 ON x2.id = m2.extracto_id AND x2.estado = 'ACTIVO' WHERE m2.cuenta_empresa_id = ? AND m2.fecha <= ? AND m2.saldo IS NOT NULL) ORDER BY m.id", [$cuentaEmpresaId, $cuentaEmpresaId, $corte])->getResultArray();
        $ultimo = null;
        foreach ($dia as $r) {
            $seguida = array_filter($dia, static fn ($o) => $o['id'] !== $r['id'] && abs(((float) $o['saldo'] - (float) $o['monto']) - (float) $r['saldo']) < 0.005);
            if (! $seguida) {
                $ultimo = $r;
            }
        }
        $ultimo ??= $dia ? end($dia) : null;
        $extractoAuto = $ultimo ? (float) $ultimo['saldo'] : null;
        $saldoE = $saldoExtracto ?? $extractoAuto;
        $uL = round(array_sum(array_column($enLibroSinBanco, 'efecto')), 2);
        $uM = round(array_sum(array_column($sinLibro, 'monto')), 2);
        $dif = $saldoE === null ? null : round(($saldoE - $uM) - ($libros - $uL), 2);
        $inicial = $this->db->query('SELECT COALESCE(SUM(el.monto), 0) s, COUNT(*) n FROM extracto_libro el WHERE el.movimiento_id IS NULL')->getRowArray();
        $anuladas = (int) $this->db->query("SELECT COUNT(*) n FROM extracto_libro el JOIN cont_asiento_lineas l ON l.id = el.linea_id JOIN cont_asientos a ON a.id = l.asiento_id WHERE a.estado = 'ANULADO' AND l.cuenta_id = ? AND l.conciliacion_id IS NULL", [(int) $cc['id']])->getRow('n');
        $ultimoCierre = $this->db->table('cont_conciliaciones')->where(['cuenta_id' => $cc['id'], 'estado' => 'CERRADA'])->orderBy('fecha_corte', 'DESC')->get()->getRowArray();

        return ['cuenta_contable' => ['id' => (int) $cc['id'], 'codigo' => $cc['codigo'], 'nombre' => $cc['nombre']], 'corte' => $corte,
            'saldo_extracto' => $saldoE, 'saldo_extracto_automatico' => $extractoAuto, 'saldo_libros' => $libros,
            'en_libro_sin_banco' => $enLibroSinBanco, 'total_en_libro_sin_banco' => $uL, 'en_banco_sin_libro' => $sinLibro, 'total_en_banco_sin_libro' => $uM,
            'saldo_extracto_conciliado' => $saldoE === null ? null : round($saldoE - $uM, 2), 'saldo_libros_conciliado' => round($libros - $uL, 2),
            'diferencia' => $dif, 'cuadra' => $dif !== null && abs($dif) < 0.005, 'saldo_inicial_marcado' => ['n' => (int) $inicial['n'], 'monto' => round((float) $inicial['s'], 2)],
            'alertas' => $anuladas ? ["Hay {$anuladas} línea(s) cruzada(s) cuyo asiento fue anulado: deshaga ese cruce para que el cierre cuadre."] : [],
            'ultimo_cierre' => $ultimoCierre ? $ultimoCierre['fecha_corte'] : null];
    }

    /** Cierra la conciliación del período: solo con diferencia cero; deja cerradas las líneas cruzadas hasta la fecha de corte. */
    public function cerrar(int $cuentaEmpresaId, string $corte, ?float $saldoExtracto, ?string $obs, int $usuarioId): array
    {
        $r = $this->cierre($cuentaEmpresaId, $corte, $saldoExtracto, $usuarioId);
        if ($r['saldo_extracto'] === null) {
            throw self::error('Indique el saldo del extracto a la fecha de corte.');
        }
        if (! $r['cuadra']) {
            throw self::error(sprintf('La conciliación no cuadra: diferencia de $%.2f entre el extracto y el libro. Cruce o registre las partidas pendientes.', $r['diferencia']));
        }
        if ($r['alertas']) {
            throw self::error($r['alertas'][0]);
        }
        $this->db->transException(true)->transStart();
        $this->db->table('cont_conciliaciones')->insert(['cuenta_id' => $r['cuenta_contable']['id'], 'fecha_corte' => $corte, 'saldo_extracto' => $r['saldo_extracto'], 'saldo_libros' => $r['saldo_libros'], 'estado' => 'CERRADA',
            'observaciones' => mb_substr(trim((string) $obs), 0, 300) ?: null, 'usuario_id' => $usuarioId, 'created_at' => date('Y-m-d H:i:s')]);
        $cid = (int) $this->db->insertID();
        $this->db->query('UPDATE cont_asiento_lineas l JOIN extracto_libro el ON el.linea_id = l.id JOIN cont_asientos a ON a.id = l.asiento_id SET l.conciliacion_id = ? WHERE l.cuenta_id = ? AND l.conciliacion_id IS NULL AND a.fecha <= ?', [$cid, $r['cuenta_contable']['id'], $corte]);
        $this->db->transComplete();

        return ['id' => $cid, 'saldo_extracto' => $r['saldo_extracto'], 'lineas' => $this->db->table('cont_asiento_lineas')->where('conciliacion_id', $cid)->countAllResults()];
    }

    /** Historial de cierres (incluye los hechos con el método anterior por saldo). */
    public function cierres(?int $cuentaEmpresaId): array
    {
        $b = $this->db->table('cont_conciliaciones k')->select('k.*, c.codigo, c.nombre AS cuenta, u.nombre AS usuario, (SELECT COUNT(*) FROM cont_asiento_lineas l WHERE l.conciliacion_id = k.id) AS lineas')
            ->join('cont_cuentas c', 'c.id = k.cuenta_id')->join('usuarios u', 'u.id = k.usuario_id');
        if ($cuentaEmpresaId) {
            $b->where('k.cuenta_id', $this->cuentaContable($cuentaEmpresaId)['id']);
        }

        return $b->orderBy('k.id', 'DESC')->limit(100)->get()->getResultArray();
    }
}
