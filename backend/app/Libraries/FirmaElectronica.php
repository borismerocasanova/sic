<?php

namespace App\Libraries;

/**
 * Firma electrónica (.p12 / .pfx) de la empresa para firmar comprobantes (XAdES-BES).
 *
 * Seguridad:
 *  - El archivo se guarda CIFRADO (AES-256 con encryption.key) fuera de la carpeta pública.
 *  - La clave del .p12 se guarda CIFRADA en la base de datos; nunca se devuelve por la API ni se escribe en logs.
 *  - Los .p12 antiguos (RC2/3DES de varias entidades certificadoras) que OpenSSL 3 rechaza se convierten a formato moderno
 *    al registrarlos; la clave viaja por variable de entorno, no por la línea de comandos.
 */
class FirmaElectronica
{
    public const MAX_BYTES = 2 * 1024 * 1024;

    private static function dir(): string
    {
        $d = WRITEPATH . 'uploads/firmas';
        if (! is_dir($d)) {
            mkdir($d, 0700, true);
        }

        return $d;
    }

    private static function cifrador()
    {
        if (trim((string) config('Encryption')->key) === '') {
            throw new \DomainException('Falta la llave de cifrado de la aplicación. Ejecute «php spark key:generate» en el servidor.');
        }

        return service('encrypter');
    }

    // --------------------------------------------------------------- validación
    /**
     * Valida el .p12 y devuelve sus datos. Lanza \DomainException con un mensaje apto para el usuario.
     *
     * @return array{p12: string, info: array, advertencias: list<string>} p12 en formato moderno
     */
    public static function procesar(string $p12, string $clave, string $ruc): array
    {
        if ($p12 === '' || strlen($p12) > self::MAX_BYTES) {
            throw new \DomainException('El archivo de la firma está vacío o supera los 2 MB.');
        }

        $leer = static function (string $bytes) use ($clave): array|false {
            while (openssl_error_string() !== false) { /* limpia errores previos */ }
            $partes = [];

            return openssl_pkcs12_read($bytes, $partes, $clave) ? $partes : false;
        };

        $partes = $leer($p12);
        if ($partes === false) {
            $errores = [];
            while (($e = openssl_error_string()) !== false) {
                $errores[] = $e;
            }
            $txt = implode(' | ', $errores);
            if (stripos($txt, 'mac verify failure') !== false || stripos($txt, 'bad decrypt') !== false) {
                throw new \DomainException('La clave de la firma es incorrecta.');
            }
            if (stripos($txt, 'unsupported') !== false) { // .p12 con cifrado antiguo
                $p12    = self::convertirLegacy($p12, $clave);
                $partes = $leer($p12);
            }
            if ($partes === false) {
                throw new \DomainException('No se pudo leer la firma: el archivo no es un .p12 válido o está dañado.');
            }
        }

        if (empty($partes['cert']) || empty($partes['pkey'])) {
            throw new \DomainException('El archivo no contiene el certificado y la llave privada.');
        }
        if (! openssl_x509_check_private_key($partes['cert'], $partes['pkey'])) {
            throw new \DomainException('La llave privada no corresponde al certificado.');
        }
        $c = openssl_x509_parse($partes['cert']);
        if (! $c) {
            throw new \DomainException('No se pudo interpretar el certificado.');
        }
        $vence = (int) $c['validTo_time_t'];
        $desde = (int) $c['validFrom_time_t'];
        if ($vence < time()) {
            throw new \DomainException('La firma electrónica está vencida desde el ' . date('d/m/Y', $vence) . '.');
        }
        if ($desde > time() + 86400) {
            throw new \DomainException('La firma electrónica aún no está vigente (desde el ' . date('d/m/Y', $desde) . ').');
        }

        $adv = [];
        $der = self::derDe($partes['cert']);
        if (! str_contains($der, $ruc) && ! str_contains($der, substr($ruc, 0, 10))) {
            $adv[] = 'No se encontró el RUC ni la cédula del titular dentro del certificado. Verifique que la firma pertenece a la empresa o a su representante legal.';
        }
        if ($vence - time() < 30 * 86400) {
            $adv[] = 'La firma vence en menos de 30 días.';
        }

        $nombre = static fn (array $n) => trim(($n['CN'] ?? '') . (isset($n['O']) ? ' — ' . $n['O'] : '')) ?: json_encode($n);

        return [
            'p12'  => $p12,
            'info' => [
                'titular' => mb_substr($nombre($c['subject']), 0, 300),
                'emisor'  => mb_substr($nombre($c['issuer']), 0, 300),
                'serial'  => mb_substr((string) ($c['serialNumberHex'] ?? ''), 0, 80),
                'desde'   => date('Y-m-d H:i:s', $desde),
                'vence'   => date('Y-m-d H:i:s', $vence),
            ],
            'advertencias' => $adv,
        ];
    }

    private static function derDe(string $pem): string
    {
        $b64 = preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem);

