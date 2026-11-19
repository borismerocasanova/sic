<?php

namespace App\Services;

use Dompdf\Dompdf;
use Dompdf\Options;
use Picqer\Barcode\BarcodeGeneratorSVG;

/**
 * Documentos impresos de una factura:
 *  - RIDE (representación impresa del comprobante electrónico) en A4, PDF.
 *  - Recibo tipo ticket de 80 mm, HTML listo para imprimir.
 * Ambos contienen los datos exigidos por la Ficha Técnica del SRI para el RIDE.
 */
class DocumentoVenta
{
    private const ETIQUETA_IVA = ['0' => '0%', '2' => '12%', '3' => '14%', '4' => '15%', '5' => '5%', '10' => '13%'];

    /** Reúne todo lo que necesitan las plantillas; null si la venta no existe. */
    public static function cargar(int $ventaId): ?array
    {
        $db = db_connect();
        $v  = $db->table('ventas')->where('id', $ventaId)->get()->getRowArray();
        if (! $v) {
            return null;
        }
        $est = $db->table('establecimientos')->where('codigo', $v['establecimiento'])->get()->getRowArray() ?? [];
        $ce  = $db->table('comprobantes_electronicos')->where('venta_id', $ventaId)->get()->getRowArray() ?? [];
        $det = $db->table('venta_detalles')->where('venta_id', $ventaId)->orderBy('id')->get()->getResultArray();

        // Marca y modelo van en columnas (se guardan al facturar; las facturas anteriores toman el dato actual del producto).
        // Código de barras y grupo son opcionales (opción de la empresa) y se imprimen bajo la descripción; solo RIDE.
        $empresa = $db->table('empresa')->where('id', 1)->get()->getRowArray();
        $extras  = array_values(array_intersect(explode(',', (string) ($empresa['ride_campos_producto'] ?? '')), ['codigo_barras', 'categoria']));
        $info    = [];
        foreach ($db->table('productos p')->select('p.id, p.modelo, p.codigo_barras, m.nombre AS marca, c.nombre AS categoria')->join('marcas m', 'm.id = p.marca_id', 'left')->join('categorias c', 'c.id = p.categoria_id', 'left')
            ->whereIn('p.id', array_unique(array_column($det, 'producto_id')) ?: [0])->get()->getResultArray() as $r) {
            $info[$r['id']] = $r;
        }
        $etq = ['codigo_barras' => 'Cód. barras', 'categoria' => 'Grupo'];
        foreach ($det as &$d) {
            $p = $info[$d['producto_id']] ?? [];
            if (($d['marca'] ?? null) === null && ($d['modelo'] ?? null) === null) {
                $d['marca']  = $p['marca'] ?? null;
                $d['modelo'] = $p['modelo'] ?? null;
            }
            $d['info_producto'] = implode(' · ', array_map(fn ($c) => "{$etq[$c]}: {$p[$c]}", array_filter($extras, fn ($c) => ! empty($p[$c]))));
        }
        unset($d);

        $doc = [
            'venta'    => $v,
            'empresa'  => $empresa,
            'est'      => $est,
            'cliente'  => $db->table('clientes')->where('id', $v['cliente_id'])->get()->getRowArray(),
            'vendedor' => ($v['vendedor_nombre'] ?? '') ?: ($db->table('usuarios')->select('nombre')->where('id', $v['usuario_id'])->get()->getRow()->nombre ?? ''),
            'ce'       => $ce,
            'detalles' => $det,
            'pagos'    => $db->table('venta_pagos vp')->select("vp.forma_pago_codigo, vp.total, IF(vp.credito = 1, CONCAT('Crédito a ', vp.plazo, ' días'), fp.nombre) AS nombre, vp.tipo_documento, vp.numero_documento, vp.tarjeta_tipo, vp.numero_voucher, vp.tarjeta_lote, bt.nombre AS banco_tarjeta, eo.nombre AS entidad_origen", false)->join('formas_pago fp', 'fp.codigo = vp.forma_pago_codigo')->join('entidades_financieras eo', 'eo.id = vp.entidad_origen_id', 'left')->join('entidades_financieras bt', 'bt.id = vp.banco_tarjeta_id', 'left')->where('vp.venta_id', $ventaId)->get()->getResultArray(),
            'logo'     => self::logoDataUri($est['logo'] ?? null),
            'autorizado' => ($ce['estado'] ?? '') === 'AUTORIZADO',
            'ambiente' => (int) ($ce['ambiente'] ?? 1) === 2 ? 'PRODUCCIÓN' : 'PRUEBAS',
            'barcode'  => ! empty($ce['clave_acceso']) ? self::barcodeDataUri($ce['clave_acceso']) : null,
        ];
        $doc['totales'] = self::totales($det, $v);

        return $doc;
    }

