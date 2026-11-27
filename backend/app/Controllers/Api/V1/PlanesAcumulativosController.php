<?php

namespace App\Controllers\Api\V1;

use App\Libraries\Auth;
use App\Services\PlanAcumulativoService;

/** Planes acumulativos: acuerdo con abonos; el cliente retira productos con varias facturas contra lo acumulado. Cajero, supervisor y administrador. */
class PlanesAcumulativosController extends BaseApi
{
    public function index()
    {
        [$limit, $offset, $pagina] = $this->paginar();
        $b = db_connect()->table('planes_acumulativos p')
            ->select("p.id, p.numero, p.fecha, p.estado, p.total_referencial, p.vendedor_nombre AS vendedor, c.razon_social AS cliente, c.identificacion, 
                (SELECT COALESCE(SUM(CASE WHEN m.tipo = 'ABONO' THEN m.monto ELSE -m.monto END), 0) FROM plan_movimientos m WHERE m.plan_id = p.id AND m.estado = 'REGISTRADO') AS acumulado,
                (SELECT COALESCE(SUM(vp.total), 0) FROM venta_pagos vp JOIN ventas v ON v.id = vp.venta_id WHERE v.plan_id = p.id AND v.estado = 'EMITIDA' AND vp.plan_abono_id IS NOT NULL) AS aplicado,
                (SELECT COUNT(*) FROM ventas v WHERE v.plan_id = p.id AND v.estado = 'EMITIDA') AS num_facturas", false)
            ->join('clientes c', 'c.id = p.cliente_id');
        \App\Libraries\Auth::acotar($b, $this->usuario(), 'p.establecimiento_id'); // supervisor local: solo los planes de su agencia
        if ($e = $this->request->getGet('estado')) {
            $b->where('p.estado', $e);
        }
        if ($q = trim((string) $this->request->getGet('q'))) {
            $b->groupStart()->like('p.numero', $q)->orLike('c.razon_social', $q)->orLike('c.identificacion', $q)->orLike('p.vendedor_nombre', $q)->groupEnd();
        }
        $total = $b->countAllResults(false);

        return $this->respond(['items' => $b->orderBy('p.id', 'DESC')->limit($limit, $offset)->get()->getResultArray(), 'total' => $total, 'page' => $pagina, 'limit' => $limit]);
    }

    /** ¿El plan es de otra agencia que la del supervisor local? */
    private function fuera($id): bool
    {
        return \App\Libraries\Auth::fueraDeAlcanceDoc($this->usuario(), 'planes_acumulativos', $id, 'establecimiento_id', true);
    }

    public function show($id = null)
    {
        if ($this->fuera($id)) {
            return $this->failNotFound('Plan no encontrado.');
        }
        $p = (new PlanAcumulativoService())->obtener((int) $id);

        return $p ? $this->respond($p) : $this->failNotFound('Plan no encontrado.');
    }

    private function ejecutar(callable $f, int $exito = 200)
    {
        try {
            $r = $f();
            \App\Services\EnvioSriService::enSegundoPlano();

            return $this->respond($r, $exito);
        } catch (\App\Services\CreditoException $e) {
            return $this->respond(['mensaje' => $e->getMessage(), 'codigo' => 'CREDITO_AUTORIZACION'], 409);
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], $e->getCode() ?: 422);
        }
    }

    public function create()
    {
        $d = $this->datos();
        if (! $this->validateData($d, ['cliente_id' => 'required|is_natural_no_zero', 'observaciones' => 'permit_empty|max_length[300]'])) {
            return $this->errorValidacion($this->validator->getErrors());
        }

        return $this->ejecutar(fn () => ['id' => (new PlanAcumulativoService())->crear($d, $this->usuario())], 201);
    }

    public function abonar($id = null)
    {
        if ($this->fuera($id)) {
            return $this->failNotFound('Plan no encontrado.');
        }
        return $this->ejecutar(fn () => (new PlanAcumulativoService())->abonar((int) $id, $this->datos(), $this->usuario()), 201);
    }

    public function anularAbono($id = null, $movId = null)
    {
        if ($this->fuera($id)) {
            return $this->failNotFound('Plan no encontrado.');
        }
        return $this->ejecutar(fn () => (new PlanAcumulativoService())->anularAbono((int) $id, (int) $movId));
    }

    public function facturar($id = null)
    {
        if ($this->fuera($id)) {
            return $this->failNotFound('Plan no encontrado.');
        }
        set_time_limit(60);

        return $this->ejecutar(fn () => (new PlanAcumulativoService())->facturar((int) $id, $this->datos(), $this->usuario()), 201);
    }

    // ------------------------------------------------------------------ comprobante bancario y recibo de cada abono
    private function movimiento($planId, $movId): ?array
    {
        return db_connect()->table('plan_movimientos')->where(['id' => (int) $movId, 'plan_id' => (int) $planId, 'tipo' => 'ABONO'])->get()->getRowArray();
    }

    public function subirComprobante($id = null, $movId = null)
    {
        if ($this->fuera($id)) {
            return $this->failNotFound('Plan no encontrado.');
        }
        $m = $this->movimiento($id, $movId);
        if (! $m || ! $m['numero_documento']) {
            return $this->failNotFound('Abono no encontrado o sin documento bancario.');
        }
        $f = $this->request->getFile('archivo');
        if (! $f || ! $f->isValid() || $f->hasMoved()) {
            return $this->errorValidacion(['archivo' => 'Seleccione la imagen del comprobante.']);
        }
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'][$f->getMimeType()] ?? null;
        if (! $ext || $f->getSize() > 6 * 1024 * 1024) {
            return $this->errorValidacion(['archivo' => 'El comprobante debe ser JPG, PNG, WebP o PDF de máximo 6 MB.']);
        }
        $carpeta = 'comprobantes/' . $m['anio'];
        $nombre  = "abono{$m['id']}-" . bin2hex(random_bytes(4)) . ".{$ext}";
        $f->move(WRITEPATH . "uploads/{$carpeta}", $nombre, true);
        if ($m['comprobante'] && ! str_contains($m['comprobante'], '..')) {
            @unlink(WRITEPATH . 'uploads/' . $m['comprobante']);
        }
        db_connect()->table('plan_movimientos')->where('id', $m['id'])->update(['comprobante' => "{$carpeta}/{$nombre}", 'updated_at' => date('Y-m-d H:i:s')]);

        return $this->respond(['mensaje' => 'Comprobante guardado.']);
    }

    public function verComprobante($id = null, $movId = null)
    {
        if ($this->fuera($id)) {
            return $this->failNotFound('Plan no encontrado.');
        }
        $m    = $this->movimiento($id, $movId);
        $ruta = $m && $m['comprobante'] && ! str_contains($m['comprobante'], '..') ? WRITEPATH . 'uploads/' . $m['comprobante'] : null;
        if (! $ruta || ! is_file($ruta)) {
            return $this->failNotFound('Sin comprobante.');
        }

        return $this->response->setContentType(mime_content_type($ruta) ?: 'application/octet-stream')->setHeader('Content-Disposition', 'inline')->setBody(file_get_contents($ruta));
    }

    /** Recibo tipo ticket de un abono (HTML para imprimir). */
    public function recibo($id = null, $movId = null)
    {
        if ($this->fuera($id)) {
            return $this->failNotFound('Plan no encontrado.');
        }
        $db = db_connect();
        $m  = $db->table('plan_movimientos m')->select('m.*, fp.nombre AS forma, u.nombre AS usuario')->join('formas_pago fp', 'fp.codigo = m.forma_pago_codigo')->join('usuarios u', 'u.id = m.usuario_id')
            ->where(['m.id' => (int) $movId, 'm.plan_id' => (int) $id])->get()->getRowArray();
        $plan = (new PlanAcumulativoService())->obtener((int) $id);
        if (! $m || ! $plan) {
            return $this->failNotFound('Abono no encontrado.');
        }
        // Saldo acumulado hasta este abono (inclusive)
        $hasta = (float) $db->query("SELECT COALESCE(SUM(CASE WHEN tipo = 'ABONO' THEN monto ELSE -monto END),0) s FROM plan_movimientos WHERE plan_id = ? AND estado = 'REGISTRADO' AND id <= ?", [(int) $id, (int) $movId])->getRowArray()['s'];
        $punto = $db->table('sesiones_caja sc')->select('e.nombre_comercial, e.nombre, e.direccion, e.telefono')->join('puntos_emision pe', 'pe.id = sc.punto_emision_id')->join('establecimientos e', 'e.id = pe.establecimiento_id')->where('sc.id', $m['sesion_caja_id'])->get()->getRowArray() ?? [];

        return $this->response->setContentType('text/html')->setBody(view('documentos/abono', [
            'empresa' => $db->table('empresa')->where('id', 1)->get()->getRowArray(), 'est' => $punto, 'plan' => $plan, 'mov' => $m, 'acumulado_hasta' => round($hasta, 2),
        ]));
    }
}
