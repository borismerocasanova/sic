<?php

namespace App\Libraries\Sri;

use DOMDocument;
use DOMElement;

/** XML de nota de crédito (esquema v1.1.0 del SRI, codDoc 04) SIN FIRMAR. */
class NotaCreditoXml
{
    public const TIPO = '04';

    private DOMDocument $doc;

    /**
     * @param array $nota      cabecera: establecimiento, punto_emision, secuencial, fecha_emision, motivo
     * @param array $factura   factura modificada: numero, fecha_emision
     * @param array $calculo   CalculadoraVenta::calcular() sobre las líneas de la nota
     */
    public function generar(array $empresa, array $nota, array $factura, array $cliente, array $calculo, string $claveAcceso, string $establecimientoDireccion, ?string $nombreComercial = null): string
    {
        $this->doc = new DOMDocument('1.0', 'UTF-8');
        $this->doc->formatOutput = false;
        $r = $this->doc->createElement('notaCredito');
        $r->setAttribute('id', 'comprobante');
        $r->setAttribute('version', '1.1.0');
        $this->doc->appendChild($r);

        $it = $this->el($r, 'infoTributaria');
        $this->el($it, 'ambiente', (string) $empresa['ambiente']);
        $this->el($it, 'tipoEmision', (string) $empresa['tipo_emision']);
        $this->el($it, 'razonSocial', $empresa['razon_social']);
        if (! empty($nombreComercial)) {
            $this->el($it, 'nombreComercial', $nombreComercial);
        }
        $this->el($it, 'ruc', $empresa['ruc']);
        $this->el($it, 'claveAcceso', $claveAcceso);
        $this->el($it, 'codDoc', self::TIPO);
        $this->el($it, 'estab', $nota['establecimiento']);
        $this->el($it, 'ptoEmi', $nota['punto_emision']);
        $this->el($it, 'secuencial', $nota['secuencial']);
        $this->el($it, 'dirMatriz', $empresa['direccion_matriz']);
        if ($empresa['regimen'] === 'RIMPE_EMPRENDEDOR') {
            $this->el($it, 'contribuyenteRimpe', 'CONTRIBUYENTE RÉGIMEN RIMPE');
        } elseif ($empresa['regimen'] === 'RIMPE_NEGOCIO_POPULAR') {
            $this->el($it, 'contribuyenteRimpe', 'CONTRIBUYENTE NEGOCIO POPULAR - RÉGIMEN RIMPE');
        }
        if (! empty($empresa['agente_retencion'])) {
            $this->el($it, 'agenteRetencion', $empresa['agente_retencion']);
        }

        $inf = $this->el($r, 'infoNotaCredito');
        $this->el($inf, 'fechaEmision', date('d/m/Y', strtotime($nota['fecha_emision'])));
        $this->el($inf, 'dirEstablecimiento', $establecimientoDireccion);
        $this->el($inf, 'tipoIdentificacionComprador', $cliente['tipo_identificacion']);
        $this->el($inf, 'razonSocialComprador', $cliente['razon_social']);
        $this->el($inf, 'identificacionComprador', $cliente['identificacion']);
        if (! empty($empresa['contribuyente_especial'])) {
            $this->el($inf, 'contribuyenteEspecial', $empresa['contribuyente_especial']);
        }
        $this->el($inf, 'obligadoContabilidad', $empresa['obligado_contabilidad'] ? 'SI' : 'NO');
        $this->el($inf, 'codDocModificado', FacturaXml::TIPO);
        $this->el($inf, 'numDocModificado', $factura['numero']);
        $this->el($inf, 'fechaEmisionDocSustento', date('d/m/Y', strtotime($factura['fecha_emision'])));
        $this->el($inf, 'totalSinImpuestos', $this->n($calculo['total_sin_impuestos']));
        $this->el($inf, 'valorModificacion', $this->n($calculo['importe_total']));
        $this->el($inf, 'moneda', 'DOLAR');
        $tci = $this->el($inf, 'totalConImpuestos');
        foreach ($calculo['impuestos'] as $imp) {
            $ti = $this->el($tci, 'totalImpuesto');
            $this->el($ti, 'codigo', $imp['codigo']);
            $this->el($ti, 'codigoPorcentaje', $imp['codigo_porcentaje']);
            $this->el($ti, 'baseImponible', $this->n($imp['base_imponible']));
            $this->el($ti, 'valor', $this->n($imp['valor']));
        }
        $this->el($inf, 'motivo', $nota['motivo']);

        $det = $this->el($r, 'detalles');
        foreach ($calculo['lineas'] as $l) {
            $d = $this->el($det, 'detalle');
            $this->el($d, 'codigoInterno', $l['codigo']);
            $this->el($d, 'descripcion', $l['descripcion']);
            $this->el($d, 'cantidad', $this->n($l['cantidad'], 6));
            $this->el($d, 'precioUnitario', $this->n($l['precio_unitario'], 6));
            $this->el($d, 'descuento', $this->n($l['descuento']));
            $this->el($d, 'precioTotalSinImpuesto', $this->n($l['base_imponible']));
            $imps = $this->el($d, 'impuestos');
            $i = $this->el($imps, 'impuesto');
            $this->el($i, 'codigo', $l['codigo_impuesto']);
            $this->el($i, 'codigoPorcentaje', $l['codigo_porcentaje']);
            $this->el($i, 'tarifa', $this->n($l['tarifa']));
            $this->el($i, 'baseImponible', $this->n($l['base_imponible']));
            $this->el($i, 'valor', $this->n($l['valor_iva']));
        }

        $extras = array_filter(['Email' => $cliente['email'] ?? null, 'Teléfono' => $cliente['telefono'] ?? null]);
        if ($extras) {
            $ia = $this->el($r, 'infoAdicional');
            foreach ($extras as $nombre => $valor) {
                $this->el($ia, 'campoAdicional', $valor)->setAttribute('nombre', $nombre);
            }
        }

        return $this->doc->saveXML();
    }

    private function el(\DOMNode $parent, string $name, ?string $text = null): DOMElement
    {
        $e = $text === null ? $this->doc->createElement($name) : $this->doc->createElement($name, htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8'));
        $parent->appendChild($e);

        return $e;
    }

    private function n(float|int|string $v, int $dec = 2): string
    {
        return number_format((float) $v, $dec, '.', '');
    }
}