        return (string) base64_decode($b64, true);
    }

    /** Re-empaqueta un .p12 con cifrado antiguo en formato moderno usando `openssl -legacy` (sin shell, clave por entorno). */
    private static function convertirLegacy(string $p12, string $clave): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'p12');
        chmod($tmp, 0600);
        file_put_contents($tmp, $p12);
        try {
            $proc = @proc_open(
                ['openssl', 'pkcs12', '-legacy', '-in', $tmp, '-passin', 'env:SIC_P12_PASS', '-passout', 'env:SIC_P12_PASS'],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['SIC_P12_PASS' => $clave, 'PATH' => getenv('PATH') ?: '/usr/bin:/bin']
            );
            if (! is_resource($proc)) {
                throw new \DomainException('Este .p12 usa un cifrado antiguo y el servidor no tiene la herramienta openssl para convertirlo.');
            }
            $pem = stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $codigo = proc_close($proc);
        } finally {
            @unlink($tmp);
        }
        if ($codigo !== 0 || $pem === '') {
            throw new \DomainException('No se pudo convertir la firma (cifrado antiguo no compatible). Reexporte el .p12 con una herramienta actual.');
        }

        // Certificados de la salida PEM y llave (cifrada con la misma clave)
        preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $pem, $certs);
        preg_match('/-----BEGIN (?:ENCRYPTED )?PRIVATE KEY-----.+?-----END (?:ENCRYPTED )?PRIVATE KEY-----/s', $pem, $k);
        $pkey = isset($k[0]) ? openssl_pkey_get_private($k[0], $clave) : false;
        if (! $pkey || empty($certs[0])) {
            throw new \DomainException('No se pudo extraer la llave y el certificado de la firma.');
        }
        // El certificado propio es el que corresponde a la llave; el resto es la cadena
        $propio = null;
        $cadena = [];
        foreach ($certs[0] as $c) {
            if ($propio === null && openssl_x509_check_private_key($c, $pkey)) {
                $propio = $c;
            } else {
                $cadena[] = $c;
            }
        }
        if ($propio === null || ! openssl_pkcs12_export($propio, $salida, $pkey, $clave, ['extracerts' => $cadena])) {
            throw new \DomainException('No se pudo reempaquetar la firma.');
        }

        return $salida;
    }

    // ----------------------------------------------------------------- almacenamiento
    /** Guarda el .p12 (cifrado) y su clave (cifrada) y actualiza los datos del certificado en la empresa. */
    public static function guardar(string $p12, string $clave, array $info): void
    {
        $enc    = self::cifrador();
        $db     = db_connect();
        $previo = $db->table('empresa')->select('firma_p12_ruta')->where('id', 1)->get()->getRow()->firma_p12_ruta ?? null;

        $archivo = bin2hex(random_bytes(12)) . '.p12.enc';
        $ruta    = self::dir() . '/' . $archivo;
        file_put_contents($ruta, $enc->encrypt($p12));
        chmod($ruta, 0600);

        $db->table('empresa')->where('id', 1)->update([
            'firma_p12_ruta' => $archivo, 'firma_p12_clave' => base64_encode($enc->encrypt($clave)),
            'firma_titular' => $info['titular'], 'firma_emisor' => $info['emisor'], 'firma_serial' => $info['serial'],
            'firma_desde' => $info['desde'], 'firma_vence' => $info['vence'], 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        if ($previo) {
            @unlink(self::dir() . '/' . basename($previo));
        }
    }

    public static function eliminar(): void
    {
        $db   = db_connect();
        $ruta = $db->table('empresa')->select('firma_p12_ruta')->where('id', 1)->get()->getRow()->firma_p12_ruta ?? null;
        $db->table('empresa')->where('id', 1)->update([
            'firma_p12_ruta' => null, 'firma_p12_clave' => null, 'firma_titular' => null, 'firma_emisor' => null,
            'firma_serial' => null, 'firma_desde' => null, 'firma_vence' => null, 'updated_at' => date('Y-m-d H:i:s'),
        ]);
        if ($ruta) {
            @unlink(self::dir() . '/' . basename($ruta));
        }
    }

    /** Estado público de la firma (sin datos sensibles). */
    public static function estado(): array
    {
        $e = db_connect()->table('empresa')->select('firma_p12_ruta, firma_titular, firma_emisor, firma_serial, firma_desde, firma_vence')->where('id', 1)->get()->getRowArray();
        if (! $e || ! $e['firma_p12_ruta']) {
            return ['cargada' => false];
        }
        if (! is_file(self::dir() . '/' . basename($e['firma_p12_ruta']))) {
            return ['cargada' => false, 'archivo_perdido' => true, 'titular' => $e['firma_titular']];
        }
        $dias = (int) floor((strtotime($e['firma_vence']) - time()) / 86400);

        return [
            'cargada' => true, 'titular' => $e['firma_titular'], 'emisor' => $e['firma_emisor'], 'serial' => $e['firma_serial'],
            'desde' => $e['firma_desde'], 'vence' => $e['firma_vence'], 'dias_restantes' => $dias, 'vigente' => $dias >= 0,
        ];
    }

    /**
     * Descifra la firma en memoria para firmar comprobantes (fase siguiente).
     *
     * @return array{cert: string, pkey: string, extracerts?: array} partes del .p12
     */
    public static function cargar(): array
    {
        $e = db_connect()->table('empresa')->select('firma_p12_ruta, firma_p12_clave')->where('id', 1)->get()->getRowArray();
        if (! $e || ! $e['firma_p12_ruta']) {
            throw new \DomainException('La empresa no tiene firma electrónica registrada.');
        }
        $enc   = self::cifrador();
        $ruta  = self::dir() . '/' . basename($e['firma_p12_ruta']);
        if (! is_file($ruta)) {
            throw new \DomainException('El archivo de la firma electrónica ya no está en el servidor (se perdió al actualizar o copiar la carpeta writable). Vuelva a registrarla en Empresa y SRI.');
        }
        try {
            $bytes = $enc->decrypt((string) file_get_contents($ruta));
        } catch (\Throwable) {
            throw new \DomainException('No se pudo descifrar la firma: la llave de cifrado (encryption.key del .env) cambió desde que se registró. Vuelva a registrarla en Empresa y SRI.');
        }
        $clave = $enc->decrypt(base64_decode($e['firma_p12_clave']));
        if (! openssl_pkcs12_read($bytes, $partes, $clave)) {
            throw new \DomainException('No se pudo abrir la firma electrónica registrada.');
        }

        return $partes;
    }
}
