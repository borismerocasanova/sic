<?php

namespace App\Controllers\Api\V1;

use App\Libraries\ConsultaSri;
use App\Libraries\Sri\Identificacion;

class ProveedoresController extends BaseApi
{
    public function index()
    {
        [$limit, $offset, $pagina] = $this->paginar(200);
        $b = db_connect()->table('proveedores');
        if ($this->request->getGet('activos') !== '0') {
            $b->where('activo', 1);
        }
        if ($q = trim((string) $this->request->getGet('q'))) {
            $b->groupStart()->like('razon_social', $q)->orLike('nombre_comercial', $q)->orLike('identificacion', $q)->groupEnd();
        }
        $total = $b->countAllResults(false);

        return $this->respond(['items' => $b->orderBy('razon_social')->limit($limit, $offset)->get()->getResultArray(), 'total' => $total, 'page' => $pagina, 'limit' => $limit]);
    }

    /**
     * Autocompleta razón social, nombre comercial y dirección desde el servicio de consulta del SRI (RUC) o del Registro Civil (cédula).
     * ?tipo=04|05 &identificacion= &id= (al editar, para no marcarlo como duplicado)
     */
    public function consultar()
    {
        $tipo = (string) $this->request->getGet('tipo');
        $id   = trim((string) $this->request->getGet('identificacion'));
        if (($msg = Identificacion::validar($tipo, $id)) || ! in_array($tipo, ['04', '05'], true)) {
            return $this->errorValidacion(['identificacion' => $msg ?: 'La consulta solo aplica a cédula o RUC.']);
        }
        $editando = (int) $this->request->getGet('id');
        $ex = db_connect()->table('proveedores')->where('identificacion', $id)->get()->getRowArray();
        if ($ex && (int) $ex['id'] !== $editando) {
            return $this->respond(['origen' => 'local', 'existe' => true, 'proveedor' => $ex]);
        }

        $clave = $tipo === '05' ? 'sic.consultaCedulaUrl' : 'sic.consultaRucUrl';
        if ((string) env($clave, '') === '') {
            return $this->respond(['mensaje' => 'La consulta automática no está configurada. Ingrese los datos manualmente.'], 501);
        }
        $d = ConsultaSri::consultar($clave, $id);
        if ($d === null) {
            return $this->respond(['mensaje' => 'El servicio de consulta no está disponible. Ingrese los datos manualmente.'], 502);
        }

        $adv = [];
        $comercial = $direccion = null;
        if ($tipo === '04') {
            $r = ConsultaSri::normalizarRuc($d, $id);
            if (! $r) {
                return $this->respond(['mensaje' => 'No se encontraron datos para ese RUC.'], 404);
            }
            $nombre    = $r['razon_social'];
            $direccion = ConsultaSri::direccionPrincipal($r['establecimientos']);
            $adv       = $r['advertencias'];
            $abiertos  = array_values(array_filter($r['establecimientos'], fn ($e) => $e['abierto'] && $e['nombre_comercial']));
            $matriz    = array_values(array_filter($abiertos, fn ($e) => $e['matriz']));
            $comercial = ($matriz[0] ?? $abiertos[0] ?? [])['nombre_comercial'] ?? null;
        } else {
            $nombre = trim((string) ($d['nombreCompleto'] ?? ''));
            if ($nombre === '') {
                return $this->respond(['mensaje' => 'No se encontraron datos para esa cédula.'], 404);
            }
            if (! empty($d['fechaDefuncion'])) {
                $adv[] = 'El servicio indica fecha de defunción para esta cédula.';
            }
        }

        return $this->respond([
            'origen' => 'externo', 'existe' => false, 'advertencias' => $adv,
            'proveedor' => ['tipo_identificacion' => $tipo, 'identificacion' => $id, 'razon_social' => mb_strtoupper($nombre), 'nombre_comercial' => $comercial ? mb_strtoupper($comercial) : null, 'direccion' => $direccion],
        ]);
    }

    private function validar(array $d, ?int $id): ?array
    {
        $tipo = (string) ($d['tipo_identificacion'] ?? '');
        $ident = trim((string) ($d['identificacion'] ?? ''));
        if ($tipo === Identificacion::CONSUMIDOR_FINAL || ($msg = Identificacion::validar($tipo, $ident))) {
            return ['identificacion' => $msg ?? 'Un proveedor no puede ser consumidor final.'];
        }
        if (! $this->validateData($d, ['razon_social' => 'required|max_length[300]', 'email' => 'permit_empty|valid_email|max_length[150]', 'telefono' => 'permit_empty|max_length[30]', 'plazo_dias' => 'permit_empty|is_natural|less_than[366]'])) {
            return $this->validator->getErrors();
        }
        $q = db_connect()->table('proveedores')->where('identificacion', $ident);
        if ($id) {
            $q->where('id !=', $id);
        }
        if ($q->countAllResults()) {
            return ['identificacion' => 'Ya existe un proveedor con esa identificación.'];
        }

        return null;
    }

    private function campos(array $d): array
    {
        return [
            'tipo_identificacion' => $d['tipo_identificacion'], 'identificacion' => trim($d['identificacion']), 'razon_social' => trim($d['razon_social']),
            'nombre_comercial' => trim((string) ($d['nombre_comercial'] ?? '')) ?: null, 'direccion' => trim((string) ($d['direccion'] ?? '')) ?: null,
            'email' => trim((string) ($d['email'] ?? '')) ?: null, 'telefono' => trim((string) ($d['telefono'] ?? '')) ?: null, 'plazo_dias' => (int) ($d['plazo_dias'] ?? 0),
        ];
    }

    public function create()
    {
        $d = $this->datos();
        if ($e = $this->validar($d, null)) {
            return $this->errorValidacion($e);
        }
        $db = db_connect();
        $a  = date('Y-m-d H:i:s');
        $db->table('proveedores')->insert($this->campos($d) + ['activo' => 1, 'created_at' => $a, 'updated_at' => $a]);

        return $this->respondCreated($db->table('proveedores')->where('id', $db->insertID())->get()->getRowArray());
    }

    public function update($id = null)
    {
        $db = db_connect();
        if (! $db->table('proveedores')->where('id', $id)->countAllResults()) {
            return $this->failNotFound('Proveedor no encontrado.');
        }
        $d = $this->datos();
        if ($e = $this->validar($d, (int) $id)) {
            return $this->errorValidacion($e);
        }
        $db->table('proveedores')->where('id', $id)->update($this->campos($d) + ['activo' => (int) (bool) ($d['activo'] ?? 1), 'updated_at' => date('Y-m-d H:i:s')]);

        return $this->respond($db->table('proveedores')->where('id', $id)->get()->getRowArray());
    }
}
