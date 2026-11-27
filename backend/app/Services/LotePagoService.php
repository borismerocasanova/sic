<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/**
 * Pagos grupales de tesorería. Un lote reúne egresos PENDIENTES de una misma cuenta bancaria para pagarlos juntos (un solo débito en el banco).
 *  - BORRADOR: se agregan y quitan egresos y se descarga el CSV para la banca en línea.
 *  - PAGADO: al confirmar, todos los egresos pasan a PAGADO (se rebajan las cuentas por pagar) y se genera un solo asiento del lote.
 *    Un lote confirmado no se edita; un egreso suyo solo se da de baja con código de baja (el asiento del lote se rehace sin él).
 *  - ANULADO: lote en borrador descartado (sus egresos vuelven a quedar pendientes y libres).
 */
class LotePagoService
{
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

    /** Egresos pendientes, sin lote y de la cuenta bancaria indicada, listos para agrupar. */
    private function egresosElegibles(array $ids, ?int $cuentaId): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (! $ids) {
            throw self::error('Seleccione al menos un egreso.');
        }
        $filas = $this->db->query('SELECT * FROM comprobantes_banco WHERE id IN (' . implode(',', $ids) . ') FOR UPDATE')->getResultArray();
        if (count($filas) !== count($ids)) {
            throw self::error('Algún egreso no existe.', 404);
        }
        foreach ($filas as $c) {
            if ($c['tipo'] !== 'EGRESO' || $c['estado'] !== 'PENDIENTE' || $c['lote_id']) {
                throw self::error("El egreso {$c['numero']} no está pendiente o ya pertenece a un pago grupal.", 409);
            }
            if (! $c['cuenta_bancaria_id']) {
                throw self::error("El egreso {$c['numero']} es en efectivo: se paga individualmente, no en un lote bancario.", 409);
            }
            $cuentaId ??= (int) $c['cuenta_bancaria_id'];
            if ((int) $c['cuenta_bancaria_id'] !== $cuentaId) {
                throw self::error("El egreso {$c['numero']} es de otra cuenta bancaria: un lote es de una sola cuenta.", 409);
            }
        }

