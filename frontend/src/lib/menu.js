/**
 * Estructura del menú: módulos -> opciones. Para agregar una pantalla basta con
 * registrar su ruta en router/index.js y añadirla aquí (con `roles` si es restringida).
 */
export const inicio = { to: '/', label: 'Panel', icon: 'panel', roles: ['admin', 'supervisor', 'gerencia', 'cajero'], keywords: 'inicio resumen dashboard indicadores' }

/** Pantalla de inicio de cada rol (el vendedor no usa caja ni ventas). */
export const lanzador = { to: '/inicio', label: 'Inicio', icon: 'panel', keywords: 'inicio módulos menú principal lanzador' }
/** Primera pantalla de cada rol: el panel de indicadores; el vendedor, que no lo tiene, entra a sus proformas. */
export const homePorRol = (rol) => (rol === 'vendedor' ? '/proformas' : '/')

/** Opciones del usuario (menú de la cabecera); no pertenecen a un módulo pero se encuentran con la búsqueda. */
export const extras = [
  { to: '/perfil', label: 'Mi perfil', icon: 'user', modulo: 'Cuenta', keywords: 'datos personales nombre correo teléfono cambiar clave contraseña' },
]

export const modulos = [
  {
    id: 'ventas', modulo: 'facturacion', label: 'Ventas', icon: 'factura',
    // Opciones con `grupo` se muestran dentro de un desplegable (p. ej. «Reportes»); la lista `items` sigue siendo plana para permisos, búsqueda y rutas.
    grupos: { entregas: { label: 'Entregas', icon: 'inventario' }, reportes: { label: 'Reportes', icon: 'reportes' } },
    items: [
      { to: '/proformas', label: 'Proformas', icon: 'factura', roles: ['admin', 'supervisor', 'vendedor'], keywords: 'cotizaciones presupuesto proforma cliente precios negociar' },
      { to: '/pos', label: 'Punto de venta', icon: 'pos', roles: ['admin', 'supervisor', 'cajero'], keywords: 'caja cobrar facturar vender escanear' },
      { to: '/notas-venta', label: 'Notas de venta', icon: 'factura', roles: ['admin', 'supervisor', 'cajero', 'gerencia'], requiereModulo: 'notas_venta', keywords: 'nota de venta recibo vender cobrar sin factura documento interno historial anular reimprimir' },
      { grupo: 'entregas', to: '/entregas', label: 'Control de entregas', icon: 'inventario', roles: ['admin', 'supervisor', 'cajero', 'gerencia'], requiereModulo: 'entregas', keywords: 'entrega despacho número de serie series garantía acta artículos vendidos' },
      { grupo: 'entregas', to: '/instalaciones', label: 'Agenda de instalaciones', icon: 'clock', roles: ['admin', 'supervisor', 'cajero', 'gerencia'], requiereModulo: 'entregas', keywords: 'instalación instalador agenda disponibilidad horario calendario visita técnico' },
      { grupo: 'entregas', to: '/instalaciones/instaladores', label: 'Instaladores', icon: 'clientes', roles: ['admin', 'supervisor'], requiereModulo: 'entregas', keywords: 'instalador externo técnico especializado contratista registro contrato certificación seguro documentos horario ausencias' },
      { to: '/planes', label: 'Planes acumulativos', icon: 'caja', roles: ['admin', 'supervisor', 'cajero'], keywords: 'abonos acumulativo apartado separar ahorro plan cuotas anticipos cliente retirar' },
      { to: '/notas-credito', label: 'Notas de crédito', icon: 'factura', roles: ['admin', 'supervisor'], keywords: 'devoluciones devolver nota de crédito descuento reverso anulación factura' },
      { to: '/cuentas-por-cobrar', label: 'Cuentas por cobrar', icon: 'caja', roles: ['admin', 'supervisor', 'cajero'], keywords: 'crédito cartera cobros clientes deudas abonos retenciones recibidas vencidas' },
      { to: '/guias-remision', label: 'Guías de remisión', icon: 'inventario', roles: ['admin', 'supervisor', 'cajero'], keywords: 'transporte traslado despacho transportista remisión envío mercadería' },
      { to: '/clientes', label: 'Clientes', icon: 'clientes', roles: ['admin', 'supervisor', 'cajero', 'vendedor'], keywords: 'cédula ruc consumidor' },
      { to: '/sobres', label: 'Imprimir sobres', icon: 'factura', roles: ['admin', 'supervisor', 'cajero', 'vendedor'], keywords: 'sobre envío correspondencia remitente destinatario cliente proveedor dirección courier etiqueta imprimir' },
      { grupo: 'reportes', to: '/ventas', label: 'Ventas y facturación', icon: 'factura', roles: ['admin', 'supervisor', 'cajero', 'gerencia'], keywords: 'facturas comprobantes sri xml historial' },
      { grupo: 'reportes', to: '/comprobantes', label: 'Comprobantes electrónicos', icon: 'factura', roles: ['admin', 'supervisor'], keywords: 'sri pendientes autorizar enviar firmar facturas autorización xml reenviar' },
      { grupo: 'reportes', to: '/comprobantes-bancarios', label: 'Comprobantes bancarios', icon: 'caja', roles: ['admin', 'supervisor'], keywords: 'transferencias depósitos cheques vouchers tarjeta revisión conciliación bancaria comprobantes imagen pagos' },
      { grupo: 'reportes', to: '/reporte-ingresos', label: 'Reporte de ingresos', icon: 'panel', roles: ['admin', 'supervisor', 'gerencia'], soloGlobal: true, keywords: 'pagos recibidos ingresos cobros recaudación efectivo transferencias punto de venta planes acumulativos cuentas por cobrar forma de pago' },
      { grupo: 'reportes', to: '/revision-ventas', label: 'Revisión de ventas', icon: 'panel', roles: ['admin', 'supervisor', 'gerencia'], soloGlobal: true, keywords: 'descuentos descuento aplicado precio mínimo bajo costo anuladas anulaciones editadas facturas control auditoría gerencia cajero vendedor' },
      { grupo: 'reportes', to: '/cuadres-caja', label: 'Cuadres de caja', icon: 'caja', roles: ['admin', 'supervisor', 'gerencia', 'cajero'], keywords: 'reporte cierre de caja arqueo diferencias sobrante faltante efectivo cajero turno' },
    ],
  },
  {
    id: 'hotel', modulo: 'hotel', label: 'Hotel', icon: 'cama',
    items: [
      { to: '/hotel', label: 'Tablero de habitaciones', icon: 'cama', roles: ['admin', 'supervisor', 'cajero'], keywords: 'hotel recepción habitaciones ocupación calendario disponibilidad huéspedes' },
      { to: '/hotel/reservas', label: 'Reservas y estancias', icon: 'factura', roles: ['admin', 'supervisor', 'cajero'], keywords: 'hotel reserva check-in check-out ingreso salida huésped hospedaje cuenta cargos factura' },
      { to: '/hotel/habitaciones', label: 'Habitaciones y tarifas', icon: 'config', roles: ['admin', 'supervisor', 'cajero'], keywords: 'hotel habitaciones tipos tarifa noche limpieza mantenimiento piso' },
    ],
  },
  {
    id: 'contabilidad', modulo: 'contabilidad', label: 'Contabilidad', icon: 'reportes',
    items: [
      { to: '/contabilidad', label: 'Panel contable', icon: 'panel', roles: ['admin', 'supervisor'], soloGlobal: true, keywords: 'contabilidad resumen utilidad balance asientos pendientes' },
      { to: '/contabilidad/asientos', label: 'Asientos contables', icon: 'factura', roles: ['admin', 'supervisor'], soloGlobal: true, keywords: 'asiento diario manual débito crédito debe haber reverso anular' },
      { to: '/contabilidad/reportes', label: 'Libros y estados financieros', icon: 'reportes', roles: ['admin', 'supervisor', 'gerencia'], soloGlobal: true, keywords: 'libro diario mayor balance de comprobación estado de resultados balance general pérdidas y ganancias' },
      { to: '/contabilidad/cuentas', label: 'Plan de cuentas', icon: 'inventario', roles: ['admin', 'supervisor'], soloGlobal: true, keywords: 'cuentas contables catálogo código activo pasivo patrimonio ingresos gastos' },
      { to: '/contabilidad/conciliacion', label: 'Conciliación bancaria', icon: 'caja', roles: ['admin', 'supervisor'], soloGlobal: true, keywords: 'banco extracto conciliar movimientos saldo importar csv comprobantes depósitos transferencias cheques' },
      { to: '/contabilidad/periodos', label: 'Períodos y cierres', icon: 'clock', roles: ['admin', 'supervisor'], soloGlobal: true, keywords: 'cerrar mes período ejercicio cierre anual reabrir' },
      { to: '/contabilidad/centros', label: 'Centros de costo', icon: 'tag', roles: ['admin', 'supervisor'], soloGlobal: true, keywords: 'centro de costo departamento sucursal análisis' },
      { to: '/contabilidad/configuracion', label: 'Configuración contable', icon: 'config', roles: ['admin'], soloGlobal: true, keywords: 'cuentas por defecto parámetros bancos categorías de gasto contabilización automática' },
    ],
  },
  {
    id: 'tesoreria', modulo: 'contabilidad', label: 'Tesorería', icon: 'caja',
    items: [
      { to: '/contabilidad/egresos', label: 'Comprobantes de egreso', icon: 'factura', roles: ['admin', 'supervisor'], soloGlobal: true, keywords: 'egreso pago proveedor cancelar cuenta por pagar cheque transferencia comprobante tesorería' },
      { to: '/contabilidad/ingresos', label: 'Comprobantes de ingreso', icon: 'factura', roles: ['admin', 'supervisor'], soloGlobal: true, keywords: 'ingreso depósito cuenta bancaria papeleta efectivo caja comprobante tesorería' },
      { to: '/contabilidad/notas-bancarias', label: 'Notas bancarias', icon: 'factura', roles: ['admin', 'supervisor'], soloGlobal: true, keywords: 'nota de crédito nota de débito banco comisión intereses cheque devuelto cargo abono' },
      { to: '/contabilidad/pagos-grupales', label: 'Pagos grupales', icon: 'caja', roles: ['admin', 'supervisor'], soloGlobal: true, keywords: 'lote pago masivo transferencias archivo banco csv confirmar pagos proveedores tesorería' },
    ],
  },
  {
    id: 'compras', modulo: 'compras', label: 'Compras y gastos', icon: 'inventario',
    items: [
      { to: '/compras', label: 'Facturas de proveedores', icon: 'factura', roles: ['admin', 'supervisor'], keywords: 'compras gastos ingreso mercadería inventario cuentas por pagar facturas proveedor pagos xml' },
      { to: '/cuentas-por-pagar', label: 'Cuentas por pagar', icon: 'caja', roles: ['admin', 'supervisor'], keywords: 'vencimientos antigüedad deudas pagar proveedores abonos saldos' },
      { to: '/cheques', label: 'Cheques', icon: 'factura', roles: ['admin', 'supervisor'], keywords: 'cheque girar imprimir chequera formato banco pago proveedor beneficiario' },
      { to: '/reportes-compras', label: 'Reportes de compras', icon: 'panel', roles: ['admin', 'supervisor', 'gerencia'], keywords: 'estado de cuenta proveedor compras gastos resumen csv exportar' },
      { to: '/ats', label: 'Anexo transaccional (ATS)', icon: 'reportes', roles: ['admin', 'supervisor', 'gerencia'], soloGlobal: true, keywords: 'ats sri anexo transaccional simplificado declaración mensual xml dimm retenciones compras ventas anulados' },
      { to: '/proveedores', label: 'Proveedores', icon: 'clientes', roles: ['admin', 'supervisor'], keywords: 'proveedor ruc acreedores' },
    ],
  },
  {
    id: 'inventario', modulo: 'inventario', label: 'Inventario', icon: 'inventario',
    items: [
      { to: '/productos', label: 'Productos', icon: 'inventario', roles: ['admin', 'supervisor'], keywords: 'artículos precios stock categorías código de barras importar csv excel carga masiva plantilla' },
      { to: '/transferencias', label: 'Transferencias', icon: 'inventario', roles: ['admin', 'supervisor', 'cajero', 'gerencia'], keywords: 'traspaso mover productos entre bodegas establecimientos agencias tránsito recepción envío guía de remisión' },
      { to: '/categorias', label: 'Categorías', icon: 'inventario', roles: ['admin', 'supervisor'], keywords: 'grupos categorías de productos clasificar líneas' },
      { to: '/marcas', label: 'Marcas', icon: 'inventario', roles: ['admin', 'supervisor'], keywords: 'marcas de productos fabricante' },
    ],
  },
  {
    id: 'config', label: 'Configuración', icon: 'config',
    items: [
      { to: '/modulos', label: 'Módulos del sistema', icon: 'config', roles: ['admin'], keywords: 'habilitar deshabilitar activar módulos inventario facturación hotel compras funciones' },
      { to: '/empresa', label: 'Empresa y SRI', icon: 'empresa', roles: ['admin'], keywords: 'ruc razón social ambiente régimen firma' },
      { to: '/establecimientos', label: 'Establecimientos y puntos de emisión', icon: 'inventario', roles: ['admin'], keywords: 'agencias sucursales serie 001 secuencial logo cajas' },
      { to: '/bancos', label: 'Bancos y cuentas', icon: 'caja', roles: ['admin'], keywords: 'cuentas bancarias entidades financieras depósitos transferencias' },
      { to: '/conceptos-retencion', label: 'Conceptos de retención', icon: 'factura', roles: ['admin'], keywords: 'retenciones renta iva porcentajes códigos sri agente de retención' },
      { to: '/integraciones', label: 'Integraciones (API)', icon: 'download', roles: ['admin'], keywords: 'api llave sincronizar productos aplicación externa token' },
      { to: '/empleados', label: 'Empleados y cargos', icon: 'clientes', roles: ['admin'], keywords: 'personal trabajadores vendedores cargos roles comisiones nómina' },
      { to: '/usuarios', label: 'Usuarios', icon: 'user', roles: ['admin'], keywords: 'cajeros roles contraseña punto de emisión permisos accesos' },
    ],
  },
]

