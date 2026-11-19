<?php

namespace App\Libraries\Sri;

/**
 * Firma XAdES-BES (enveloped) de comprobantes electrónicos según la ficha técnica del SRI:
 * RSA-SHA1, canonicalización C14N 1.0, referencias a SignedProperties, KeyInfo y al comprobante (#comprobante).
 */
class XadesBes
{
    private const DS   = 'http://www.w3.org/2000/09/xmldsig#';
    private const ETSI = 'http://uri.etsi.org/01903/v1.3.2#';

    /**
     * @param string $xml     XML del comprobante sin firmar (raíz con id="comprobante")
     * @param string $certPem certificado del firmante
     * @param string $pkeyPem llave privada (PEM descifrado)
     */
    public static function firmar(string $xml, string $certPem, string $pkeyPem): string
    {
        $doc = new \DOMDocument('1.0', 'UTF-8');
        $doc->preserveWhiteSpace = true;
        if (! $doc->loadXML($xml)) {
            throw new \DomainException('El XML del comprobante no es válido.');
        }
        $raiz = $doc->documentElement;

        $der   = self::der($certPem);
        $cert  = openssl_x509_parse($certPem);
        $pub   = openssl_pkey_get_details(openssl_pkey_get_public($certPem));
        $n     = random_int(100000, 999999);
        $sigId = "Signature{$n}";
        $spId  = "{$sigId}-SignedProperties" . random_int(100000, 999999);
        $kiId  = "Certificate" . random_int(100000, 999999);
        $refId = 'Reference-ID-' . random_int(100000, 999999);
        $svId  = "SignatureValue" . random_int(100000, 999999);

        // 1) Digest del comprobante (transformación enveloped: se calcula antes de insertar la firma)
        $digComprobante = base64_encode(sha1($raiz->C14N(), true));

        // 2) Estructura de la firma
        $sig = $doc->createElementNS(self::DS, 'ds:Signature');
        $sig->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:etsi', self::ETSI);
        $sig->setAttribute('Id', $sigId);
        $raiz->appendChild($sig);

        $el = static function (\DOMElement $padre, string $nombre, ?string $texto = null, array $attrs = [], string $ns = self::DS) use ($doc): \DOMElement {
            $e = $doc->createElementNS($ns, $nombre);
            if ($texto !== null) {
                $e->appendChild($doc->createTextNode($texto));
            }
            foreach ($attrs as $k => $v) {
                $e->setAttribute($k, $v);
            }
            $padre->appendChild($e);

            return $e;
        };
        $etsi = static fn (\DOMElement $p, string $nombre, ?string $texto = null, array $attrs = []) => $el($p, "etsi:{$nombre}", $texto, $attrs, self::ETSI);

        $si = $el($sig, 'ds:SignedInfo', null, ['Id' => "{$sigId}-SignedInfo"]);
        $el($si, 'ds:CanonicalizationMethod', null, ['Algorithm' => 'http://www.w3.org/TR/2001/REC-xml-c14n-20010315']);
        $el($si, 'ds:SignatureMethod', null, ['Algorithm' => self::DS . 'rsa-sha1']);

        $refSp = $el($si, 'ds:Reference', null, ['Id' => "{$spId}-ref", 'Type' => 'http://uri.etsi.org/01903#SignedProperties', 'URI' => "#{$spId}"]);
        $el($refSp, 'ds:DigestMethod', null, ['Algorithm' => self::DS . 'sha1']);
        $dvSp = $el($refSp, 'ds:DigestValue', '');
        $refKi = $el($si, 'ds:Reference', null, ['URI' => "#{$kiId}"]);
        $el($refKi, 'ds:DigestMethod', null, ['Algorithm' => self::DS . 'sha1']);
        $dvKi = $el($refKi, 'ds:DigestValue', '');
        $refCo = $el($si, 'ds:Reference', null, ['Id' => $refId, 'URI' => '#comprobante']);
        $tr = $el($refCo, 'ds:Transforms');
        $el($tr, 'ds:Transform', null, ['Algorithm' => self::DS . 'enveloped-signature']);
        $el($refCo, 'ds:DigestMethod', null, ['Algorithm' => self::DS . 'sha1']);
        $el($refCo, 'ds:DigestValue', $digComprobante);

        $sv = $el($sig, 'ds:SignatureValue', '', ['Id' => $svId]);

        $ki = $el($sig, 'ds:KeyInfo', null, ['Id' => $kiId]);
        $x509 = $el($ki, 'ds:X509Data');
        $el($x509, 'ds:X509Certificate', chunk_split(base64_encode($der), 76, "\n"));
        $kv  = $el($ki, 'ds:KeyValue');
        $rsa = $el($kv, 'ds:RSAKeyValue');
        $el($rsa, 'ds:Modulus', base64_encode($pub['rsa']['n']));
        $el($rsa, 'ds:Exponent', base64_encode($pub['rsa']['e']));

        $obj = $el($sig, 'ds:Object', null, ['Id' => "{$sigId}-Object"]);
        $qp  = $etsi($obj, 'QualifyingProperties', null, ['Target' => "#{$sigId}"]);
        $sp  = $etsi($qp, 'SignedProperties', null, ['Id' => $spId]);
        $ssp = $etsi($sp, 'SignedSignatureProperties');
        $etsi($ssp, 'SigningTime', (new \DateTimeImmutable('now', new \DateTimeZone('America/Guayaquil')))->format('Y-m-d\TH:i:sP'));
        $sc   = $etsi($ssp, 'SigningCertificate');
        $c    = $etsi($sc, 'Cert');
        $cd   = $etsi($c, 'CertDigest');
        $el($cd, 'ds:DigestMethod', null, ['Algorithm' => self::DS . 'sha1']);
        $el($cd, 'ds:DigestValue', base64_encode(sha1($der, true)));
        $is = $etsi($c, 'IssuerSerial');
        $el($is, 'ds:X509IssuerName', self::nombre($cert['issuer']));
        $el($is, 'ds:X509SerialNumber', (string) $cert['serialNumber']);
        $sdop = $etsi($sp, 'SignedDataObjectProperties');
        $dof  = $etsi($sdop, 'DataObjectFormat', null, ['ObjectReference' => "#{$refId}"]);
        $etsi($dof, 'Description', 'contenido comprobante');
        $etsi($dof, 'MimeType', 'text/xml');

        // 3) Digests de SignedProperties y KeyInfo (canonicalizados dentro del documento) y firma de SignedInfo
        $dvSp->nodeValue = base64_encode(sha1($sp->C14N(), true));
        $dvKi->nodeValue = base64_encode(sha1($ki->C14N(), true));
        if (! openssl_sign($si->C14N(), $firma, $pkeyPem, OPENSSL_ALGO_SHA1)) {
            throw new \DomainException('No se pudo firmar el comprobante con la llave privada.');
        }
        $sv->nodeValue = chunk_split(base64_encode($firma), 76, "\n");

        return $doc->saveXML();
    }

    private static function der(string $pem): string
    {
        return (string) base64_decode(preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem), true);
    }

    /** Nombre distinguido en orden RFC 2253 (del más específico al país). */
    private static function nombre(array $dn): string
    {
        $partes = [];
        foreach (array_reverse($dn, true) as $k => $v) {
            foreach ((array) $v as $x) {
                $partes[] = $k . '=' . str_replace([',', '+', '"', '\\', '<', '>', ';'], ['\\,', '\\+', '\\"', '\\\\', '\\<', '\\>', '\;'], (string) $x);
            }
        }

        return implode(',', $partes);
    }
}
