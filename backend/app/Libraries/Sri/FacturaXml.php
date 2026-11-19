<?php

namespace App\Libraries\Sri;

use DOMDocument;
use DOMElement;

/**
 * Genera el XML de factura (esquema v1.1.0 del SRI) SIN FIRMAR.
 * La firma XAdES-BES con el certificado .p12 y el envío SOAP al SRI son la siguiente fase.
 */
class FacturaXml
{
    public const TIPO = '01';

    private DOMDocument $doc;

    /**
     * @param array $empresa  fila de `empresa`
     * @param array $venta    cabecera: establecimiento, punto_emision, secuencial, fecha_emision, totales
     * @param array $cliente  fila de `clientes`
     * @param array $calculo  resultado de CalculadoraVenta::calcular()
     * @param list<array{forma_pago_codigo: string, total: float}> $pagos
     * @param string $establecimientoDireccion dirección del establecimiento emisor
     * @param string|null $nombreComercial nombre comercial (fantasía) del establecimiento
     */
    public function generar(
        array $empresa,
        array $venta,
        array $cliente,
        array $calculo,
        array $pagos,
        string $claveAcceso,
        string $establecimientoDireccion,
        ?string $nombreComercial = null,
    ): string {
        $this->doc = new DOMDocument('1.0', 'UTF-8');
        $this->doc->formatOutput = false;

        $factura = $this->doc->createElement('factura');
        $factura->setAttribute('id', 'comprobante');
        $factura->setAttribute('version', '1.1.0');
        $this->doc->appendChild($factura);

        // --- infoTributaria
        $it = $this->el($factura, 'infoTributaria');
        $this->el($it, 'ambiente', (string) $empresa['ambiente']);
        $this->el($it, 'tipoEmision', (string) $empresa['tipo_emision']);
        $this->el($it, 'razonSocial', $empresa['razon_social']);
        if (! empty($nombreComercial)) { // nombre de fantasía del establecimiento emisor
            $this->el($it, 'nombreComercial', $nombreComercial);
        }
        $this->el($it, 'ruc', $empresa['ruc']);
        $this->el($it, 'claveAcceso', $claveAcceso);
        $this->el($it, 'codDoc', self::TIPO);
        $this->el($it, 'estab', $venta['establecimiento']);
        $this->el($it, 'ptoEmi', $venta['punto_emision']);
        $this->el($it, 'secuencial', $venta['secuencial']);
        $this->el($it, 'dirMatriz', $empresa['direccion_matriz']);
        if ($empresa['regimen'] === 'RIMPE_EMPRENDEDOR') {
            $this->el($it, 'contribuyenteRimpe', 'CONTRIBUYENTE RÉGIMEN RIMPE');
        } elseif ($empresa['regimen'] === 'RIMPE_NEGOCIO_POPULAR') {
            $this->el($it, 'contribuyenteRimpe', 'CONTRIBUYENTE NEGOCIO POPULAR - RÉGIMEN RIMPE');
        }
        if (! empty($empresa['agente_retencion'])) {
            $this->el($it, 'agenteRetencion', $empresa['agente_retencion']);
        }

        // --- infoFactura
        $inf = $this->el($factura, 'infoFactura');
        $this->el($inf, 'fechaEmision', date('d/m/Y', strtotime($venta['fecha_emision'])));
        $this->el($inf, 'dirEstablecimiento', $establecimientoDireccion);
        if (! empty($empresa['contribuyente_especial'])) {
            $this->el($inf, 'contribuyenteEspecial', $empresa['contribuyente_especial']);
        }
        $this->el($inf, 'obligadoContabilidad', $empresa['obligado_contabilidad'] ? 'SI' : 'NO');
        $this->el($inf, 'tipoIdentificacionComprador', $cliente['tipo_identificacion']);
        $this->el($inf, 'razonSocialComprador', $cliente['razon_social']);
        $this->el($inf, 'identificacionComprador', $cliente['identificacion']);
        if (! empty($cliente['direccion'])) {
            $this->el($inf, 'direccionComprador', $cliente['direccion']);
        }
        $this->el($inf, 'totalSinImpuestos', $this->n($calculo['total_sin_impuestos']));
        $this->el($inf, 'totalDescuento', $this->n($calculo['total_descuento']));

        $tci = $this->el($inf, 'totalConImpuestos');
        foreach ($calculo['impuestos'] as $imp) {
            $ti = $this->el($tci, 'totalImpuesto');
            $this->el($ti, 'codigo', $imp['codigo']);
            $this->el($ti, 'codigoPorcentaje', $imp['codigo_porcentaje']);
            $this->el($ti, 'baseImponible', $this->n($imp['base_imponible']));
            $this->el($ti, 'valor', $this->n($imp['valor']));
        }
        $this->el($inf, 'propina', '0.00');
        $this->el($inf, 'importeTotal', $this->n($calculo['importe_total']));
        $this->el($inf, 'moneda', 'DOLAR');

        $pagosEl = $this->el($inf, 'pagos');
        foreach ($pagos as $pago) {
            $pg = $this->el($pagosEl, 'pago');
            $this->el($pg, 'formaPago', $this->n($calculo['importe_total']) >= 500 &&  $pago['forma_pago_codigo'] == '01' ? '20': $pago['forma_pago_codigo']);
            $this->el($pg, 'total', $this->n($pago['total']));
            if (! empty($pago['plazo'])) { // venta a crédito: plazo en días
                $this->el($pg, 'plazo', (string) (int) $pago['plazo']);
                $this->el($pg, 'unidadTiempo', 'dias');
            }
        }

        // --- detalles
        $det = $this->el($factura, 'detalles');
        foreach ($calculo['lineas'] as $l) {
            $d = $this->el($det, 'detalle');
            $this->el($d, 'codigoPrincipal', $l['codigo']);
            $this->el($d, 'descripcion', $l['descripcion']);
            $this->el($d, 'cantidad', $this->n($l['cantidad'], 6));
            $this->el($d, 'precioUnitario', $this->n($l['precio_unitario'], 6));
            $this->el($d, 'descuento', $this->n($l['descuento']));
            $this->el($d, 'precioTotalSinImpuesto', $this->n($l['base_imponible']));
            $adicionales = array_filter(['Marca' => $l['marca'] ?? null, 'Modelo' => $l['modelo'] ?? null], static fn ($v) => $v !== null && trim((string) $v) !== '');
            if ($adicionales) { // detallesAdicionales va antes de impuestos (máx. 3 por ítem)
                $da = $this->el($d, 'detallesAdicionales');
                foreach ($adicionales as $nombre => $valor) {
                    $x = $this->doc->createElement('detAdicional');
                    $x->setAttribute('nombre', $nombre);
                    $x->setAttribute('valor', mb_substr(trim((string) $valor), 0, 300));
                    $da->appendChild($x);
                }
            }
            $imps = $this->el($d, 'impuestos');
            $i = $this->el($imps, 'impuesto');
            $this->el($i, 'codigo', $l['codigo_impuesto']);
            $this->el($i, 'codigoPorcentaje', $l['codigo_porcentaje']);
            $this->el($i, 'tarifa', $this->n($l['tarifa']));
            $this->el($i, 'baseImponible', $this->n($l['base_imponible']));
            $this->el($i, 'valor', $this->n($l['valor_iva']));
        }

        // --- infoAdicional (correo del comprador para el envío del RIDE)
        $extras = array_filter([
            'Email' => $cliente['email'] ?? null, 'Teléfono' => $cliente['telefono'] ?? null,
            'vendedor' => $venta['vendedor_nombre'] ?? null, 'OrdenCompra' => $venta['orden_compra_numero'] ?? null, 'Observacion' => $venta['observaciones'] ?? null,
        ], static fn ($v) => $v !== null && trim((string) $v) !== '');
        if ($extras) {
            $ia = $this->el($factura, 'infoAdicional');
            foreach ($extras as $nombre => $valor) {
                $c = $this->el($ia, 'campoAdicional', mb_substr((string) $valor, 0, 300));
                $c->setAttribute('nombre', $nombre);
            }
        }

        return $this->doc->saveXML();
    }

    private function el(\DOMNode $parent, string $name, ?string $text = null): DOMElement
    {
        $e = $text === null
            ? $this->doc->createElement($name)
            : $this->doc->createElement($name, htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8'));
        $parent->appendChild($e);

        return $e;
    }

    private function n(float|int|string $v, int $dec = 2): string
    {
        return number_format((float) $v, $dec, '.', '');
    }
}
