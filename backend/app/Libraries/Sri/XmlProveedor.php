<?php

namespace App\Libraries\Sri;

/** Lee el XML de una factura electrónica de proveedor (autorizada por el SRI, con o sin el sobre «autorizacion»). */
class XmlProveedor
{
    /**
     * @return array{proveedor: array, documento: array, lineas: list<array>}
     */
    public static function leer(string $xml): array
    {
        if ($xml === '' || strlen($xml) > 2 * 1024 * 1024) {
            throw new \DomainException('El archivo XML está vacío o supera los 2 MB.');
        }
        $d = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $d->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (! $ok || ! $d->documentElement) {
            throw new \DomainException('El archivo no es un XML válido.');
        }

        $autorizacion = null;
        $fechaAut = null;
        if ($d->documentElement->nodeName === 'autorizacion') {
            $autorizacion = self::t($d->documentElement, 'numeroAutorizacion');
            $fechaAut = self::t($d->documentElement, 'fechaAutorizacion');
            $inner = self::t($d->documentElement, 'comprobante');
            $d = new \DOMDocument();
            if (! $inner || ! @$d->loadXML($inner, LIBXML_NONET)) {
                throw new \DomainException('El XML autorizado no contiene un comprobante válido.');
            }
        }
        $raiz = $d->documentElement;
        if ($raiz->nodeName !== 'factura') {
            throw new \DomainException('Solo se pueden cargar facturas (el comprobante es de tipo «' . $raiz->nodeName . '»).');
        }

        $it  = $raiz->getElementsByTagName('infoTributaria')->item(0);
        $inf = $raiz->getElementsByTagName('infoFactura')->item(0);
        if (! $it || ! $inf) {
            throw new \DomainException('El XML de la factura está incompleto.');
        }
        $ruc  = self::t($it, 'ruc');
        $f    = \DateTime::createFromFormat('d/m/Y', self::t($inf, 'fechaEmision') ?? '');
        $clave = self::t($it, 'claveAcceso');

        $lineas = [];
        foreach ($raiz->getElementsByTagName('detalle') as $det) {
            $tarifa = 0.0;
            foreach ($det->getElementsByTagName('impuesto') as $imp) {
                if (self::t($imp, 'codigo') === '2') {
                    $tarifa = (float) self::t($imp, 'tarifa');
                }
            }
            $lineas[] = [
                'codigo'          => self::t($det, 'codigoPrincipal') ?? self::t($det, 'codigoInterno'),
                'codigo_auxiliar' => self::t($det, 'codigoAuxiliar'),
                'descripcion'     => self::t($det, 'descripcion'),
                'cantidad'        => (float) self::t($det, 'cantidad'),
                'precio_unitario' => (float) self::t($det, 'precioUnitario'),
                'descuento'       => (float) (self::t($det, 'descuento') ?? 0),
                'tarifa_iva'      => $tarifa,
            ];
        }
        if (! $lineas) {
            throw new \DomainException('La factura no tiene detalles.');
        }

        return [
            'proveedor' => [
                'tipo_identificacion' => strlen((string) $ruc) === 13 ? '04' : '05', 'identificacion' => $ruc,
                'razon_social' => self::t($it, 'razonSocial'), 'nombre_comercial' => self::t($it, 'nombreComercial'), 'direccion' => self::t($it, 'dirMatriz'),
            ],
            'documento' => [
                'tipo_documento' => '01', 'numero' => self::t($it, 'estab') . '-' . self::t($it, 'ptoEmi') . '-' . self::t($it, 'secuencial'),
                'clave_acceso' => $clave && ClaveAcceso::esValida($clave) ? $clave : null, 'numero_autorizacion' => $autorizacion ?: ($clave ?: null),
                'fecha_emision' => $f ? $f->format('Y-m-d') : null, 'fecha_autorizacion' => $fechaAut,
                'total_sin_impuestos' => (float) self::t($inf, 'totalSinImpuestos'), 'total_descuento' => (float) (self::t($inf, 'totalDescuento') ?? 0),
                'importe_total' => (float) self::t($inf, 'importeTotal'),
            ],
            'lineas' => $lineas,
        ];
    }

    private static function t(\DOMNode $n, string $tag): ?string
    {
        $l = $n instanceof \DOMDocument ? $n->getElementsByTagName($tag) : $n->getElementsByTagName($tag);

        return $l->length ? trim($l->item(0)->textContent) : null;
    }
}
