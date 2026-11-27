<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/**
 * Comprobantes de tesorería.
 *  - EGRESO: pago por caja o banco. Cancela cuentas por pagar de un proveedor y/o paga otros conceptos (cuenta contable).
 *  - INGRESO: depósito a una cuenta bancaria, con su origen (efectivo de caja u otra cuenta contable).
 *  - NOTA_CREDITO / NOTA_DEBITO: abonos y cargos del banco (intereses, comisiones, cheques devueltos…) contra una cuenta contable.
 * El asiento contable lo genera ContabilizacionService (origen BANCO, o LOTE si se pagó en un lote). Un comprobante no se edita: se anula y se emite otro.
 *
 * Estados: ingresos y notas nacen REGISTRADO. El egreso nace PENDIENTE (reserva las cuentas por pagar que cancela, sin asiento ni rebaja de saldo)
 * y pasa a PAGADO al pagarse (solo o en un lote de pago): ahí se rebajan las cuentas por pagar y se genera el asiento.
 * Un egreso PAGADO solo se anula con un código de baja de un solo uso generado por otro usuario.
 */
class ComprobanteBancoService
{
    public const TIPOS = ['EGRESO' => 'CE', 'INGRESO' => 'CI', 'NOTA_CREDITO' => 'NC', 'NOTA_DEBITO' => 'ND'];

    /** Horas de vigencia de un código de baja. */
    public const CODIGO_BAJA_HORAS = 24;

    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    private static function error(string $m, int $code = 422): \DomainException
    {
        return new \DomainException($m, $code);
    }

    private static function r2(float $v): float
    {
        return round($v + 1e-9 * ($v <=> 0), 2);
    }

    /** Valor de una cuenta por pagar comprometido en egresos PENDIENTES (sin contar `$excepto`): aún no se paga pero no está disponible para otro pago. */
    public static function reservado(int $transaccionId, ?int $excepto = null): float
    {
        $b = db_connect()->table('comprobante_banco_lineas l')->selectSum('l.monto', 'r')->join('comprobantes_banco c', 'c.id = l.comprobante_id')
            ->where(['l.transaccion_id' => $transaccionId, 'c.estado' => 'PENDIENTE']);
        if ($excepto) {
            $b->where('c.id !=', $excepto);
        }

        return self::r2((float) ($b->get()->getRow('r') ?? 0));
    }

    /** Cuenta de caja (contable) para las líneas «efectivo de caja». */
    private function cuentaCaja(): int
    {
        $id = (int) ($this->db->table('cont_parametros')->select('cuenta_id')->where('clave', 'caja')->get()->getRow('cuenta_id') ?? 0);
        if (! $id) {
            throw self::error('Falta configurar la cuenta contable «caja» (Contabilidad › Configuración).');
        }

        return $id;
    }

    /** Datos para armar los formularios. */
    public function catalogo(): array
    {
        return [
            'cuentas_bancarias' => $this->db->query("SELECT cb.id, cb.tipo_cuenta, cb.numero, cb.alias, e.nombre AS entidad FROM cuentas_bancarias cb JOIN entidades_financieras e ON e.id = cb.entidad_id WHERE cb.activo = 1 ORDER BY e.nombre, cb.numero")->getResultArray(),
            'formas_pago'       => $this->db->query("SELECT codigo, nombre, es_efectivo FROM formas_pago WHERE activo = 1 ORDER BY es_efectivo DESC, nombre")->getResultArray(),
            'cuenta_caja_id'    => (int) ($this->db->table('cont_parametros')->select('cuenta_id')->where('clave', 'caja')->get()->getRow('cuenta_id') ?? 0) ?: null,
        ];
    }

