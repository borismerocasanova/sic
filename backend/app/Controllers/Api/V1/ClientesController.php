<?php

namespace App\Controllers\Api\V1;

use App\Libraries\ConsultaSri;
use App\Libraries\Sri\Identificacion;
use App\Models\ClienteModel;

class ClientesController extends BaseApi
{
    public function index()
    {
        [$limit, $offset, $pagina] = $this->paginar();
        $q = trim((string) $this->request->getGet('q'));
        $m = new ClienteModel();
        $m->where('activo', 1);
        if ($q !== '') {
            $m->groupStart()->like('razon_social', $q)->orLike('identificacion', $q)->groupEnd();
        }
        $total = $m->countAllResults(false);

        return $this->respond(['items' => $m->orderBy('razon_social')->findAll($limit, $offset), 'total' => $total, 'page' => $pagina, 'limit' => $limit]);
    }

    /**
     * Autocompleta nombre/razón social desde el servicio externo de consulta (cédula o RUC).
     * URLs en .env: sic.consultaCedulaUrl / sic.consultaRucUrl con el marcador {id}.
     */
    public function consultar()
    {
        $tipo = (string) $this->request->getGet('tipo');
        $id   = trim((string) $this->request->getGet('identificacion'));
        if (($msg = Identificacion::validar($tipo, $id)) || ! in_array($tipo, ['04', '05'], true)) {
            return $this->errorValidacion(['identificacion' => $msg ?: 'La consulta solo aplica a cédula o RUC.']);
        }

        // Si ya está registrado no hace falta consultar
        $editando = (int) $this->request->getGet('id'); // al editar un cliente se puede refrescar su información desde el SRI
        if (($c = (new ClienteModel())->where('identificacion', $id)->first()) && (int) $c['id'] !== $editando) {
            return $this->respond(['origen' => 'local', 'cliente' => $c, 'existe' => true]);
        }

        $clave = $tipo === '05' ? 'sic.consultaCedulaUrl' : 'sic.consultaRucUrl';
        if ((string) env($clave, '') === '') {
            return $this->respond(['mensaje' => 'La consulta automática no está configurada. Ingrese los datos manualmente.'], 501);
        }
        $d = ConsultaSri::consultar($clave, $id);
        if ($d === null) {
            return $this->respond(['mensaje' => 'El servicio de consulta no está disponible. Ingrese los datos manualmente.'], 502);
        }

        [$nombre, $direccion, $advertencias, $especial] = $tipo === '04' ? $this->datosRuc($d, $id) : $this->datosCedula($d);
        if ($nombre === '') {
            return $this->respond(['mensaje' => 'No se encontraron datos para esa identificación.'], 404);
        }

        return $this->respond([
            'origen' => 'externo', 'existe' => false, 'advertencias' => $advertencias,
            'cliente' => ['tipo_identificacion' => $tipo, 'identificacion' => $id, 'razon_social' => mb_strtoupper($nombre), 'direccion' => $direccion, 'contribuyente_especial' => $especial],
        ]);
    }

    /** {identificacion, nombreCompleto, fechaDefuncion} */
    private function datosCedula(array $d): array
    {
        $adv = empty($d['fechaDefuncion']) ? [] : ['El servicio indica fecha de defunción para esta cédula. Verifique antes de facturar.'];

        return [trim((string) ($d['nombreCompleto'] ?? '')), null, $adv, false];
    }

    /** RUC: razón social, dirección principal y advertencias del SRI (estado, contribuyente fantasma...). */
    private function datosRuc(array $d, string $ruc): array
    {
        $r = ConsultaSri::normalizarRuc($d, $ruc);
        if (! $r) {
            return ['', null, [], false];
        }

        return [$r['razon_social'], ConsultaSri::direccionPrincipal($r['establecimientos']), $r['advertencias'], $r['contribuyente_especial']];
    }

    public function create()
    {
        $d = $this->datos();
        if ($e = $this->validar($d)) {
            return $this->errorValidacion($e);
        }
        $m  = new ClienteModel();
        $id = $m->insert($this->limpiar($d), true);

        return $this->respondCreated($m->find($id));
    }

    public function update($id = null)
    {
        $m = new ClienteModel();
        if (! $m->find($id) || (int) $id === 1) { // el consumidor final no se edita
            return $this->failNotFound('Cliente no encontrado o no editable.');
        }
        $d = $this->datos();
        if ($e = $this->validar($d, (int) $id)) {
            return $this->errorValidacion($e);
        }
        $m->update($id, $this->limpiar($d));

        return $this->respond($m->find($id));
    }

    private function validar(array $d, ?int $id = null): array
    {
        // El formulario envía booleanos (true/false): se normalizan a 0/1 antes de validar
        if (array_key_exists('contribuyente_especial', $d)) {
            $d['contribuyente_especial'] = filter_var($d['contribuyente_especial'], FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
        }
        $ok = $this->validateData($d, [
            'tipo_identificacion' => 'required|in_list[04,05,06,08]',
            'identificacion'      => "required|max_length[20]|is_unique[clientes.identificacion,id,$id]",
            'razon_social'        => 'required|max_length[300]',
            'email'               => 'permit_empty|valid_email|max_length[150]',
            'contribuyente_especial' => 'permit_empty|in_list[0,1]',
            'telefono'            => 'permit_empty|max_length[30]',
            'direccion'           => 'permit_empty|max_length[300]',
        ]);
        $errores = $ok ? [] : $this->validator->getErrors();
        if (! $errores && ($msg = Identificacion::validar($d['tipo_identificacion'], $d['identificacion']))) {
            $errores['identificacion'] = $msg;
        }

        return $errores;
    }

    private function limpiar(array $d): array
    {
        $o = array_intersect_key($d, array_flip(['tipo_identificacion', 'identificacion', 'razon_social', 'direccion', 'email', 'telefono']));
        $o['email'] = strtolower(trim((string) ($o['email'] ?? ''))) ?: null;
        $o['contribuyente_especial'] = (int) (bool) ($d['contribuyente_especial'] ?? 0);
        $o['razon_social'] = mb_strtoupper(trim($o['razon_social']));
        // El crédito (cupo, plazo, bloqueo) solo lo define administración o supervisión
        if (\App\Libraries\Auth::tiene($this->usuario(), 'admin', 'supervisor') && array_key_exists('credito_activo', $d)) {
            $o['credito_activo']     = (int) (bool) $d['credito_activo'];
            $o['limite_credito']     = max(0, round((float) ($d['limite_credito'] ?? 0), 2));
            $o['plazo_credito_dias'] = max(0, min(365, (int) ($d['plazo_credito_dias'] ?? 30)));
            $o['credito_bloqueado']  = (int) (bool) ($d['credito_bloqueado'] ?? 0);
        }

        return $o;
    }
}