const permitido = (item, auth) => (!item.roles || auth.can(...item.roles)) && !(item.soloGlobal && auth.user?.alcance_establecimiento_id)
  && (!item.requiereModulo || habilitado(item.requiereModulo, auth)) // opción de un módulo activable que vive dentro de otro grupo del menú

/** Módulos habilitados de la empresa (los usuarios sin la lista —sesiones antiguas— ven todo). */
const habilitado = (codigo, auth) => !codigo || !auth.user?.modulos || auth.user.modulos.includes(codigo)
/** Rutas de la aplicación que pertenecen a cada módulo (para bloquear el acceso directo por URL). */
export const rutasModulo = {
  inventario: ['/productos', '/categorias', '/marcas', '/transferencias'],
  facturacion: ['/pos', '/ventas', '/proformas', '/planes', '/comprobantes-bancarios', '/reporte-ingresos', '/revision-ventas', '/cuadres-caja', '/notas-credito', '/comprobantes', '/cuentas-por-cobrar', '/guias-remision'],
  compras: ['/compras', '/cuentas-por-pagar', '/cheques', '/reportes-compras', '/ats', '/proveedores', '/conceptos-retencion'],
  hotel: ['/hotel'],
  entregas: ['/entregas', '/instalaciones'],
  contabilidad: ['/contabilidad'],
  notas_venta: ['/notas-venta'],
}
export function moduloDeRuta(path) {
  return Object.keys(rutasModulo).find((m) => rutasModulo[m].some((p) => path === p || path.startsWith(p + '/'))) ?? null
}
export const rutaHabilitada = (path, auth) => habilitado(moduloDeRuta(path), auth)

