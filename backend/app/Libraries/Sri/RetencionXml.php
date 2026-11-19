<?php

namespace App\Libraries\Sri;

use DOMDocument;
use DOMElement;

/** XML de comprobante de retención (esquema 2.0.0 del SRI, codDoc 07) SIN FIRMAR. */
class RetencionXml
{
    public const TIPO = '07';

    private DOMDocument $doc;

    /**
     * @param array $ret       cabecera: establecimiento, punto_emision, secuencial, fecha_emision, periodo_fiscal, cod_sustento
     * @param array $proveedor fila de proveedores (sujeto retenido)
     * @param array $sustento  numero, fecha_emision, fecha_registro (Y-m-d), clave|autorizacion, total_sin_impuestos, importe_total, impuestos[{codigo_porcentaje,tarifa,base,valor}]
     * @param list<array{impuesto: string, codigo: string, base_imponible: float, porcentaje: float, valor_retenido: float}> $detalles
     */
    public function generar(array $empresa, array $ret, array $proveedor, array $sustento, array $detalles, string $claveAcceso, string $dirEstablecimiento, ?string $nombreComercial = null): string
    {
        $this->doc = new DOMDocument('1.0', 'UTF-8');
        $this->doc->formatOutput = false;
        $r = $this->doc->createElement('comprobanteRetencion');
        $r->setAttribute('id', 'comprobante');
        $r->setAttribute('version', '2.0.0');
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
        $this->el($it, 'estab', $ret['establecimiento']);
        $this->el($it, 'ptoEmi', $ret['punto_emision']);
        $this->el($it, 'secuencial', $ret['secuencial']);
        $this->el($it, 'dirMatriz', $empresa['direccion_matriz']);
        if ($empresa['regimen'] === 'RIMPE_EMPRENDEDOR') {
            $this->el($it, 'contribuyenteRimpe', 'CONTRIBUYENTE RÉGIMEN RIMPE');
        } elseif ($empresa['regimen'] === 'RIMPE_NEGOCIO_POPULAR') {
            $this->el($it, 'contribuyenteRimpe', 'CONTRIBUYENTE NEGOCIO POPULAR - RÉGIMEN RIMPE');
        }
        if (! empty($empresa['agente_retencion'])) {
            $this->el($it, 'agenteRetencion', $empresa['agente_retencion']);
        }

        $inf = $this->el($r, 'infoCompRetencion');
        $this->el($inf, 'fechaEmision', date('d/m/Y', strtotime($ret['fecha_emision'])));
        $this->el($inf, 'dirEstablecimiento', $dirEstablecimiento);
        if (! empty($empresa['contribuyente_especial'])) {
            $this->el($inf, 'contribuyenteEspecial', $empresa['contribuyente_especial']);
        }
        $this->el($inf, 'obligadoContabilidad', $empresa['obligado_contabilidad'] ? 'SI' : 'NO');
        $this->el($inf, 'tipoIdentificacionSujetoRetenido', $proveedor['tipo_identificacion']);
        // 01 persona natural, 02 sociedad (3.er dígito del RUC: 6 y 9)
        $sociedad = $proveedor['tipo_identificacion'] === '04' && in_array(substr($proveedor['identificacion'], 2, 1), ['6', '9'], true);
        $this->el($inf, 'tipoSujetoRetenido', $sociedad ? '02' : '01');
        $this->el($inf, 'parteRel', 'NO');
        $this->el($inf, 'razonSocialSujetoRetenido', $proveedor['razon_social']);
        $this->el($inf, 'identificacionSujetoRetenido', $proveedor['identificacion']);
        $this->el($inf, 'periodoFiscal', $ret['periodo_fiscal']);

        $ds = $this->el($r, 'docsSustento');
        $d  = $this->el($ds, 'docSustento');
        $this->el($d, 'codSustento', $ret['cod_sustento']);
        $this->el($d, 'codDocSustento', '01');
        $this->el($d, 'numDocSustento', str_replace('-', '', $sustento['numero']));
        $this->el($d, 'fechaEmisionDocSustento', date('d/m/Y', strtotime($sustento['fecha_emision'])));
        $this->el($d, 'fechaRegistroContable', date('d/m/Y', strtotime($sustento['fecha_registro'])));
        if (! empty($sustento['autorizacion'])) {
            $this->el($d, 'numAutDocSustento', $sustento['autorizacion']);
        }
        $this->el($d, 'pagoLocExt', '01');
        $this->el($d, 'totalSinImpuestos', $this->n($sustento['total_sin_impuestos']));
        $this->el($d, 'importeTotal', $this->n($sustento['importe_total']));
        $imps = $this->el($d, 'impuestosDocSustento');
        foreach ($sustento['impuestos'] as $i) {
            $e = $this->el($imps, 'impuestoDocSustento');
            $this->el($e, 'codImpuestoDocSustento', '2');
            $this->el($e, 'codigoPorcentaje', (string) $i['codigo_porcentaje']);
            $this->el($e, 'baseImponible', $this->n($i['base']));
            $this->el($e, 'tarifa', $this->n($i['tarifa']));
            $this->el($e, 'valorImpuesto', $this->n($i['valor']));
        }
        $rets = $this->el($d, 'retenciones');
        foreach ($detalles as $x) {
            $e = $this->el($rets, 'retencion');
            $this->el($e, 'codigo', $x['impuesto'] === 'RENTA' ? '1' : '2');
            $this->el($e, 'codigoRetencion', (string) $x['codigo']);
            $this->el($e, 'baseImponible', $this->n($x['base_imponible']));
            $this->el($e, 'porcentajeRetener', $this->n($x['porcentaje']));
            $this->el($e, 'valorRetenido', $this->n($x['valor_retenido']));
        }
        $pagos = $this->el($d, 'pagos');
        $p = $this->el($pagos, 'pago');
        $this->el($p, 'formaPago', '20');
        $this->el($p, 'total', $this->n($sustento['importe_total']));

        $extras = array_filter(['Email' => $proveedor['email'] ?? null]);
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

    private function n(float|int|string $v): string
    {
        return number_format((float) $v, 2, '.', '');
    }
}
