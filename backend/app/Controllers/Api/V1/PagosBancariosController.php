<?php

namespace App\Controllers\Api\V1;

use App\Libraries\Auth;
use App\Libraries\PagosBancarios;

/** Bandeja única de comprobantes bancarios (transferencias, depósitos, cheques y vouchers) para revisión y futura conciliación. */
class PagosBancariosController extends BaseApi
{
    /** Filtros de alcance del usuario: un supervisor local solo ve su agencia. */
    private function alcance(array $f): array
    {
        if (($a = Auth::alcance($this->usuario())) !== null) {
            $f['establecimiento_id'] = $a;
        }

        return $f;
    }

    /** ?desde= &hasta= &origen=VENTA|PLAN|COBRO &clase=DOCUMENTO|TARJETA &revision=PENDIENTE|REVISADO|OBSERVADO &estado= &cuenta_empresa_id= &q= &page= &limit= &formato=csv */
    public function index()
    {
        $g = $this->request->getGet();
        $f = $this->alcance([
            'desde' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($g['desde'] ?? '')) ? $g['desde'] : date('Y-m-01'),
            'hasta' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($g['hasta'] ?? '')) ? $g['hasta'] : date('Y-m-d'),
            'origen' => $g['origen'] ?? null, 'clase' => $g['clase'] ?? null, 'revision' => $g['revision'] ?? null, 'estado' => $g['estado'] ?? 'REGISTRADO',
            'cuenta_empresa_id' => $g['cuenta_empresa_id'] ?? null, 'q' => $g['q'] ?? null, 'conciliado' => $g['conciliado'] ?? null,
        ]);
        if (($g['estado'] ?? null) === 'TODOS') {
            $f['estado'] = null;
        }
        $db = db_connect();
        [$sql, $arg] = PagosBancarios::sql($f);

        if (($g['formato'] ?? '') === 'csv') {
            $filas = $db->query($sql . ' ORDER BY t.fecha, t.origen_id', $arg)->getResultArray();
            $h = fopen('php://temp', 'w+');
            fwrite($h, "\xEF\xBB\xBF");
            fputcsv($h, ['Fecha', 'Origen', 'Referencia', 'Cliente', 'Clase', 'Tipo documento', 'Número', 'Voucher', 'Forma de pago', 'Entidad origen', 'Cuenta empresa', 'Monto', 'Estado', 'Revisión', 'Nota', 'Usuario'], ';');
            foreach ($filas as $r) {
                fputcsv($h, [$r['fecha'], $r['origen'], $r['referencia'], $r['cliente'], $r['clase'], $r['tipo_documento'], $r['numero_documento'], $r['numero_voucher'], $r['forma_pago'], $r['entidad_origen'], trim(($r['cuenta_numero'] ?? '') . ' ' . ($r['cuenta_alias'] ?? '')), $r['monto'], $r['estado'], $r['revision'], $r['nota'], $r['usuario']], ';');
            }
            rewind($h);
            $out = stream_get_contents($h);
            fclose($h);

            return $this->response->setContentType('text/csv; charset=utf-8')->setHeader('Content-Disposition', 'attachment; filename="comprobantes-bancarios.csv"')->setBody($out);
        }

        [$limit, $offset, $pagina] = $this->paginar(100);
        $r = $db->query("SELECT COUNT(*) n, COALESCE(SUM(x.monto), 0) monto, COALESCE(SUM(x.revision = 'PENDIENTE'), 0) pendientes, COALESCE(SUM(x.revision = 'REVISADO'), 0) revisados, COALESCE(SUM(x.revision = 'OBSERVADO'), 0) observados FROM ({$sql}) x", $arg)->getRowArray();
        $items = $db->query($sql . ' ORDER BY t.fecha DESC, t.origen_id DESC LIMIT ? OFFSET ?', array_merge($arg, [$limit, $offset]))->getResultArray();
        foreach ($items as &$i) {
            $i['tiene_comprobante'] = (bool) $i['tiene_comprobante'];
        }

        return $this->respond(['items' => $items, 'total' => (int) $r['n'], 'page' => $pagina, 'limit' => $limit,
            'resumen' => ['monto' => round((float) $r['monto'], 2), 'pendientes' => (int) $r['pendientes'], 'revisados' => (int) $r['revisados'], 'observados' => (int) $r['observados']]]);
    }

    /** Marca documentos como REVISADO / OBSERVADO (o vuelve a PENDIENTE): { claves: [], estado, nota? } */
    public function revisar()
    {
        $d = $this->datos();
        $estado = (string) ($d['estado'] ?? '');
        $claves = array_values(array_unique(array_filter(array_map('strval', (array) ($d['claves'] ?? [])))));
        if (! in_array($estado, ['PENDIENTE', 'REVISADO', 'OBSERVADO'], true) || ! $claves || count($claves) > 200) {
            return $this->errorValidacion(['claves' => 'Seleccione de 1 a 200 comprobantes y el estado de revisión.']);
        }
        $nota = mb_substr(trim((string) ($d['nota'] ?? '')), 0, 300) ?: null;
        if ($estado === 'OBSERVADO' && ! $nota) {
            return $this->errorValidacion(['nota' => 'Indique la observación del comprobante.']);
        }
        $db = db_connect();
        // Solo los documentos visibles para el usuario (alcance de agencia)
        [$sql, $arg] = PagosBancarios::sql($this->alcance(['estado' => 'REGISTRADO']));
        $validas = array_column($db->query("SELECT DISTINCT x.clave FROM ({$sql}) x WHERE x.clave IN (" . implode(',', array_fill(0, count($claves), '?')) . ')', array_merge($arg, $claves))->getResultArray(), 'clave');
        $ahora = date('Y-m-d H:i:s');
        $db->transStart();
        foreach ($validas as $c) {
            $db->table('pagos_bancarios_rev')->where('clave', $c)->delete();
            if ($estado !== 'PENDIENTE') {
                $db->table('pagos_bancarios_rev')->insert(['clave' => $c, 'estado' => $estado, 'nota' => $nota, 'revisado_por' => $this->usuario()['id'], 'revisado_at' => $ahora, 'created_at' => $ahora, 'updated_at' => $ahora]);
            }
        }
        $db->transComplete();

        return $this->respond(['actualizados' => count($validas)]);
    }

    /** ¿El usuario puede operar el pago? Supervisor local: su agencia; cajero: solo los que registró. */
    private function permitido(array $p): bool
    {
        $u = $this->usuario();
        if (Auth::fueraDeAlcance($u, $p['establecimiento_id'] ?? 0)) {
            return false;
        }

        return ! Auth::limitadoAPropias($u, 'cajero') || (int) ($p['usuario_id'] ?? 0) === (int) $u['id'];
    }

    public function ver($origen = null, $id = null)
    {
        $p = PagosBancarios::pago((string) $origen, (int) $id);
        if (! $p || ! $this->permitido($p) || ! $p['comprobante'] || str_contains($p['comprobante'], '..') || ! is_file($ruta = WRITEPATH . 'uploads/' . $p['comprobante'])) {
            return $this->failNotFound('Sin comprobante.');
        }

        return $this->response->setContentType(mime_content_type($ruta) ?: 'application/octet-stream')->setHeader('Content-Disposition', 'inline')->setBody(file_get_contents($ruta));
    }

    /** Sube o reemplaza la imagen del comprobante (JPG, PNG, WebP o PDF de hasta 6 MB). En un cobro repartido se aplica a todo el lote. */
    public function subir($origen = null, $id = null)
    {
        $p = PagosBancarios::pago((string) $origen, (int) $id);
        if (! $p || ! $this->permitido($p)) {
            return $this->failNotFound('Pago no encontrado o sin documento bancario.');
        }
        $f = $this->request->getFile('archivo');
        if (! $f || ! $f->isValid() || $f->hasMoved()) {
            return $this->errorValidacion(['archivo' => 'Seleccione la imagen del comprobante.']);
        }
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'][$f->getMimeType()] ?? null;
        if (! $ext || $f->getSize() > 6 * 1024 * 1024) {
            return $this->errorValidacion(['archivo' => 'El comprobante debe ser JPG, PNG, WebP o PDF de máximo 6 MB.']);
        }
        $carpeta = 'comprobantes/' . $p['anio'];
        $nombre  = strtolower((string) $origen) . "{$p['id']}-" . bin2hex(random_bytes(4)) . ".{$ext}";
        $f->move(WRITEPATH . "uploads/{$carpeta}", $nombre, true);
        if ($p['comprobante'] && ! str_contains($p['comprobante'], '..')) {
            @unlink(WRITEPATH . 'uploads/' . $p['comprobante']);
        }
        $b = db_connect()->table($p['_tabla']);
        $origen === 'COBRO' && $p['lote'] ? $b->where('lote', $p['lote']) : $b->where('id', $p['id']);
        $b->update(['comprobante' => "{$carpeta}/{$nombre}"] + ($origen === 'VENTA' ? [] : ['updated_at' => date('Y-m-d H:i:s')])); // updated_at: la sincronización detecta el cambio

        return $this->respond(['mensaje' => 'Comprobante guardado.']);
    }
}
