<?php

namespace App\Controllers\Api\V1;

use App\Libraries\Auth;
use App\Services\TransferenciaService;

/** Transferencias de productos entre establecimientos (con bodega en tránsito y guía de remisión). */
class TransferenciasController extends BaseApi
{
    private function ejecutar(callable $fn, bool $crea = false)
    {
        try {
            $r = $fn();
            \App\Services\EnvioSriService::enSegundoPlano();

            return $crea ? $this->respondCreated($r) : $this->respond($r);
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], $e->getCode() ?: 422);
        }
    }

    /** Establecimiento al que se restringe el usuario (null = ve todo). */
    private function restringidoA(array $u): ?int
    {
        if (Auth::tiene($u, 'admin', 'gerencia') || (Auth::tiene($u, 'supervisor') && Auth::alcance($u) === null)) {
            return null;
        }

        return Auth::tiene($u, 'supervisor') ? Auth::alcance($u) : \App\Services\InventarioService::establecimientoDe($u);
    }

    public function index()
    {
        [$limit, $offset, $pagina] = $this->paginar();
        $u = $this->usuario();
        $g = $this->request->getGet();
        $b = db_connect()->table('transferencias t')
            ->select('t.id, t.numero, t.estado, t.revision, t.fecha_envio, t.fecha_recepcion, t.created_at, t.origen_id, t.destino_id, eo.nombre AS origen, ed.nombre AS destino,
                      (SELECT COUNT(*) FROM transferencia_detalles d WHERE d.transferencia_id = t.id) AS lineas,
                      (SELECT COALESCE(SUM(d.cantidad), 0) FROM transferencia_detalles d WHERE d.transferencia_id = t.id) AS unidades,
                      g.numero AS guia_numero, ce.estado AS guia_estado_sri')
            ->join('establecimientos eo', 'eo.id = t.origen_id')->join('establecimientos ed', 'ed.id = t.destino_id')
            ->join('guias_remision g', 'g.id = t.guia_remision_id', 'left')->join('comprobantes_electronicos ce', 'ce.guia_remision_id = g.id', 'left');
        if (($e = $this->restringidoA($u)) !== null) {
            $b->groupStart()->where('t.origen_id', $e)->orWhere('t.destino_id', $e)->groupEnd();
        }
        if (in_array($g['estado'] ?? '', ['BORRADOR', 'ENVIADA', 'RECIBIDA', 'ANULADA'], true)) {
            $b->where('t.estado', $g['estado']);
        }
        if (in_array($g['revision'] ?? '', ['PENDIENTE', 'ATENDIDA'], true)) {
            $b->where('t.revision', $g['revision']);
        }
        foreach (['origen_id', 'destino_id'] as $c) {
            if (! empty($g[$c])) {
                $b->where("t.{$c}", (int) $g[$c]);
            }
        }
        foreach (['desde' => '>=', 'hasta' => '<='] as $c => $op) {
            if (! empty($g[$c]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $g[$c])) {
                $b->where("DATE(t.created_at) {$op}", $g[$c]);
            }
        }
        if ($q = trim((string) ($g['q'] ?? ''))) {
            $b->groupStart()->like('t.numero', $q)->orLike('g.numero', $q)->groupEnd();
        }
        $total = $b->countAllResults(false);

        return $this->respond(['items' => $b->orderBy('t.id', 'DESC')->limit($limit, $offset)->get()->getResultArray(), 'total' => $total, 'page' => $pagina, 'limit' => $limit]);
    }

    /** Contadores para las notificaciones: por recibir en mi establecimiento y revisiones pendientes de atender. */
    public function pendientes()
    {
        $u = $this->usuario();
        $e = $this->restringidoA($u);
        $db = db_connect();
        $r = $db->table('transferencias')->where('estado', 'ENVIADA');
        $v = $db->table('transferencias')->where('revision', 'PENDIENTE');
        if ($e !== null) {
            $r->where('destino_id', $e);
            $v->groupStart()->where('origen_id', $e)->orWhere('destino_id', $e)->groupEnd();
        }

        return $this->respond([
            'por_recibir' => Auth::tiene($u, 'admin', 'supervisor', 'cajero') ? $r->countAllResults() : 0,
            'revisiones'  => Auth::tiene($u, 'admin', 'supervisor', 'gerencia') ? $v->countAllResults() : 0,
        ]);
    }

    public function show($id = null)
    {
        $t = (new TransferenciaService())->obtener((int) $id);
        if (! $t || ! TransferenciaService::puedeVer($this->usuario(), $t)) {
            return $this->failNotFound('Transferencia no encontrada.');
        }

        return $this->respond($t + ['puede_operar_origen' => TransferenciaService::puedeOperarEn($this->usuario(), (int) $t['origen_id']) && Auth::tiene($this->usuario(), 'admin', 'supervisor'),
            'puede_operar_destino' => TransferenciaService::puedeOperarEn($this->usuario(), (int) $t['destino_id'])]);
    }

    public function create()
    {
        return $this->ejecutar(function () {
            $s = new TransferenciaService();

            return $s->obtener($s->guardar($this->datos(), $this->usuario()));
        }, true);
    }

    public function update($id = null)
    {
        return $this->ejecutar(function () use ($id) {
            $s = new TransferenciaService();

            return $s->obtener($s->guardar($this->datos(), $this->usuario(), (int) $id));
        });
    }

    public function enviar($id = null)
    {
        return $this->ejecutar(fn () => (new TransferenciaService())->enviar((int) $id, $this->datos(), $this->usuario()));
    }

    public function recibir($id = null)
    {
        return $this->ejecutar(fn () => (new TransferenciaService())->recibir((int) $id, $this->datos(), $this->usuario()));
    }

    public function atender($id = null)
    {
        return $this->ejecutar(fn () => (new TransferenciaService())->atender((int) $id, (string) ($this->datos()['nota'] ?? ''), $this->usuario()));
    }

    public function anular($id = null)
    {
        return $this->ejecutar(fn () => (new TransferenciaService())->anular((int) $id, (string) ($this->datos()['motivo'] ?? ''), $this->usuario()));
    }
}
