<?php

namespace App\Controllers\Api\V1;

use App\Libraries\ConsultaSri;
use App\Libraries\FirmaElectronica;
use App\Libraries\Sri\Identificacion;
use App\Services\EstructuraEmision;

/**
 * Datos del emisor (razón social, RUC, dirección matriz, contacto). El nombre comercial NO va aquí:
 * pertenece a cada establecimiento (nombreFantasiaComercial del SRI).
 */
class EmpresaController extends BaseApi
{
    private const PUBLICOS = ['ruc', 'razon_social', 'direccion_matriz', 'telefono', 'email',
        'obligado_contabilidad', 'contribuyente_especial', 'agente_retencion', 'regimen', 'ambiente', 'monto_sistema_financiero', 'margen_minimo_pct', 'proforma_dias', 'exigir_cliente', 'usar_caja', 'arqueo_ciego', 'controlar_descuento_maximo', 'ride_campos_producto', 'ride_leyenda', 'credito_exigir_sistema_financiero', 'credito_dias_gracia', 'vendedor_modo', 'bodega_modo', 'bodega_central_id', 'sri_envio_automatico'];

    public function show()
    {
        $db = db_connect();
        $e  = $db->table('empresa')->select(implode(',', self::PUBLICOS) . ', (firma_p12_ruta IS NOT NULL) AS tiene_firma')->where('id', 1)->get()->getRowArray();
        $pe = $db->table('puntos_emision pe')->select('pe.id, e.codigo AS establecimiento, e.nombre_comercial, pe.codigo AS punto_emision, pe.descripcion')
            ->join('establecimientos e', 'e.id = pe.establecimiento_id')->where('pe.activo', 1)->orderBy('e.codigo')->orderBy('pe.codigo')->get()->getResultArray();

        return $this->respond(['empresa' => $e, 'puntos_emision' => $pe]);
    }

    public function update()
    {
        $d = $this->datos();
        if (! $this->validateData($d, [
            'ruc'                    => 'required|exact_length[13]|numeric',
            'razon_social'           => 'required|max_length[300]',
            'direccion_matriz'       => 'required|max_length[300]',
            'telefono'               => 'permit_empty|max_length[30]',
            'email'                  => 'permit_empty|valid_email',
            'regimen'                => 'required|in_list[GENERAL,RIMPE_EMPRENDEDOR,RIMPE_NEGOCIO_POPULAR]',
            'ambiente'               => 'required|in_list[1,2]',
            'monto_sistema_financiero' => 'required|decimal|greater_than_equal_to[0]',
            'margen_minimo_pct'      => 'required|decimal|greater_than_equal_to[0]|less_than[1000]',
            'proforma_dias'          => 'required|is_natural_no_zero|less_than[366]',
            'contribuyente_especial' => 'permit_empty|max_length[13]',
            'agente_retencion'       => 'permit_empty|max_length[8]',
        ])) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        if (! Identificacion::rucValido($d['ruc'])) {
            return $this->errorValidacion(['ruc' => 'RUC inválido.']);
        }
        $d = array_intersect_key($d, array_flip(self::PUBLICOS));
        $d['obligado_contabilidad'] = (int) (bool) ($d['obligado_contabilidad'] ?? 0);
        $d['exigir_cliente']        = (int) (bool) ($d['exigir_cliente'] ?? 0);
        if (array_key_exists('arqueo_ciego', $d)) {
            $d['arqueo_ciego'] = (int) filter_var($d['arqueo_ciego'], FILTER_VALIDATE_BOOLEAN);
        }
        if (array_key_exists('controlar_descuento_maximo', $d)) {
            $d['controlar_descuento_maximo'] = (int) filter_var($d['controlar_descuento_maximo'], FILTER_VALIDATE_BOOLEAN);
        }
        if (array_key_exists('usar_caja', $d)) {
            $d['usar_caja'] = (int) filter_var($d['usar_caja'], FILTER_VALIDATE_BOOLEAN);
        }
        // RIDE: datos del producto bajo la descripción y leyenda (solo se imprimen, no van en el XML)
        $campos = is_array($d['ride_campos_producto'] ?? null) ? $d['ride_campos_producto'] : explode(',', (string) ($d['ride_campos_producto'] ?? ''));
        $d['ride_campos_producto'] = implode(',', array_values(array_intersect(['marca', 'modelo', 'codigo_barras', 'categoria'], array_map('trim', $campos)))) ?: null;
        $leyenda = trim((string) ($d['ride_leyenda'] ?? ''));
        if (mb_strlen($leyenda) > 500) {
            return $this->errorValidacion(['ride_leyenda' => 'La leyenda no puede superar los 500 caracteres.']);
        }
        $d['ride_leyenda'] = $leyenda !== '' ? $leyenda : null;
        $d['credito_exigir_sistema_financiero'] = (int) (bool) ($d['credito_exigir_sistema_financiero'] ?? 1);
        $d['bodega_modo']           = in_array($d['bodega_modo'] ?? '', ['AGENCIA', 'ELEGIR', 'CENTRAL'], true) ? $d['bodega_modo'] : 'AGENCIA';
        $d['bodega_central_id']     = ! empty($d['bodega_central_id']) && \App\Libraries\Bodega::activa((int) $d['bodega_central_id']) ? (int) $d['bodega_central_id'] : null;
        if ($d['bodega_modo'] === 'CENTRAL' && ! $d['bodega_central_id']) {
            return $this->errorValidacion(['bodega_central_id' => 'Seleccione la bodega central.']);
        }
        $d['sri_envio_automatico']  = (int) filter_var($d['sri_envio_automatico'] ?? 1, FILTER_VALIDATE_BOOLEAN);
        $d['vendedor_modo']         = in_array($d['vendedor_modo'] ?? '', ['USUARIO', 'EMPLEADO'], true) ? $d['vendedor_modo'] : 'USUARIO';
        $d['credito_dias_gracia']   = max(0, min(365, (int) ($d['credito_dias_gracia'] ?? 0)));
        foreach (['telefono', 'email', 'contribuyente_especial', 'agente_retencion'] as $k) {
            $d[$k] = ($d[$k] ?? '') !== '' ? $d[$k] : null;
        }
        $d['updated_at'] = date('Y-m-d H:i:s');
        db_connect()->table('empresa')->where('id', 1)->update($d);

        return $this->show();
    }

