<?php

namespace App\Controllers\Api\V1;

/** Remitente predeterminado para imprimir datos de envío en sobres. */
class SobresController extends BaseApi
{
    private const CAMPOS = ['razon_social' => 300, 'identificacion' => 20, 'direccion' => 300, 'telefono' => 30];

    public function remitente()
    {
        $e = db_connect()->table('empresa')->select('razon_social, ruc, direccion_matriz, telefono, remitente_sobres')->where('id', 1)->get()->getRowArray() ?? [];
        $deEmpresa = ['razon_social' => (string) ($e['razon_social'] ?? ''), 'identificacion' => (string) ($e['ruc'] ?? ''),
            'direccion' => (string) ($e['direccion_matriz'] ?? ''), 'telefono' => (string) ($e['telefono'] ?? '')];
        $guardado = json_decode((string) ($e['remitente_sobres'] ?? ''), true);

        return $this->respond(['remitente' => is_array($guardado) ? $guardado : $deEmpresa, 'empresa' => $deEmpresa, 'personalizado' => is_array($guardado)]);
    }

    /** Con `restablecer` vuelve a usar los datos de la empresa. */
    public function guardar()
    {
        $d     = $this->datos();
        $valor = null;
        if (empty($d['restablecer'])) {
            $r = [];
            foreach (self::CAMPOS as $campo => $max) {
                $r[$campo] = trim((string) ($d[$campo] ?? ''));
                if (mb_strlen($r[$campo]) > $max) {
                    return $this->errorValidacion([$campo => "Máximo {$max} caracteres."]);
                }
            }
            if ($r['razon_social'] === '') {
                return $this->errorValidacion(['razon_social' => 'Ingrese el nombre del remitente.']);
            }
            $valor = json_encode($r, JSON_UNESCAPED_UNICODE);
        }
        db_connect()->table('empresa')->where('id', 1)->update(['remitente_sobres' => $valor]);

        return $this->remitente();
    }
}
