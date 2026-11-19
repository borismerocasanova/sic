<?php

namespace App\Services;

use App\Libraries\Auth;
use CodeIgniter\Database\BaseConnection;

/**
 * Transferencias de productos entre establecimientos:
 *   BORRADOR → ENVIADA (sale del origen hacia la bodega en tránsito y se emite la guía de remisión) → RECIBIDA (el destino recibe todo lo enviado).
 * Si al recibir lo contado difiere de lo enviado (faltante o sobrante), la transferencia queda con una revisión pendiente que un supervisor atiende.
 * El costo de cada línea es el costo del producto al enviar; no se modifica el costo del producto.
 */
class TransferenciaService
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

    // ------------------------------------------------------------------ permisos
    /** ¿Puede el usuario operar (enviar/recibir) en ese establecimiento? Admin y supervisor global: todos; supervisor local y cajero: el suyo. */
    public static function puedeOperarEn(array $u, int $estId): bool
    {
        if (Auth::tiene($u, 'admin')) {
            return true;
        }
        if (Auth::tiene($u, 'supervisor')) {
            $a = Auth::alcance($u);

            return $a === null || $a === $estId;
        }

        return Auth::tiene($u, 'cajero') && InventarioService::establecimientoDe($u) === $estId;
    }

    /** ¿La transferencia es visible para el usuario? (restringidos: solo si su establecimiento es origen o destino) */
    public static function puedeVer(array $u, array $t): bool
    {
        if (Auth::tiene($u, 'admin', 'gerencia') || (Auth::tiene($u, 'supervisor') && Auth::alcance($u) === null)) {
            return true;
        }
        $e = Auth::tiene($u, 'supervisor') ? Auth::alcance($u) : InventarioService::establecimientoDe($u);

        return $e !== null && in_array($e, [(int) $t['origen_id'], (int) $t['destino_id']], true);
    }

    // ------------------------------------------------------------------ lectura
    public function obtener(int $id): ?array
    {
        $t = $this->db->table('transferencias t')
            ->select('t.*, eo.codigo AS origen_codigo, eo.nombre AS origen, eo.direccion AS origen_direccion, ed.codigo AS destino_codigo, ed.nombre AS destino, ed.direccion AS destino_direccion,
                      u.nombre AS creada_por, ue.nombre AS enviada_por_nombre, ur.nombre AS recibida_por_nombre, ua.nombre AS revision_por_nombre,
                      g.numero AS guia_numero, g.estado AS guia_estado, ce.estado AS guia_estado_sri')
            ->join('establecimientos eo', 'eo.id = t.origen_id')->join('establecimientos ed', 'ed.id = t.destino_id')
            ->join('usuarios u', 'u.id = t.usuario_id', 'left')->join('usuarios ue', 'ue.id = t.enviada_por', 'left')
            ->join('usuarios ur', 'ur.id = t.recibida_por', 'left')->join('usuarios ua', 'ua.id = t.revision_por', 'left')
            ->join('guias_remision g', 'g.id = t.guia_remision_id', 'left')->join('comprobantes_electronicos ce', 'ce.guia_remision_id = g.id', 'left')
            ->where('t.id', $id)->get()->getRowArray();
        if (! $t) {
            return null;
        }
        $t['detalles'] = $this->db->query(
            'SELECT d.id, d.producto_id, p.codigo, p.nombre, d.cantidad, d.cantidad_recibida, d.costo_unitario, ROUND(d.cantidad * d.costo_unitario, 2) AS costo_total,
                    COALESCE((SELECT se.stock FROM stock_establecimiento se WHERE se.producto_id = d.producto_id AND se.establecimiento_id = ?), 0) AS stock_origen
               FROM transferencia_detalles d JOIN productos p ON p.id = d.producto_id WHERE d.transferencia_id = ? ORDER BY d.id',
            [$t['origen_id'], $id]
        )->getResultArray();
        $t['costo_total'] = round(array_sum(array_column($t['detalles'], 'costo_total')), 2);
        $t['con_diferencias'] = (bool) array_filter($t['detalles'], fn ($d) => $d['cantidad_recibida'] !== null && abs((float) $d['cantidad_recibida'] - (float) $d['cantidad']) > 0.00005);

        return $t;
    }

    // ------------------------------------------------------------------ borrador
    /** Crea (o reemplaza el contenido de) un borrador. */
    public function guardar(array $in, array $u, ?int $id = null): int
    {
        $origen  = (int) ($in['origen_id'] ?? 0);
        $destino = (int) ($in['destino_id'] ?? 0);
        if (! $origen || ! $destino) {
            throw self::error('Seleccione el establecimiento de origen y el de destino.');
        }
        if ($origen === $destino) {
            throw self::error('El origen y el destino deben ser distintos.');
        }
        foreach ([$origen, $destino] as $e) {
            if (! $this->db->table('establecimientos')->where(['id' => $e, 'activo' => 1])->countAllResults()) {
                throw self::error('El establecimiento seleccionado no existe o está anulado.');
            }
        }
        if (! self::puedeOperarEn($u, $origen)) {
            throw self::error('Solo puede crear transferencias desde su propio establecimiento.', 403);
        }
        $lineas = [];
        foreach ((array) ($in['lineas'] ?? []) as $l) {
            $pid  = (int) ($l['producto_id'] ?? 0);
            $cant = round((float) ($l['cantidad'] ?? 0), 4);
            if ($pid <= 0 || $cant <= 0) {
                throw self::error('Cada línea necesita un producto y una cantidad mayor a cero.');
            }
            $lineas[$pid] = round(($lineas[$pid] ?? 0) + $cant, 4);
        }
        if (! $lineas) {
            throw self::error('Agregue al menos un producto.');
        }
        foreach (array_keys($lineas) as $pid) {
            $p = $this->db->table('productos')->select('nombre, tipo, activo')->where('id', $pid)->get()->getRowArray();
            if (! $p || $p['tipo'] !== 'BIEN' || ! (int) $p['activo']) {
                throw self::error('Solo se transfieren productos (bienes) activos' . ($p ? ": «{$p['nombre']}» no lo es." : '.'));
            }
        }
        $obs   = mb_substr(trim((string) ($in['observaciones'] ?? '')), 0, 300) ?: null;
        $ahora = date('Y-m-d H:i:s');

        $this->db->transException(true)->transStart();
        try {
            if ($id) {
                $t = $this->db->query('SELECT * FROM transferencias WHERE id = ? FOR UPDATE', [$id])->getRowArray();
                if (! $t) {
                    throw self::error('Transferencia no encontrada.', 404);
                }
                if ($t['estado'] !== 'BORRADOR') {
                    throw self::error('Solo se puede modificar una transferencia en borrador.', 409);
                }
                if (! self::puedeOperarEn($u, (int) $t['origen_id'])) {
                    throw self::error('Transferencia no encontrada.', 404);
                }
                $this->db->table('transferencias')->where('id', $id)->update(['origen_id' => $origen, 'destino_id' => $destino, 'observaciones' => $obs, 'updated_at' => $ahora]);
                $this->db->table('transferencia_detalles')->where('transferencia_id', $id)->delete();
            } else {
                $sig = (int) ($this->db->query("SELECT COALESCE(MAX(CAST(SUBSTRING(numero, 4) AS UNSIGNED)), 0) + 1 AS n FROM transferencias")->getRow()->n ?? 1);
                $this->db->table('transferencias')->insert([
                    'numero' => 'TR-' . str_pad((string) $sig, 6, '0', STR_PAD_LEFT), 'origen_id' => $origen, 'destino_id' => $destino, 'estado' => 'BORRADOR',
                    'observaciones' => $obs, 'usuario_id' => $u['id'], 'created_at' => $ahora, 'updated_at' => $ahora,
                ]);
                $id = (int) $this->db->insertID();
            }
            foreach ($lineas as $pid => $cant) {
                $this->db->table('transferencia_detalles')->insert(['transferencia_id' => $id, 'producto_id' => $pid, 'cantidad' => $cant]);
            }
            $this->db->transComplete();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return $id;
    }

    // ------------------------------------------------------------------ envío
    /**
     * Despacha: el stock sale del origen hacia la bodega en tránsito y se emite la guía de remisión (que se envía al SRI en segundo plano).
     *
     * @param array $in transportista{tipo_identificacion, identificacion, razon_social} | transportista_id, placa, fecha_ini_transporte, fecha_fin_transporte, ruta?
     */
    public function enviar(int $id, array $in, array $u): array
    {
        $this->db->transException(true)->transStart();
        try {
            $t = $this->db->query('SELECT * FROM transferencias WHERE id = ? FOR UPDATE', [$id])->getRowArray();
            if (! $t || ! self::puedeOperarEn($u, (int) $t['origen_id'])) {
                throw self::error('Transferencia no encontrada.', 404);
            }
            if ($t['estado'] !== 'BORRADOR') {
                throw self::error('Solo se puede enviar una transferencia en borrador.', 409);
            }
            $ids = array_map('intval', array_column($this->db->table('transferencia_detalles')->select('producto_id')->where('transferencia_id', $id)->get()->getResultArray(), 'producto_id'));
            if (! $ids) {
                throw self::error('La transferencia no tiene productos.');
            }
            sort($ids);
            $this->db->query('SELECT id FROM productos WHERE id IN (' . implode(',', $ids) . ') ORDER BY id FOR UPDATE'); // bloqueo en orden para evitar bloqueos cruzados

            $origen  = $this->db->table('establecimientos')->where('id', $t['origen_id'])->get()->getRowArray();
            $destino = $this->db->table('establecimientos')->where('id', $t['destino_id'])->get()->getRowArray();
            if (! (int) $destino['activo'] || ! (int) $origen['activo']) {
                throw self::error('El origen o el destino está anulado.', 409);
            }
            $permiteNegativo = (int) $origen['permite_venta_sin_stock'] === 1;
            $detalles = $this->db->query('SELECT d.id, d.producto_id, d.cantidad, p.codigo, p.nombre, p.costo FROM transferencia_detalles d JOIN productos p ON p.id = d.producto_id WHERE d.transferencia_id = ? ORDER BY d.id', [$id])->getResultArray();
            foreach ($detalles as $d) {
                $disp = InventarioService::disponible((int) $d['producto_id'], (int) $t['origen_id']);
                if (! $permiteNegativo && (float) $d['cantidad'] > $disp + 0.00005) {
                    throw self::error("«{$d['nombre']}»: en {$origen['nombre']} hay {$disp} y se quiere enviar {$d['cantidad']}.", 409);
                }
            }

            // Guía de remisión (traslado entre establecimientos de la misma empresa)
            $emp = $this->db->table('empresa')->where('id', 1)->get()->getRowArray();
            $guia = (new GuiaRemisionService())->emitirEnTransaccion([
                'establecimiento_id' => (int) $t['origen_id'], 'transferencia_id' => $id,
                'dir_partida' => $origen['direccion'], 'motivo_traslado' => 'Traslado entre establecimientos', 'ruta' => $in['ruta'] ?? null,
                'cod_estab_destino' => $destino['codigo'], 'fecha_ini_transporte' => $in['fecha_ini_transporte'] ?? date('Y-m-d'), 'fecha_fin_transporte' => $in['fecha_fin_transporte'] ?? null,
                'placa' => $in['placa'] ?? '', 'transportista' => $in['transportista'] ?? [], 'transportista_id' => $in['transportista_id'] ?? null,
                'destinatario' => ['identificacion' => $emp['ruc'] ?? '', 'razon_social' => $emp['razon_social'] ?? '', 'direccion' => $destino['direccion']],
                'lineas' => array_map(fn ($d) => ['producto_id' => (int) $d['producto_id'], 'codigo' => $d['codigo'], 'descripcion' => $d['nombre'], 'cantidad' => (float) $d['cantidad']], $detalles),
            ], $u);

            foreach ($detalles as $d) {
                InventarioService::salidaTransferencia((int) $d['producto_id'], (int) $t['origen_id'], (float) $d['cantidad'], $id, (int) $u['id']);
                InventarioService::entradaTransito((int) $d['producto_id'], (int) $t['destino_id'], (float) $d['cantidad'], $id, (int) $u['id']);
                $this->db->table('transferencia_detalles')->where('id', $d['id'])->update(['costo_unitario' => (float) $d['costo']]);
            }
            $ahora = date('Y-m-d H:i:s');
            $this->db->table('transferencias')->where('id', $id)->update(['estado' => 'ENVIADA', 'guia_remision_id' => $guia, 'enviada_por' => $u['id'], 'fecha_envio' => $ahora, 'updated_at' => $ahora]);
            $this->db->transComplete();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return $this->obtener($id);
    }

    // ------------------------------------------------------------------ recepción
    /**
     * El destino recibe TODO lo enviado (el stock sube por la cantidad enviada). Lo contado se registra; si difiere
     * (faltante o sobrante) —o si el receptor lo pide— queda una revisión pendiente para un supervisor.
     *
     * @param array $in lineas[{producto_id, cantidad_recibida}], observaciones?, solicitar_revision?
     */
    public function recibir(int $id, array $in, array $u): array
    {
        $this->db->transException(true)->transStart();
        try {
            $t = $this->db->query('SELECT * FROM transferencias WHERE id = ? FOR UPDATE', [$id])->getRowArray();
            if (! $t || ! self::puedeOperarEn($u, (int) $t['destino_id'])) {
                throw self::error('Transferencia no encontrada.', 404);
            }
            if ($t['estado'] !== 'ENVIADA') {
                throw self::error($t['estado'] === 'RECIBIDA' ? 'La transferencia ya fue recibida.' : 'Solo se recibe una transferencia enviada.', 409);
            }
            $contado = [];
            foreach ((array) ($in['lineas'] ?? []) as $l) {
                $c = round((float) ($l['cantidad_recibida'] ?? -1), 4);
                if ($c < 0) {
                    throw self::error('La cantidad recibida no puede ser negativa.');
                }
                $contado[(int) ($l['producto_id'] ?? 0)] = $c;
            }
            $detalles = $this->db->table('transferencia_detalles')->where('transferencia_id', $id)->orderBy('producto_id')->get()->getResultArray();
            $ids = array_map(fn ($d) => (int) $d['producto_id'], $detalles);
            $this->db->query('SELECT id FROM productos WHERE id IN (' . implode(',', $ids) . ') ORDER BY id FOR UPDATE');

            $hayDiferencia = false;
            foreach ($detalles as $d) {
                if (abs(($contado[(int) $d['producto_id']] ?? (float) $d['cantidad']) - (float) $d['cantidad']) > 0.00005) { // sin dato: se asume completo
                    $hayDiferencia = true;
                }
            }
            $obs = mb_substr(trim((string) ($in['observaciones'] ?? '')), 0, 300) ?: null;
            if ($hayDiferencia && $obs === null) {
                throw self::error('Hay diferencias entre lo enviado y lo contado: explique en las observaciones qué ocurrió.');
            }
            foreach ($detalles as $d) {
                $pid = (int) $d['producto_id'];
                $this->db->table('transferencia_detalles')->where('id', $d['id'])->update(['cantidad_recibida' => $contado[$pid] ?? (float) $d['cantidad']]);
                InventarioService::salidaTransito($pid, (float) $d['cantidad'], $id, (int) $u['id']);
                InventarioService::ingresar($pid, (int) $t['destino_id'], (float) $d['cantidad'], 'TRANSFERENCIA', $id, (int) $u['id']);
            }
            $revision = ($hayDiferencia || ! empty($in['solicitar_revision'])) ? 'PENDIENTE' : 'NINGUNA';
            $ahora = date('Y-m-d H:i:s');
            $this->db->table('transferencias')->where('id', $id)->update([
                'estado' => 'RECIBIDA', 'recibida_por' => $u['id'], 'fecha_recepcion' => $ahora, 'obs_recepcion' => $obs, 'revision' => $revision, 'updated_at' => $ahora,
            ]);
            $this->db->transComplete();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return $this->obtener($id);
    }

    /** Un supervisor registra la atención de una revisión pendiente. */
    public function atender(int $id, string $nota, array $u): array
    {
        $nota = trim($nota);
        if ($nota === '') {
            throw self::error('Indique cómo se atendió la revisión.');
        }
        $t = $this->db->table('transferencias')->where('id', $id)->get()->getRowArray();
        if (! $t || ! self::puedeVer($u, $t)) {
            throw self::error('Transferencia no encontrada.', 404);
        }
        if ($t['revision'] !== 'PENDIENTE') {
            throw self::error('La transferencia no tiene una revisión pendiente.', 409);
        }
        $ahora = date('Y-m-d H:i:s');
        $this->db->table('transferencias')->where('id', $id)->update(['revision' => 'ATENDIDA', 'revision_nota' => mb_substr($nota, 0, 500), 'revision_por' => $u['id'], 'revision_fecha' => $ahora, 'updated_at' => $ahora]);

        return $this->obtener($id);
    }

    // ------------------------------------------------------------------ anulación
    /** Borrador: se anula sin más. Enviada: la mercadería en tránsito vuelve al origen y se anula la guía. Recibida: no se anula. */
    public function anular(int $id, string $motivo, array $u): array
    {
        $motivo = trim($motivo);
        if ($motivo === '') {
            throw self::error('Indique el motivo de la anulación.');
        }
        $this->db->transException(true)->transStart();
        try {
            $t = $this->db->query('SELECT * FROM transferencias WHERE id = ? FOR UPDATE', [$id])->getRowArray();
            if (! $t || ! self::puedeOperarEn($u, (int) $t['origen_id'])) {
                throw self::error('Transferencia no encontrada.', 404);
            }
            if (in_array($t['estado'], ['RECIBIDA', 'ANULADA'], true)) {
                throw self::error($t['estado'] === 'RECIBIDA' ? 'Una transferencia recibida no se puede anular: haga una transferencia de vuelta.' : 'La transferencia ya está anulada.', 409);
            }
            if ($t['estado'] === 'ENVIADA') {
                foreach ($this->db->table('transferencia_detalles')->where('transferencia_id', $id)->orderBy('producto_id')->get()->getResultArray() as $d) {
                    $pid = (int) $d['producto_id'];
                    $this->db->query('SELECT id FROM productos WHERE id = ? FOR UPDATE', [$pid]);
                    InventarioService::salidaTransito($pid, (float) $d['cantidad'], $id, (int) $u['id']);
                    InventarioService::ingresar($pid, (int) $t['origen_id'], (float) $d['cantidad'], 'TRANSFERENCIA', $id, (int) $u['id']);
                }
                if ($t['guia_remision_id']) {
                    (new GuiaRemisionService())->anular((int) $t['guia_remision_id'], "Anulación de la transferencia {$t['numero']}: {$motivo}");
                }
            }
            $ahora = date('Y-m-d H:i:s');
            $this->db->table('transferencias')->where('id', $id)->update(['estado' => 'ANULADA', 'motivo_anulacion' => mb_substr($motivo, 0, 300), 'updated_at' => $ahora]);
            $this->db->transComplete();
        } catch (\Throwable $e) {
            $this->db->transRollback();
            throw $e;
        }

        return $this->obtener($id);
    }
}
