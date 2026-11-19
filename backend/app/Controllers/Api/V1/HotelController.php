<?php

namespace App\Controllers\Api\V1;

use App\Services\HotelService;

/** Administración hotelera: habitaciones, reservas, estancias y cuenta del huésped. */
class HotelController extends BaseApi
{
    private function ejecutar(callable $fn, int $ok = 200)
    {
        try {
            return $this->respond($fn(new HotelService(), $this->usuario()), $ok);
        } catch (\App\Services\CreditoException $e) {
            return $this->respond(['mensaje' => $e->getMessage(), 'codigo' => 'CREDITO_AUTORIZACION'], 409);
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], $e->getCode() ?: 422);
        }
    }

    private function estab(): ?int
    {
        return ($e = (int) $this->request->getGet('establecimiento_id')) ? $e : null;
    }

    public function tablero()
    {
        $desde = (string) $this->request->getGet('desde');
        $desde = preg_match('/^\d{4}-\d{2}-\d{2}$/', $desde) ? $desde : date('Y-m-d');
        $dias  = max(1, min(31, (int) ($this->request->getGet('dias') ?: 14)));

        return $this->ejecutar(fn (HotelService $s, array $u) => $s->tablero($desde, $dias, HotelService::agencia($u), $this->estab()));
    }

    public function disponibilidad()
    {
        $g = $this->request->getGet();

        return $this->ejecutar(function (HotelService $s, array $u) use ($g) {
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($g['entrada'] ?? '')) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($g['salida'] ?? '')) || $g['salida'] <= $g['entrada']) {
                throw new \DomainException('Indique fechas de entrada y salida válidas.');
            }

            return $s->disponibilidad($g['entrada'], $g['salida'], HotelService::agencia($u), $this->estab(), ((int) ($g['tipo_id'] ?? 0)) ?: null, ((int) ($g['excluir'] ?? 0)) ?: null);
        });
    }

    // Tipos y habitaciones
    public function tipos()
    {
        return $this->ejecutar(fn (HotelService $s) => $s->tipos($this->request->getGet('activos') === '1'));
    }

    public function guardarTipo($id = null)
    {
        $d = $this->datos();

        return $this->ejecutar(fn (HotelService $s) => $s->guardarTipo($d, $id ? (int) $id : null), $id ? 200 : 201);
    }

    public function habitaciones()
    {
        $todas = $this->request->getGet('activas') === '0';

        return $this->ejecutar(fn (HotelService $s, array $u) => $s->habitaciones(HotelService::agencia($u), $this->estab(), ! $todas));
    }

    public function guardarHabitacion($id = null)
    {
        $d = $this->datos();

        return $this->ejecutar(fn (HotelService $s, array $u) => $s->guardarHabitacion($d, $id ? (int) $id : null, $u), $id ? 200 : 201);
    }

    public function estadoHabitacion($id = null)
    {
        $d = $this->datos();

        return $this->ejecutar(fn (HotelService $s, array $u) => $s->estadoHabitacion((int) $id, (string) ($d['estado'] ?? ''), $u));
    }

    // Reservas y estancias
    public function reservas()
    {
        [$limit, $offset] = $this->paginar(100);
        $f = $this->request->getGet() + ['limit' => $limit, 'offset' => $offset];

        return $this->ejecutar(fn (HotelService $s, array $u) => $s->listar($f, HotelService::agencia($u)));
    }

    public function reserva($id = null)
    {
        return $this->ejecutar(fn (HotelService $s, array $u) => $s->obtener((int) $id, $u));
    }

    public function guardarReserva($id = null)
    {
        $d = $this->datos();

        return $this->ejecutar(fn (HotelService $s, array $u) => $s->guardarReserva($d, $id ? (int) $id : null, $u), $id ? 200 : 201);
    }

    public function checkin($id = null)
    {
        return $this->ejecutar(fn (HotelService $s, array $u) => $s->checkin((int) $id, $u));
    }

    public function cancelar($id = null)
    {
        $d = $this->datos();

        return $this->ejecutar(fn (HotelService $s, array $u) => $s->cancelar((int) $id, (string) ($d['motivo'] ?? ''), $u));
    }

    public function agregarCargo($id = null)
    {
        $d = $this->datos();

        return $this->ejecutar(fn (HotelService $s, array $u) => $s->agregarCargo((int) $id, $d, $u), 201);
    }

    public function anularCargo($id = null)
    {
        return $this->ejecutar(fn (HotelService $s, array $u) => $s->anularCargo((int) $id, $u));
    }

    public function checkout($id = null)
    {
        $d = $this->datos();

        return $this->ejecutar(function (HotelService $s, array $u) use ($id, $d) {
            $r = $s->checkout((int) $id, $d, $u);
            \App\Services\EnvioSriService::enSegundoPlano();

            return $r;
        });
    }

    public function facturar($id = null)
    {
        $d = $this->datos();

        return $this->ejecutar(function (HotelService $s, array $u) use ($id, $d) {
            $r = $s->facturar((int) $id, $d, $u);
            \App\Services\EnvioSriService::enSegundoPlano();

            return $r;
        });
    }
}