        return [$filas, $cuentaId];
    }

    /** @param array $in comprobante_ids: list<int>, cuenta_bancaria_id? */
    public function crear(array $in, array $usuario): array
    {
        $db = $this->db;
        $db->transException(true)->transStart();
        try {
            [$filas, $cuentaId] = $this->egresosElegibles((array) ($in['comprobante_ids'] ?? []), (int) ($in['cuenta_bancaria_id'] ?? 0) ?: null);
            $ahora = date('Y-m-d H:i:s');
            $sec = (int) $db->query('SELECT COALESCE(MAX(secuencia), 0) + 1 AS n FROM lotes_pago FOR UPDATE')->getRow('n');
            $db->table('lotes_pago')->insert(['secuencia' => $sec, 'numero' => 'LP-' . str_pad((string) $sec, 6, '0', STR_PAD_LEFT), 'cuenta_bancaria_id' => $cuentaId, 'estado' => 'BORRADOR', 'usuario_id' => $usuario['id'], 'created_at' => $ahora, 'updated_at' => $ahora]);
            $id = (int) $db->insertID();
            $db->table('comprobantes_banco')->whereIn('id', array_column($filas, 'id'))->update(['lote_id' => $id, 'updated_at' => $ahora]);
            $db->transComplete();
        } catch (\Throwable $e) {
            $db->transRollback();
            throw $e;
        }

        return $this->obtener($id);
    }

    private function bloquear(int $id, string $estado = 'BORRADOR'): array
    {
        $l = $this->db->query('SELECT * FROM lotes_pago WHERE id = ? FOR UPDATE', [$id])->getRowArray();
        if (! $l) {
            throw self::error('Pago grupal no encontrado.', 404);
        }
        if ($l['estado'] !== $estado) {
            throw self::error($estado === 'BORRADOR' ? 'El pago grupal ya fue confirmado o descartado: no se puede modificar.' : 'El pago grupal no está confirmado.', 409);
        }

        return $l;
    }

    public function agregar(int $id, array $ids, array $usuario): array
    {
        $this->db->transException(true)->transStart();
        try {
            $l = $this->bloquear($id);
            [$filas] = $this->egresosElegibles($ids, (int) $l['cuenta_bancaria_id']);
            $this->db->table('comprobantes_banco')->whereIn('id', array_column($filas, 'id'))->update(['lote_id' => $id, 'updated_at' => date('Y-m-d H:i:s')]);
            $this->db->transComplete();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return $this->obtener($id);
    }

    public function quitar(int $id, int $comprobanteId, array $usuario): array
    {
        $this->db->transException(true)->transStart();
        try {
            $this->bloquear($id);
            $this->db->table('comprobantes_banco')->where(['id' => $comprobanteId, 'lote_id' => $id, 'estado' => 'PENDIENTE'])->update(['lote_id' => null, 'updated_at' => date('Y-m-d H:i:s')]);
            $this->db->transComplete();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return $this->obtener($id);
    }

    /** Confirma el pago de todo el lote. `$in`: fecha?, referencia? (N.º de la transferencia masiva o del débito). */
    public function pagar(int $id, array $in, array $usuario): array
    {
        $fecha = (string) ($in['fecha'] ?? date('Y-m-d'));
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha) || ! strtotime($fecha)) {
            throw self::error('Fecha de pago inválida.');
        }
        if ($fecha > date('Y-m-d')) {
            throw self::error('La fecha de pago no puede ser futura.');
        }
        $ref = mb_substr(trim((string) ($in['referencia'] ?? '')), 0, 100) ?: null;
        $db = $this->db;
        $db->transException(true)->transStart();
        try {
            $this->bloquear($id);
            $egresos = $db->query("SELECT * FROM comprobantes_banco WHERE lote_id = ? AND estado = 'PENDIENTE' ORDER BY id FOR UPDATE", [$id])->getResultArray();
            if (! $egresos) {
                throw self::error('El pago grupal no tiene egresos.');
            }
            $svc = new ComprobanteBancoService();
            foreach ($egresos as $c) {
                $svc->aplicarPago($c, $fecha, $ref, $usuario);
            }
            $ahora = date('Y-m-d H:i:s');
            $db->table('lotes_pago')->where('id', $id)->update(['estado' => 'PAGADO', 'fecha' => $fecha, 'referencia' => $ref, 'pagado_por' => $usuario['id'], 'pagado_at' => $ahora, 'updated_at' => $ahora]);
            $db->transComplete();
        } catch (\Throwable $e) {
            $db->transRollback();
            throw $e;
        }
        try {
            (new ContabilizacionService())->sincronizar((int) $usuario['id']);
        } catch (\Throwable) {
        }

        return $this->obtener($id);
    }

    /** Descarta un lote en borrador: sus egresos quedan pendientes y libres. */
    public function descartar(int $id, string $motivo, array $usuario): array
    {
        $this->db->transException(true)->transStart();
        try {
            $this->bloquear($id);
            $ahora = date('Y-m-d H:i:s');
            $this->db->table('comprobantes_banco')->where(['lote_id' => $id, 'estado' => 'PENDIENTE'])->update(['lote_id' => null, 'updated_at' => $ahora]);
            $this->db->table('lotes_pago')->where('id', $id)->update(['estado' => 'ANULADO', 'motivo_anulacion' => mb_substr(trim($motivo), 0, 300) ?: 'Descartado', 'updated_at' => $ahora]);
            $this->db->transComplete();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return $this->obtener($id);
    }

    public function obtener(int $id): ?array
    {
        $l = $this->db->table('lotes_pago l')
            ->select("l.*, u.nombre AS usuario, up.nombre AS pagado_por_nombre, CONCAT(en.nombre, ' · ', cb.tipo_cuenta, ' ', cb.numero) AS cuenta_bancaria", false)
            ->join('usuarios u', 'u.id = l.usuario_id')->join('usuarios up', 'up.id = l.pagado_por', 'left')->join('cuentas_bancarias cb', 'cb.id = l.cuenta_bancaria_id')->join('entidades_financieras en', 'en.id = cb.entidad_id')
            ->where('l.id', $id)->get()->getRowArray();
        if (! $l) {
            return null;
        }
        $l['egresos'] = $this->db->table('comprobantes_banco c')
            ->select('c.id, c.numero, c.fecha, c.total, c.estado, c.concepto, c.beneficiario, c.referencia, c.forma_pago_codigo, ch.id AS cheque_id, ch.numero AS cheque_numero, pr.identificacion AS proveedor_identificacion')
            ->join('cheques ch', "ch.comprobante_id = c.id AND ch.estado = 'EMITIDO'", 'left')
            ->join('proveedores pr', 'pr.id = c.proveedor_id', 'left')->where('c.lote_id', $id)->orderBy('c.id')->get()->getResultArray();
        $vigentes = array_filter($l['egresos'], fn ($e) => in_array($e['estado'], ['PENDIENTE', 'PAGADO'], true));
        $l['total'] = self::r2(array_sum(array_column($vigentes, 'total')));
        $l['asiento'] = $this->db->query("SELECT id, numero FROM cont_asientos WHERE origen_tipo = 'LOTE' AND origen_id = ? AND origen_vigente = 1", [$id])->getRowArray() ?: null;

        return $l;
    }

    /** ?estado= &q= */
    public function listar(array $f, int $limit, int $offset): array
    {
        $b = $this->db->table('lotes_pago l')
            ->select("l.id, l.numero, l.fecha, l.estado, l.referencia, l.created_at, CONCAT(en.nombre, ' ', cb.numero) AS cuenta_bancaria,
                (SELECT COUNT(*) FROM comprobantes_banco c WHERE c.lote_id = l.id AND c.estado IN ('PENDIENTE','PAGADO')) AS egresos,
                (SELECT COALESCE(SUM(c.total), 0) FROM comprobantes_banco c WHERE c.lote_id = l.id AND c.estado IN ('PENDIENTE','PAGADO')) AS total", false)
            ->join('cuentas_bancarias cb', 'cb.id = l.cuenta_bancaria_id')->join('entidades_financieras en', 'en.id = cb.entidad_id');
        if (! empty($f['estado'])) {
            $b->where('l.estado', $f['estado']);
        }
        if (! empty($f['q'])) {
            $b->groupStart()->like('l.numero', $f['q'])->orLike('l.referencia', $f['q'])->groupEnd();
        }
        $total = $b->countAllResults(false);

        return ['items' => $b->orderBy('l.id', 'DESC')->limit($limit, $offset)->get()->getResultArray(), 'total' => $total];
    }

    /** CSV para cargar en la banca en línea: una fila por egreso del lote (separador «;», con BOM para Excel). */
    public function csv(int $id): array
    {
        $l = $this->obtener($id);
        if (! $l) {
            throw self::error('Pago grupal no encontrado.', 404);
        }
        $f = fopen('php://temp', 'w+');
        fwrite($f, "\xEF\xBB\xBF");
        fputcsv($f, ['Egreso', 'Beneficiario', 'Identificación', 'Concepto', 'Valor', 'Referencia'], ';');
        foreach ($l['egresos'] as $e) {
            // los egresos con cheque no van en el archivo del banco: no son transferencias
            if (in_array($e['estado'], ['PENDIENTE', 'PAGADO'], true) && $e['forma_pago_codigo'] !== ChequeService::FORMA) {
                fputcsv($f, [$e['numero'], $e['beneficiario'], $e['proveedor_identificacion'], $e['concepto'], number_format((float) $e['total'], 2, '.', ''), $e['referencia'] ?: $e['numero']], ';');
            }
        }
        rewind($f);
        $out = stream_get_contents($f);
        fclose($f);

        return ['nombre' => $l['numero'], 'contenido' => $out];
    }
}
