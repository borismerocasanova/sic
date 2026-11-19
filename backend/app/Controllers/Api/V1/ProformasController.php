<?php

namespace App\Controllers\Api\V1;

use App\Services\DocumentoVenta;
use App\Services\ProformaService;

class ProformasController extends BaseApi
{
    private function servicio(): ProformaService
    {
        return new ProformaService();
    }

    /** Ejecuta una acción de negocio traduciendo \DomainException al código HTTP correspondiente. */
    private function ejecutar(callable $accion, int $ok = 200)
    {
        try {
            return $this->respond($accion(), $ok);
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], $e->getCode() ?: 422);
        }
    }

    public function index()
    {
        [$limit, $offset, $pagina] = $this->paginar();
        $u = $this->usuario();
        $b = db_connect()->table('proformas pf')
            ->select("o.numero AS orden_numero, o.id AS orden_id, o.estado AS orden_estado, pf.id, pf.numero, pf.fecha, pf.valida_hasta, pf.estado, pf.importe_total, c.razon_social AS cliente, u.nombre AS vendedor, (pf.estado = 'ABIERTA' AND pf.valida_hasta < CURDATE()) AS vencida")
            ->join('clientes c', 'c.id = pf.cliente_id')->join('usuarios u', 'u.id = pf.usuario_id')
            ->join('ordenes_venta o', 'o.proforma_id = pf.id', 'left');
        if (\App\Libraries\Auth::limitadoAPropias($u, 'vendedor')) {
            $b->where('pf.usuario_id', $u['id']);
        }
        \App\Libraries\Auth::acotar($b, $u, 'pf.establecimiento_id'); // supervisor local: solo su agencia
        if ($e = $this->request->getGet('estado')) {
            if ($e === 'VENCIDA') {
                $b->where('pf.estado', 'ABIERTA')->where('pf.valida_hasta <', date('Y-m-d'));
            } elseif ($e === 'ABIERTA') {
                $b->where('pf.estado', 'ABIERTA')->where('pf.valida_hasta >=', date('Y-m-d'));
            } elseif (in_array($e, ['CON_ORDEN', 'CONVERTIDA', 'ANULADA'], true)) {
                $b->where('pf.estado', $e);
            }
        }
        if ($q = trim((string) $this->request->getGet('q'))) {
            $b->groupStart()->like('pf.numero', $q)->orLike('o.numero', $q)->orLike('c.razon_social', $q)->orLike('c.identificacion', $q)->groupEnd();
        }
        $total = $b->countAllResults(false);

        return $this->respond(['items' => $b->orderBy('pf.id', 'DESC')->limit($limit, $offset)->get()->getResultArray(), 'total' => $total, 'page' => $pagina, 'limit' => $limit]);
    }

    public function show($id = null)
    {
        return $this->ejecutar(function () use ($id) {
            $s = $this->servicio();
            $p = $s->obtener((int) $id);
            if (! $p) {
                throw new \DomainException('Proforma no encontrada.', 404);
            }
            $s->verificarAcceso($p, $this->usuario());

            return $p;
        });
    }

    public function create()
    {
        return $this->ejecutar(fn () => $this->servicio()->guardar($this->datos(), $this->usuario()), 201);
    }

    public function update($id = null)
    {
        return $this->ejecutar(fn () => $this->servicio()->guardar($this->datos(), $this->usuario(), (int) $id));
    }

    public function anular($id = null)
    {
        return $this->ejecutar(fn () => $this->servicio()->anular((int) $id, $this->usuario()));
    }

    public function generarOrden($id = null)
    {
        return $this->ejecutar(fn () => $this->servicio()->generarOrden((int) $id, $this->usuario(), $this->datos()['observaciones'] ?? null), 201);
    }

    public function anularOrden($ordenId = null)
    {
        return $this->ejecutar(fn () => $this->servicio()->anularOrden((int) $ordenId, $this->usuario()));
    }

    /** Órdenes de venta pendientes de facturar (para elegirlas en el POS). Filtra por número, cliente o vendedor. */
    public function ordenes()
    {
        [$limit, $offset, $pagina] = $this->paginar(50);
        $b = db_connect()->table('ordenes_venta o')
            ->select('o.id, o.numero, o.created_at AS fecha, pf.numero AS proforma, pf.importe_total, c.razon_social AS cliente, c.identificacion, u.nombre AS vendedor')
            ->join('proformas pf', 'pf.id = o.proforma_id')->join('clientes c', 'c.id = pf.cliente_id')->join('usuarios u', 'u.id = pf.usuario_id')
            ->where('o.estado', 'PENDIENTE');
        \App\Libraries\Auth::acotar($b, $this->usuario(), 'pf.establecimiento_id');
        if ($q = trim((string) $this->request->getGet('q'))) {
            $b->groupStart()->like('o.numero', $q)->orLike('pf.numero', $q)->orLike('c.razon_social', $q)->orLike('c.identificacion', $q)->orLike('u.nombre', $q)->groupEnd();
        }
        $total = $b->countAllResults(false);

        return $this->respond(['items' => $b->orderBy('o.id', 'DESC')->limit($limit, $offset)->get()->getResultArray(), 'total' => $total, 'page' => $pagina, 'limit' => $limit]);
    }

    /** Para el POS: trae lo que se va a facturar por el número de la orden (OV-000005) o de su proforma (PF-000012). */
    public function porNumero($numero = null)
    {
        return $this->ejecutar(function () use ($numero) {
            $n = strtoupper(trim((string) $numero));
            if (ctype_digit($n)) { // solo dígitos: se asume número de orden
                $n = 'OV-' . str_pad($n, 6, '0', STR_PAD_LEFT);
            }
            $db  = db_connect();
            $row = str_starts_with($n, 'OV-')
                ? $db->table('ordenes_venta')->select('proforma_id AS id')->where('numero', $n)->get()->getRowArray()
                : $db->table('proformas')->select('id')->where('numero', $n)->get()->getRowArray();
            $p = $row ? $this->servicio()->obtener((int) $row['id']) : null;
            if (! $p) {
                throw new \DomainException('No existe una orden o proforma con ese número.', 404);
            }
            if ($p['estado'] === 'CONVERTIDA') {
                throw new \DomainException("Ya fue facturada ({$p['venta_numero']}).", 409);
            }
            if ($p['estado'] === 'ANULADA') {
                throw new \DomainException('La orden o proforma está anulada.', 409);
            }
            if ($p['estado'] === 'ABIERTA') {
                throw new \DomainException("La proforma {$p['numero']} aún no tiene orden de venta. El vendedor debe generarla para poder facturar.", 409);
            }
            if (\App\Libraries\Auth::limitadoAPropias($this->usuario(), 'cajero')) { // el cajero no necesita (ni debe ver) el piso de negociación
                foreach ($p['detalles'] as &$d) {
                    unset($d['precio_minimo'], $d['precio_minimo_con_iva']);
                }
            }

            return $p;
        });
    }

    public function pdf($id = null)
    {
        $s = $this->servicio();
        $p = $s->obtener((int) $id);
        if (! $p) {
            return $this->failNotFound('Proforma no encontrada.');
        }
        try {
            $s->verificarAcceso($p, $this->usuario());
        } catch (\DomainException) {
            return $this->failNotFound('Proforma no encontrada.');
        }

        return $this->response->setContentType('application/pdf')
            ->setHeader('Content-Disposition', 'inline; filename="proforma-' . $p['numero'] . '.pdf"')
            ->setBody(DocumentoVenta::proformaPdf($p));
    }
}
