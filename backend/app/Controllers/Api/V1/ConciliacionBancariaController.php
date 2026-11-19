<?php

namespace App\Controllers\Api\V1;

use App\Libraries\Auth;
use App\Services\ConciliacionBancariaService;

/** Conciliación de comprobantes bancarios contra el extracto (administración y supervisión global: las cuentas son de toda la empresa). */
class ConciliacionBancariaController extends BaseApi
{
    private function ejecutar(callable $fn, int $ok = 200)
    {
        $u = $this->usuario();
        if (Auth::alcance($u) !== null) {
            return $this->respond(['mensaje' => 'La conciliación bancaria está disponible para administración y supervisión global.'], 403);
        }
        try {
            return $this->respond($fn(new ConciliacionBancariaService(), $u), $ok);
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], $e->getCode() ?: 422);
        }
    }

    public function extractos()
    {
        return $this->ejecutar(fn (ConciliacionBancariaService $s) => ['items' => $s->extractos((int) $this->request->getGet('cuenta_empresa_id') ?: null)]);
    }

    /** { cuenta_empresa_id, nombre?, movimientos: [{fecha, descripcion, referencia, monto, saldo}], simular? } */
    public function importar()
    {
        $d = $this->datos();

        return $this->ejecutar(fn (ConciliacionBancariaService $s, array $u) => $s->importar((int) ($d['cuenta_empresa_id'] ?? 0), $d['nombre'] ?? null, (array) ($d['movimientos'] ?? []), (int) $u['id'], ! empty($d['simular'])), 201);
    }

    public function anularExtracto($id = null)
    {
        return $this->ejecutar(fn (ConciliacionBancariaService $s) => $s->anularExtracto((int) $id));
    }

    public function movimientos()
    {
        [$limit, $offset, $pagina] = $this->paginar(200);
        $g = $this->request->getGet();

        return $this->ejecutar(fn (ConciliacionBancariaService $s) => $s->movimientos($g, $limit, $offset) + ['page' => $pagina, 'limit' => $limit]);
    }

    public function sugerencias($id = null)
    {
        return $this->ejecutar(fn (ConciliacionBancariaService $s) => $s->sugerencias((int) $id, trim((string) $this->request->getGet('q')) ?: null));
    }

    public function conciliar($id = null)
    {
        $d = $this->datos();

        return $this->ejecutar(fn (ConciliacionBancariaService $s, array $u) => $s->conciliar((int) $id, (array) ($d['claves'] ?? []), (int) $u['id']));
    }

    public function deshacer($id = null)
    {
        return $this->ejecutar(fn (ConciliacionBancariaService $s) => $s->deshacer((int) $id));
    }

    public function ignorar($id = null)
    {
        $d = $this->datos();

        return $this->ejecutar(fn (ConciliacionBancariaService $s) => $s->ignorar((int) $id, ! isset($d['ignorar']) || (bool) $d['ignorar'], $d['nota'] ?? null));
    }

    public function automatica()
    {
        $d = $this->datos();

        return $this->ejecutar(fn (ConciliacionBancariaService $s, array $u) => $s->automatica(['cuenta_empresa_id' => $d['cuenta_empresa_id'] ?? null, 'extracto_id' => $d['extracto_id'] ?? null], (int) $u['id']));
    }

    // ---- Libro contable y cierre del período
    public function libroSugerencias($id = null)
    {
        return $this->ejecutar(fn (ConciliacionBancariaService $s, array $u) => $s->libroSugerencias((int) $id, trim((string) $this->request->getGet('q')) ?: null, (int) $u['id']));
    }

    public function conciliarLibro($id = null)
    {
        $d = $this->datos();

        return $this->ejecutar(fn (ConciliacionBancariaService $s, array $u) => $s->conciliarLibro((int) $id, (array) ($d['lineas'] ?? []), (int) $u['id']));
    }

    public function registrarAsiento($id = null)
    {
        $d = $this->datos();

        return $this->ejecutar(fn (ConciliacionBancariaService $s, array $u) => $s->registrarAsiento((int) $id, $d, (int) $u['id']), 201);
    }

    public function marcarInicial($id = null)
    {
        $d = $this->datos();

        return $this->ejecutar(fn (ConciliacionBancariaService $s, array $u) => $s->marcarInicial((int) $id, ! isset($d['marcar']) || (bool) $d['marcar'], (int) $u['id']));
    }

    public function automaticaLibro()
    {
        $d = $this->datos();

        return $this->ejecutar(fn (ConciliacionBancariaService $s, array $u) => $s->automaticaLibro(['cuenta_empresa_id' => $d['cuenta_empresa_id'] ?? null, 'extracto_id' => $d['extracto_id'] ?? null], (int) $u['id']));
    }

    public function cierre()
    {
        $g = $this->request->getGet();
        $corte = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($g['corte'] ?? '')) ? $g['corte'] : date('Y-m-d');

        return $this->ejecutar(fn (ConciliacionBancariaService $s, array $u) => $s->cierre((int) ($g['cuenta_empresa_id'] ?? 0), $corte, is_numeric($g['saldo_extracto'] ?? null) ? (float) $g['saldo_extracto'] : null, (int) $u['id']));
    }

    public function cerrar()
    {
        $d = $this->datos();
        $corte = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($d['fecha_corte'] ?? '')) ? $d['fecha_corte'] : '';
        if (! $corte) {
            return $this->errorValidacion(['fecha_corte' => 'Indique la fecha de corte.']);
        }

        return $this->ejecutar(fn (ConciliacionBancariaService $s, array $u) => $s->cerrar((int) ($d['cuenta_empresa_id'] ?? 0), $corte, is_numeric($d['saldo_extracto'] ?? null) ? (float) $d['saldo_extracto'] : null, $d['observaciones'] ?? null, (int) $u['id']), 201);
    }

    public function cierres()
    {
        return $this->ejecutar(fn (ConciliacionBancariaService $s) => ['items' => $s->cierres((int) $this->request->getGet('cuenta_empresa_id') ?: null)]);
    }
}