    /** Cuentas por pagar con saldo de un proveedor, las que vencen primero arriba. */
    public function pendientesProveedor(int $proveedorId): array
    {
        $filas = $this->db->query(
            "SELECT t.id, t.numero, t.tipo, t.fecha, t.vencimiento, t.importe_total, d.numero AS factura,
                    ROUND(t.importe_total - t.pagado - t.retenido, 2) AS saldo_total
               FROM transacciones_proveedor t LEFT JOIN documentos_proveedor d ON d.id = t.documento_id
              WHERE t.proveedor_id = ? AND t.estado = 'REGISTRADA' AND (t.importe_total - t.pagado - t.retenido) > 0.004
              ORDER BY COALESCE(t.vencimiento, t.fecha), t.id",
            [$proveedorId]
        )->getResultArray();
        $out = [];
        foreach ($filas as $f) { // el saldo disponible descuenta lo ya comprometido en egresos pendientes
            $f['reservado'] = self::reservado((int) $f['id']);
            $f['saldo']     = self::r2((float) $f['saldo_total'] - $f['reservado']);
            if ($f['saldo'] > 0.004) {
                $out[] = $f;
            }
        }

        return $out;
    }

    /**
     * @param array $in fecha, cuenta_bancaria_id?, forma_pago_codigo?, referencia?, proveedor_id?, beneficiario?, concepto,
     *                  lineas: [{transaccion_id?, cuenta_contable_id?, origen?: 'CAJA', detalle?, monto}]
     */
    public function crear(string $tipo, array $in, array $usuario): array
    {
        if (! isset(self::TIPOS[$tipo])) {
            throw self::error('Tipo de comprobante inválido.');
        }
        $fecha = (string) ($in['fecha'] ?? date('Y-m-d'));
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) || ! strtotime($fecha)) {
            throw self::error('Fecha inválida.');
        }
        if ($fecha > date('Y-m-d')) {
            throw self::error('La fecha no puede ser futura.');
        }
        $concepto = trim((string) ($in['concepto'] ?? ''));
        if ($concepto === '') {
            throw self::error($tipo === 'EGRESO' ? 'Indique el concepto del egreso.' : ($tipo === 'INGRESO' ? 'Indique el concepto del ingreso.' : 'Indique el motivo de la nota (comisión, intereses, cheque devuelto…).'));
        }
        $cuentaBancaria = (int) ($in['cuenta_bancaria_id'] ?? 0) ?: null;
        if ($cuentaBancaria && ! $this->db->table('cuentas_bancarias')->where(['id' => $cuentaBancaria, 'activo' => 1])->countAllResults()) {
            throw self::error('La cuenta bancaria no existe o está inactiva.');
        }
        $forma = (string) ($in['forma_pago_codigo'] ?? '') ?: null;
        if ($forma && ! $this->db->table('formas_pago')->where('codigo', $forma)->countAllResults()) {
            throw self::error('Forma de pago inválida.');
        }
        if ($tipo !== 'EGRESO' && ! $cuentaBancaria) {
            throw self::error('Seleccione la cuenta bancaria.');
        }
        if ($tipo === 'EGRESO') {
            if (! $forma) {
                throw self::error('Seleccione la forma de pago.');
            }
            $efectivo = (int) $this->db->table('formas_pago')->select('es_efectivo')->where('codigo', $forma)->get()->getRow('es_efectivo') === 1;
            if ($efectivo) {
                $cuentaBancaria = null; // sale de la caja
            } elseif (! $cuentaBancaria) {
                throw self::error('Seleccione la cuenta bancaria desde la que se paga.');
            }
        }
        $conCheque = $tipo === 'EGRESO' && $forma === ChequeService::FORMA;
        $chequeNumero = trim((string) ($in['cheque_numero'] ?? ''));
        if ($conCheque && $chequeNumero === '') {
            throw self::error('Ingrese el número del cheque.');
        }
        $lineas = $this->normalizarLineas($tipo, (array) ($in['lineas'] ?? []));
        $total  = self::r2(array_sum(array_column($lineas, 'monto')));
        if ($total <= 0) {
            throw self::error('El valor del comprobante debe ser mayor a cero.');
        }
        if ($tipo !== 'EGRESO') {
            (new ContabilidadService())->exigirAbierto($fecha); // no se registran comprobantes en un período contable cerrado (el egreso lo valida al pagarse)
        }

        $db = $this->db;
        $db->transException(true)->transStart();
        try {
            $proveedorId = null;
            $ahora = date('Y-m-d H:i:s');
            $sec   = (int) ($db->query('SELECT COALESCE(MAX(secuencia), 0) + 1 AS n FROM comprobantes_banco WHERE tipo = ? FOR UPDATE', [$tipo])->getRow('n'));
            $numero = self::TIPOS[$tipo] . '-' . str_pad((string) $sec, 6, '0', STR_PAD_LEFT);

            // Cuentas por pagar: todas del mismo proveedor, con saldo suficiente
            $cxp = array_values(array_filter($lineas, fn ($l) => $l['transaccion_id']));
            $bloqueadas = [];
            foreach ($cxp as $l) {
                $t = $db->query('SELECT * FROM transacciones_proveedor WHERE id = ? FOR UPDATE', [$l['transaccion_id']])->getRowArray();
                if (! $t || $t['estado'] !== 'REGISTRADA') {
                    throw self::error('Una de las cuentas por pagar no existe o está anulada.', 409);
                }
                $proveedorId ??= (int) $t['proveedor_id'];
                if ((int) $t['proveedor_id'] !== $proveedorId) {
                    throw self::error('Las cuentas por pagar de un mismo egreso deben ser del mismo proveedor.');
                }
                $bloqueadas[$t['id']] = $t;
                $acum = array_sum(array_map(fn ($x) => $x['transaccion_id'] == $t['id'] ? $x['monto'] : 0, $cxp));
                $saldo = self::r2((float) $t['importe_total'] - (float) $t['pagado'] - (float) $t['retenido'] - self::reservado((int) $t['id']));
                if ($acum > $saldo + 0.001) {
                    throw self::error(sprintf('El pago de %s ($%.2f) supera su saldo por pagar disponible ($%.2f, sin contar lo comprometido en otros egresos pendientes).', $t['numero'] ?: "#{$t['id']}", $acum, $saldo));
                }
            }
            if ($proveedorId === null && ! empty($in['proveedor_id'])) {
                $proveedorId = (int) $in['proveedor_id'];
                if (! $db->table('proveedores')->where('id', $proveedorId)->countAllResults()) {
                    throw self::error('Proveedor no encontrado.');
                }
            }
            $beneficiario = trim((string) ($in['beneficiario'] ?? ''));
            if ($beneficiario === '' && $proveedorId) {
                $beneficiario = (string) $db->table('proveedores')->select('razon_social')->where('id', $proveedorId)->get()->getRow('razon_social');
            }

            $db->table('comprobantes_banco')->insert([
                'tipo' => $tipo, 'secuencia' => $sec, 'numero' => $numero, 'fecha' => $fecha, 'cuenta_bancaria_id' => $cuentaBancaria, 'forma_pago_codigo' => $forma,
                'referencia' => $conCheque ? ChequeService::referencia($chequeNumero) : (mb_substr(trim((string) ($in['referencia'] ?? '')), 0, 100) ?: null), 'proveedor_id' => $proveedorId,
                'beneficiario' => mb_substr($beneficiario, 0, 200) ?: null, 'concepto' => mb_substr($concepto, 0, 300), 'total' => $total, 'estado' => $tipo === 'EGRESO' ? 'PENDIENTE' : 'REGISTRADO',
                'usuario_id' => $usuario['id'], 'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
            $id = (int) $db->insertID();
            foreach ($lineas as $l) {
                $db->table('comprobante_banco_lineas')->insert(['comprobante_id' => $id] + $l);
            }
            if ($conCheque) {
                (new ChequeService())->emitir([
                    'cuenta_bancaria_id' => $cuentaBancaria, 'numero' => $chequeNumero, 'fecha' => (string) (($in['cheque_fecha'] ?? '') ?: $fecha),
                    'beneficiario' => $beneficiario, 'monto' => $total, 'concepto' => $concepto, 'comprobante_id' => $id,
                ], $usuario);
            }
            $db->transComplete();
        } catch (\Throwable $e) {
            $db->transRollback();
            throw $e;
        }
        $this->alDia($usuario);

        return $this->obtener($id);
    }

    /** Valida y normaliza las líneas según el tipo. */
    private function normalizarLineas(string $tipo, array $in): array
    {
        $out = [];
        foreach ($in as $l) {
            $monto = self::r2((float) ($l['monto'] ?? 0));
            if ($monto <= 0) {
                continue;
            }
            $trans = (int) ($l['transaccion_id'] ?? 0) ?: null;
            $cuenta = (int) ($l['cuenta_contable_id'] ?? 0) ?: null;
            if (($l['origen'] ?? '') === 'CAJA') {
                $cuenta = $this->cuentaCaja();
            }
            if ($trans && $tipo !== 'EGRESO') {
                throw self::error('Solo los egresos pueden cancelar cuentas por pagar.');
            }
            if (! $trans && ! $cuenta) {
                throw self::error('Cada renglón necesita una cuenta contable (o una cuenta por pagar en los egresos).');
            }
            if ($cuenta && ! $this->db->table('cont_cuentas')->where(['id' => $cuenta, 'activo' => 1, 'acepta_movimiento' => 1])->countAllResults()) {
                throw self::error('Hay una cuenta contable inexistente, inactiva o que no acepta movimientos.');
            }
            $out[] = ['transaccion_id' => $trans, 'cuenta_contable_id' => $trans ? null : $cuenta, 'detalle' => mb_substr(trim((string) ($l['detalle'] ?? '')), 0, 200) ?: null, 'monto' => $monto];
        }
        if (! $out) {
            throw self::error('Agregue al menos un renglón con valor.');
        }
        if ($tipo === 'NOTA_CREDITO' || $tipo === 'NOTA_DEBITO') {
            // la contrapartida de una nota no puede ser el propio banco
            foreach ($out as $l) {
                $esBanco = $l['cuenta_contable_id'] && $this->db->table('cont_cuentas')->where(['id' => $l['cuenta_contable_id'], 'es_banco' => 1])->countAllResults();
                if ($esBanco) {
                    throw self::error('La contrapartida de una nota bancaria no puede ser una cuenta de bancos.');
                }
            }
        }

        return $out;
    }

    /** Paga un egreso pendiente que no está en un lote: rebaja las cuentas por pagar y genera el asiento. `$in`: fecha?, referencia? */
    public function pagar(int $id, array $in, array $usuario): array
    {
        $fecha = (string) ($in['fecha'] ?? date('Y-m-d'));
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) || ! strtotime($fecha)) {
            throw self::error('Fecha de pago inválida.');
        }
        if ($fecha > date('Y-m-d')) {
            throw self::error('La fecha de pago no puede ser futura.');
        }
        $db = $this->db;
        $db->transException(true)->transStart();
        try {
            $c = $db->query('SELECT * FROM comprobantes_banco WHERE id = ? FOR UPDATE', [$id])->getRowArray();
            if (! $c || $c['tipo'] !== 'EGRESO') {
                throw self::error('Egreso no encontrado.', 404);
            }
            if ($c['estado'] !== 'PENDIENTE') {
                throw self::error($c['estado'] === 'PAGADO' ? 'El egreso ya fue pagado.' : 'El egreso no está pendiente de pago.', 409);
            }
            if ($c['lote_id']) {
                throw self::error('El egreso está en un pago grupal: se paga al confirmar el lote.', 409);
            }
            $this->aplicarPago($c, $fecha, trim((string) ($in['referencia'] ?? '')) ?: null, $usuario);
            $db->transComplete();
        } catch (\Throwable $e) {
            $db->transRollback();
            throw $e;
        }
        $this->alDia($usuario);

        return $this->obtener($id);
    }

    /**
     * Efecto del pago de un egreso (dentro de una transacción, con el comprobante bloqueado): rebaja las cuentas por pagar,
     * registra los pagos a proveedores y deja el egreso PAGADO. Lo usan el pago individual y la confirmación de un lote.
     */
    public function aplicarPago(array $c, string $fecha, ?string $referencia, array $usuario): void
    {
        (new ContabilidadService())->exigirAbierto($fecha);
        $db = $this->db;
        $ahora = date('Y-m-d H:i:s');
        // el egreso con cheque conserva su número: la referencia del pago o del lote no lo reemplaza
        $ref = $c['forma_pago_codigo'] === ChequeService::FORMA ? $c['referencia'] : ($referencia ?: $c['referencia']);
        foreach ($db->table('comprobante_banco_lineas')->where('comprobante_id', $c['id'])->where('transaccion_id IS NOT NULL', null, false)->get()->getResultArray() as $l) {
            $t = $db->query('SELECT * FROM transacciones_proveedor WHERE id = ? FOR UPDATE', [$l['transaccion_id']])->getRowArray();
            if (! $t || $t['estado'] !== 'REGISTRADA') {
                throw self::error(sprintf('La cuenta por pagar de %s está anulada: anule el egreso %s.', $c['numero'], $c['numero']), 409);
            }
            $saldo = self::r2((float) $t['importe_total'] - (float) $t['pagado'] - (float) $t['retenido']);
            if ((float) $l['monto'] > $saldo + 0.001) {
                throw self::error(sprintf('%s: el pago ($%.2f) supera el saldo actual de %s ($%.2f).', $c['numero'], $l['monto'], $t['numero'] ?: "#{$t['id']}", $saldo), 409);
            }
            $db->table('pagos_proveedor')->insert([
                'transaccion_id' => $t['id'], 'comprobante_id' => $c['id'], 'fecha' => $fecha, 'monto' => $l['monto'], 'forma_pago_codigo' => $c['forma_pago_codigo'],
                'referencia' => mb_substr($ref ?: $c['numero'], 0, 100), 'observaciones' => mb_substr("Comprobante de egreso {$c['numero']}", 0, 300),
                'usuario_id' => $usuario['id'], 'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
            $db->table('transacciones_proveedor')->where('id', $t['id'])->update(['pagado' => self::r2((float) $t['pagado'] + (float) $l['monto']), 'updated_at' => $ahora]);
            $this->evento((int) $t['id'], (int) $t['documento_id'], 'PAGO', sprintf('Pago de $%.2f con comprobante de egreso %s', $l['monto'], $c['numero']), $usuario);
        }
        $db->table('comprobantes_banco')->where('id', $c['id'])->update([
            'estado' => 'PAGADO', 'fecha_pago' => $fecha, 'referencia' => $ref ? mb_substr($ref, 0, 100) : null, 'pagado_por' => $usuario['id'], 'pagado_at' => $ahora, 'updated_at' => $ahora,
        ]);
    }

    /**
     * Código de baja de un solo uso para anular un egreso pagado. Lo genera un usuario y lo canjea otro: quien lo generó no puede usarlo.
     * Se devuelve en claro una única vez; en la base solo queda su huella.
     *
     * @return array{codigo: string, expira_at: string}
     */
    public function generarCodigoBaja(int $id, array $usuario): array
    {
        $c = $this->db->table('comprobantes_banco')->where('id', $id)->get()->getRowArray();
        if (! $c) {
            throw self::error('Comprobante no encontrado.', 404);
        }
        if ($c['tipo'] !== 'EGRESO' || $c['estado'] !== 'PAGADO') {
            throw self::error('El código de baja solo se emite para egresos pagados.', 409);
        }
        $alfabeto = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // sin caracteres que se confundan (0/O, 1/I)
        $codigo = '';
        for ($i = 0; $i < 8; $i++) {
            $codigo .= $alfabeto[random_int(0, strlen($alfabeto) - 1)];
        }
        $ahora = date('Y-m-d H:i:s');
        $expira = date('Y-m-d H:i:s', time() + self::CODIGO_BAJA_HORAS * 3600);
        $this->db->transException(true)->transStart();
        $this->db->table('codigos_baja')->where(['comprobante_id' => $id, 'usado_at' => null, 'invalidado_at' => null])->update(['invalidado_at' => $ahora]); // un solo código vigente por comprobante
        $this->db->table('codigos_baja')->insert(['comprobante_id' => $id, 'codigo_hash' => self::huellaCodigo($id, $codigo), 'generado_por' => $usuario['id'], 'generado_at' => $ahora, 'expira_at' => $expira]);
        $this->db->transComplete();

        return ['codigo' => substr($codigo, 0, 4) . '-' . substr($codigo, 4), 'expira_at' => $expira];
    }

    private static function huellaCodigo(int $comprobanteId, string $codigo): string
    {
        return hash('sha256', $comprobanteId . '|' . strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $codigo)));
    }

    /** Anula un comprobante. Un egreso PAGADO exige `$codigo` (código de baja emitido por otro usuario). */
    public function anular(int $id, string $motivo, array $usuario, ?string $codigo = null): array
    {
        $motivo = trim($motivo);
        if ($motivo === '') {
            throw self::error('Indique el motivo de la anulación.');
        }
        $db = $this->db;
        $db->transException(true)->transStart();
        try {
            $c = $db->query('SELECT * FROM comprobantes_banco WHERE id = ? FOR UPDATE', [$id])->getRowArray();
            if (! $c) {
                throw self::error('Comprobante no encontrado.', 404);
            }
            if ($c['estado'] === 'ANULADO') {
                throw self::error('El comprobante ya está anulado.', 409);
            }
            $ahora = date('Y-m-d H:i:s');
            if ($c['estado'] === 'PAGADO') {
                $this->canjearCodigo($c, (string) $codigo, $usuario, $ahora);
            }
            foreach ($db->query("SELECT * FROM pagos_proveedor WHERE comprobante_id = ? AND estado = 'REGISTRADO' FOR UPDATE", [$id])->getResultArray() as $p) {
                $t = $db->query('SELECT * FROM transacciones_proveedor WHERE id = ? FOR UPDATE', [$p['transaccion_id']])->getRowArray();
                $db->table('pagos_proveedor')->where('id', $p['id'])->update(['estado' => 'ANULADO', 'updated_at' => $ahora]);
                $db->table('transacciones_proveedor')->where('id', $t['id'])->update(['pagado' => max(0, self::r2((float) $t['pagado'] - (float) $p['monto'])), 'updated_at' => $ahora]);
                $this->evento((int) $t['id'], (int) $t['documento_id'], 'PAGO_ANULADO', sprintf('Pago de $%.2f anulado (comprobante de egreso %s)', $p['monto'], $c['numero']), $usuario);
            }
            (new ChequeService())->anular(['comprobante_id' => $id]);
            // si estaba en un lote sin confirmar, sale de él; en un lote pagado se queda para el historial (el asiento del lote se rehace sin él)
            $quitar = $c['lote_id'] && $c['estado'] === 'PENDIENTE';
            $db->table('comprobantes_banco')->where('id', $id)->update(['estado' => 'ANULADO', 'motivo_anulacion' => mb_substr($motivo, 0, 300), 'anulado_por' => $usuario['id'], 'anulado_at' => $ahora, 'updated_at' => $ahora] + ($quitar ? ['lote_id' => null] : []));
            $db->transComplete();
        } catch (\Throwable $e) {
            $db->transRollback();
            throw $e;
        }
        $this->alDia($usuario);

        return $this->obtener($id);
    }

    /** Valida y consume el código de baja de un egreso pagado. */
    private function canjearCodigo(array $c, string $codigo, array $usuario, string $ahora): void
    {
        if (trim($codigo) === '') {
            throw self::error('Un egreso pagado solo se anula con un código de baja: pídalo a un supervisor general.', 403);
        }
        $fila = $this->db->query(
            'SELECT * FROM codigos_baja WHERE comprobante_id = ? AND codigo_hash = ? AND usado_at IS NULL AND invalidado_at IS NULL FOR UPDATE',
            [$c['id'], self::huellaCodigo((int) $c['id'], $codigo)]
        )->getRowArray();
        if (! $fila) {
            throw self::error('El código de baja no es válido para este comprobante o ya fue usado.', 403);
        }
        if ($fila['expira_at'] < $ahora) {
            throw self::error('El código de baja venció: solicite uno nuevo.', 403);
        }
        if ((int) $fila['generado_por'] === (int) $usuario['id']) {
            throw self::error('No puede usar un código de baja generado por usted: debe canjearlo otro usuario.', 403);
        }
        $this->db->table('codigos_baja')->where('id', $fila['id'])->update(['usado_por' => $usuario['id'], 'usado_at' => $ahora]);
    }

    public function obtener(int $id): ?array
    {
        $c = $this->db->table('comprobantes_banco c')
            ->select("c.*, u.nombre AS usuario, ua.nombre AS anulado_por_nombre, fp.nombre AS forma_pago, pr.razon_social AS proveedor, pr.identificacion AS proveedor_identificacion,
                CONCAT(en.nombre, ' · ', cb.tipo_cuenta, ' ', cb.numero) AS cuenta_bancaria", false)
            ->join('usuarios u', 'u.id = c.usuario_id')->join('usuarios ua', 'ua.id = c.anulado_por', 'left')->join('formas_pago fp', 'fp.codigo = c.forma_pago_codigo', 'left')
            ->join('proveedores pr', 'pr.id = c.proveedor_id', 'left')->join('cuentas_bancarias cb', 'cb.id = c.cuenta_bancaria_id', 'left')->join('entidades_financieras en', 'en.id = cb.entidad_id', 'left')
            ->where('c.id', $id)->get()->getRowArray();
        if (! $c) {
            return null;
        }
        $c['lineas'] = $this->db->table('comprobante_banco_lineas l')
            ->select("l.*, cc.codigo AS cuenta_codigo, cc.nombre AS cuenta_nombre, t.numero AS cxp_numero, d.numero AS cxp_factura, t.tipo AS cxp_tipo", false)
            ->join('cont_cuentas cc', 'cc.id = l.cuenta_contable_id', 'left')->join('transacciones_proveedor t', 't.id = l.transaccion_id', 'left')->join('documentos_proveedor d', 'd.id = t.documento_id', 'left')
            ->where('l.comprobante_id', $id)->orderBy('l.id')->get()->getResultArray();
        $c['lote'] = $c['lote_id'] ? $this->db->table('lotes_pago')->select('id, numero, estado')->where('id', $c['lote_id'])->get()->getRowArray() : null;
        $cod = $this->db->query('SELECT cb.expira_at, u.nombre AS generado_por_nombre, cb.generado_por, cb.generado_at FROM codigos_baja cb JOIN usuarios u ON u.id = cb.generado_por WHERE cb.comprobante_id = ? AND cb.usado_at IS NULL AND cb.invalidado_at IS NULL AND cb.expira_at > NOW() ORDER BY cb.id DESC LIMIT 1', [$id])->getRowArray();
        $c['codigo_baja'] = $cod ?: null; // código vigente (sin revelar el código)
        $c['pagado_por_nombre'] = $c['pagado_por'] ? $this->db->table('usuarios')->select('nombre')->where('id', $c['pagado_por'])->get()->getRow('nombre') : null;
        $c['empresa'] = $this->db->table('empresa')->select('razon_social, ruc, direccion_matriz')->where('id', 1)->get()->getRowArray();
        $c['asiento'] = $this->db->query("SELECT id, numero FROM cont_asientos WHERE origen_tipo = 'BANCO' AND origen_id = ? AND origen_vigente = 1", [$id])->getRowArray() ?: null;
        $c['cheque'] = $this->db->table('cheques')->select('id, numero, fecha, estado, impresiones')->where('comprobante_id', $id)->get()->getRowArray();
        $c['asiento_compartido'] = false;
        if (! $c['asiento'] && $c['lote_id']) { // egreso pagado en un pago grupal: el asiento es el del lote
            $c['asiento'] = $this->db->query("SELECT id, numero FROM cont_asientos WHERE origen_tipo = 'LOTE' AND origen_id = ? AND origen_vigente = 1", [$c['lote_id']])->getRowArray() ?: null;
            $c['asiento_compartido'] = $c['asiento'] !== null;
        }
        if ($c['asiento']) {
            $c['asiento']['lineas'] = $this->db->table('cont_asiento_lineas l')->select('cc.codigo, cc.nombre, l.detalle, l.debe, l.haber')
                ->join('cont_cuentas cc', 'cc.id = l.cuenta_id')->where('l.asiento_id', $c['asiento']['id'])->orderBy('l.id')->get()->getResultArray();
        }

        return $c;
    }

    /** @return array{items: list<array>, total: int} filtros: tipo (uno o varios separados por coma), estado, q, desde, hasta, cuenta_bancaria_id */
    public function listar(array $f, int $limit, int $offset): array
    {
        $b = $this->db->table('comprobantes_banco c')
            ->select("c.id, c.tipo, c.numero, c.fecha, c.fecha_pago, c.lote_id, c.cuenta_bancaria_id, c.proveedor_id, c.total, c.estado, c.concepto, c.beneficiario, c.referencia, CONCAT(en.nombre, ' ', cb.numero) AS cuenta_bancaria, fp.nombre AS forma_pago", false)
            ->join('cuentas_bancarias cb', 'cb.id = c.cuenta_bancaria_id', 'left')->join('entidades_financieras en', 'en.id = cb.entidad_id', 'left')->join('formas_pago fp', 'fp.codigo = c.forma_pago_codigo', 'left');
        if (! empty($f['tipo'])) {
            $b->whereIn('c.tipo', array_values(array_intersect(array_keys(self::TIPOS), explode(',', (string) $f['tipo']))) ?: ['-']);
        }
        if (! empty($f['estado'])) {
            $b->where('c.estado', $f['estado']);
        }
        if (! empty($f['sin_lote'])) {
            $b->where('c.lote_id IS NULL', null, false);
        }
        if (! empty($f['cuenta_bancaria_id'])) {
            $b->where('c.cuenta_bancaria_id', (int) $f['cuenta_bancaria_id']);
        }
        if (! empty($f['desde'])) {
            $b->where('c.fecha >=', $f['desde']);
        }
        if (! empty($f['hasta'])) {
            $b->where('c.fecha <=', $f['hasta']);
        }
        if (! empty($f['q'])) {
            $b->groupStart()->like('c.numero', $f['q'])->orLike('c.concepto', $f['q'])->orLike('c.beneficiario', $f['q'])->orLike('c.referencia', $f['q'])->groupEnd();
        }
        $total = $b->countAllResults(false);

        return ['items' => $b->orderBy('c.fecha', 'DESC')->orderBy('c.id', 'DESC')->limit($limit, $offset)->get()->getResultArray(), 'total' => $total];
    }

    private function evento(int $transId, ?int $docId, string $accion, string $detalle, array $usuario): void
    {
        $this->db->table('transaccion_eventos')->insert([
            'transaccion_id' => $transId, 'documento_id' => $docId, 'accion' => $accion, 'detalle' => mb_substr($detalle, 0, 500),
            'usuario_id' => $usuario['id'] ?? null, 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** Genera de inmediato el asiento (o el reverso); si la contabilidad no está lista, queda para la próxima corrida. */
    private function alDia(array $usuario): void
    {
        try {
            (new ContabilizacionService())->sincronizar((int) $usuario['id']);
        } catch (\Throwable) {
        }
    }
}