    /** Datos para el RIDE de una nota de crédito; null si no existe. */
    public static function cargarNota(int $notaId): ?array
    {
        $db = db_connect();
        $n  = $db->table('notas_credito')->where('id', $notaId)->get()->getRowArray();
        if (! $n) {
            return null;
        }
        $est = $db->table('establecimientos')->where('codigo', $n['establecimiento'])->get()->getRowArray() ?? [];
        $ce  = $db->table('comprobantes_electronicos')->where('nota_credito_id', $notaId)->get()->getRowArray() ?? [];
        $det = $db->table('nota_credito_detalles')->where('nota_credito_id', $notaId)->orderBy('id')->get()->getResultArray();
        $fac = $db->table('ventas')->select('numero, fecha_emision')->where('id', $n['venta_id'])->get()->getRowArray();

        return [
            'nota' => $n, 'factura' => $fac, 'empresa' => $db->table('empresa')->where('id', 1)->get()->getRowArray(), 'est' => $est,
            'cliente' => $db->table('clientes')->where('id', $n['cliente_id'])->get()->getRowArray(), 'ce' => $ce, 'detalles' => $det,
            'logo' => self::logoDataUri($est['logo'] ?? null), 'autorizado' => ($ce['estado'] ?? '') === 'AUTORIZADO',
            'ambiente' => (int) ($ce['ambiente'] ?? 1) === 2 ? 'PRODUCCIÓN' : 'PRUEBAS',
            'barcode' => ! empty($ce['clave_acceso']) ? self::barcodeDataUri($ce['clave_acceso']) : null,
            'totales' => self::totales($det, ['total_sin_impuestos' => $n['total_sin_impuestos'], 'total_descuento' => array_sum(array_column($det, 'descuento')), 'importe_total' => $n['importe_total']]),
        ];
    }

    /** Datos para el RIDE de una retención; null si no existe. */
    public static function cargarRetencion(int $id): ?array
    {
        $db = db_connect();
        $r  = $db->table('retenciones')->where('id', $id)->get()->getRowArray();
        if (! $r) {
            return null;
        }
        $est = $db->table('establecimientos')->where('codigo', $r['establecimiento'])->get()->getRowArray() ?? [];
        $ce  = $db->table('comprobantes_electronicos')->where('retencion_id', $id)->get()->getRowArray() ?? [];

        return [
            'ret' => $r, 'empresa' => $db->table('empresa')->where('id', 1)->get()->getRowArray(), 'est' => $est,
            'proveedor' => $db->table('proveedores')->where('id', $r['proveedor_id'])->get()->getRowArray(),
            'factura' => $db->table('documentos_proveedor')->select('numero, fecha_emision, tipo_documento')->where('id', $r['documento_id'])->get()->getRowArray(),
            'detalles' => $db->table('retencion_detalles')->where('retencion_id', $id)->orderBy('id')->get()->getResultArray(),
            'ce' => $ce, 'logo' => self::logoDataUri($est['logo'] ?? null), 'autorizado' => ($ce['estado'] ?? '') === 'AUTORIZADO',
            'ambiente' => (int) ($ce['ambiente'] ?? 1) === 2 ? 'PRODUCCIÓN' : 'PRUEBAS',
            'barcode' => ! empty($ce['clave_acceso']) ? self::barcodeDataUri($ce['clave_acceso']) : null,
        ];
    }

    /** Datos para el RIDE de una guía de remisión; null si no existe. */
    public static function cargarGuia(int $id): ?array
    {
        $db = db_connect();
        $g  = $db->table('guias_remision')->where('id', $id)->get()->getRowArray();
        if (! $g) {
            return null;
        }
        $est = $db->table('establecimientos')->where('codigo', $g['establecimiento'])->get()->getRowArray() ?? [];
        $ce  = $db->table('comprobantes_electronicos')->where('guia_remision_id', $id)->get()->getRowArray() ?? [];

        return [
            'guia' => $g, 'empresa' => $db->table('empresa')->where('id', 1)->get()->getRowArray(), 'est' => $est,
            'detalles' => $db->table('guia_remision_detalles')->where('guia_id', $id)->orderBy('id')->get()->getResultArray(),
            'ce' => $ce, 'logo' => self::logoDataUri($est['logo'] ?? null), 'autorizado' => ($ce['estado'] ?? '') === 'AUTORIZADO',
            'ambiente' => (int) ($ce['ambiente'] ?? 1) === 2 ? 'PRODUCCIÓN' : 'PRUEBAS',
            'barcode' => ! empty($ce['clave_acceso']) ? self::barcodeDataUri($ce['clave_acceso']) : null,
        ];
    }

    /** PDF A4 de cualquier vista de documentos. */
    public static function ridePdfVista(string $vista, array $doc): string
    {
        $o = new Options();
        $o->set('isRemoteEnabled', false);
        $o->set('isHtml5ParserEnabled', true);
        $o->set('defaultFont', 'DejaVu Sans');
        foreach (['fontDir', 'fontCache', 'tempDir'] as $k) {
            $o->set($k, WRITEPATH . 'cache/dompdf');
        }
        $pdf = new Dompdf($o);
        $pdf->loadHtml(view($vista, $doc));
        $pdf->setPaper('A4');
        $pdf->render();

        return $pdf->output();
    }

