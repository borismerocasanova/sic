<?php

namespace App\Libraries\Sri;

/**
 * Lee el XML de una factura electrónica (esquema del SRI) y devuelve sus datos ordenados para mostrarlos.
 * Acepta el comprobante solo o envuelto en el documento «autorizacion» que entrega el SRI.
 */
class LectorFactura
{
    /** @throws \DomainException si no es un XML de factura legible */
    public static function leer(string $xml): array
    {
        $xml = trim(preg_replace('/^\xEF\xBB\xBF/', '', $xml));
        if ($xml === '' || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            throw new \DomainException('El XML está vacío o no es válido.');
        }
        $prev = libxml_use_internal_errors(true);
        $raiz = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (! $raiz) {
            throw new \DomainException('El XML no se puede leer.');
        }

        $auth = null;
        if ($raiz->getName() === 'autorizacion') {
            $auth = ['numero' => (string) $raiz->numeroAutorizacion, 'fecha' => (string) $raiz->fechaAutorizacion, 'estado' => (string) $raiz->estado];
            $inner = trim((string) $raiz->comprobante);
            $prev = libxml_use_internal_errors(true);
            $raiz = $inner !== '' && stripos($inner, '<!DOCTYPE') === false ? simplexml_load_string($inner, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA) : false;
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
            if (! $raiz) {
                throw new \DomainException('El XML autorizado no contiene un comprobante legible.');
            }
        }
        if ($raiz->getName() !== 'factura') {
            throw new \DomainException('El XML no corresponde a una factura.');
        }

        $t  = static fn ($n) => trim((string) $n);
        $n  = static fn ($v) => round((float) $v, 2);
        $i  = $raiz->infoTributaria;
        $f  = $raiz->infoFactura;
        $num = $t($i->estab) . '-' . $t($i->ptoEmi) . '-' . $t($i->secuencial);

        $fecha = $t($f->fechaEmision); // dd/mm/aaaa
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $fecha, $m)) {
            $fecha = "{$m[3]}-{$m[2]}-{$m[1]}";
        }

        $detalles = [];
        foreach ($raiz->detalles->detalle ?? [] as $d) {
            $tarifa = null;
            foreach ($d->impuestos->impuesto ?? [] as $imp) {
                if ($t($imp->codigo) === '2') {
                    $tarifa = (float) $imp->tarifa;
                }
            }
            $detalles[] = [
                'codigo' => $t($d->codigoPrincipal) ?: $t($d->codigoAuxiliar), 'descripcion' => $t($d->descripcion), 'cantidad' => (float) $d->cantidad,
                'precio_unitario' => (float) $d->precioUnitario, 'descuento' => $n($d->descuento), 'total_sin_impuesto' => $n($d->precioTotalSinImpuesto), 'iva_tarifa' => $tarifa,
            ];
        }
        $impuestos = [];
        foreach ($f->totalConImpuestos->totalImpuesto ?? [] as $x) {
            $impuestos[] = ['codigo' => $t($x->codigo), 'codigo_porcentaje' => $t($x->codigoPorcentaje), 'base' => $n($x->baseImponible), 'valor' => $n($x->valor), 'tarifa' => isset($x->tarifa) ? (float) $x->tarifa : null];
        }
        $pagos = [];
        foreach ($f->pagos->pago ?? [] as $p) {
            $pagos[] = ['forma_codigo' => $t($p->formaPago), 'total' => $n($p->total), 'plazo' => $t($p->plazo) !== '' ? (int) $p->plazo : null, 'unidad_tiempo' => $t($p->unidadTiempo) ?: null];
        }
        $adic = [];
        foreach ($raiz->infoAdicional->campoAdicional ?? [] as $c) {
            $adic[] = ['nombre' => $t($c['nombre']), 'valor' => $t($c)];
        }

        return [
            'autorizacion' => $auth, 'clave_acceso' => $t($i->claveAcceso), 'numero' => $num, 'fecha_emision' => $fecha, 'ambiente' => $t($i->ambiente),
            'emisor' => ['ruc' => $t($i->ruc), 'razon_social' => $t($i->razonSocial), 'nombre_comercial' => $t($i->nombreComercial), 'direccion_matriz' => $t($i->dirMatriz), 'direccion_establecimiento' => $t($f->dirEstablecimiento)],
            'comprador' => ['tipo_identificacion' => $t($f->tipoIdentificacionComprador), 'identificacion' => $t($f->identificacionComprador), 'razon_social' => $t($f->razonSocialComprador), 'direccion' => $t($f->direccionComprador)],
            'detalles' => $detalles, 'impuestos' => $impuestos, 'pagos' => $pagos, 'info_adicional' => $adic,
            'totales' => ['sin_impuestos' => $n($f->totalSinImpuestos), 'descuento' => $n($f->totalDescuento), 'propina' => $n($f->propina), 'importe_total' => $n($f->importeTotal)],
        ];
    }
}
