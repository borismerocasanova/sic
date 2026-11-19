<?php

namespace App\Libraries\Sri;

/** Servicios web de comprobantes electrónicos del SRI (recepción y autorización offline) por SOAP sobre HTTPS. */
class ClienteSri
{
    private const HOSTS = [1 => 'celcer.sri.gob.ec', 2 => 'cel.sri.gob.ec'];

    public function __construct(private int $ambiente) {}

    private function url(string $servicio): string
    {
        return 'https://' . self::HOSTS[$this->ambiente === 2 ? 2 : 1] . "/comprobantes-electronicos-ws/{$servicio}";
    }

    private function soap(string $servicio, string $cuerpo): \DOMDocument
    {
        $sobre = '<?xml version="1.0" encoding="UTF-8"?><soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/" xmlns:ec="%s"><soapenv:Header/><soapenv:Body>%s</soapenv:Body></soapenv:Envelope>';
        $ns    = $servicio === 'RecepcionComprobantesOffline' ? 'http://ec.gob.sri.ws.recepcion' : 'http://ec.gob.sri.ws.autorizacion';
        $ch    = curl_init($this->url($servicio));
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => sprintf($sobre, $ns, $cuerpo), CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: text/xml; charset=UTF-8', 'SOAPAction: ""'], CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 40,
        ]);
        $resp = curl_exec($ch);
        $err  = curl_error($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($resp === false || $resp === '') {
            throw new \RuntimeException('No hay comunicación con el SRI: ' . ($err ?: 'sin respuesta') . '.');
        }
        $d = new \DOMDocument();
        if (! @$d->loadXML($resp)) {
            throw new \RuntimeException("Respuesta no válida del SRI (HTTP {$http}).");
        }

        return $d;
    }

    private static function texto(\DOMNode $n, string $tag): ?string
    {
        $l = $n instanceof \DOMDocument ? $n->getElementsByTagName($tag) : $n->getElementsByTagName($tag);

        return $l->length ? trim($l->item(0)->textContent) : null;
    }

    private static function mensajes(\DOMNode $n): array
    {
        $out = [];
        foreach ($n->getElementsByTagName('mensaje') as $m) {
            if ($m->getElementsByTagName('identificador')->length) {
                $out[] = [
                    'identificador' => self::texto($m, 'identificador'), 'mensaje' => self::texto($m, 'mensaje'),
                    'informacion' => self::texto($m, 'informacionAdicional'), 'tipo' => self::texto($m, 'tipo'),
                ];
            }
        }

        return $out;
    }

    /** @return array{estado: string, mensajes: list<array>} estado: RECIBIDA | DEVUELTA */
    public function recepcion(string $xmlFirmado): array
    {
        $d = $this->soap('RecepcionComprobantesOffline', '<ec:validarComprobante><xml>' . base64_encode($xmlFirmado) . '</xml></ec:validarComprobante>');
        $e = self::texto($d, 'estado');
        if ($e === null) {
            throw new \RuntimeException('El SRI no devolvió el estado de la recepción.');
        }

        return ['estado' => $e, 'mensajes' => self::mensajes($d)];
    }

    /**
     * @return array{estado: string, numero?: string, fecha?: string, ambiente?: string, comprobante?: string, mensajes: list<array>}
     *         estado: AUTORIZADO | NO AUTORIZADO | EN PROCESO (aún sin respuesta)
     */
    public function autorizacion(string $claveAcceso): array
    {
        $d   = $this->soap('AutorizacionComprobantesOffline', '<ec:autorizacionComprobante><claveAccesoComprobante>' . htmlspecialchars($claveAcceso, ENT_XML1) . '</claveAccesoComprobante></ec:autorizacionComprobante>');
        $aut = $d->getElementsByTagName('autorizacion');
        if (! $aut->length) {
            return ['estado' => 'EN PROCESO', 'mensajes' => []];
        }
        $a = $aut->item(0);

        return [
            'estado' => self::texto($a, 'estado') ?? 'EN PROCESO', 'numero' => self::texto($a, 'numeroAutorizacion'), 'fecha' => self::texto($a, 'fechaAutorizacion'),
            'ambiente' => self::texto($a, 'ambiente'), 'comprobante' => self::texto($a, 'comprobante'), 'mensajes' => self::mensajes($a),
        ];
    }
}