    /** Consulta el RUC en el SRI (sin guardar): datos del emisor y sus establecimientos, comparados con los locales. */
    public function consultarSri()
    {
        $ruc = trim((string) $this->request->getGet('ruc'));
        if (! Identificacion::rucValido($ruc)) {
            return $this->errorValidacion(['ruc' => 'RUC inválido.']);
        }
        $r = ConsultaSri::ruc($ruc);
        if (! $r) {
            return $this->respond(['mensaje' => 'No se pudo obtener información del RUC (servicio no disponible o sin resultados).'], 502);
        }
        $locales = array_column(db_connect()->table('establecimientos')->select('codigo, nombre_comercial, direccion')->get()->getResultArray(), null, 'codigo');
        foreach ($r['establecimientos'] as &$e) {
            $l = $locales[$e['codigo']] ?? null;
            $e['local'] = $l !== null;
            $e['al_dia'] = $l && ($l['nombre_comercial'] ?? null) === $e['nombre_comercial'] && $l['direccion'] === $e['direccion'];
        }
        $r['direccion_matriz'] = ConsultaSri::direccionPrincipal($r['establecimientos']);

        return $this->respond($r);
    }

    /**
     * Sincroniza los establecimientos con el SRI usando el RUC guardado: actualiza nombre comercial y dirección de los
     * existentes y crea los que falten (con punto de emisión 001). Nunca elimina ni desactiva nada.
     */
    public function sincronizarSri()
    {
        $db  = db_connect();
        $emp = $db->table('empresa')->where('id', 1)->get()->getRowArray();
        $r   = $emp ? ConsultaSri::ruc($emp['ruc']) : null;
        if (! $r) {
            return $this->respond(['mensaje' => 'No se pudo consultar el SRI con el RUC guardado.'], 502);
        }

        $ahora = date('Y-m-d H:i:s');
        $res   = ['creados' => [], 'actualizados' => [], 'sin_cambios' => [], 'cerrados_en_sri' => []];
        $db->transStart();
        foreach ($r['establecimientos'] as $e) {
            if ($e['codigo'] === '000') {
                continue;
            }
            $local = $db->table('establecimientos')->where('codigo', $e['codigo'])->get()->getRowArray();
            if (! $e['abierto']) {
                $res['cerrados_en_sri'][] = $e['codigo'];
            }
            if ($local) {
                if (($local['nombre_comercial'] ?? null) === $e['nombre_comercial'] && $local['direccion'] === $e['direccion']) {
                    $res['sin_cambios'][] = $e['codigo'];
                    continue;
                }
                $db->table('establecimientos')->where('id', $local['id'])->update([
                    'nombre_comercial' => $e['nombre_comercial'], 'direccion' => $e['direccion'] ?: $local['direccion'], 'updated_at' => $ahora,
                ]);
                $res['actualizados'][] = $e['codigo'];
                continue;
            }
            $db->table('establecimientos')->insert([
                'codigo' => $e['codigo'], 'nombre' => $e['nombre_comercial'] ?: "Establecimiento {$e['codigo']}", 'nombre_comercial' => $e['nombre_comercial'],
                'direccion' => $e['direccion'], 'activo' => $e['abierto'] ? 1 : 0, 'created_at' => $ahora, 'updated_at' => $ahora,
            ]);
            EstructuraEmision::crearPunto((int) $db->insertID(), '001', 'Caja 1');
            $res['creados'][] = $e['codigo'];
        }
        $db->transComplete();

        return $this->respond($res);
    }

    // ------------------------------------------------------------ firma electrónica
    /** Estado de la firma registrada (nunca expone la clave ni el archivo). */
    public function firma()
    {
        return $this->respond(FirmaElectronica::estado());
    }

    /** Registra (o reemplaza) la firma electrónica .p12 con su clave; ambos se guardan cifrados. */
    public function registrarFirma()
    {
        $f     = $this->request->getFile('archivo');
        $clave = (string) $this->request->getPost('clave');
        if (! $f || ! $f->isValid() || $f->hasMoved()) {
            return $this->errorValidacion(['archivo' => 'Seleccione el archivo de la firma (.p12 o .pfx).']);
        }
        if (! in_array(strtolower($f->getClientExtension()), ['p12', 'pfx'], true)) {
            return $this->errorValidacion(['archivo' => 'El archivo debe tener extensión .p12 o .pfx.']);
        }
        if ($clave === '') {
            return $this->errorValidacion(['clave' => 'Ingrese la clave de la firma.']);
        }
        $empresa = db_connect()->table('empresa')->select('ruc')->where('id', 1)->get()->getRowArray();

        try {
            $r = FirmaElectronica::procesar((string) file_get_contents($f->getTempName()), $clave, $empresa['ruc']);
            FirmaElectronica::guardar($r['p12'], $clave, $r['info']);
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], 422);
        }

        return $this->respond(FirmaElectronica::estado() + ['advertencias' => $r['advertencias']]);
    }

    public function eliminarFirma()
    {
        FirmaElectronica::eliminar();

        return $this->respond(['mensaje' => 'Firma electrónica eliminada.']);
    }
}
