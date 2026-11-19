import { createRouter, createWebHistory } from 'vue-router'
import { homePorRol, rutaHabilitada } from '../lib/menu'
import { useAuth } from '../stores/auth'

const routes = [
  { path: '/login', name: 'login', component: () => import('../views/LoginView.vue'), meta: { public: true } },
  {
    path: '/',
    component: () => import('../components/AppLayout.vue'),
    children: [
      { path: 'inicio', name: 'inicio', component: () => import('../views/InicioView.vue'), meta: { title: 'Inicio' } },
      { path: '', name: 'dashboard', component: () => import('../views/DashboardView.vue'), meta: { title: 'Panel principal', roles: ['admin', 'supervisor', 'cajero', 'gerencia'] } },
      { path: 'perfil', name: 'perfil', component: () => import('../views/PerfilView.vue'), meta: { title: 'Mi perfil' } },
      { path: 'pos', name: 'pos', component: () => import('../views/PosView.vue'), meta: { title: 'Punto de venta', roles: ['admin', 'supervisor', 'cajero'] } },
      { path: 'proformas', name: 'proformas', component: () => import('../views/ProformasView.vue'), meta: { title: 'Proformas', roles: ['admin', 'supervisor', 'vendedor'] } },
      { path: 'proformas/nueva', name: 'proforma-nueva', component: () => import('../views/ProformaEditorView.vue'), meta: { title: 'Nueva proforma', roles: ['admin', 'supervisor', 'vendedor'] } },
      { path: 'proformas/:id(\\d+)', name: 'proforma-editar', component: () => import('../views/ProformaEditorView.vue'), meta: { title: 'Proforma', roles: ['admin', 'supervisor', 'vendedor'] } },
      { path: 'ventas', name: 'ventas', component: () => import('../views/VentasView.vue'), meta: { title: 'Ventas y facturación', roles: ['admin', 'supervisor', 'cajero', 'gerencia'] } },
      { path: 'productos', name: 'productos', component: () => import('../views/ProductosView.vue'), meta: { title: 'Productos', roles: ['admin', 'supervisor'] } },
      { path: 'transferencias', name: 'transferencias', component: () => import('../views/TransferenciasView.vue'), meta: { title: 'Transferencias', roles: ['admin', 'supervisor', 'cajero', 'gerencia'] } },
      { path: 'transferencias/nueva', name: 'transferencia-nueva', component: () => import('../views/TransferenciaEditorView.vue'), meta: { title: 'Nueva transferencia', roles: ['admin', 'supervisor'] } },
      { path: 'transferencias/:id(\\d+)', name: 'transferencia', component: () => import('../views/TransferenciaView.vue'), meta: { title: 'Transferencia', roles: ['admin', 'supervisor', 'cajero', 'gerencia'] } },
      { path: 'transferencias/:id(\\d+)/editar', name: 'transferencia-editar', component: () => import('../views/TransferenciaEditorView.vue'), meta: { title: 'Editar transferencia', roles: ['admin', 'supervisor'] } },
      { path: 'transferencias/:id(\\d+)/enviar', name: 'transferencia-enviar', component: () => import('../views/TransferenciaEnviarView.vue'), meta: { title: 'Enviar transferencia', roles: ['admin', 'supervisor'] } },
      { path: 'transferencias/:id(\\d+)/recibir', name: 'transferencia-recibir', component: () => import('../views/TransferenciaRecibirView.vue'), meta: { title: 'Recibir transferencia', roles: ['admin', 'supervisor', 'cajero'] } },
      { path: 'categorias', name: 'categorias', component: () => import('../views/GruposProductoView.vue'), meta: { title: 'Categorías', roles: ['admin', 'supervisor'], tipo: 'categorias' } },
      { path: 'categorias/nuevo', name: 'categorias-nuevo', component: () => import('../views/GrupoProductoEditorView.vue'), meta: { title: 'Nueva categoría', roles: ['admin', 'supervisor'], tipo: 'categorias' } },
      { path: 'categorias/:id', name: 'categorias-editar', component: () => import('../views/GrupoProductoEditorView.vue'), meta: { title: 'Editar categoría', roles: ['admin', 'supervisor'], tipo: 'categorias' } },
      { path: 'marcas', name: 'marcas', component: () => import('../views/GruposProductoView.vue'), meta: { title: 'Marcas', roles: ['admin', 'supervisor'], tipo: 'marcas' } },
      { path: 'marcas/nuevo', name: 'marcas-nuevo', component: () => import('../views/GrupoProductoEditorView.vue'), meta: { title: 'Nueva marca', roles: ['admin', 'supervisor'], tipo: 'marcas' } },
      { path: 'marcas/:id', name: 'marcas-editar', component: () => import('../views/GrupoProductoEditorView.vue'), meta: { title: 'Editar marca', roles: ['admin', 'supervisor'], tipo: 'marcas' } },
      { path: 'clientes', name: 'clientes', component: () => import('../views/ClientesView.vue'), meta: { title: 'Clientes', roles: ['admin', 'supervisor', 'cajero', 'vendedor'] } },
      { path: 'establecimientos', name: 'establecimientos', component: () => import('../views/EstablecimientosView.vue'), meta: { title: 'Establecimientos y puntos de emisión', roles: ['admin'] } },
      { path: 'compras', name: 'compras', component: () => import('../views/ComprasView.vue'), meta: { title: 'Facturas de proveedores', roles: ['admin', 'supervisor'] } },
      { path: 'compras/nueva', name: 'compra-nueva', component: () => import('../views/CompraEditorView.vue'), meta: { title: 'Registrar factura de proveedor', roles: ['admin', 'supervisor'] } },
      { path: 'compras/:id/reemplazar', name: 'compra-reemplazar', component: () => import('../views/CompraEditorView.vue'), meta: { title: 'Reemplazar factura', roles: ['admin', 'supervisor'] } },
      { path: 'cuentas-por-pagar', name: 'cuentas-por-pagar', component: () => import('../views/CuentasPorPagarView.vue'), meta: { title: 'Cuentas por pagar', roles: ['admin', 'supervisor'] } },
      { path: 'reportes-compras', name: 'reportes-compras', component: () => import('../views/ReportesComprasView.vue'), meta: { title: 'Reportes de compras', roles: ['admin', 'supervisor', 'gerencia'] } },
      { path: 'proveedores', name: 'proveedores', component: () => import('../views/ProveedoresView.vue'), meta: { title: 'Proveedores', roles: ['admin', 'supervisor'] } },
      { path: 'contabilidad/conciliacion/importar', name: 'cont-extracto-importar', component: () => import('../views/ExtractoImportarView.vue'), meta: { title: 'Importar extracto bancario', roles: ['admin', 'supervisor'] } },
      { path: 'comprobantes-bancarios', name: 'comprobantes-bancarios', component: () => import('../views/PagosBancariosView.vue'), meta: { title: 'Comprobantes bancarios', roles: ['admin', 'supervisor'] } },
      { path: 'reporte-ingresos', name: 'reporte-ingresos', component: () => import('../views/ReporteIngresosView.vue'), meta: { title: 'Reporte de ingresos', roles: ['admin', 'supervisor', 'gerencia'] } },
      { path: 'revision-ventas', name: 'revision-ventas', component: () => import('../views/RevisionVentasView.vue'), meta: { title: 'Revisión de ventas', roles: ['admin', 'supervisor', 'gerencia'] } },
      { path: 'cuadres-caja', name: 'cuadres-caja', component: () => import('../views/ReporteCuadresCajaView.vue'), meta: { title: 'Cuadres de caja', roles: ['admin', 'supervisor', 'cajero', 'gerencia'] } },
      { path: 'cuentas-por-cobrar', name: 'cuentas-por-cobrar', component: () => import('../views/CuentasPorCobrarView.vue'), meta: { title: 'Cuentas por cobrar', roles: ['admin', 'supervisor', 'cajero'] } },
      { path: 'guias-remision', name: 'guias-remision', component: () => import('../views/GuiasRemisionView.vue'), meta: { title: 'Guías de remisión', roles: ['admin', 'supervisor', 'cajero'] } },
      { path: 'planes/nuevo', name: 'plan-nuevo', component: () => import('../views/PlanEditorView.vue'), meta: { title: 'Nuevo plan acumulativo', roles: ['admin', 'supervisor', 'cajero'] } },
      { path: 'planes/:id(\\d+)', name: 'plan-detalle', component: () => import('../views/PlanDetalleView.vue'), meta: { title: 'Plan acumulativo', roles: ['admin', 'supervisor', 'cajero'] } },
      { path: 'planes/:id(\\d+)/abono', name: 'plan-abono', component: () => import('../views/PlanAbonoView.vue'), meta: { title: 'Registrar abono', roles: ['admin', 'supervisor', 'cajero'] } },
      { path: 'planes/:id(\\d+)/facturar', name: 'plan-facturar', component: () => import('../views/PlanFacturarView.vue'), meta: { title: 'Facturar contra el plan', roles: ['admin', 'supervisor', 'cajero'] } },
      { path: 'planes', name: 'planes', component: () => import('../views/PlanesAcumulativosView.vue'), meta: { title: 'Planes acumulativos', roles: ['admin', 'supervisor', 'cajero'] } },
      { path: 'hotel', name: 'hotel', component: () => import('../views/HotelTableroView.vue'), meta: { title: 'Tablero de habitaciones', roles: ['admin', 'supervisor', 'cajero'] } },
      { path: 'hotel/reservas', name: 'hotel-reservas', component: () => import('../views/HotelReservasView.vue'), meta: { title: 'Reservas y estancias', roles: ['admin', 'supervisor', 'cajero'] } },
      { path: 'hotel/reservas/nueva', name: 'hotel-reserva-nueva', component: () => import('../views/HotelReservaEditorView.vue'), meta: { title: 'Nueva reserva', roles: ['admin', 'supervisor', 'cajero'] } },
      { path: 'hotel/reservas/:id(\\d+)/editar', name: 'hotel-reserva-editar', component: () => import('../views/HotelReservaEditorView.vue'), meta: { title: 'Modificar reserva', roles: ['admin', 'supervisor', 'cajero'] } },
      { path: 'hotel/reservas/:id(\\d+)', name: 'hotel-reserva', component: () => import('../views/HotelReservaView.vue'), meta: { title: 'Reserva', roles: ['admin', 'supervisor', 'cajero'] } },
      { path: 'hotel/reservas/:id(\\d+)/salida', name: 'hotel-salida', component: () => import('../views/HotelSalidaView.vue'), meta: { title: 'Salida y facturación', roles: ['admin', 'supervisor', 'cajero'] } },
      { path: 'hotel/habitaciones', name: 'hotel-habitaciones', component: () => import('../views/HotelHabitacionesView.vue'), meta: { title: 'Habitaciones y tarifas', roles: ['admin', 'supervisor', 'cajero'] } },
      { path: 'hotel/habitaciones/nueva', name: 'hotel-habitacion-nueva', component: () => import('../views/HotelHabitacionEditorView.vue'), meta: { title: 'Nueva habitación', roles: ['admin', 'supervisor'] } },
      { path: 'hotel/habitaciones/:id(\\d+)', name: 'hotel-habitacion-editar', component: () => import('../views/HotelHabitacionEditorView.vue'), meta: { title: 'Habitación', roles: ['admin', 'supervisor'] } },
      { path: 'hotel/tipos/nuevo', name: 'hotel-tipo-nuevo', component: () => import('../views/HotelTipoEditorView.vue'), meta: { title: 'Nuevo tipo de habitación', roles: ['admin', 'supervisor'] } },
      { path: 'hotel/tipos/:id(\\d+)', name: 'hotel-tipo-editar', component: () => import('../views/HotelTipoEditorView.vue'), meta: { title: 'Tipo de habitación', roles: ['admin', 'supervisor'] } },
      { path: 'contabilidad', name: 'cont-0', component: () => import('../views/ContabilidadView.vue'), meta: { title: 'Panel contable', roles: ['admin', 'supervisor'] } },
      { path: 'contabilidad/asientos', name: 'cont-1', component: () => import('../views/ContAsientosView.vue'), meta: { title: 'Asientos contables', roles: ['admin', 'supervisor'] } },
      { path: 'contabilidad/asientos/nuevo', name: 'cont-2', component: () => import('../views/ContAsientoEditorView.vue'), meta: { title: 'Nuevo asiento', roles: ['admin', 'supervisor'] } },
      { path: 'contabilidad/asientos/:id(\\d+)', name: 'cont-3', component: () => import('../views/ContAsientoView.vue'), meta: { title: 'Asiento contable', roles: ['admin', 'supervisor'] } },
      { path: 'contabilidad/reportes', name: 'cont-4', component: () => import('../views/ContReportesView.vue'), meta: { title: 'Libros y estados financieros', roles: ['admin', 'supervisor', 'gerencia'] } },
      { path: 'contabilidad/cuentas', name: 'cont-5', component: () => import('../views/ContCuentasView.vue'), meta: { title: 'Plan de cuentas', roles: ['admin', 'supervisor'] } },
      { path: 'contabilidad/cuentas/nueva', name: 'cont-6', component: () => import('../views/ContCuentaEditorView.vue'), meta: { title: 'Nueva cuenta', roles: ['admin', 'supervisor'] } },
      { path: 'contabilidad/cuentas/:id(\\d+)', name: 'cont-7', component: () => import('../views/ContCuentaEditorView.vue'), meta: { title: 'Cuenta contable', roles: ['admin', 'supervisor'] } },
      { path: 'contabilidad/conciliacion', name: 'cont-8', component: () => import('../views/ContConciliacionView.vue'), meta: { title: 'Conciliación bancaria', roles: ['admin', 'supervisor'] } },
      { path: 'contabilidad/periodos', name: 'cont-9', component: () => import('../views/ContPeriodosView.vue'), meta: { title: 'Períodos y cierres', roles: ['admin', 'supervisor'] } },
      { path: 'contabilidad/centros', name: 'cont-10', component: () => import('../views/ContCentrosView.vue'), meta: { title: 'Centros de costo', roles: ['admin', 'supervisor'] } },
      { path: 'contabilidad/centros/nuevo', name: 'cont-11', component: () => import('../views/ContCentroEditorView.vue'), meta: { title: 'Nuevo centro de costo', roles: ['admin', 'supervisor'] } },
      { path: 'contabilidad/centros/:id(\\d+)', name: 'cont-12', component: () => import('../views/ContCentroEditorView.vue'), meta: { title: 'Centro de costo', roles: ['admin', 'supervisor'] } },
      { path: 'contabilidad/configuracion', name: 'cont-13', component: () => import('../views/ContConfigView.vue'), meta: { title: 'Configuración contable', roles: ['admin'] } },
      { path: 'notas-credito', name: 'notas-credito', component: () => import('../views/NotasCreditoView.vue'), meta: { title: 'Notas de crédito', roles: ['admin', 'supervisor'] } },
      { path: 'comprobantes', name: 'comprobantes', component: () => import('../views/ComprobantesView.vue'), meta: { title: 'Comprobantes electrónicos', roles: ['admin', 'supervisor'] } },
      { path: 'conceptos-retencion', name: 'conceptos-retencion', component: () => import('../views/ConceptosRetencionView.vue'), meta: { title: 'Conceptos de retención', roles: ['admin'] } },
      { path: 'integraciones', name: 'integraciones', component: () => import('../views/IntegracionesView.vue'), meta: { title: 'Integraciones (API)', roles: ['admin'] } },
      { path: 'bancos', name: 'bancos', component: () => import('../views/BancosView.vue'), meta: { title: 'Bancos y cuentas', roles: ['admin'] } },
      { path: 'empleados', name: 'empleados', component: () => import('../views/EmpleadosView.vue'), meta: { title: 'Empleados y cargos', roles: ['admin'] } },
      { path: 'usuarios', name: 'usuarios', component: () => import('../views/UsuariosView.vue'), meta: { title: 'Usuarios', roles: ['admin'] } },
      { path: 'modulos', name: 'modulos', component: () => import('../views/ModulosView.vue'), meta: { title: 'Módulos del sistema', roles: ['admin'] } },
      { path: 'empresa', name: 'empresa', component: () => import('../views/EmpresaView.vue'), meta: { title: 'Empresa y SRI', roles: ['admin'] } },
    ],
  },
  { path: '/:pathMatch(.*)*', redirect: '/' },
]

const router = createRouter({ history: createWebHistory(), routes })

router.beforeEach(async (to) => {
  const auth = useAuth()
  await auth.restore()
  if (!to.meta.public && !auth.isAuth) return { name: 'login', query: { redirect: to.fullPath } }
  if (to.name === 'login' && auth.isAuth) return homePorRol(auth.user.rol)
  if (to.meta.roles && !auth.can(...to.meta.roles)) return homePorRol(auth.user.rol)
  if (auth.isAuth && !rutaHabilitada(to.path, auth)) return auth.can('admin') ? '/modulos' : '/inicio'
})

export default router
