<?php

namespace App\Libraries\Sri;

use DOMDocument;
use DOMElement;

/** XML de guía de remisión (esquema 1.1.0 del SRI, codDoc 06) SIN FIRMAR. Un destinatario por guía. */
class GuiaRemisionXml
{
    public const TIPO = '06';

    private DOMDocument $doc;

    /**
     * @param array $g  fila de guias_remision (+ dirección del establecimiento en `dir_establecimiento`)
     * @param list<array{codigo: string, descripcion: string, cantidad: float}> $detalles
     */
    public function generar(array $empresa, array $g, array $detalles, string $claveAcceso, ?string $nombreComercial = null): string
    {
        $this->doc = new DOMDocument('1.0', 'UTF-8');
        $this->doc->formatOutput = false;
        $r = $this->doc->createElement('guiaRemision');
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
        $this->el($it, 'estab', $g['establecimiento']);
        $this->el($it, 'ptoEmi', $g['punto_emision']);
        $this->el($it, 'secuencial', $g['secuencial']);
        $this->el($it, 'dirMatriz', $empresa['direccion_matriz']);
        if ($empresa['regimen'] === 'RIMPE_EMPRENDEDOR') {
            $this->el($it, 'contribuyenteRimpe', 'CONTRIBUYENTE RÉGIMEN RIMPE');
        } elseif ($empresa['regimen'] === 'RIMPE_NEGOCIO_POPULAR') {
            $this->el($it, 'contribuyenteRimpe', 'CONTRIBUYENTE NEGOCIO POPULAR - RÉGIMEN RIMPE');
        }
        if (! empty($empresa['agente_retencion'])) {
            $this->el($it, 'agenteRetencion', $empresa['agente_retencion']);
        }

        $inf = $this->el($r, 'infoGuiaRemision');
        $this->el($inf, 'dirEstablecimiento', $g['dir_establecimiento']);
        $this->el($inf, 'dirPartida', $g['dir_partida']);
        $this->el($inf, 'razonSocialTransportista', $g['transp_razon_social']);
        $this->el($inf, 'tipoIdentificacionTransportista', $g['transp_tipo_identificacion']);
        $this->el($inf, 'rucTransportista', $g['transp_identificacion']);
        $this->el($inf, 'obligadoContabilidad', $empresa['obligado_contabilidad'] ? 'SI' : 'NO');
        if (! empty($empresa['contribuyente_especial'])) {
            $this->el($inf, 'contribuyenteEspecial', $empresa['contribuyente_especial']);
        }
        $this->el($inf, 'fechaIniTransporte', date('d/m/Y', strtotime($g['fecha_ini_transporte'])));
        $this->el($inf, 'fechaFinTransporte', date('d/m/Y', strtotime($g['fecha_fin_transporte'])));
        $this->el($inf, 'placa', $g['placa']);

        $ds = $this->el($r, 'destinatarios');
        $d  = $this->el($ds, 'destinatario');
        $this->el($d, 'identificacionDestinatario', $g['dest_identificacion']);
        $this->el($d, 'razonSocialDestinatario', $g['dest_razon_social']);
        $this->el($d, 'dirDestinatario', $g['dest_direccion']);
        $this->el($d, 'motivoTraslado', $g['motivo_traslado']);
        if (! empty($g['cod_estab_destino'])) {
            $this->el($d, 'codEstabDestino', $g['cod_estab_destino']);
        }
        if (! empty($g['ruta'])) {
            $this->el($d, 'ruta', $g['ruta']);
        }
        if (! empty($g['doc_sustento_numero'])) {
            $this->el($d, 'codDocSustento', '01');
            $this->el($d, 'numDocSustento', $g['doc_sustento_numero']);
            if (! empty($g['doc_sustento_autorizacion'])) {
                $this->el($d, 'numAutDocSustento', $g['doc_sustento_autorizacion']);
            }
            if (! empty($g['doc_sustento_fecha'])) {
                $this->el($d, 'fechaEmisionDocSustento', date('d/m/Y', strtotime($g['doc_sustento_fecha'])));
            }
        }
        $dets = $this->el($d, 'detalles');
        foreach ($detalles as $l) {
            $x = $this->el($dets, 'detalle');
            $this->el($x, 'codigoInterno', $l['codigo']);
            $this->el($x, 'descripcion', $l['descripcion']);
            $this->el($x, 'cantidad', number_format((float) $l['cantidad'], 6, '.', ''));
        }

        return $this->doc->saveXML();
    }

    private function el(\DOMNode $parent, string $name, ?string $text = null): DOMElement
    {
        $e = $text === null ? $this->doc->createElement($name) : $this->doc->createElement($name, htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8'));
        $parent->appendChild($e);

        return $e;
    }
}
