<?php

namespace App\Controllers\Api\V1;

use App\Libraries\Auth;
use App\Services\AgendaService;
use App\Services\EntregaService;
use App\Services\InstaladorService;

/** Agenda de instalaciones e instaladores (horario y ausencias). */
class InstalacionesController extends BaseApi
{
    private function ejecutar(callable $fn)
    {
        try {
            return $this->respond($fn(new AgendaService()));
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], $e->getCode() ?: 422);
        }
    }

    public function agenda()
    {
        $g = $this->request->getGet();

        return $this->ejecutar(fn (AgendaService $s) => $s->agenda((string) ($g['desde'] ?? date('Y-m-d')), (string) ($g['hasta'] ?? date('Y-m-d')), (int) ($g['instalador_id'] ?? 0) ?: null, EntregaService::alcance($this->usuario())));
    }

    public function disponibilidad()
    {
        $g = $this->request->getGet();

        return $this->ejecutar(fn (AgendaService $s) => $s->disponibilidad((string) ($g['fecha'] ?? ''), (string) ($g['hora'] ?? ''), (int) ($g['minutos'] ?? 0), (int) ($g['excepto'] ?? 0) ?: null));
    }

    /** Los activos con su horario (para la agenda). Con ?gestion=1, el directorio completo (administración y supervisión). */
    public function instaladores()
    {
        if ($this->request->getGet('gestion') === '1' && Auth::tiene($this->usuario(), 'admin', 'supervisor')) {
            return $this->ejecutar(fn () => ['items' => (new InstaladorService())->directorio((string) $this->request->getGet('q'), $this->request->getGet('inactivos') === '1')]);
        }

        return $this->ejecutar(fn (AgendaService $s) => ['items' => $s->instaladores()]);
    }

    public function instalador($id = null)
    {
        return $this->ejecutar(fn () => (new InstaladorService())->obtener((int) $id));
    }

    public function crear()
    {
        $d = $this->datos();

        return $this->ejecutar(fn () => (new InstaladorService())->guardar(null, $d));
    }

    public function actualizar($id = null)
    {
        $d = $this->datos();

        return $this->ejecutar(fn () => (new InstaladorService())->guardar((int) $id, $d));
    }

    public function horario($id = null)
    {
        $d = $this->datos();

        return $this->ejecutar(function (AgendaService $s) use ($id, $d) {
            $s->guardarHorario((int) $id, (array) ($d['horario'] ?? []));

            return (new InstaladorService())->obtener((int) $id);
        });
    }

    public function crearAusencia($id = null)
    {
        $d = $this->datos();

        return $this->ejecutar(function (AgendaService $s) use ($id, $d) {
            $s->crearAusencia((int) $id, $d);

            return (new InstaladorService())->obtener((int) $id);
        });
    }

    public function quitarAusencia($id = null, $ausenciaId = null)
    {
        return $this->ejecutar(function (AgendaService $s) use ($id, $ausenciaId) {
            $s->quitarAusencia((int) $id, (int) $ausenciaId);

            return (new InstaladorService())->obtener((int) $id);
        });
    }
}