/** Módulos con solo las opciones visibles para el usuario; se omiten los vacíos. */
export function modulosVisibles(auth) {
  return modulos
    .filter((m) => habilitado(m.modulo, auth))
    .map((m) => ({ ...m, items: m.items.filter((i) => permitido(i, auth)) }))
    .filter((m) => m.items.length)
}

/**
 * Entradas de un módulo tal como se dibujan: cada opción suelta, y las que comparten `grupo` reunidas en una sola entrada desplegable
 * (en el lugar de la primera del grupo). Un grupo sin opciones visibles no aparece, y con una sola se muestra como opción suelta.
 */
export function entradasDeModulo(m) {
  const out = []
  const grupos = {}
  for (const i of m.items) {
    const g = i.grupo && m.grupos?.[i.grupo]
    if (!g) { out.push({ ...i, tipo: 'opcion' }); continue }
    if (!grupos[i.grupo]) { grupos[i.grupo] = { tipo: 'grupo', id: `${m.id}:${i.grupo}`, label: g.label, icon: g.icon, items: [] }; out.push(grupos[i.grupo]) }
    grupos[i.grupo].items.push(i)
  }
  // un desplegable con una sola opción visible para este usuario no aporta: se muestra como opción suelta
  return out.map((e) => (e.tipo === 'grupo' && e.items.length === 1 ? { ...e.items[0], tipo: 'opcion' } : e))
}

