<?php

namespace App\Controllers\Api\V1;

class CatalogoController extends BaseApi
{
    /** Catálogos para formularios y POS en una sola llamada. */
    public function index()
    {
        $db = db_connect();

        return $this->respond([
            'impuestos'  => $db->table('impuestos')->where('activo', 1)->orderBy('tarifa', 'DESC')->get()->getResultArray(),
            'formas_pago' => $db->table('formas_pago')->where('activo', 1)->orderBy('es_efectivo', 'DESC')->orderBy('codigo')->get()->getResultArray(),
            // `productos` = cantidad de productos activos (el POS solo ofrece categorías con productos)
            'categorias' => $db->query('SELECT c.id, c.nombre, (SELECT COUNT(*) FROM productos p WHERE p.categoria_id = c.id AND p.activo = 1) AS productos FROM categorias c WHERE c.activo = 1 ORDER BY c.nombre')->getResultArray(),
            'entidades_financieras' => $db->table('entidades_financieras')->select('id, nombre')->where('activo', 1)->orderBy('nombre')->get()->getResultArray(),
            'cuentas_empresa' => $db->query("SELECT cb.id, cb.tipo_cuenta, cb.numero, cb.alias, e.nombre AS entidad FROM cuentas_bancarias cb JOIN entidades_financieras e ON e.id = cb.entidad_id WHERE cb.activo = 1 ORDER BY e.nombre, cb.numero")->getResultArray(),
            'tipos_tarjeta' => array_column($db->table('tipos_tarjeta')->select('nombre')->where('activo', 1)->orderBy('nombre')->get()->getResultArray(), 'nombre'),
            'marcas' => $db->table('marcas')->select('id, nombre')->where('activo', 1)->orderBy('nombre')->get()->getResultArray(),
            'puntos_emision' => $this->puntosEmision(),
            'alcance_establecimiento_id' => \App\Libraries\Auth::alcance(\App\Libraries\Auth::usuario()), // null = ve todas las agencias
            'tipos_identificacion' => [
                ['codigo' => '05', 'nombre' => 'Cédula'],
                ['codigo' => '04', 'nombre' => 'RUC'],
                ['codigo' => '06', 'nombre' => 'Pasaporte'],
                ['codigo' => '08', 'nombre' => 'Identificación del exterior'],
            ],
            'exigir_cliente' => (bool) ($db->table('empresa')->select('exigir_cliente')->where('id', 1)->get()->getRow()->exigir_cliente ?? 1),
            'margen_minimo_pct' => \App\Libraries\Precios::margenMinimo(),
            'controlar_descuento_maximo' => \App\Libraries\Precios::controlaMinimo(),
            'vendedor_modo'     => db_connect()->table('empresa')->select('vendedor_modo')->where('id', 1)->get()->getRowArray()['vendedor_modo'] ?? 'USUARIO',
            'vendedores'        => db_connect()->query("SELECT e.id, e.nombre FROM empleados e WHERE e.activo = 1 AND EXISTS
                (SELECT 1 FROM empleado_cargos ec JOIN cargos c ON c.id = ec.cargo_id WHERE ec.empleado_id = e.id AND c.es_vendedor = 1 AND c.activo = 1) ORDER BY e.nombre")->getResultArray(),
            'mi_vendedor'       => (function () {
                $u = \App\Libraries\Auth::usuario();
                $e = ! empty($u['empleado_id']) ? db_connect()->table('empleados')->select('id, nombre')->where(['id' => $u['empleado_id'], 'activo' => 1])->get()->getRowArray() : null;

                return ['empleado_id' => $e ? (int) $e['id'] : null, 'nombre' => $e['nombre'] ?? ($u['nombre'] ?? '')];
            })(),
            'establecimientos'  => db_connect()->table('establecimientos')->select('id, codigo, nombre, direccion, permite_venta_sin_stock')->where('activo', 1)->orderBy('codigo')->get()->getResultArray(),
            'establecimiento_id' => \App\Libraries\Bodega::resolver(null, \App\Services\InventarioService::establecimientoDe(\App\Libraries\Auth::usuario())),
            'agencia_id'        => \App\Services\InventarioService::establecimientoDe(\App\Libraries\Auth::usuario()),
            'bodega_modo'       => \App\Libraries\Bodega::config()['modo'],
            'bodega_central_id' => \App\Libraries\Bodega::config()['central_id'],
            'proforma_dias' => (int) ($db->table('empresa')->select('proforma_dias')->where('id', 1)->get()->getRow()->proforma_dias ?? 15),
            'monto_sistema_financiero' => (float) ($db->table('empresa')->select('monto_sistema_financiero')->where('id', 1)->get()->getRow()->monto_sistema_financiero ?? 500),
            'limite_consumidor_final' => \App\Libraries\Sri\Identificacion::LIMITE_CONSUMIDOR_FINAL,
        ]);
    }

    /** Agencias con su punto de emisión (serie 001-001) y URL del logo. */
    public static function puntosEmision(): array
    {
        $filas = db_connect()->table('puntos_emision pe')
            ->select('pe.id, e.id AS establecimiento_id, e.codigo AS establecimiento, pe.codigo AS punto_emision, e.nombre AS agencia, e.direccion, e.logo')
            ->join('establecimientos e', 'e.id = pe.establecimiento_id')->where(['pe.activo' => 1, 'e.activo' => 1]);
        \App\Libraries\Auth::acotar($filas, \App\Libraries\Auth::usuario(), 'e.id'); // supervisor local: solo su agencia
        $filas = $filas->orderBy('e.codigo')->orderBy('pe.codigo')->get()->getResultArray();

        return array_map(static function ($f) {
            $f['logo_url'] = EstablecimientosController::logoUrl((int) $f['establecimiento_id'], $f['logo']);
            unset($f['logo']);

            return $f;
        }, $filas);
    }
}
