<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('/', static fn () => service('response')->setJSON(['sistema' => 'SIC ERP API', 'version' => 'v1']));

// Preflight CORS (el filtro 'cors' responde)
$routes->options('api/(:any)', static function (): void {
});

$routes->group('api/v1', ['namespace' => 'App\Controllers\Api\V1'], static function (RouteCollection $routes): void {
    // Público
    $routes->post('auth/login', 'AuthController::login');
    $routes->get('productos/(:num)/imagen', 'ProductosController::imagen/$1'); // <img> no envía el token
    $routes->get('establecimientos/(:num)/logo', 'EstablecimientosController::logo/$1'); // <img> no envía el token

    // Aplicaciones externas (llave de API en la cabecera X-API-Key)
    $routes->group('sync', ['filter' => 'apikey'], static function (RouteCollection $routes): void {
        $routes->get('catalogos', 'SyncController::catalogos');
        $routes->get('productos', 'SyncController::productos');
        $routes->get('productos/(:segment)', 'SyncController::producto/$1');
        $routes->get('facturas', 'SyncController::facturas');
        $routes->get('notas-credito', 'SyncController::notasCredito');
        $routes->get('cierres-caja', 'SyncController::cierresCaja');
        $routes->get('cobros-credito', 'SyncController::cobrosCredito');
        $routes->get('pagos/(:segment)/(:num)/comprobante', 'SyncController::comprobantePago/$1/$2');
        $routes->get('planes', 'SyncController::planes');
        $routes->get('planes/(:segment)', 'SyncController::plan/$1');
        $routes->get('notas-credito/(:segment)/xml', 'SyncController::notaCreditoXml/$1');
        $routes->get('facturas/(:segment)/xml', 'SyncController::facturaXml/$1');
        $routes->get('facturas/(:segment)/ride', 'SyncController::facturaRide/$1');
        $routes->get('facturas/(:segment)', 'SyncController::factura/$1');
        $routes->post('productos', 'SyncController::guardarProductos', ['filter' => 'apikey:escritura']);
        $routes->post('cuentas-por-cobrar', 'SyncController::guardarCuentasPorCobrar', ['filter' => 'apikey:escritura']);
        $routes->post('creditos-clientes', 'SyncController::guardarCreditosClientes', ['filter' => 'apikey:escritura']);
    });

    // Autenticado
    $routes->group('', ['filter' => 'auth'], static function (RouteCollection $routes): void {
        $routes->get('auth/me', 'AuthController::me');
        $routes->put('auth/perfil', 'AuthController::actualizarPerfil');
        $routes->post('auth/password', 'AuthController::cambiarPassword');

        $routes->get('catalogos', 'CatalogoController::index');

        $routes->get('productos', 'ProductosController::index');
        $routes->get('productos/(:num)', 'ProductosController::show/$1');
        $routes->get('clientes', 'ClientesController::index');
        $routes->get('clientes/consulta', 'ClientesController::consultar');
        $routes->post('clientes', 'ClientesController::create', ['filter' => 'role:admin,supervisor,cajero,vendedor']);



        // Reportes (solo lectura): los ve también el rol gerencia
        $routes->group('', ['filter' => 'role:admin,supervisor,cajero,gerencia'], static function (RouteCollection $routes): void {
            $routes->get('dashboard', 'DashboardController::resumen');
            $routes->get('caja/cierres', 'CajaController::cierres');
            $routes->get('caja/cierres/(:num)', 'CajaController::cierre/$1');
            $routes->get('ventas', 'VentasController::index');
            $routes->get('transferencias', 'TransferenciasController::index');
            $routes->get('transferencias/pendientes', 'TransferenciasController::pendientes');
            $routes->get('transferencias/(:num)', 'TransferenciasController::show/$1');
            $routes->get('ventas/(:num)', 'VentasController::show/$1');
            $routes->get('ventas/(:num)/ride', 'VentasController::ride/$1');
            $routes->get('ventas/(:num)/pagos/(:num)/comprobante', 'VentasController::verComprobante/$1/$2');
        });
        $routes->group('', ['filter' => 'role:admin,supervisor,gerencia'], static function (RouteCollection $routes): void {
            $routes->get('caja/ingresos', 'CajaController::ingresos');
            $routes->get('ventas/reportes/descuentos', 'ReportesVentasController::descuentos');
            $routes->get('ventas/reportes/anulaciones', 'ReportesVentasController::anulaciones');
            $routes->get('ventas/reportes/anulaciones/(:num)', 'ReportesVentasController::anulacionDetalle/$1');
            $routes->get('ventas/reportes/productos', 'ReportesVentasController::productos');
            $routes->get('reportes/cuentas-por-pagar', 'ReportesComprasController::cuentasPorPagar');
            $routes->get('reportes/estado-cuenta/(:num)', 'ReportesComprasController::estadoCuenta/$1');
            $routes->get('reportes/compras-gastos', 'ReportesComprasController::resumen');
            $routes->get('ats', 'AtsController::index');
            $routes->get('ats/xml', 'AtsController::xml');
            $routes->get('proveedores', 'ProveedoresController::index');
            $routes->get('contabilidad/reportes/diario', 'ContabilidadController::diario');
            $routes->get('contabilidad/reportes/mayor', 'ContabilidadController::mayor');
            $routes->get('contabilidad/reportes/comprobacion', 'ContabilidadController::comprobacion');
            $routes->get('contabilidad/reportes/resultados', 'ContabilidadController::resultados');
            $routes->get('contabilidad/reportes/balance', 'ContabilidadController::balance');
            $routes->get('contabilidad/centros', 'ContabilidadController::centros');
        });
        // Operación de caja y ventas: no incluye al rol vendedor
        $routes->group('', ['filter' => 'role:admin,supervisor,cajero'], static function (RouteCollection $routes): void {
            $routes->get('caja/actual', 'CajaController::actual');
            $routes->post('caja/abrir', 'CajaController::abrir');
            $routes->post('caja/cerrar', 'CajaController::cerrar');
            $routes->get('caja/(:num)/recibo', 'CajaController::recibo/$1');
            $routes->get('pagos-bancarios/(:segment)/(:num)/comprobante', 'PagosBancariosController::ver/$1/$2');
            $routes->post('pagos-bancarios/(:segment)/(:num)/comprobante', 'PagosBancariosController::subir/$1/$2');
            $routes->group('conciliacion-bancaria', ['filter' => 'role:admin,supervisor'], static function (RouteCollection $routes): void {
                $routes->get('extractos', 'ConciliacionBancariaController::extractos');
                $routes->post('extractos', 'ConciliacionBancariaController::importar');
                $routes->post('extractos/(:num)/anular', 'ConciliacionBancariaController::anularExtracto/$1');
                $routes->get('movimientos', 'ConciliacionBancariaController::movimientos');
                $routes->get('movimientos/(:num)/sugerencias', 'ConciliacionBancariaController::sugerencias/$1');
                $routes->post('movimientos/(:num)/conciliar', 'ConciliacionBancariaController::conciliar/$1');
                $routes->post('movimientos/(:num)/deshacer', 'ConciliacionBancariaController::deshacer/$1');
                $routes->post('movimientos/(:num)/ignorar', 'ConciliacionBancariaController::ignorar/$1');
                $routes->post('automatica', 'ConciliacionBancariaController::automatica');
                $routes->get('movimientos/(:num)/libro', 'ConciliacionBancariaController::libroSugerencias/$1');
                $routes->post('movimientos/(:num)/libro', 'ConciliacionBancariaController::conciliarLibro/$1');
                $routes->post('movimientos/(:num)/asiento', 'ConciliacionBancariaController::registrarAsiento/$1');
                $routes->post('libro/(:num)/inicial', 'ConciliacionBancariaController::marcarInicial/$1');
                $routes->post('automatica-libro', 'ConciliacionBancariaController::automaticaLibro');
                $routes->get('cierre', 'ConciliacionBancariaController::cierre');
                $routes->post('cierre', 'ConciliacionBancariaController::cerrar');
                $routes->get('cierres', 'ConciliacionBancariaController::cierres');
            });
            $routes->get('pagos-bancarios', 'PagosBancariosController::index', ['filter' => 'role:admin,supervisor']);
            $routes->post('pagos-bancarios/revisar', 'PagosBancariosController::revisar', ['filter' => 'role:admin,supervisor']);
            $routes->get('caja/vales', 'CajaController::vales');
            $routes->post('caja/vales', 'CajaController::crearVale');
            $routes->post('caja/vales/(:num)/anular', 'CajaController::anularVale/$1');
            $routes->get('ordenes', 'ProformasController::ordenes');
            $routes->get('proformas/numero/(:segment)', 'ProformasController::porNumero/$1'); // el POS carga proformas por su número
            $routes->post('ventas', 'VentasController::create');
            // Hotel: recepción (reservas, ingreso, cargos y salida con factura)
            $routes->get('hotel/tablero', 'HotelController::tablero');
            $routes->get('hotel/disponibilidad', 'HotelController::disponibilidad');
            $routes->get('hotel/tipos', 'HotelController::tipos');
            $routes->get('hotel/habitaciones', 'HotelController::habitaciones');
            $routes->post('hotel/habitaciones/(:num)/estado', 'HotelController::estadoHabitacion/$1');
            $routes->get('hotel/reservas', 'HotelController::reservas');
            $routes->post('hotel/reservas', 'HotelController::guardarReserva');
            $routes->get('hotel/reservas/(:num)', 'HotelController::reserva/$1');
            $routes->put('hotel/reservas/(:num)', 'HotelController::guardarReserva/$1');
            $routes->post('hotel/reservas/(:num)/ingreso', 'HotelController::checkin/$1');
            $routes->post('hotel/reservas/(:num)/cancelar', 'HotelController::cancelar/$1');
            $routes->post('hotel/reservas/(:num)/cargos', 'HotelController::agregarCargo/$1');
            $routes->post('hotel/cargos/(:num)/anular', 'HotelController::anularCargo/$1');
            $routes->post('hotel/reservas/(:num)/salida', 'HotelController::checkout/$1');
            $routes->post('hotel/reservas/(:num)/facturar', 'HotelController::facturar/$1');
            $routes->post('hotel/tipos', 'HotelController::guardarTipo', ['filter' => 'role:admin,supervisor']);
            $routes->put('hotel/tipos/(:num)', 'HotelController::guardarTipo/$1', ['filter' => 'role:admin,supervisor']);
            $routes->post('hotel/habitaciones', 'HotelController::guardarHabitacion', ['filter' => 'role:admin,supervisor']);
            $routes->put('hotel/habitaciones/(:num)', 'HotelController::guardarHabitacion/$1', ['filter' => 'role:admin,supervisor']);
            // Planes acumulativos (abonos que terminan en una factura)
            $routes->get('planes', 'PlanesAcumulativosController::index');
            $routes->post('planes', 'PlanesAcumulativosController::create');
            $routes->get('planes/(:num)', 'PlanesAcumulativosController::show/$1');
            $routes->post('planes/(:num)/abonos', 'PlanesAcumulativosController::abonar/$1');
            $routes->post('planes/(:num)/facturar', 'PlanesAcumulativosController::facturar/$1');
            $routes->get('planes/(:num)/abonos/(:num)/recibo', 'PlanesAcumulativosController::recibo/$1/$2');
            $routes->post('planes/(:num)/abonos/(:num)/comprobante', 'PlanesAcumulativosController::subirComprobante/$1/$2');
            $routes->get('planes/(:num)/abonos/(:num)/comprobante', 'PlanesAcumulativosController::verComprobante/$1/$2');
            $routes->post('planes/(:num)/abonos/(:num)/anular', 'PlanesAcumulativosController::anularAbono/$1/$2', ['filter' => 'role:admin,supervisor']);
            $routes->post('comprobantes/(:num)/enviar', 'ComprobantesController::enviar/$1'); // el cajero solo envía sus propias facturas (se valida en el controlador)
            $routes->get('ventas/(:num)/xml', 'VentasController::xml/$1');
            $routes->get('ventas/(:num)/recibo', 'VentasController::recibo/$1');
            $routes->post('ventas/(:num)/orden-compra', 'VentasController::subirOrdenCompra/$1');
            $routes->get('ventas/(:num)/orden-compra', 'VentasController::verOrdenCompra/$1');
            $routes->get('vendedores', 'EmpleadosController::vendedores');
            // Crédito y cuentas por cobrar
            $routes->get('credito/cliente/(:num)', 'CreditoController::estado/$1');
            $routes->post('credito/autorizar', 'CreditoController::autorizar');
            $routes->get('cuentas-por-cobrar', 'CreditoController::index');
            $routes->get('cuentas-por-cobrar/cobros', 'CreditoController::cobros');
            $routes->get('cuentas-por-cobrar/resumen', 'CreditoController::resumen');
            $routes->get('cuentas-por-cobrar/estado-cuenta/(:num)', 'CreditoController::estadoCuenta/$1');
            $routes->get('cuentas-por-cobrar/(:num)/comprobante', 'CreditoController::comprobante/$1');
            $routes->get('cuentas-por-cobrar/(:num)', 'CreditoController::show/$1');
            $routes->post('cuentas-por-cobrar/(:num)/retencion', 'CreditoController::retencion/$1');
            $routes->post('clientes/(:num)/cobros', 'CreditoController::cobrar/$1');
            // Guías de remisión
            $routes->get('guias-remision', 'GuiasRemisionController::index');
            $routes->post('guias-remision', 'GuiasRemisionController::create');
            $routes->get('guias-remision/factura/(:num)', 'GuiasRemisionController::desdeFactura/$1');
            $routes->get('guias-remision/(:num)', 'GuiasRemisionController::show/$1');
            $routes->post('guias-remision/(:num)/anular', 'GuiasRemisionController::anular/$1');
            $routes->get('guias-remision/(:num)/xml', 'GuiasRemisionController::xml/$1');
            $routes->get('guias-remision/(:num)/ride', 'GuiasRemisionController::ride/$1');
            $routes->get('transportistas', 'GuiasRemisionController::transportistas');
            $routes->post('transportistas', 'GuiasRemisionController::guardarTransportista');
            $routes->put('transportistas/(:num)', 'GuiasRemisionController::guardarTransportista/$1');
            $routes->post('ventas/(:num)/pagos/(:num)/comprobante', 'VentasController::subirComprobante/$1/$2');
        });

        $routes->post('ordenes/(:num)/anular', 'ProformasController::anularOrden/$1', ['filter' => 'role:admin,supervisor']);
        // Edición y anulación de facturas: administrador y supervisor
        $routes->post('ventas/(:num)/editar', 'VentasController::editar/$1', ['filter' => 'role:admin,supervisor']);
        $routes->post('ventas/(:num)/anular', 'VentasController::anular/$1', ['filter' => 'role:admin,supervisor']);
        $routes->post('ventas/(:num)/anulacion-sri', 'VentasController::confirmarAnulacionSri/$1', ['filter' => 'role:admin,supervisor']);

        // Proformas: las crea el vendedor; supervisor y administrador ven y autorizan todas
        $routes->group('', ['filter' => 'role:admin,supervisor,vendedor'], static function (RouteCollection $routes): void {
            $routes->get('proformas', 'ProformasController::index');
            $routes->post('proformas', 'ProformasController::create');
            $routes->get('proformas/(:num)', 'ProformasController::show/$1');
            $routes->put('proformas/(:num)', 'ProformasController::update/$1');
            $routes->post('proformas/(:num)/anular', 'ProformasController::anular/$1');
            $routes->post('proformas/(:num)/orden', 'ProformasController::generarOrden/$1');
            $routes->get('proformas/(:num)/pdf', 'ProformasController::pdf/$1');
        });

        $routes->group('', ['filter' => 'role:admin,supervisor,cajero'], static function (RouteCollection $routes): void {
            $routes->post('transferencias/(:num)/recibir', 'TransferenciasController::recibir/$1');
        });

        $routes->get('empresa', 'EmpresaController::show');
        // Control de entrega de ventas y agenda de instalaciones (gerencia solo consulta)
        $routes->group('', ['filter' => 'role:admin,supervisor,cajero,gerencia'], static function (RouteCollection $routes): void {
            $routes->get('entregas', 'EntregasController::index');
            $routes->get('entregas/(:num)', 'EntregasController::show/$1');
            $routes->get('instalaciones', 'InstalacionesController::agenda');
            $routes->get('instalaciones/disponibilidad', 'InstalacionesController::disponibilidad');
            $routes->get('instaladores', 'InstalacionesController::instaladores');
        });
        $routes->group('', ['filter' => 'role:admin,supervisor,cajero'], static function (RouteCollection $routes): void {
            $routes->put('entregas/(:num)', 'EntregasController::guardar/$1');
            $routes->post('entregas/(:num)/instalacion', 'EntregasController::agendar/$1');
            $routes->post('instalaciones/(:num)/cerrar', 'EntregasController::cerrarInstalacion/$1');
        });
        $routes->group('', ['filter' => 'role:admin,supervisor'], static function (RouteCollection $routes): void {
            // la ficha trae datos legales y bancarios: solo administración y supervisión
            $routes->get('instaladores/(:num)', 'InstalacionesController::instalador/$1');
            $routes->post('instaladores', 'InstalacionesController::crear');
            $routes->put('instaladores/(:num)', 'InstalacionesController::actualizar/$1');
            $routes->put('instaladores/(:num)/horario', 'InstalacionesController::horario/$1');
            $routes->post('instaladores/(:num)/ausencias', 'InstalacionesController::crearAusencia/$1');
            $routes->delete('instaladores/(:num)/ausencias/(:num)', 'InstalacionesController::quitarAusencia/$1/$2');
        });
        // Impresión de sobres: remitente predeterminado
        $routes->get('sobres/remitente', 'SobresController::remitente');
        $routes->put('sobres/remitente', 'SobresController::guardar', ['filter' => 'role:admin,supervisor']);

        // Solo administración / supervisión
        $routes->group('', ['filter' => 'role:admin,supervisor'], static function (RouteCollection $routes): void {
            $routes->post('transferencias', 'TransferenciasController::create');
            $routes->put('transferencias/(:num)', 'TransferenciasController::update/$1');
            $routes->post('transferencias/(:num)/enviar', 'TransferenciasController::enviar/$1');
            $routes->post('transferencias/(:num)/atender', 'TransferenciasController::atender/$1');
            $routes->post('transferencias/(:num)/anular', 'TransferenciasController::anular/$1');
            $routes->get('productos/importar/plantilla', 'ProductosImportController::plantilla');
            $routes->get('productos/importar/guia', 'ProductosImportController::guia');
            $routes->post('productos/importar', 'ProductosImportController::importar');
            $routes->post('productos', 'ProductosController::create');
            $routes->get('categorias', 'GruposProductoController::index');
            $routes->post('categorias', 'GruposProductoController::create');
            $routes->get('marcas', 'GruposProductoController::index');
            $routes->post('marcas', 'GruposProductoController::create');
            $routes->get('categorias/(:segment)', 'GruposProductoController::show/$1');
            $routes->put('categorias/(:segment)', 'GruposProductoController::update/$1');
            $routes->get('marcas/(:segment)', 'GruposProductoController::show/$1');
            $routes->put('marcas/(:segment)', 'GruposProductoController::update/$1');
            $routes->put('productos/(:num)', 'ProductosController::update/$1');
            $routes->delete('productos/(:num)', 'ProductosController::delete/$1');
            $routes->post('productos/(:num)/stock', 'ProductosController::ajustarStock/$1');
            $routes->get('empleados', 'EmpleadosController::index');
            $routes->get('cargos', 'EmpleadosController::cargos');
            $routes->post('cobros/(:num)/anular', 'CreditoController::anularCobro/$1');
            $routes->post('productos/(:num)/imagen', 'ProductosController::subirImagen/$1');
            $routes->delete('productos/(:num)/imagen', 'ProductosController::quitarImagen/$1');
            // Cheques girados
            $routes->get('cheques', 'ChequesController::index');
            $routes->get('cheques/cuentas', 'ChequesController::cuentas');
            $routes->post('cheques/impresos', 'ChequesController::impresos');
            $routes->put('cheques/formato/(:num)', 'ChequesController::formato/$1');
            // Compras y gastos (facturas de proveedores)
            $routes->get('proveedores/consulta', 'ProveedoresController::consultar');
            $routes->post('proveedores', 'ProveedoresController::create');
            $routes->put('proveedores/(:num)', 'ProveedoresController::update/$1');
            $routes->get('categorias-gasto', 'ComprasController::categorias');
            $routes->post('categorias-gasto', 'ComprasController::crearCategoria');
            $routes->post('compras/xml', 'ComprasController::leerXml');
            $routes->get('compras/facturas-disponibles', 'ComprasController::facturasDisponibles');
            $routes->get('compras/facturas/(:num)', 'ComprasController::factura/$1');
            $routes->get('compras', 'ComprasController::index');
            $routes->post('compras', 'ComprasController::create');
            $routes->get('compras/(:num)', 'ComprasController::show/$1');
            $routes->post('compras/(:num)/reemplazar-factura', 'ComprasController::reemplazar/$1');
            $routes->post('compras/(:num)/liberar-factura', 'ComprasController::liberar/$1');
            $routes->post('compras/(:num)/anular', 'ComprasController::anular/$1');
            $routes->post('compras/(:num)/pagos', 'ComprasController::pagar/$1');
            $routes->post('compras/pagos/(:num)/anular', 'ComprasController::anularPago/$1');
            $routes->post('proveedores/(:num)/pagos', 'ReportesComprasController::pagarProveedor/$1');
            $routes->get('compras/(:num)/retencion', 'RetencionesController::sugerir/$1');
            $routes->post('compras/(:num)/retencion', 'RetencionesController::emitir/$1');
            $routes->get('retenciones/(:num)', 'RetencionesController::show/$1');
            $routes->post('retenciones/(:num)/anular', 'RetencionesController::anular/$1');
            $routes->get('retenciones/(:num)/xml', 'RetencionesController::xml/$1');
            $routes->get('retenciones/(:num)/ride', 'RetencionesController::ride/$1');
            $routes->get('retencion-conceptos', 'RetencionesController::conceptos');
            $routes->get('notas-credito', 'NotasCreditoController::index');
            $routes->post('notas-credito', 'NotasCreditoController::create');
            $routes->get('notas-credito/(:num)', 'NotasCreditoController::show/$1');
            $routes->get('notas-credito/(:num)/xml', 'NotasCreditoController::xml/$1');
            $routes->get('notas-credito/(:num)/ride', 'NotasCreditoController::ride/$1');
            $routes->get('ventas/(:num)/devolucion', 'NotasCreditoController::disponible/$1');
            $routes->get('comprobantes', 'ComprobantesController::index');
            $routes->post('comprobantes/enviar-pendientes', 'ComprobantesController::enviarPendientes');
            $routes->put('clientes/(:num)', 'ClientesController::update/$1');
        });
        // Contabilidad (administración y supervisión; el supervisor local queda fuera en el controlador)
        $routes->group('contabilidad', ['filter' => 'role:admin,supervisor'], static function (RouteCollection $routes): void {
            $routes->get('panel', 'ContabilidadController::panel');
            $routes->get('comprobantes', 'ComprobantesBancoController::index');
            $routes->get('comprobantes/catalogo', 'ComprobantesBancoController::catalogo');
            $routes->get('comprobantes/pendientes/(:num)', 'ComprobantesBancoController::pendientes/$1');
            $routes->post('comprobantes', 'ComprobantesBancoController::create');
            $routes->get('comprobantes/(:num)', 'ComprobantesBancoController::show/$1');
            $routes->post('comprobantes/(:num)/anular', 'ComprobantesBancoController::anular/$1');
            $routes->post('comprobantes/(:num)/pagar', 'ComprobantesBancoController::pagar/$1');
            $routes->post('comprobantes/(:num)/codigo-baja', 'ComprobantesBancoController::codigoBaja/$1');
            $routes->get('lotes', 'LotesPagoController::index');
            $routes->post('lotes', 'LotesPagoController::create');
            $routes->get('lotes/(:num)', 'LotesPagoController::show/$1');
            $routes->get('lotes/(:num)/csv', 'LotesPagoController::csv/$1');
            $routes->post('lotes/(:num)/agregar', 'LotesPagoController::agregar/$1');
            $routes->post('lotes/(:num)/quitar/(:num)', 'LotesPagoController::quitar/$1/$2');
            $routes->post('lotes/(:num)/pagar', 'LotesPagoController::pagar/$1');
            $routes->post('lotes/(:num)/descartar', 'LotesPagoController::descartar/$1');
            $routes->post('contabilizar', 'ContabilidadController::contabilizar');
            $routes->get('cuentas', 'ContabilidadController::cuentas');
            $routes->post('cuentas', 'ContabilidadController::guardarCuenta');
            $routes->put('cuentas/(:num)', 'ContabilidadController::guardarCuenta/$1');
            $routes->get('parametros', 'ContabilidadController::parametros');
            $routes->put('parametros', 'ContabilidadController::guardarParametros');
            $routes->post('centros', 'ContabilidadController::guardarCentro');
            $routes->put('centros/(:num)', 'ContabilidadController::guardarCentro/$1');
            $routes->get('asientos', 'ContabilidadController::asientos');
            $routes->post('asientos', 'ContabilidadController::crearAsiento');
            $routes->get('asientos/(:num)', 'ContabilidadController::asiento/$1');
            $routes->post('asientos/(:num)/anular', 'ContabilidadController::anularAsiento/$1');
            $routes->get('periodos', 'ContabilidadController::periodos');
            $routes->post('periodos/(:num)/cerrar', 'ContabilidadController::cerrarPeriodo/$1');
            $routes->post('periodos/(:num)/reabrir', 'ContabilidadController::reabrirPeriodo/$1');
            $routes->post('ejercicios/(:num)/cerrar', 'ContabilidadController::cerrarEjercicio/$1');
            $routes->post('ejercicios/(:num)/anular-cierre', 'ContabilidadController::anularCierre/$1');
            $routes->get('conciliacion/pendiente', 'ContabilidadController::conciliacionPendiente');
            $routes->get('conciliaciones', 'ContabilidadController::conciliaciones');
            $routes->post('conciliaciones', 'ContabilidadController::conciliar');
            $routes->post('conciliaciones/(:num)/anular', 'ContabilidadController::anularConciliacion/$1');
        });
        // Solo administrador: estructura de emisión y usuarios
        $routes->group('', ['filter' => 'role:admin'], static function (RouteCollection $routes): void {
            $routes->put('empresa', 'EmpresaController::update');
            $routes->get('modulos', 'ModulosController::index');
            $routes->put('modulos', 'ModulosController::guardar');
            $routes->get('empresa/consulta-sri', 'EmpresaController::consultarSri');
            $routes->get('empresa/firma', 'EmpresaController::firma');
            $routes->post('empresa/firma', 'EmpresaController::registrarFirma');
            $routes->delete('empresa/firma', 'EmpresaController::eliminarFirma');
            $routes->post('empresa/sincronizar-sri', 'EmpresaController::sincronizarSri');
            $routes->get('establecimientos', 'EstablecimientosController::index');
            $routes->post('establecimientos', 'EstablecimientosController::create');
            $routes->put('establecimientos/(:num)', 'EstablecimientosController::update/$1');
            $routes->post('establecimientos/(:num)/logo', 'EstablecimientosController::subirLogo/$1');
            $routes->post('puntos-emision', 'EstablecimientosController::crearPuntoEmision');
            $routes->put('puntos-emision/(:num)', 'EstablecimientosController::actualizarPuntoEmision/$1');
            $routes->put('establecimientos/(:num)/estado', 'EstablecimientosController::estadoEstablecimiento/$1');
            $routes->put('puntos-emision/(:num)/estado', 'EstablecimientosController::estadoPunto/$1');
            $routes->get('entidades-financieras', 'BancosController::entidades');
            $routes->post('entidades-financieras', 'BancosController::crearEntidad');
            $routes->put('entidades-financieras/(:num)', 'BancosController::actualizarEntidad/$1');
            $routes->get('tipos-tarjeta', 'BancosController::tiposTarjeta');
            $routes->post('tipos-tarjeta', 'BancosController::crearTipoTarjeta');
            $routes->put('tipos-tarjeta/(:num)', 'BancosController::actualizarTipoTarjeta/$1');
            $routes->get('cuentas-bancarias', 'BancosController::cuentas');
            $routes->post('cuentas-bancarias', 'BancosController::crearCuenta');
            $routes->put('cuentas-bancarias/(:num)', 'BancosController::actualizarCuenta/$1');
            $routes->post('retencion-conceptos', 'RetencionesController::crearConcepto');
            $routes->put('retencion-conceptos/(:num)', 'RetencionesController::actualizarConcepto/$1');
            $routes->get('integraciones', 'IntegracionesController::index');
            $routes->post('integraciones', 'IntegracionesController::crear');
            $routes->put('integraciones/(:num)', 'IntegracionesController::actualizar/$1');
            $routes->post('integraciones/(:num)/llave', 'IntegracionesController::regenerar/$1');
            $routes->post('empleados', 'EmpleadosController::create');
            $routes->put('empleados/(:num)', 'EmpleadosController::update/$1');
            $routes->post('cargos', 'EmpleadosController::guardarCargo');
            $routes->put('cargos/(:num)', 'EmpleadosController::guardarCargo/$1');
            $routes->get('usuarios', 'UsuariosController::index');
            $routes->post('usuarios', 'UsuariosController::create');
            $routes->put('usuarios/(:num)', 'UsuariosController::update/$1');
            $routes->post('usuarios/(:num)/password', 'UsuariosController::resetPassword/$1');
        });
    });
});