/** Las entradas en una lista plana de filas (para menús verticales): cabecera del grupo y, si está expandido, sus opciones sangradas. */
export function filasDeModulo(m, abiertos = []) {
  const filas = []
  for (const e of entradasDeModulo(m)) {
    if (e.tipo === 'opcion') { filas.push(e); continue }
    const abierto = abiertos.includes(e.id)
    filas.push({ tipo: 'grupo', id: e.id, label: e.label, icon: e.icon, abierto, cantidad: e.items.length })
    if (abierto) filas.push(...e.items.map((i) => ({ ...i, tipo: 'opcion', hijo: true })))
  }
  return filas
}

const coincide = (path, to) => (to === '/' ? path === '/' : path === to || path.startsWith(to + '/'))
/** ¿Se marca como activa la opción `to`? Si otra opción más específica también coincide (/instalaciones/instaladores frente a /instalaciones), gana esa. */
export const rutaActiva = (path, to) => coincide(path, to) && !modulos.some((m) => m.items.some((i) => i.to.length > to.length && coincide(path, i.to)))

/** Lista plana de todas las opciones con su módulo (para buscar y recientes). */
export function opcionesPlanas(auth) {
  return [
    ...(permitido(inicio, auth) ? [{ ...inicio, modulo: null }] : []),
    ...extras,
    ...modulosVisibles(auth).flatMap((m) => m.items.map((i) => ({ ...i, modulo: m.label, moduloId: m.id }))),
  ]
}

