<?php

namespace App\Controllers\Api\V1;

/** Entidades financieras y cuentas bancarias de la empresa (destino de transferencias/depósitos). Solo admin. */
class BancosController extends BaseApi
{
    public function entidades()
    {
        $filas = db_connect()->query(
            'SELECT e.id, e.nombre, e.activo,
                    (SELECT COUNT(*) FROM cuentas_bancarias c WHERE c.entidad_id = e.id) AS cuentas,
                    (SELECT COUNT(*) FROM venta_pagos vp WHERE vp.entidad_origen_id = e.id) AS usos
               FROM entidades_financieras e ORDER BY e.nombre'
        )->getResultArray();

        return $this->respond(['items' => $filas]);
    }

    public function crearEntidad()
    {
        $d = $this->datos();
        if (! $this->validateData($d, ['nombre' => 'required|max_length[120]|is_unique[entidades_financieras.nombre]'])) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        db_connect()->table('entidades_financieras')->insert(['nombre' => trim($d['nombre']), 'activo' => 1]);

        return $this->respondCreated(['id' => db_connect()->insertID()]);
    }

    public function actualizarEntidad($id = null)
    {
        $d = $this->datos();
        if (! $this->validateData($d, ['nombre' => "required|max_length[120]|is_unique[entidades_financieras.nombre,id,$id]"])) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        $db = db_connect();
        if (! $db->table('entidades_financieras')->where('id', $id)->countAllResults()) {
            return $this->failNotFound('Entidad no encontrada.');
        }
        $db->table('entidades_financieras')->where('id', $id)->update(['nombre' => trim($d['nombre']), 'activo' => (int) (bool) ($d['activo'] ?? 1)]);

        return $this->respond(['id' => (int) $id]);
    }

    // ------------------------------------------------------------------ tipos de tarjeta
    public function tiposTarjeta()
    {
        $filas = db_connect()->query('SELECT t.id, t.nombre, t.activo, (SELECT COUNT(*) FROM venta_pagos vp WHERE vp.tarjeta_tipo = t.nombre) AS usos FROM tipos_tarjeta t ORDER BY t.nombre')->getResultArray();

        return $this->respond(['items' => $filas]);
    }

    public function crearTipoTarjeta()
    {
        $d = $this->datos();
        $d['nombre'] = mb_strtoupper(trim((string) ($d['nombre'] ?? '')));
        if (! $this->validateData($d, ['nombre' => 'required|max_length[30]|is_unique[tipos_tarjeta.nombre]'])) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        db_connect()->table('tipos_tarjeta')->insert(['nombre' => $d['nombre'], 'activo' => 1]);

        return $this->respondCreated(['id' => db_connect()->insertID()]);
    }

    public function actualizarTipoTarjeta($id = null)
    {
        $d = $this->datos();
        $d['nombre'] = mb_strtoupper(trim((string) ($d['nombre'] ?? '')));
        if (! $this->validateData($d, ['nombre' => "required|max_length[30]|is_unique[tipos_tarjeta.nombre,id,$id]"])) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        $db = db_connect();
        if (! $db->table('tipos_tarjeta')->where('id', $id)->countAllResults()) {
            return $this->failNotFound('Tipo de tarjeta no encontrado.');
        }
        $db->table('tipos_tarjeta')->where('id', $id)->update(['nombre' => $d['nombre'], 'activo' => (int) (bool) ($d['activo'] ?? 1)]);

        return $this->respond(['id' => (int) $id]);
    }

    // ------------------------------------------------------------------ cuentas
    public function cuentas()
    {
        $filas = db_connect()->query(
            'SELECT cb.id, cb.entidad_id, e.nombre AS entidad, cb.tipo_cuenta, cb.numero, cb.titular, cb.alias, cb.activo,
                    (SELECT COUNT(*) FROM venta_pagos vp WHERE vp.cuenta_empresa_id = cb.id) AS usos
               FROM cuentas_bancarias cb JOIN entidades_financieras e ON e.id = cb.entidad_id ORDER BY cb.activo DESC, e.nombre, cb.numero'
        )->getResultArray();

        return $this->respond(['items' => $filas]);
    }

    private function reglasCuenta(): array
    {
        return [
            'entidad_id'  => 'required|is_natural_no_zero|is_not_unique[entidades_financieras.id]',
            'tipo_cuenta' => 'required|in_list[CORRIENTE,AHORROS]',
            'numero'      => 'required|regex_match[/^[0-9A-Za-z\-]{4,30}$/]',
            'titular'     => 'permit_empty|max_length[150]',
            'alias'       => 'permit_empty|max_length[100]',
        ];
    }

    public function crearCuenta()
    {
        $d = $this->datos();
        if (! $this->validateData($d, $this->reglasCuenta())) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        $db = db_connect();
        if ($db->table('cuentas_bancarias')->where(['entidad_id' => $d['entidad_id'], 'numero' => $d['numero']])->countAllResults()) {
            return $this->errorValidacion(['numero' => 'Esa cuenta ya está registrada en la entidad.']);
        }
        $ahora = date('Y-m-d H:i:s');
        $db->table('cuentas_bancarias')->insert($this->campos($d) + ['activo' => 1, 'created_at' => $ahora, 'updated_at' => $ahora]);

        return $this->respondCreated(['id' => $db->insertID()]);
    }

    public function actualizarCuenta($id = null)
    {
        $db = db_connect();
        if (! $db->table('cuentas_bancarias')->where('id', $id)->countAllResults()) {
            return $this->failNotFound('Cuenta no encontrada.');
        }
        $d = $this->datos();
        if (! $this->validateData($d, $this->reglasCuenta())) {
            return $this->errorValidacion($this->validator->getErrors());
        }
        if ($db->table('cuentas_bancarias')->where(['entidad_id' => $d['entidad_id'], 'numero' => $d['numero'], 'id !=' => $id])->countAllResults()) {
            return $this->errorValidacion(['numero' => 'Esa cuenta ya está registrada en la entidad.']);
        }
        $db->table('cuentas_bancarias')->where('id', $id)->update($this->campos($d) + ['activo' => (int) (bool) ($d['activo'] ?? 1), 'updated_at' => date('Y-m-d H:i:s')]);

        return $this->respond(['id' => (int) $id]);
    }

    private function campos(array $d): array
    {
        return [
            'entidad_id' => (int) $d['entidad_id'], 'tipo_cuenta' => $d['tipo_cuenta'], 'numero' => $d['numero'],
            'titular' => trim((string) ($d['titular'] ?? '')) ?: null, 'alias' => trim((string) ($d['alias'] ?? '')) ?: null,
        ];
    }
}