    public static function ridePdfNota(array $doc): string
    {
        $o = new Options();
        $o->set('isRemoteEnabled', false);
        $o->set('isHtml5ParserEnabled', true);
        $o->set('defaultFont', 'DejaVu Sans');
        foreach (['fontDir', 'fontCache', 'tempDir'] as $k) {
            $o->set($k, WRITEPATH . 'cache/dompdf');
        }
        $pdf = new Dompdf($o);
        $pdf->loadHtml(view('documentos/ride_nc', $doc));
        $pdf->setPaper('A4');
        $pdf->render();

        return $pdf->output();
    }

    /** Subtotales por tarifa e IVA por tarifa, con las etiquetas del RIDE. */
    private static function totales(array $detalles, array $venta): array
    {
        $bases = $ivas = [];
        foreach ($detalles as $d) {
            $c = (string) $d['codigo_porcentaje'];
            $bases[$c] = round(($bases[$c] ?? 0) + (float) $d['base_imponible'], 2);
            $ivas[$c]  = round(($ivas[$c] ?? 0) + (float) $d['valor_iva'], 2);
        }
        krsort($bases);
        $sub = $iva = [];
        foreach ($bases as $c => $base) {
            $c   = (string) $c; // las claves numéricas de un arreglo PHP son enteros
            $etq = match ($c) {
                '6' => 'SUBTOTAL NO OBJETO DE IVA',
                '7' => 'SUBTOTAL EXENTO DE IVA',
                default => 'SUBTOTAL ' . (self::ETIQUETA_IVA[$c] ?? "IVA cód. {$c}"),
            };
            $sub[] = [$etq, $base];
            if (isset(self::ETIQUETA_IVA[$c]) && $c !== '0') {
                $iva[] = ['IVA ' . self::ETIQUETA_IVA[$c], $ivas[$c]];
            }
        }

        return [
            'subtotales' => $sub, 'ivas' => $iva,
            'sin_impuestos' => (float) $venta['total_sin_impuestos'], 'descuento' => (float) $venta['total_descuento'],
            'total' => (float) $venta['importe_total'],
        ];
    }

    private static function logoDataUri(?string $archivo): ?string
    {
        $ruta = $archivo ? WRITEPATH . 'uploads/logos/' . basename($archivo) : null;
        if (! $ruta || ! is_file($ruta)) {
            return null;
        }
        $mime = mime_content_type($ruta) ?: 'image/jpeg';
        // Dompdf necesita la extensión GD para PNG/WebP/GIF; sin ella el PDF fallaría. Se omite el logo en lugar de romper el RIDE.
        if (! extension_loaded('gd') && $mime !== 'image/jpeg') {
            log_message('warning', 'RIDE sin logo: falta la extensión PHP GD para incrustar imágenes {mime}.', ['mime' => $mime]);

            return null;
        }

        return "data:{$mime};base64," . base64_encode(file_get_contents($ruta));
    }

    /** Código de barras Code 128 de la clave de acceso, como SVG embebido. */
    private static function barcodeDataUri(string $clave): string
    {
        $svg = (new BarcodeGeneratorSVG())->getBarcode($clave, BarcodeGeneratorSVG::TYPE_CODE_128, 1.2, 46);

        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    // ------------------------------------------------------------------ salidas
    public static function ridePdf(array $doc): string
    {
        $o = new Options();
        $o->set('isRemoteEnabled', false);
        $o->set('isHtml5ParserEnabled', true);
        $o->set('defaultFont', 'DejaVu Sans');
        $o->set('fontDir', WRITEPATH . 'cache/dompdf');
        $o->set('fontCache', WRITEPATH . 'cache/dompdf');
        $o->set('tempDir', WRITEPATH . 'cache/dompdf');
        $pdf = new Dompdf($o);
        $pdf->loadHtml(view('documentos/ride', $doc));
        $pdf->setPaper('A4');
        $pdf->render();

        return $pdf->output();
    }

    /** PDF A4 de una proforma (arreglo devuelto por ProformaService::obtener). */
    public static function proformaPdf(array $p): string
    {
        $db  = db_connect();
        $est = $p['establecimiento_id'] ? ($db->table('establecimientos')->where('id', $p['establecimiento_id'])->get()->getRowArray() ?? []) : [];
        $doc = [
            'p' => $p, 'est' => $est, 'empresa' => $db->table('empresa')->where('id', 1)->get()->getRowArray(),
            'logo' => self::logoDataUri($est['logo'] ?? null),
        ];
        $o = new Options();
        $o->set('isRemoteEnabled', false);
        $o->set('isHtml5ParserEnabled', true);
        $o->set('defaultFont', 'DejaVu Sans');
        foreach (['fontDir', 'fontCache', 'tempDir'] as $k) {
            $o->set($k, WRITEPATH . 'cache/dompdf');
        }
        $pdf = new Dompdf($o);
        $pdf->loadHtml(view('documentos/proforma', $doc));
        $pdf->setPaper('A4');
        $pdf->render();

        return $pdf->output();
    }

    public static function reciboHtml(array $doc): string
    {
        return view('documentos/recibo', $doc);
    }
}