/** Grupo del menú al que pertenece una ruta: gana la opción que mejor la describe (la ruta más larga). */
export const moduloDe = (path, auth) => {
  let mejor = null
  let largo = -1
  for (const m of modulosVisibles(auth)) {
    for (const i of m.items) {
      if ((path === i.to || path.startsWith(i.to + '/')) && i.to.length > largo) { mejor = m; largo = i.to.length }
    }
  }
  return mejor ?? undefined
}

/** Acciones que no son una pantalla del menú pero se ofrecen como acceso directo. */
const rapidos = [
  { to: '/guias-remision', label: 'Nueva guía de remisión', icon: 'plus', roles: ['admin', 'supervisor', 'cajero'], modulo: 'ventas', keywords: 'transporte traslado despacho' },
  { to: '/hotel/reservas/nueva', label: 'Nueva reserva de hotel', icon: 'plus', roles: ['admin', 'supervisor', 'cajero'], modulo: 'hotel', keywords: 'hotel habitación huésped' },
  { to: '/proformas/nueva', label: 'Nueva proforma', icon: 'plus', roles: ['admin', 'supervisor', 'vendedor'], modulo: 'ventas' },
  { to: '/compras/nueva', label: 'Registrar factura de proveedor', icon: 'plus', roles: ['admin', 'supervisor'], modulo: 'compras', keywords: 'compra gasto ingreso mercadería xml' },
  { to: '/notas-venta/nueva', label: 'Nueva nota de venta', icon: 'plus', roles: ['admin', 'supervisor', 'cajero'], modulo: 'ventas', requiereModulo: 'notas_venta', keywords: 'nota de venta recibo sin factura documento interno' },
  { to: '/notas-credito', label: 'Nueva nota de crédito', icon: 'plus', roles: ['admin', 'supervisor'], modulo: 'ventas', keywords: 'devolución descuento' },
]

/** Accesos que se ofrecen en la barra inferior del móvil si el usuario aún no eligió favoritos. */
export const accesosPorRol = (rol) => ({
  admin: ['/inicio', '/pos', '/compras', '/ventas'],
  supervisor: ['/inicio', '/pos', '/compras', '/ventas'],
  cajero: ['/inicio', '/pos', '/ventas', '/clientes'],
  gerencia: ['/', '/ventas', '/reporte-ingresos', '/revision-ventas'],
  vendedor: ['/proformas/nueva', '/proformas', '/clientes'],
}[rol] ?? ['/'])

/** Todas las opciones a las que el usuario puede llegar (menú + accesos directos), por ruta. */
export function opcionPorRuta(to, auth) {
  return [lanzador, ...opcionesPlanas(auth), ...opcionesRapidas(auth)].find((o) => o.to === to) ?? null
}
const moduloMenu = (id) => modulos.find((m) => m.id === id)?.modulo
const rapidoVisible = (r, auth) => auth.can(...r.roles) && habilitado(moduloMenu(r.modulo), auth) && (!r.requiereModulo || habilitado(r.requiereModulo, auth))
export const opcionesRapidas = (auth) => rapidos.filter((r) => rapidoVisible(r, auth))

/** Acciones de creación que se ofrecen junto a las opciones del módulo abierto (cinta de opciones). */
export const accionesDeModulo = (moduloId, auth) => rapidos.filter((r) => r.modulo === moduloId && rapidoVisible(r, auth))
