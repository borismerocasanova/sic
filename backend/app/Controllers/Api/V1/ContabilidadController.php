<?php

namespace App\Controllers\Api\V1;

use App\Libraries\Auth;
use App\Services\ContabilidadService;
use App\Services\ContabilizacionService;

/** Contabilidad básica (administración y supervisión global). */
class ContabilidadController extends BaseApi
{
    private function ejecutar(callable $fn, int $ok = 200)
    {
        $u = $this->usuario();
        if (Auth::alcance($u) !== null) { // la contabilidad es de toda la empresa: no se acota por agencia
            return $this->respond(['mensaje' => 'La contabilidad está disponible para administración y supervisión global.'], 403);
        }
        try {
            return $this->respond($fn(new ContabilidadService(), $u), $ok);
        } catch (\DomainException $e) {
            return $this->respond(['mensaje' => $e->getMessage()], $e->getCode() ?: 422);
        }
    }

    private function fechas(): array
    {
        $f = fn ($v, $def) => $v && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $v) ? $v : $def;

        return [$f($this->request->getGet('desde'), date('Y-m-01')), $f($this->request->getGet('hasta'), date('Y-m-d'))];
    }

    /** Pone al día los asientos automáticos (barato cuando no hay nada pendiente). */
    private function al_dia(array $u): array
    {
        return (new ContabilizacionService())->sincronizar((int) $u['id']);
    }

    /** CSV de una lista de filas con su cabecera. */
    private function csv(string $nombre, array $cab, array $filas)
    {
        $f = fopen('php://temp', 'w+');
        fwrite($f, "\xEF\xBB\xBF");
        fputcsv($f, $cab, ';');
        foreach ($filas as $r) {
            fputcsv($f, array_values($r), ';');
        }
        rewind($f);
        $out = stream_get_contents($f);
        fclose($f);

        return $this->response->setContentType('text/csv; charset=utf-8')->setHeader('Content-Disposition', "attachment; filename=\"{$nombre}.csv\"")->setBody($out);
    }

    // Panel
    public function panel()
    {
        return $this->ejecutar(function (ContabilidadService $s, array $u) {
            $r = $this->al_dia($u);
            $hoy = date('Y-m-d');
            $res = $s->resultados(date('Y-01-01'), $hoy);
            $bal = $s->balance($hoy);

            return [
                'sincronizacion' => ['creados' => $r['creados'], 'reversados' => $r['reversados'], 'errores' => $r['errores']],
                'pendientes' => (new ContabilizacionService())->pendientes(),
                'anio' => ['ingresos' => $res['total_ingresos'], 'costos' => $res['total_costos'], 'gastos' => $res['total_gastos'], 'utilidad' => $res['utilidad_neta']],
                'balance' => ['activo' => $bal['total_activo'], 'pasivo' => $bal['total_pasivo'], 'patrimonio' => $bal['total_patrimonio'], 'diferencia' => $bal['diferencia']],
                'asientos' => $s->listarAsientos(['limit' => 8])['items'],
            ];
        });
    }

    public function contabilizar()
    {
        return $this->ejecutar(fn (ContabilidadService $s, array $u) => $this->al_dia($u));
    }

    // Plan de cuentas, parámetros y centros
    public function cuentas()
    {
        return $this->ejecutar(fn (ContabilidadService $s) => $s->cuentas($this->request->getGet('activas') === '1'));
    }

    public function guardarCuenta($id = null)
    {
        $d = $this->datos();

        return $this->ejecutar(fn (ContabilidadService $s) => $s->guardarCuenta($d, $id ? (int) $id : null), $id ? 200 : 201);
    }

    public function parametros()
    {
        return $this->ejecutar(fn (ContabilidadService $s) => $s->parametros());
    }

    public function guardarParametros()
    {
        $d = $this->datos();

        return $this->ejecutar(fn (ContabilidadService $s) => $s->guardarParametros($d));
    }

    public function centros()
    {
        return $this->ejecutar(fn (ContabilidadService $s) => $s->centros());
    }

    public function guardarCentro($id = null)
    {
        $d = $this->datos();

        return $this->ejecutar(fn (ContabilidadService $s) => $s->guardarCentro($d, $id ? (int) $id : null), $id ? 200 : 201);
    }

    // Asientos
    public function asientos()
    {
        [$limit, $offset] = $this->paginar(100);
        $f = $this->request->getGet() + ['limit' => $limit, 'offset' => $offset];

        return $this->ejecutar(function (ContabilidadService $s, array $u) use ($f) {
            $this->al_dia($u);

            return $s->listarAsientos($f);
        });
    }

    public function asiento($id = null)
    {
        return $this->ejecutar(fn (ContabilidadService $s) => $s->asiento((int) $id));
    }

    public function crearAsiento()
    {
        $d = $this->datos();

        return $this->ejecutar(fn (ContabilidadService $s, array $u) => $s->asientoManual($d, $u), 201);
    }

    public function anularAsiento($id = null)
    {
        $d = $this->datos();

        return $this->ejecutar(fn (ContabilidadService $s, array $u) => $s->anularAsiento((int) $id, $u, $d['fecha'] ?? null, $d['motivo'] ?? null));
    }

    // Reportes
    public function diario()
    {
        [$d, $h] = $this->fechas();

        return $this->ejecutar(function (ContabilidadService $s, array $u) use ($d, $h) {
            $this->al_dia($u);
            $r = $s->diario($d, $h);
            if ($this->request->getGet('formato') === 'csv') {
                $f = [];
                foreach ($r['asientos'] as $a) {
                    foreach ($a['lineas'] as $l) {
                        $f[] = [$a['fecha'], $a['numero'], $a['concepto'], $l['codigo'], $l['cuenta'], $l['debe'], $l['haber']];
                    }
                }

                return $this->csv("libro-diario-{$d}-{$h}", ['Fecha', 'Asiento', 'Concepto', 'Cuenta', 'Nombre', 'Debe', 'Haber'], $f);
            }

            return $r;
        });
    }

    public function mayor()
    {
        [$d, $h] = $this->fechas();
        $cuenta = (int) $this->request->getGet('cuenta_id');
        $centro = ((int) $this->request->getGet('centro_id')) ?: null;

        return $this->ejecutar(function (ContabilidadService $s, array $u) use ($d, $h, $cuenta, $centro) {
            $this->al_dia($u);
            $r = $s->mayor($cuenta, $d, $h, $centro);
            if ($this->request->getGet('formato') === 'csv') {
                return $this->csv("mayor-{$r['cuenta']['codigo']}", ['Fecha', 'Asiento', 'Concepto', 'Debe', 'Haber', 'Saldo'],
                    array_merge([[$d, '', 'Saldo inicial', '', '', $r['saldo_inicial']]], array_map(fn ($m) => [$m['fecha'], $m['numero'], $m['concepto'], $m['debe'], $m['haber'], $m['saldo']], $r['movimientos'])));
            }

            return $r;
        });
    }

    public function comprobacion()
    {
        [$d, $h] = $this->fechas();

        return $this->ejecutar(function (ContabilidadService $s, array $u) use ($d, $h) {
            $this->al_dia($u);
            $r = $s->comprobacion($d, $h);
            if ($this->request->getGet('formato') === 'csv') {
                return $this->csv("balance-comprobacion-{$d}-{$h}", ['Cuenta', 'Nombre', 'Saldo inicial deudor', 'Saldo inicial acreedor', 'Debe', 'Haber', 'Saldo deudor', 'Saldo acreedor'],
                    array_map(fn ($c) => [$c['codigo'], $c['nombre'], $c['ini_d'], $c['ini_h'], $c['debe'], $c['haber'], $c['fin_d'], $c['fin_h']], $r['cuentas']));
            }

            return $r;
        });
    }

    public function resultados()
    {
        [$d, $h] = $this->fechas();
        $centro = ((int) $this->request->getGet('centro_id')) ?: null;

        return $this->ejecutar(function (ContabilidadService $s, array $u) use ($d, $h, $centro) {
            $this->al_dia($u);
            $r = $s->resultados($d, $h, $centro);
            if ($this->request->getGet('formato') === 'csv') {
                $f = [];
                foreach (['ingresos' => 'INGRESOS', 'costos' => 'COSTOS', 'gastos' => 'GASTOS'] as $k => $t) {
                    $f[] = ['', $t, ''];
                    foreach ($r[$k] as $l) {
                        $f[] = [$l['codigo'], str_repeat('  ', $l['nivel'] - 1) . $l['nombre'], $l['saldo']];
                    }
                }
                $f[] = ['', 'UTILIDAD NETA', $r['utilidad_neta']];

                return $this->csv("estado-resultados-{$d}-{$h}", ['Cuenta', 'Nombre', 'Valor'], $f);
            }

            return $r;
        });
    }

    public function balance()
    {
        $al = (string) $this->request->getGet('al');
        $al = preg_match('/^\d{4}-\d{2}-\d{2}$/', $al) ? $al : date('Y-m-d');

        return $this->ejecutar(function (ContabilidadService $s, array $u) use ($al) {
            $this->al_dia($u);
            $r = $s->balance($al);
            if ($this->request->getGet('formato') === 'csv') {
                $f = [];
                foreach (['activo' => 'ACTIVO', 'pasivo' => 'PASIVO', 'patrimonio' => 'PATRIMONIO'] as $k => $t) {
                    $f[] = ['', $t, ''];
                    foreach ($r[$k] as $l) {
                        $f[] = [$l['codigo'], str_repeat('  ', $l['nivel'] - 1) . $l['nombre'], $l['saldo']];
                    }
                    if ($k === 'patrimonio') {
                        $f[] = ['', 'Resultado del ejercicio en curso', $r['resultado_ejercicio']];
                    }
                }

                return $this->csv("balance-general-{$al}", ['Cuenta', 'Nombre', 'Valor'], $f);
            }

            return $r;
        });
    }

    // Períodos y cierres
    public function periodos()
    {
        $anio = (int) ($this->request->getGet('anio') ?: date('Y'));

        return $this->ejecutar(fn (ContabilidadService $s) => $s->periodos($anio));
    }

    public function cerrarPeriodo($id = null)
    {
        return $this->ejecutar(fn (ContabilidadService $s, array $u) => $s->cerrarPeriodo((int) $id, $u));
    }

    public function reabrirPeriodo($id = null)
    {
        return $this->ejecutar(fn (ContabilidadService $s) => $s->reabrirPeriodo((int) $id));
    }

    public function cerrarEjercicio($anio = null)
    {
        return $this->ejecutar(fn (ContabilidadService $s, array $u) => $s->cerrarEjercicio((int) $anio, $u));
    }

    public function anularCierre($anio = null)
    {
        return $this->ejecutar(fn (ContabilidadService $s, array $u) => $s->anularCierre((int) $anio, $u));
    }

    // Conciliación bancaria
    public function conciliacionPendiente()
    {
        $h = (string) $this->request->getGet('hasta');
        $h = preg_match('/^\d{4}-\d{2}-\d{2}$/', $h) ? $h : date('Y-m-d');
        $c = (int) $this->request->getGet('cuenta_id');

        return $this->ejecutar(function (ContabilidadService $s, array $u) use ($c, $h) {
            $this->al_dia($u);

            return $s->conciliacionPendiente($c, $h);
        });
    }

    public function conciliar()
    {
        $d = $this->datos();

        return $this->ejecutar(fn (ContabilidadService $s, array $u) => $s->conciliar($d, $u), 201);
    }

    public function conciliaciones()
    {
        $c = ((int) $this->request->getGet('cuenta_id')) ?: null;

        return $this->ejecutar(fn (ContabilidadService $s) => $s->conciliaciones($c));
    }

    public function anularConciliacion($id = null)
    {
        return $this->ejecutar(fn (ContabilidadService $s) => $s->anularConciliacion((int) $id));
    }
}
