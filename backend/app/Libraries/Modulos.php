<?php

namespace App\Libraries;

/**
 * Módulos del sistema que se pueden habilitar o deshabilitar por empresa (Configuración › Módulos del sistema).
 *
 * Para agregar un módulo nuevo: añadirlo en CATALOGO (nombre, descripción, dependencias y prefijos de sus rutas del API),
 * indicar su `modulo` en frontend/src/lib/menu.js y listar sus rutas en rutasModulo. El filtro `modulos` bloquea
 * en el servidor las rutas de los módulos apagados.
 */
class Modulos
{
    /** codigo => [nombre, descripcion, requiere, prefijos de ruta del API (sin api/v1/)] */
    public const CATALOGO = [
        'inventario' => [
            'nombre' => 'Inventario', 'descripcion' => 'Productos, precios, categorías, marcas y stock por agencia.',
            'requiere' => [], 'prefijos' => ['productos', 'categorias', 'marcas', 'transferencias'],
        ],
        'facturacion' => [
            'nombre' => 'Ventas y facturación', 'descripcion' => 'Punto de venta, caja, facturas electrónicas, proformas, planes acumulativos, notas de crédito, guías de remisión, comprobantes del SRI y cuentas por cobrar.',
            'requiere' => ['inventario'], 'prefijos' => ['ventas', 'proformas', 'ordenes', 'planes', 'notas-credito', 'guias-remision', 'transportistas', 'comprobantes', 'cuentas-por-cobrar', 'credito', 'caja', 'cierres-caja', 'cobros', 'pagos-bancarios'],
        ],
        'compras' => [
            'nombre' => 'Compras y gastos', 'descripcion' => 'Facturas de proveedores, gastos, retenciones, cuentas por pagar y sus reportes.',
            'requiere' => ['inventario'], 'prefijos' => ['compras', 'proveedores', 'retenciones', 'retencion-conceptos', 'categorias-gasto', 'reportes'],
        ],
        'notas_venta' => [
            'nombre' => 'Notas de venta', 'descripcion' => 'Notas de venta: documento interno sin factura electrónica ni envío al SRI, con su propio formulario, numeración y cuenta de ingresos. No entra al ATS.',
            'requiere' => ['facturacion'], 'prefijos' => [],
        ],
        'entregas' => [
            'nombre' => 'Entregas e instalaciones', 'descripcion' => 'Control de entrega de cada venta con el número de serie de cada artículo, y agenda de instalaciones con los instaladores registrados.',
            'requiere' => ['facturacion'], 'prefijos' => ['entregas', 'instalaciones', 'instaladores'],
        ],
        'contabilidad' => [
            'nombre' => 'Contabilidad', 'descripcion' => 'Plan de cuentas, asientos automáticos de ventas, compras, cobros y pagos, libro diario y mayor, estados financieros, períodos y cierre del ejercicio, centros de costo y conciliación bancaria.',
            'requiere' => [], 'prefijos' => ['contabilidad', 'conciliacion-bancaria'],
        ],
        'hotel' => [
            'nombre' => 'Hotel', 'descripcion' => 'Habitaciones y tarifas, reservas, ingreso y salida de huéspedes, cuenta del huésped y facturación de la estancia.',
            'requiere' => ['facturacion'], 'prefijos' => ['hotel'],
        ],
    ];

    private static ?array $cache = null;

    /** @return list<string> códigos habilitados */
    public static function activos(): array
    {
        if (self::$cache === null) {
            $v = (string) (db_connect()->table('empresa')->select('modulos_activos')->where('id', 1)->get()->getRow('modulos_activos') ?? 'inventario,facturacion,compras');
            self::$cache = array_values(array_intersect(array_keys(self::CATALOGO), array_filter(array_map('trim', explode(',', $v)))));
        }

        return self::$cache;
    }

    public static function activo(string $codigo): bool
    {
        return in_array($codigo, self::activos(), true);
    }

    /** Módulo al que pertenece una ruta del API (p. ej. «hotel/reservas/3») o null si es de uso general. */
    public static function deRuta(string $ruta): ?string
    {
        $ruta = trim($ruta, '/');
        foreach (self::CATALOGO as $codigo => $m) {
            foreach ($m['prefijos'] as $p) {
                if ($ruta === $p || str_starts_with($ruta, $p . '/')) {
                    return $codigo;
                }
            }
        }

        return null;
    }

    /**
     * Valida y guarda la lista de módulos habilitados.
     *
     * @param list<string> $codigos
     *
     * @throws \DomainException
     */
    public static function guardar(array $codigos): array
    {
        $codigos = array_values(array_unique(array_filter(array_map('strval', $codigos))));
        foreach ($codigos as $c) {
            if (! isset(self::CATALOGO[$c])) {
                throw new \DomainException("Módulo desconocido: {$c}.");
            }
        }
        foreach ($codigos as $c) {
            foreach (self::CATALOGO[$c]['requiere'] as $dep) {
                if (! in_array($dep, $codigos, true)) {
                    throw new \DomainException('«' . self::CATALOGO[$c]['nombre'] . '» requiere «' . self::CATALOGO[$dep]['nombre'] . '».');
                }
            }
        }
        $db = db_connect();
        $quita = array_diff(self::activos(), $codigos);
        if (in_array('hotel', $quita, true) && $db->table('hotel_reservas')->where('estado', 'EN_CASA')->countAllResults()) {
            throw new \DomainException('Hay huéspedes en casa: registre su salida antes de deshabilitar el módulo Hotel.');
        }
        if (in_array('facturacion', $quita, true) && $db->table('sesiones_caja')->where('estado', 'ABIERTA')->countAllResults()) {
            throw new \DomainException('Hay cajas abiertas: ciérrelas antes de deshabilitar Ventas y facturación.');
        }
        $ordenados = array_values(array_intersect(array_keys(self::CATALOGO), $codigos));
        $db->table('empresa')->where('id', 1)->update(['modulos_activos' => implode(',', $ordenados), 'updated_at' => date('Y-m-d H:i:s')]);
        self::$cache = $ordenados;

        return $ordenados;
    }
}
