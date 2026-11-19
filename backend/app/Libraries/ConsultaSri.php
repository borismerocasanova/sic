<?php

namespace App\Libraries;

/** Cliente del servicio externo de consulta de cédula/RUC (URLs en .env: sic.consultaCedulaUrl / sic.consultaRucUrl). */
class ConsultaSri
{
    /**
     * @return array|null JSON decodificado, o null si el servicio no está configurado o no responde.
     *                    El servicio antepone un BOM UTF-8 que rompe json_decode.
     */
    public static function consultar(string $claveEnv, string $id): ?array
    {
        $plantilla = (string) env($claveEnv, '');
        if ($plantilla === '') {
            return null;
        }
        try {
            $r = service('curlrequest')->get(str_replace('{id}', rawurlencode($id), $plantilla), [
                'timeout' => 10, 'connect_timeout' => 4, 'http_errors' => false, 'headers' => ['Accept' => 'application/json'],
            ]);
            $d = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $r->getBody()), true);
        } catch (\Throwable $e) {
            log_message('error', 'Consulta externa falló: ' . $e->getMessage());

            return null;
        }

        return is_array($d) ? $d : null;
    }

    /**
     * Consulta un RUC y devuelve sus datos normalizados, o null si no hay resultado.
     *
     * @return array{ruc: string, razon_social: string, estado: string, regimen: string, obligado_contabilidad: bool,
     *               contribuyente_especial: bool, agente_retencion: bool, advertencias: list<string>,
     *               establecimientos: list<array{codigo: string, nombre_comercial: ?string, direccion: string, abierto: bool, matriz: bool}>}|null
     */
    public static function ruc(string $ruc): ?array
    {
        $d = self::consultar('sic.consultaRucUrl', $ruc);

        return $d === null ? null : self::normalizarRuc($d, $ruc);
    }

    /** Normaliza la respuesta ya obtenida del servicio de RUC (sin nueva llamada HTTP). */
    public static function normalizarRuc(array $d, string $ruc): ?array
    {
        $r = $d['result'] ?? null;
        if (empty($d['success']) || ! is_array($r) || trim((string) ($r['razonSocial'] ?? '')) === '') {
            return null;
        }
        $si = static fn ($v) => strtoupper(trim((string) $v)) === 'SI';

        $advertencias = [];
        $estado = strtoupper(trim((string) ($r['estadoContribuyenteRuc'] ?? '')));
        if ($estado !== '' && $estado !== 'ACTIVO') {
            $advertencias[] = "El RUC figura como {$estado} en el SRI.";
        }
        if ($si($r['contribuyenteFantasma'] ?? '')) {
            $advertencias[] = 'El SRI lo marca como contribuyente fantasma.';
        }
        if ($si($r['transaccionesInexistente'] ?? '')) {
            $advertencias[] = 'El SRI lo marca con transacciones inexistentes.';
        }

        $regimen = strtoupper((string) ($r['regimen'] ?? ''));
        $regimen = str_contains($regimen, 'POPULAR') ? 'RIMPE_NEGOCIO_POPULAR' : (str_contains($regimen, 'RIMPE') ? 'RIMPE_EMPRENDEDOR' : 'GENERAL');

        $estab = [];
        foreach ((is_array($r['establecimiento'] ?? null) ? $r['establecimiento'] : []) as $e) {
            $estab[] = [
                'codigo'           => str_pad((string) ($e['numeroEstablecimiento'] ?? ''), 3, '0', STR_PAD_LEFT),
                'nombre_comercial' => trim((string) ($e['nombreFantasiaComercial'] ?? '')) ?: null,
                'direccion'        => trim((string) ($e['direccionCompleta'] ?? '')),
                'abierto'          => strtoupper((string) ($e['estado'] ?? '')) === 'ABIERTO',
                'matriz'           => $si($e['matriz'] ?? ''),
            ];
        }

        return [
            'ruc' => (string) ($r['numeroRuc'] ?? $ruc), 'razon_social' => trim((string) $r['razonSocial']), 'estado' => $estado,
            'regimen' => $regimen, 'obligado_contabilidad' => $si($r['obligadoLlevarContabilidad'] ?? ''),
            'contribuyente_especial' => $si($r['contribuyenteEspecial'] ?? ''), 'agente_retencion' => $si($r['agenteRetencion'] ?? ''),
            'advertencias' => $advertencias, 'establecimientos' => $estab,
        ];
    }

    /** Dirección de la matriz abierta; si no, de cualquier establecimiento abierto; si no, del primero. */
    public static function direccionPrincipal(array $establecimientos): ?string
    {
        $abiertos = array_values(array_filter($establecimientos, fn ($e) => $e['abierto']));
        $matriz   = array_values(array_filter($abiertos, fn ($e) => $e['matriz']));

        return (($matriz[0] ?? $abiertos[0] ?? $establecimientos[0] ?? [])['direccion'] ?? '') ?: null;
    }
}
