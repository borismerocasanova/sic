<?php

namespace App\Services;

use CodeIgniter\Database\BaseConnection;

/** Agenda de los instaladores: horario semanal, ausencias, disponibilidad e instalaciones programadas. Su ficha la maneja InstaladorService. */
class AgendaService
{
    /** Horario de quien no tiene uno propio configurado: lunes a viernes de 08:00 a 17:00. */
    private const HORARIO_DEFECTO = [1, 2, 3, 4, 5];

    private BaseConnection $db;

    public function __construct()
    {
        $this->db = db_connect();
    }

    private static function error(string $m, int $code = 422): \DomainException
    {
        return new \DomainException($m, $code);
    }

    public static function fechaHora(string $v, string $campo): string
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T]([01]\d|2[0-3]):([0-5]\d)(:\d{2})?$/', trim($v), $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw self::error("{$campo}: fecha u hora inválida.");
        }

        return "{$m[1]}-{$m[2]}-{$m[3]} {$m[4]}:{$m[5]}:00";
    }

    private static function hora(string $v): string
    {
        if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d(:00)?$/', $v)) {
            throw self::error('Hora inválida en el horario.');
        }

        return substr($v, 0, 5);
    }

    /** Instaladores activos con su horario (`propio` indica si lo tiene configurado). */
    public function instaladores(?int $id = null): array
    {
        $b = $this->db->table('instaladores')->select('id, identificacion, nombre, nombre_comercial, telefono, especialidades, cobertura')->where('activo', 1);
        if ($id) {
            $b->where('id', $id);
        }

        return $this->conHorario($b->orderBy('nombre')->get()->getResultArray());
    }

    /** Agrega a cada fila su horario semanal (o el predeterminado). */
    public function conHorario(array $filas): array
    {
        if (! $filas) {
            return [];
        }
        $horarios = [];
        foreach ($this->db->table('instalador_horarios')->whereIn('instalador_id', array_column($filas, 'id'))->orderBy('dia')->orderBy('desde')->get()->getResultArray() as $h) {
            $horarios[$h['instalador_id']][] = ['dia' => (int) $h['dia'], 'desde' => substr($h['desde'], 0, 5), 'hasta' => substr($h['hasta'], 0, 5)];
        }

        return array_map(function ($f) use ($horarios) {
            $f['id']      = (int) $f['id'];
            $f['propio']  = isset($horarios[$f['id']]);
            $f['horario'] = $horarios[$f['id']] ?? array_map(fn ($d) => ['dia' => $d, 'desde' => '08:00', 'hasta' => '17:00'], self::HORARIO_DEFECTO);

            return $f;
        }, $filas);
    }

    /** Un instalador activo, con horario y ausencias vigentes: el que puede agendarse. */
    public function instalador(int $id): array
    {
        $i = $this->instaladores($id)[0] ?? null;
        if (! $i) {
            throw self::error('El instalador no existe o está inactivo.', 404);
        }
        $i['ausencias'] = $this->db->table('instalador_ausencias')->where('instalador_id', $id)->where('hasta >=', date('Y-m-d 00:00:00'))->orderBy('desde')->get()->getResultArray();

        return $i;
    }

    /** Reemplaza el horario semanal. Lista vacía: vuelve al horario por defecto. */
    public function guardarHorario(int $id, array $bloques): array
    {
        $this->instalador($id);
        $filas = [];
        foreach ($bloques as $b) {
            $dia   = (int) ($b['dia'] ?? 0);
            $desde = self::hora((string) ($b['desde'] ?? ''));
            $hasta = self::hora((string) ($b['hasta'] ?? ''));
            if ($dia < 1 || $dia > 7 || $hasta <= $desde) {
                throw self::error('Revise el horario: la hora final debe ser posterior a la inicial.');
            }
            foreach ($filas as $f) {
                if ($f['dia'] === $dia && $desde < $f['hasta'] && $hasta > $f['desde']) {
                    throw self::error('Hay turnos del mismo día que se cruzan.');
                }
            }
            $filas[] = ['instalador_id' => $id, 'dia' => $dia, 'desde' => $desde, 'hasta' => $hasta];
        }
        $this->db->transStart();
        $this->db->table('instalador_horarios')->where('instalador_id', $id)->delete();
        if ($filas) {
            $this->db->table('instalador_horarios')->insertBatch($filas);
        }
        $this->db->transComplete();

        return $this->instalador($id);
    }

    public function crearAusencia(int $id, array $in): array
    {
        $this->instalador($id);
        $desde = self::fechaHora((string) ($in['desde'] ?? ''), 'Desde');
        $hasta = self::fechaHora((string) ($in['hasta'] ?? ''), 'Hasta');
        if ($hasta <= $desde) {
            throw self::error('La ausencia debe terminar después de empezar.');
        }
        if ($n = count($this->ocupaciones($id, $desde, $hasta))) {
            throw self::error("El instalador tiene {$n} instalación(es) programada(s) en ese lapso: reprográmelas antes de registrar la ausencia.", 409);
        }
        $this->db->table('instalador_ausencias')->insert(['instalador_id' => $id, 'desde' => $desde, 'hasta' => $hasta, 'motivo' => mb_substr(trim((string) ($in['motivo'] ?? '')), 0, 200) ?: null, 'created_at' => date('Y-m-d H:i:s')]);

        return $this->instalador($id);
    }

    public function quitarAusencia(int $id, int $ausenciaId): array
    {
        $this->db->table('instalador_ausencias')->where(['id' => $ausenciaId, 'instalador_id' => $id])->delete();

        return $this->instalador($id);
    }

    /** Instalaciones programadas del instalador que se cruzan con el lapso (las de ventas anuladas no ocupan agenda). */
    private function ocupaciones(int $instaladorId, string $desde, string $hasta, ?int $excepto = null): array
    {
        $b = $this->db->table('instalaciones i')->select('i.id, i.inicio, i.fin, v.numero')->join('entregas e', 'e.id = i.entrega_id')->join('ventas v', 'v.id = e.venta_id')
            ->where(['i.instalador_id' => $instaladorId, 'i.estado' => 'PROGRAMADA', 'v.estado' => 'EMITIDA'])->where('i.inicio <', $hasta)->where('i.fin >', $desde);
        if ($excepto) {
            $b->where('i.id !=', $excepto);
        }

        return $b->orderBy('i.inicio')->get()->getResultArray();
    }

    private function ausenciasEntre(int $instaladorId, string $desde, string $hasta): array
    {
        return $this->db->table('instalador_ausencias')->where('instalador_id', $instaladorId)->where('desde <', $hasta)->where('hasta >', $desde)->orderBy('desde')->get()->getResultArray();
    }

    /** Motivo por el que el instalador no puede atender ese lapso, o null si está libre. */
    private function impedimento(array $instalador, string $inicio, string $fin, ?int $excepto = null): ?string
    {
        $dia   = (int) date('N', strtotime($inicio));
        $desde = substr($inicio, 11, 5);
        $hasta = substr($fin, 11, 5);
        if (! array_filter($instalador['horario'], fn ($h) => $h['dia'] === $dia && $h['desde'] <= $desde && $h['hasta'] >= $hasta)) {
            return 'Fuera de su horario';
        }
        if ($a = $this->ausenciasEntre($instalador['id'], $inicio, $fin)) {
            return 'No disponible' . ($a[0]['motivo'] ? ": {$a[0]['motivo']}" : '');
        }
        if ($o = $this->ocupaciones($instalador['id'], $inicio, $fin, $excepto)) {
            return sprintf('Ocupado de %s a %s (venta %s)', substr($o[0]['inicio'], 11, 5), substr($o[0]['fin'], 11, 5), $o[0]['numero']);
        }

        return null;
    }

    /** Valida (dentro de una transacción) que el instalador esté libre; bloquea su ficha para que no se agende dos veces a la vez. */
    public function exigirLibre(int $instaladorId, string $inicio, string $fin, ?int $excepto = null): void
    {
        $this->db->query('SELECT id FROM instaladores WHERE id = ? FOR UPDATE', [$instaladorId]);
        $i = $this->instalador($instaladorId);
        if ($m = $this->impedimento($i, $inicio, $fin, $excepto)) {
            throw self::error("{$i['nombre']} no está disponible en ese horario. {$m}.", 409);
        }
    }

    /** Disponibilidad de todos los instaladores para un día, hora y duración, con lo que cada uno tiene ese día. Libres primero. */
    public function disponibilidad(string $fecha, string $hora, int $minutos, ?int $excepto = null): array
    {
        $inicio = self::fechaHora("{$fecha} {$hora}", 'Inicio');
        if ($minutos < 15 || $minutos > 720) {
            throw self::error('La duración debe estar entre 15 minutos y 12 horas.');
        }
        $fin = date('Y-m-d H:i:s', strtotime($inicio) + $minutos * 60);
        if (substr($fin, 0, 10) !== $fecha) {
            throw self::error('La instalación debe terminar el mismo día.');
        }
        $dia = (int) date('N', strtotime($fecha));
        $out = array_map(function ($i) use ($inicio, $fin, $fecha, $dia, $excepto) {
            $motivo = $this->impedimento($i, $inicio, $fin, $excepto);

            return [
                'id' => $i['id'], 'nombre' => $i['nombre'], 'telefono' => $i['telefono'], 'especialidades' => $i['especialidades'], 'cobertura' => $i['cobertura'],
                'vencidos' => InstaladorService::vencidos($i['id'], $fecha), 'libre' => $motivo === null, 'motivo' => $motivo,
                'turnos' => array_values(array_filter($i['horario'], fn ($h) => $h['dia'] === $dia)),
                'ocupado' => array_map(fn ($o) => ['desde' => substr($o['inicio'], 11, 5), 'hasta' => substr($o['fin'], 11, 5), 'numero' => $o['numero']], $this->ocupaciones($i['id'], "{$fecha} 00:00:00", "{$fecha} 23:59:59", $excepto)),
            ];
        }, $this->instaladores());
        usort($out, fn ($a, $b) => [$b['libre'], count($a['ocupado']), $a['nombre']] <=> [$a['libre'], count($b['ocupado']), $b['nombre']]);

        return ['items' => $out, 'inicio' => $inicio, 'fin' => $fin];
    }

    /** Agenda entre dos fechas: instalaciones y ausencias. $estab limita a una agencia. */
    public function agenda(string $desde, string $hasta, ?int $instaladorId, ?int $estab): array
    {
        foreach ([$desde, $hasta] as $f) {
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $f)) {
                throw self::error('Rango de fechas inválido.');
            }
        }
        $b = $this->db->table('instalaciones i')
            ->select('i.*, em.nombre AS instalador, v.id AS venta_id, v.numero, v.estado AS venta_estado, c.razon_social AS cliente')
            ->join('instaladores em', 'em.id = i.instalador_id')->join('entregas e', 'e.id = i.entrega_id')->join('ventas v', 'v.id = e.venta_id')->join('clientes c', 'c.id = v.cliente_id')
            ->join('puntos_emision pe', 'pe.id = v.punto_emision_id', 'left')
            ->where('i.estado !=', 'CANCELADA')->where('i.inicio >=', "{$desde} 00:00:00")->where('i.inicio <=', "{$hasta} 23:59:59");
        if ($instaladorId) {
            $b->where('i.instalador_id', $instaladorId);
        }
        if ($estab) {
            $b->where('pe.establecimiento_id', $estab);
        }
        $a = $this->db->table('instalador_ausencias a')->select('a.*, em.nombre AS instalador')->join('instaladores em', 'em.id = a.instalador_id')
            ->where('a.desde <=', "{$hasta} 23:59:59")->where('a.hasta >=', "{$desde} 00:00:00");
        if ($instaladorId) {
            $a->where('a.instalador_id', $instaladorId);
        }

        return ['instalaciones' => $b->orderBy('i.inicio')->get()->getResultArray(), 'ausencias' => $a->orderBy('a.desde')->get()->getResultArray()];
    }
}
