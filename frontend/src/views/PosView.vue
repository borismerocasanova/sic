<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import AjustePrecioModal from '../components/AjustePrecioModal.vue'
import ClienteArea from '../components/ClienteArea.vue'
import Icon from '../components/Icon.vue'
import ProductoImagen from '../components/ProductoImagen.vue'
import ModalDialog from '../components/ModalDialog.vue'
import { api, assetUrl, errorMessage } from '../lib/api'
import { abrirRide, imprimirCierreCaja, imprimirRecibo, subirComprobante, subirOrdenCompra } from '../lib/documentos'
import { fmtMoney, r2 } from '../lib/format'
import { calcularTotales, lineaTotales, pvp, repartirTotal } from '../lib/totales'
import { useAuth } from '../stores/auth'
import { useToast } from '../stores/toast'
import { useDialogo } from '../stores/dialogo'

// «Punto de venta» emite facturas electrónicas; «Nueva nota de venta» usa la misma pantalla con documento = NOTA_VENTA
const props = defineProps({ documento: { type: String, default: 'FACTURA' } })
const toast = useToast()
const dialogo = useDialogo()
const auth = useAuth()
const CF = { id: 1, tipo_identificacion: '07', identificacion: '9999999999999', razon_social: 'CONSUMIDOR FINAL' }

const cat = ref({ formas_pago: [], categorias: [], tipos_identificacion: [], puntos_emision: [], entidades_financieras: [], cuentas_empresa: [], limite_consumidor_final: 50, monto_sistema_financiero: 500, exigir_cliente: true })
const puntoSel = ref(null)
// Cajero con agencia asignada no elige; el resto selecciona al abrir caja
const esCajero = computed(() => auth.can('cajero') && !auth.can('admin', 'supervisor')) // con rol de supervisión también elige la agencia
const sinPunto = computed(() => esCajero.value && !auth.user.punto_emision_id)
const elegirAgencia = computed(() => !esCajero.value)
const caja = ref(null)
const usaCaja = ref(true) // si la empresa no usa apertura/cierre, no se pide efectivo inicial ni arqueo
const cajaLista = ref(false)
const productos = ref([])
const q = ref('')
const categoriaId = ref('')
const page = ref(1)
const total = ref(0)
const PAGE_SIZE = 24
const totalPages = computed(() => Math.max(1, Math.ceil(total.value / PAGE_SIZE)))
const cargando = ref(false)
const buscador = ref(null)

// Área de productos: pestañas (todos / más vendidos / favoritos) y vista (tarjetas / lista compacta), por usuario
const pestana = ref('todos')
const vista = ref('tarjetas')
const favoritos = ref([])
const soloStock = ref(true)
const kStock = () => `sic_pos_solo_stock_${auth.user.id}`
const kFav = () => `sic_pos_favoritos_${auth.user.id}`
const kVista = () => `sic_pos_vista_${auth.user.id}`
try {
  favoritos.value = JSON.parse(localStorage.getItem(kFav()) || '[]')
  vista.value = localStorage.getItem(kVista()) || 'tarjetas'
  soloStock.value = localStorage.getItem(kStock()) !== '0'
} catch { /* sin almacenamiento */ }
const esFavorito = (p) => favoritos.value.includes(p.id)
function alternarFavorito(p) {
  favoritos.value = esFavorito(p) ? favoritos.value.filter((i) => i !== p.id) : [...favoritos.value, p.id]
  try { localStorage.setItem(kFav(), JSON.stringify(favoritos.value)) } catch { /* sin almacenamiento */ }
  if (pestana.value === 'favoritos') cargarProductos()
}
function cambiarSoloStock() {
  try { localStorage.setItem(kStock(), soloStock.value ? '1' : '0') } catch { /* sin almacenamiento */ }
}
function cambiarVista(v) {
  vista.value = v
  try { localStorage.setItem(kVista(), v) } catch { /* sin almacenamiento */ }
}

const carrito = ref([]) // { producto, cantidad, descuento, precio? (sin IVA, de una proforma) }
const proforma = ref(null) // proforma cargada: se factura con sus precios y cantidades
const numProforma = ref('') // texto del filtro / número de orden
const cargandoPf = ref(false)
const ordenes = ref([])
const totalOrdenes = ref(0)
const buscandoOrdenes = ref(false)
const cliente = ref(CF)
const enviando = ref(false)

// Vendedor de la venta y observación (van como campos adicionales del XML y en el RIDE)
// Bodega de despacho: según la configuración, la propia (AGENCIA), la que elija el cajero (ELEGIR) o la central (CENTRAL)
const bodegaSel = ref('')
const modoBodega = computed(() => cat.value.bodega_modo ?? 'AGENCIA')
// Bodega de despacho vigente y si admite vender sin existencias (parámetro del establecimiento)
const bodegaDespacho = computed(() => proforma.value?.bodega_id || (modoBodega.value === 'ELEGIR' && bodegaSel.value ? bodegaSel.value : cat.value.establecimiento_id))
const sinStockOk = computed(() => cat.value.establecimientos?.find((e) => e.id == bodegaDespacho.value)?.permite_venta_sin_stock == 1)
const nombreBodega = (id) => cat.value.establecimientos?.find((e) => e.id == id)?.nombre ?? ''
const obsVenta = ref('')
const ordenCompra = ref('') // N° de orden de compra del cliente (opcional, alfanumérico de hasta 20)
const ordenArchivo = ref(null) // imagen o PDF de la orden de compra (opcional)
const ordenCompraOk = computed(() => ordenCompra.value === '' || /^[A-Za-z0-9]{1,20}$/.test(ordenCompra.value))
function elegirOrdenArchivo(ev) {
  const f = ev.target.files[0]
  ev.target.value = ''
  if (!f) return
  if (!['image/jpeg', 'image/png', 'image/webp', 'application/pdf'].includes(f.type) || f.size > 8 * 1024 * 1024) { toast.error('La orden de compra debe ser JPG, PNG, WebP o PDF de máximo 8 MB.'); return }
  ordenArchivo.value = f
}
const vendSel = ref('mi') // 'mi' (usuario / su empleado) | 'e<id>' (empleado vendedor) | 'otro' (nombre libre)
const vendOtro = ref('')
const vendedorTocado = ref(false)
const modoEmpleado = computed(() => cat.value.vendedor_modo === 'EMPLEADO')
function reiniciarVendedor() {
  obsVenta.value = ''
  ordenCompra.value = ''
  ordenArchivo.value = null
  vendOtro.value = ''
  vendedorTocado.value = false
  const mi = cat.value.mi_vendedor?.empleado_id
  vendSel.value = modoEmpleado.value ? (mi && cat.value.vendedores?.some((v) => v.id === mi) ? `e${mi}` : '') : 'mi'
}
const vendedorPayload = computed(() => {
  if (proforma.value && (!vendedorTocado.value || vendSel.value === 'orden')) return {} // la orden trae a su vendedor
  if (vendSel.value.startsWith('e')) return { vendedor_empleado_id: Number(vendSel.value.slice(1)) }
  if (vendSel.value === 'otro') return { vendedor_nombre: vendOtro.value.trim() }
  return cat.value.mi_vendedor?.empleado_id ? { vendedor_empleado_id: cat.value.mi_vendedor.empleado_id } : { vendedor_nombre: cat.value.mi_vendedor?.nombre }
})
const vendedorFalta = computed(() => !(proforma.value && (!vendedorTocado.value || vendSel.value === 'orden')) && (modoEmpleado.value ? !vendSel.value.startsWith('e') : vendSel.value === 'otro' && !vendOtro.value.trim()))

const modal = ref(null) // 'cobro' | 'cliente' | 'cerrar' | 'recibo'
const montoApertura = ref('0.00')
const efectivoContado = ref('')
// Ancho del panel de detalle de venta (pantallas xl): se ajusta arrastrando el divisor y se recuerda por usuario
const ANCHO_DET = 420
const kAncho = () => `sic_pos_ancho_detalle_${auth.user.id}`
const limitarAncho = (n) => Math.round(Math.min(Math.max(n, 340), Math.max(380, window.innerWidth * 0.6)))
const anchoDetalle = ref(ANCHO_DET)
const ajustando = ref(false)
try { const g = Number(localStorage.getItem(kAncho())); if (g) anchoDetalle.value = limitarAncho(g) } catch { /* sin almacenamiento */ }
watch(anchoDetalle, (v) => { try { localStorage.setItem(kAncho(), String(v)) } catch { /* sin almacenamiento */ } })
function ajustarAncho(delta) { anchoDetalle.value = limitarAncho(anchoDetalle.value + delta) }
function iniciarAjuste(ev) {
  ev.preventDefault()
  ajustando.value = true
  const x0 = ev.clientX
  const w0 = anchoDetalle.value
  const mover = (e) => { anchoDetalle.value = limitarAncho(w0 + (x0 - e.clientX)) } // arrastrar a la izquierda ensancha el detalle
  const soltar = () => { ajustando.value = false; window.removeEventListener('pointermove', mover); window.removeEventListener('pointerup', soltar) }
  window.addEventListener('pointermove', mover)
  window.addEventListener('pointerup', soltar)
}
// Vales de caja: depósitos / retiros / ingresos de efectivo que afectan el cuadre
const vales = ref([])
const valeVacio = () => ({ tipo: 'DEPOSITO', monto: '', concepto: '', banco: '', referencia: '', autorizado_por: '' })
const valeForm = ref(valeVacio())
const valeError = ref('')
const TIPOS_VALE = { DEPOSITO: 'Depósito al banco', GASTO_VARIOS: 'Gastos varios', AUTORIZACION_GERENCIA: 'Gasto por autorización de gerencia', RETIRO: 'Otro retiro de efectivo', INGRESO: 'Ingreso de efectivo' }
async function abrirVales() {
  valeError.value = ''
  valeForm.value = valeVacio()
  await cargarCaja()
  vales.value = (await api.get('/caja/vales')).data.items
  modal.value = 'vales'
}
async function guardarVale() {
  valeError.value = ''
  try {
    const { data } = await api.post('/caja/vales', valeForm.value)
    vales.value = data.items
    if (data.sesion) caja.value = data.sesion
    valeForm.value = valeVacio()
    toast.ok('Vale registrado.')
  } catch (e) { valeError.value = errorMessage(e) }
}
async function anularVale(v) {
  if (!(await dialogo.confirmar(`¿Anular el vale ${v.numero} por ${fmtMoney(Number(v.monto))}?`))) return
  try {
    const { data } = await api.post(`/caja/vales/${v.id}/anular`, {})
    vales.value = data.items
    if (data.sesion) caja.value = data.sesion
  } catch (e) { valeError.value = errorMessage(e) }
}
// Arqueo: efectivo por denominaciones (o total directo) y valores contados de las demás formas de pago
const DENOM = ['100', '50', '20', '10', '5', '2', '1', '0.50', '0.25', '0.10', '0.05', '0.01']
const denom = ref({})
const arqueoPorDenom = ref(true)
const otrosContado = ref({})
const totalDenom = computed(() => Math.round(DENOM.reduce((a, v) => a + (Number(denom.value[v]) || 0) * Number(v), 0) * 100) / 100)
const totalContado = computed(() => (arqueoPorDenom.value ? totalDenom.value : efectivoContado.value === '' ? null : Number(efectivoContado.value)))
const difEfectivo = computed(() => (totalContado.value === null || !caja.value ? null : Math.round((totalContado.value - Number(caja.value.efectivo_esperado)) * 100) / 100))
// Formas de pago que no son efectivo ni crédito, con lo esperado en esta caja
const otrasFormas = computed(() => {
  const m = {}
  for (const f of caja.value?.por_forma_pago ?? []) {
    if (f.es_efectivo == 1 || f.codigo === 'CR') continue
    const o = (m[f.codigo] ??= { codigo: f.codigo, nombre: String(f.nombre).replace(/^(Cobros de crédito|Planes acumulativos) · /, ''), esperado: 0 })
    o.esperado = Math.round((o.esperado + Number(f.total)) * 100) / 100
  }
  return Object.values(m)
})
const efectivoVentas = computed(() => (caja.value?.por_forma_pago ?? []).find((x) => x.es_efectivo == 1 && (x.origen ?? 'VENTAS') === 'VENTAS'))
const difOtro = (o) => Math.round(((otrosContado.value[o.codigo] === '' || otrosContado.value[o.codigo] == null ? o.esperado : Number(otrosContado.value[o.codigo])) - o.esperado) * 100) / 100
const observaciones = ref('')
const recibo = ref(null)
// Nota de venta: documento interno, precio final de los productos sin desglose de IVA, sin factura electrónica
const esNota = computed(() => props.documento === 'NOTA_VENTA')
const resumenCierre = ref(null)

const totales = computed(() => calcularTotales(carrito.value))
const exigeCliente = computed(() => cat.value.exigir_cliente && cliente.value.tipo_identificacion === '07') // falta elegir un cliente identificado
const excedeCF = computed(
  () => !esNota.value && cliente.value.tipo_identificacion === '07' && totales.value.total > cat.value.limite_consumidor_final, // la nota de venta no tiene el tope de consumidor final
)

// ---------- Carga
async function cargarCaja() {
  const r = (await api.get('/caja/actual')).data
  caja.value = r.sesion
  usaCaja.value = r.usa_caja !== false
  cajaLista.value = true
}
let timer
async function cargarProductos() {
  cargando.value = true
  try {
    const params = { limit: PAGE_SIZE, page: page.value }
    if (q.value.trim()) params.q = q.value.trim()
    if (categoriaId.value) params.categoria_id = categoriaId.value
    if (pestana.value === 'vendidos') params.mas_vendidos = 1
    if (soloStock.value) params.con_stock = 1
    if (modoBodega.value === 'ELEGIR' && bodegaSel.value) params.establecimiento_id = bodegaSel.value
    if (pestana.value === 'favoritos') {
      if (!favoritos.value.length) { productos.value = []; total.value = 0; return }
      params.ids = favoritos.value.join(',')
    }
    const { data } = await api.get('/productos', { params })
    productos.value = data.items
    total.value = data.total
  } finally {
    cargando.value = false
  }
}
watch([q, categoriaId, pestana, soloStock], () => {
  page.value = 1
  clearTimeout(timer)
  timer = setTimeout(cargarProductos, 250)
})
watch(page, cargarProductos)
onMounted(async () => {
  cat.value = (await api.get('/catalogos')).data
  bodegaSel.value = cat.value.establecimiento_id ?? ''
  reiniciarVendedor()
  puntoSel.value = auth.user.punto_emision_id || (cat.value.puntos_emision.length === 1 ? cat.value.puntos_emision[0].id : null)
  if (esCajero.value) puntoSel.value = auth.user.punto_emision_id
  await Promise.all([cargarCaja(), cargarProductos()])
  buscador.value?.focus()
})

// ---------- Carrito
// Ajuste de precio de una venta directa: se guarda como % de descuento sobre la lista (igual que en las proformas)
const lineaAjuste = ref(null)
const controlaMinimo = computed(() => cat.value.controlar_descuento_maximo !== false) // parámetro de la empresa
const conIvaLinea = (v, l) => r2(Number(v) * (1 + Number(l.producto.tarifa) / 100))
function recalcularDescuento(l) {
  if (l.pct > 0) l.descuento = r2(r2(l.cantidad * Number(l.producto.precio)) * l.pct / 100)
}
function aplicarPrecio(l, pvpNuevo) {
  const lista = conIvaLinea(l.producto.precio, l)
  l.pct = lista > 0 ? Math.max(0, Math.round((1 - Number(pvpNuevo) / lista) * 1e6) / 1e4) : 0
  l.descuento = l.pct > 0 ? r2(r2(l.cantidad * Number(l.producto.precio)) * l.pct / 100) : 0
  l.pvp = l.pct > 0 ? Number(pvpNuevo) : undefined // el precio final con IVA es el que se factura
  lineaAjuste.value = null
}
// Descuento global: se indica en cuánto debe quedar el total y se reparte como un mismo % entre los ítems (respetando el mínimo de cada uno)
const ajusteTotal = ref(false)
const lineasAjuste = computed(() => carrito.value.map((l) => ({
  cantidad: l.cantidad, lista: conIvaLinea(l.producto.precio, l), minimo: conIvaLinea(l.producto.precio_minimo_efectivo ?? l.producto.precio, l),
})))
const totalLista = computed(() => r2(lineasAjuste.value.reduce((s, l) => s + r2(l.cantidad * l.lista), 0)))
const totalMinimo = computed(() => (controlaMinimo.value ? r2(lineasAjuste.value.reduce((s, l) => s + r2(l.cantidad * l.minimo), 0)) : 0))
function aplicarTotal(deseado) {
  const r = repartirTotal(lineasAjuste.value, Number(deseado), controlaMinimo.value)
  carrito.value.forEach((l, i) => aplicarPrecio(l, r.pvps[i]))
  ajusteTotal.value = false
  if (r.pct > 0 && Math.abs(r.total - Number(deseado)) > 0.004) toast.error(`No se puede cuadrar exactamente ${fmtMoney(deseado)} con esos precios y cantidades (el precio por unidad es en centavos). Quedó en ${fmtMoney(r.total)}.`)
  else toast.ok(r.pct > 0 ? `Descuento de ${r.pct.toFixed(2)}% aplicado a ${carrito.value.length} ítem(s). Total: ${fmtMoney(r.total)}.` : 'Descuentos quitados.')
}
function agregar(p) {
  if (proforma.value) return toast.error(`Hay una orden cargada (${proforma.value.orden_numero}). Quítela para vender otros productos.`)
  const l = carrito.value.find((x) => x.producto.id === p.id)
  const enCarrito = l ? l.cantidad : 0
  if (!sinStockOk.value && p.controla_stock == 1 && enCarrito + 1 > Number(p.stock)) {
    toast.error(`Stock insuficiente de ${p.nombre} (disponible: ${Number(p.stock)}).`)
    return
  }
  if (l) l.cantidad += 1
  else carrito.value.push({ producto: p, cantidad: 1, descuento: 0, pct: 0 })
}
function cambiarCantidad(l, delta) {
  const n = l.cantidad + delta
  if (n <= 0) return quitar(l)
  if (!sinStockOk.value && l.producto.controla_stock == 1 && n > Number(l.producto.stock)) {
    return toast.error(`Stock máximo disponible: ${Number(l.producto.stock)}.`)
  }
  l.cantidad = n
  recalcularDescuento(l)
}
function fijarCantidad(l, ev) {
  const n = Number(ev.target.value)
  if (!(n > 0)) return (ev.target.value = l.cantidad)
  if (!sinStockOk.value && l.producto.controla_stock == 1 && n > Number(l.producto.stock)) {
    toast.error(`Stock máximo disponible: ${Number(l.producto.stock)}.`)
    return (ev.target.value = l.cantidad)
  }
  l.cantidad = n
  recalcularDescuento(l)
}
/** Órdenes de venta pendientes de facturar; el texto filtra por número, cliente, cédula/RUC o vendedor. */
async function buscarOrdenes() {
  buscandoOrdenes.value = true
  try {
    const { data } = await api.get('/ordenes', { params: { q: numProforma.value.trim() || undefined, limit: 8 } })
    ordenes.value = data.items
    totalOrdenes.value = data.total
  } catch (e) { toast.error(errorMessage(e)) } finally { buscandoOrdenes.value = false }
}
let tOrd
watch(numProforma, () => { if (modal.value === 'proforma') { clearTimeout(tOrd); tOrd = setTimeout(buscarOrdenes, 250) } })
function abrirOrdenes() {
  numProforma.value = ''
  modal.value = 'proforma'
  buscarOrdenes()
}
/** Enter: carga la orden única que coincide con el filtro, o el número escrito. */
function cargarEscrita() {
  const t = numProforma.value.trim()
  if (ordenes.value.length === 1) return cargarProforma(ordenes.value[0].numero)
  if (t) return cargarProforma(t)
}
async function cargarProforma(numero) {
  cargandoPf.value = true
  try {
    const { data } = await api.get(`/proformas/numero/${encodeURIComponent(String(numero ?? numProforma.value).trim())}`)
    proforma.value = data
    // El vendedor de la factura es el de la proforma (se puede cambiar)
    vendedorTocado.value = false
    const eid = Number(data.vendedor_empleado_id) || 0
    vendSel.value = eid && cat.value.vendedores?.some((v) => v.id === eid) ? `e${eid}` : 'orden'
    cliente.value = { id: data.cliente_id, tipo_identificacion: data.tipo_identificacion, identificacion: data.identificacion, razon_social: data.cliente }
    carrito.value = data.detalles.map((d) => {
      // Se factura al precio de lista con el % de descuento acordado (igual que el servidor y el XML del SRI)
      const lista = Number(d.precio_lista)
      const pct = Number(d.descuento_pct) > 0 ? Number(d.descuento_pct) : lista > 0 ? Math.max(0, Math.round((1 - Number(d.precio_unitario) / lista) * 1e6) / 1e4) : 0
      const cant = Number(d.cantidad)
      return { producto: d.producto, cantidad: cant, descuento: r2(r2(cant * lista) * pct / 100), precio: lista, pvp: Number(d.precio_con_iva) }
    })
    modal.value = null
    numProforma.value = ''
    toast.ok(`Orden ${data.orden_numero} cargada.`)
  } catch (e) { toast.error(errorMessage(e)) } finally { cargandoPf.value = false }
}
function quitarProforma() {
  proforma.value = null
  carrito.value = []
  cliente.value = CF
}
const quitar = (l) => (carrito.value = carrito.value.filter((x) => x !== l))
const precioLinea = (l) => Number(l.precio ?? l.producto.precio)
const descuentoLinea = (l) => {
  const bruto = r2(l.cantidad * precioLinea(l))
  const iva = 1 + Number(l.producto.tarifa) / 100
  return { pct: bruto > 0 ? (l.descuento / bruto) * 100 : 0, valor: r2(l.descuento * iva), lista: r2(precioLinea(l) * iva) }
}
// Bienes de la orden cargada cuyo stock actual no alcanza (se revalida en el servidor al facturar)
const sinStock = computed(() => carrito.value.filter((l) => !sinStockOk.value && l.producto.controla_stock == 1 && l.cantidad > Number(l.producto.stock)))
const importeLinea = (l) => lineaTotales(l).total

// Lector de código de barras: Enter agrega la coincidencia exacta
async function onEnterBusqueda() {
  const t = q.value.trim()
  if (!t) return
  let p = productos.value.find((x) => x.codigo_barras === t || x.codigo.toLowerCase() === t.toLowerCase())
  if (!p) {
    const items = (await api.get('/productos', { params: { q: t, limit: 2 } })).data.items
    if (items.length === 1) p = items[0]
  }
  if (p) {
    agregar(p)
    q.value = ''
  } else if (productos.value.length !== 1) {
    toast.error('Producto no encontrado.')
  } else {
    agregar(productos.value[0])
    q.value = ''
  }
}

// ---------- Caja
const abriendoCaja = ref(false)
async function abrirCaja() {
  if (abriendoCaja.value) return // evita abrir dos veces con doble clic o Enter repetido
  abriendoCaja.value = true
  try {
    caja.value = (await api.post('/caja/abrir', { monto_apertura: usaCaja.value ? montoApertura.value : 0, punto_emision_id: puntoSel.value })).data.sesion
    modal.value = null
    toast.ok('Caja abierta.')
    cargarProductos()
  } catch (e) { toast.error(errorMessage(e)) } finally { abriendoCaja.value = false }
}
watch(bodegaSel, async (nueva, anterior) => {
  if (!anterior || modoBodega.value !== 'ELEGIR') return
  await cargarProductos()
  const ids = carrito.value.map((l) => l.producto.id)
  if (!ids.length) return
  const { data } = await api.get('/productos', { params: { ids: ids.join(','), limit: 200, activos: 0, establecimiento_id: nueva } })
  for (const l of carrito.value) {
    const p = data.items.find((x) => x.id === l.producto.id)
    if (p) l.producto.stock = p.stock
  }
})
async function cambiarAgencia() {
  if (carrito.value.length && !(await dialogo.confirmar('Se vaciará el carrito actual. ¿Cambiar de agencia?'))) return
  try { await api.post('/caja/cerrar'); caja.value = null; carrito.value = []; proforma.value = null; puntoSel.value = null } catch (e) { toast.error(errorMessage(e)) }
}
async function abrirCierre() {
  await cargarCaja()
  efectivoContado.value = ''
  denom.value = {}
  arqueoPorDenom.value = true
  // Las demás formas de pago se autollenan con lo esperado; el cajero puede ajustarlas
  otrosContado.value = Object.fromEntries(otrasFormas.value.map((o) => [o.codigo, String(o.esperado)]))
  observaciones.value = ''
  resumenCierre.value = null
  modal.value = 'cerrar'
}
async function cerrarCaja() {
  try {
    const cuerpo = { observaciones: observaciones.value, otros: otrosContado.value }
    if (arqueoPorDenom.value) cuerpo.denominaciones = denom.value
    else cuerpo.efectivo_contado = efectivoContado.value
    resumenCierre.value = (await api.post('/caja/cerrar', cuerpo)).data
    caja.value = null
    carrito.value = []
    imprimirCierreCaja(resumenCierre.value.sesion_id) // el recibo se emite al cerrar
  } catch (e) { toast.error(errorMessage(e)) }
}

// ---------- Cliente
function elegirCliente(c) { cliente.value = c }

// ---------- Cobro
const pagos = ref([])
const pagado = computed(() => r2(pagos.value.reduce((s, p) => s + (Number(p.monto) || 0), 0)))
const vuelto = computed(() => Math.max(0, r2(pagado.value - totales.value.total)))
const faltante = computed(() => Math.max(0, r2(totales.value.total - pagado.value)))
const hayEfectivo = computed(() => pagos.value.some((p) => cat.value.formas_pago.find((f) => f.codigo === p.codigo)?.es_efectivo == 1 && Number(p.monto) > 0))
const pagoValido = computed(() => faltante.value === 0 && (vuelto.value === 0 || hayEfectivo.value))

const hoy = () => new Date().toLocaleDateString('en-CA') // AAAA-MM-DD en hora local
// Crédito: forma de pago interna («CR»); se declara al SRI como forma 20 con plazo en días
const FORMA_CREDITO = { codigo: 'CR', nombre: 'Crédito', es_efectivo: 0, requiere_documento: 0, sistema_financiero: 1, credito: true }
const credito = ref(null) // estado de crédito del cliente seleccionado
watch(() => cliente.value.id, async () => {
  credito.value = null
  if (cliente.value.tipo_identificacion === '07') return
  try { credito.value = (await api.get(`/credito/cliente/${cliente.value.id}`)).data } catch { /* sin datos de crédito */ }
}, { immediate: true })
const autorizacionCredito = ref(null) // token de un supervisor para esta venta
const forma = (codigo) => (codigo === 'CR' ? FORMA_CREDITO : cat.value.formas_pago.find((f) => f.codigo === codigo))
const requiereDoc = (p) => forma(p.codigo)?.requiere_documento == 1

/** Datos del documento bancario (transferencia / depósito) de un pago. */
function docVacio() {
  const unica = cat.value.cuentas_empresa.length === 1 ? cat.value.cuentas_empresa[0].id : ''
  return { tipo: 'TRANSFERENCIA', numero: '', fecha: hoy(), entidad_origen_id: '', cuenta_empresa_id: unica, archivo: null }
}
function alCambiarForma(p) {
  p.doc = requiereDoc(p) ? (p.doc ?? docVacio()) : null
  p.tarjeta = esTarjeta(p) ? (p.tarjeta ?? { tipo: '', voucher: '', lote: '', banco_id: '' }) : null
  if (p.doc) p.doc.tipo = p.codigo === 'CH' ? 'CHEQUE' : p.doc.tipo === 'CHEQUE' ? 'TRANSFERENCIA' : p.doc.tipo
}
const pagoActivo = ref(0) // pago al que escribe el teclado numérico
const nuevoPago = (codigo, monto) => { const p = { codigo, monto, doc: null }; alCambiarForma(p); return p }
const esTarjeta = (p) => forma(p.codigo)?.es_tarjeta == 1
const tarjetaObligatoria = (p) => forma(p.codigo)?.tarjeta_datos_obligatorios == 1
const tarjetaCompleta = (p) => !esTarjeta(p) || (!!p.tarjeta?.tipo && (!tarjetaObligatoria(p) || (p.tarjeta.voucher.trim() && p.tarjeta.lote.trim() && p.tarjeta.banco_id)))
const docCompleto = (p) => tarjetaCompleta(p)
  && (!requiereDoc(p) || (p.doc.numero.trim().length >= 3 && p.doc.fecha && p.doc.entidad_origen_id && (p.codigo === 'CH' || p.doc.cuenta_empresa_id)))
// Ventas de monto alto: el pago debe hacerse por el sistema financiero (no efectivo)
const exigeFinanciero = computed(() => !esNota.value && cat.value.monto_sistema_financiero > 0 && totales.value.total >= cat.value.monto_sistema_financiero)
const permiteCredito = computed(() => cliente.value.tipo_identificacion !== '07' && !!credito.value)
const formasDisponibles = computed(() => [...(exigeFinanciero.value ? cat.value.formas_pago.filter((f) => true) : cat.value.formas_pago), ...(permiteCredito.value ? [FORMA_CREDITO] : [])])
const formaInicial = () => (exigeFinanciero.value ? (formasDisponibles.value.find((f) => f.requiere_documento == 1) ?? formasDisponibles.value[0]).codigo : '01')
const formasValidas = computed(() => !exigeFinanciero.value || pagos.value.every((p) => !(Number(p.monto) > 0) || forma(p.codigo)?.sistema_financiero == 1))
const docsValidos = computed(() => pagos.value.every((p) => !(Number(p.monto) > 0) || docCompleto(p)))
const sinCuentas = computed(() => pagos.value.some((p) => requiereDoc(p)) && !cat.value.cuentas_empresa.length)

function abrirCobro() {
  if (!carrito.value.length) return
  pagos.value = [nuevoPago(formaInicial(), totales.value.total.toFixed(2))]
  pagoActivo.value = 0
  modal.value = 'cobro'
}
function agregarPago() {
  const usadas = new Set(pagos.value.map((p) => p.codigo))
  const f = formasDisponibles.value.find((x) => !usadas.has(x.codigo)) || formasDisponibles.value[0]
  pagos.value.push(nuevoPago(f.codigo, faltante.value.toFixed(2)))
}
const esEfectivo = (p) => forma(p.codigo)?.es_efectivo == 1
const iconoForma = (f) => (f.credito ? 'clientes' : f.es_efectivo == 1 ? 'caja' : f.requiere_documento == 1 ? 'factura' : 'pos')
const BILLETES = [5, 10, 20, 50, 100]
const montoCredito = computed(() => r2(pagos.value.filter((p) => p.codigo === 'CR').reduce((s, p) => s + (Number(p.monto) || 0), 0)))
const creditoExcede = computed(() => !!credito.value && montoCredito.value > 0 && (montoCredito.value > credito.value.disponible + 0.001 || !credito.value.activo || credito.value.bloqueado || credito.value.facturas_vencidas > 0))
function elegirForma(p, codigo) { p.codigo = codigo; alCambiarForma(p) }
/** Lo que falta por cobrar sin contar el pago indicado (para «Exacto»). */
const restoSin = (i) => Math.max(0, r2(totales.value.total - pagos.value.reduce((s, x, j) => s + (j === i ? 0 : Number(x.monto) || 0), 0)))
function teclear(tecla) {
  const p = pagos.value[pagoActivo.value]
  if (!p) return
  let v = String(p.monto ?? '')
  if (tecla === 'C') v = ''
  else if (tecla === '<') v = v.slice(0, -1)
  else if (tecla === '.') { if (!v.includes('.')) v = (v || '0') + '.' }
  else if (!/\.\d{2}$/.test(v)) v += tecla
  p.monto = v
}
function elegirArchivo(p, ev) { p.doc.archivo = ev.target.files[0] ?? null }

async function confirmarVenta() {
  enviando.value = true
  try {
    const enviados = pagos.value.filter((p) => Number(p.monto) > 0)
    const { data } = await api.post('/ventas', {
      cliente_id: cliente.value.id,
      tipo_documento: esNota.value ? 'NOTA_VENTA' : undefined,
      proforma_id: proforma.value?.id,
      items: carrito.value.map((l) => ({ producto_id: l.producto.id, cantidad: l.cantidad, ...(proforma.value ? { descuento: l.descuento } : l.pct > 0 ? { descuento_pct: l.pct } : {}) })),
      observaciones: obsVenta.value.trim() || undefined,
      bodega_id: modoBodega.value === 'ELEGIR' && !proforma.value && bodegaSel.value ? bodegaSel.value : undefined,
      orden_compra: ordenCompra.value.trim() || undefined,
      ...vendedorPayload.value,
      autorizacion_credito: autorizacionCredito.value ?? undefined,
      pagos: enviados.map((p) => ({
        forma_pago_codigo: p.codigo === 'CR' ? '20' : p.codigo, total: Number(p.monto), credito: p.codigo === 'CR' ? true : undefined,
        documento: requiereDoc(p) ? { tipo: p.doc.tipo, numero: p.doc.numero.trim(), fecha: p.doc.fecha, entidad_origen_id: p.doc.entidad_origen_id, cuenta_empresa_id: p.codigo === 'CH' ? undefined : p.doc.cuenta_empresa_id } : undefined,
        tarjeta: esTarjeta(p) ? { tipo: p.tarjeta.tipo, voucher: p.tarjeta.voucher.trim() || undefined, lote: p.tarjeta.lote.trim() || undefined, banco_id: p.tarjeta.banco_id || undefined } : undefined,
      })),
    })
    recibo.value = { ...data, cliente: cliente.value.razon_social, items: carrito.value.length, esNota: esNota.value }

    // Imágenes de los comprobantes: se suben una vez creada la venta (los pagos con documento van en el mismo orden)
    const conDoc = data.pagos.filter((x) => x.requiere_documento)
    const subidas = enviados.filter(requiereDoc)
    for (let i = 0; i < subidas.length; i++) {
      if (!subidas[i].doc.archivo) continue
      try { await subirComprobante(data.id, conDoc[i].id, subidas[i].doc.archivo) } catch (e) {
        toast.error(`La venta se registró, pero no se pudo subir el comprobante: ${errorMessage(e)} Puede adjuntarlo desde Ventas y facturación.`)
      }
    }
    // Archivo de la orden de compra del cliente (opcional)
    if (ordenArchivo.value) {
      try { await subirOrdenCompra(data.id, ordenArchivo.value) } catch (e) {
        toast.error(`La venta se registró, pero no se pudo subir la orden de compra: ${errorMessage(e)} Puede adjuntarla desde Ventas y facturación.`)
      }
    }
    autorizacionCredito.value = null
    reiniciarVendedor()
    modal.value = 'recibo'
    carrito.value = []
    proforma.value = null
    cliente.value = CF
    cargarProductos()
    cargarCaja()
  } catch (e) {
    // El crédito necesita la autorización de un supervisor: se pide y se reintenta la venta
    if (e.response?.data?.codigo === 'CREDITO_AUTORIZACION') {
      enviando.value = false
      await pedirAutorizacion(e.response.data.mensaje)
      return
    }
    toast.error(errorMessage(e))
  } finally { enviando.value = false }
}
const autorizar = ref(null) // { mensaje, usuario, clave, error, enviando }
async function pedirAutorizacion(mensaje) {
  autorizar.value = { mensaje, usuario: '', clave: '', error: '', enviando: false }
}
async function enviarAutorizacion() {
  const a = autorizar.value
  a.error = ''
  a.enviando = true
  try {
    const { data } = await api.post('/credito/autorizar', { cliente_id: cliente.value.id, usuario: a.usuario.trim(), clave: a.clave })
    autorizacionCredito.value = data.token
    toast.ok(`Crédito autorizado por ${data.autorizado_por}.`)
    autorizar.value = null
    await confirmarVenta()
  } catch (e) { a.error = errorMessage(e) } finally { if (autorizar.value) autorizar.value.enviando = false }
}
function nuevaVenta() { modal.value = null; recibo.value = null; buscador.value?.focus() }
</script>

<template>
  <!-- Caja cerrada -->
  <div v-if="cajaLista && !caja && modal !== 'cerrar'" class="mx-auto mt-6 max-w-2xl">
    <div class="card p-8 text-center">
      <div class="mx-auto mb-4 grid size-14 place-items-center rounded-2xl bg-brand-tint text-brand-deep"><Icon name="pos" :size="28" /></div>
      <h2 class="text-2xl font-bold">{{ usaCaja ? 'Abrir caja' : 'Seleccione la agencia' }}</h2>
      <p v-if="sinPunto" class="mt-4 rounded-ctl bg-warn-tint px-4 py-3 text-sm font-medium text-warn-ink" role="alert">Su usuario no tiene un punto de emisión asignado. Pida al administrador que se lo asigne en Configuración › Usuarios.</p>
      <p v-else-if="!elegirAgencia" class="mt-1 text-[15px] text-muted">Punto de emisión asignado: <b class="num">{{ cat.puntos_emision.find((a) => a.id === auth.user.punto_emision_id)?.establecimiento }}-{{ cat.puntos_emision.find((a) => a.id === auth.user.punto_emision_id)?.punto_emision }}</b> · {{ cat.puntos_emision.find((a) => a.id === auth.user.punto_emision_id)?.agencia }}</p>
      <p v-if="!sinPunto && usaCaja" class="mt-1 text-[15px] text-muted">Registre el efectivo inicial para empezar a vender.</p>
      <fieldset v-if="elegirAgencia" class="mt-6 text-left">
        <legend class="label">Agencia</legend>
        <div class="grid gap-3 sm:grid-cols-3">
          <label
            v-for="a in cat.puntos_emision" :key="a.id"
            class="flex cursor-pointer flex-col items-center gap-2 rounded-xl border-2 p-3 text-center transition-colors has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-brand"
            :class="puntoSel === a.id ? 'border-brand bg-brand-tint' : 'border-line hover:border-line-2'"
          >
            <input v-model="puntoSel" type="radio" name="agencia" :value="a.id" class="sr-only" />
            <span class="grid h-20 w-full place-items-center overflow-hidden rounded-lg bg-surface">
              <img v-if="a.logo_url" :src="assetUrl(a.logo_url)" :alt="`Logo ${a.agencia}`" class="max-h-20 max-w-full object-contain" />
            </span>
            <span class="text-sm font-semibold">{{ a.agencia }}</span>
            <span class="num text-xs text-muted">{{ a.establecimiento }}-{{ a.punto_emision }}</span>
          </label>
        </div>
      </fieldset>
      <div v-if="!sinPunto && usaCaja" class="mt-6 text-left">
        <label for="m-ap" class="label">Efectivo inicial (USD)</label>
        <input id="m-ap" v-model="montoApertura" class="input num h-12 text-lg" inputmode="decimal" @keyup.enter="abrirCaja" />
      </div>
      <button type="button" class="btn-primary mt-5 h-12 w-full" :disabled="!puntoSel || sinPunto || abriendoCaja" @click="abrirCaja">{{ usaCaja ? 'Abrir caja' : 'Continuar' }}</button>
    </div>
  </div>

  <!-- Punto de venta -->
  <div v-else-if="caja" class="grid gap-5 xl:grid-cols-[minmax(0,1fr)_var(--pos-der)]" :style="{ '--pos-der': `${anchoDetalle}px` }">
    <section class="flex min-w-0 flex-col gap-3 xl:h-[calc(100vh-9rem)]">
      <section class="card shrink-0 p-3" aria-label="Datos de la venta">
        <div class="grid gap-3 md:grid-cols-2 2xl:grid-cols-3">
          <div v-if="modoBodega === 'ELEGIR' && !proforma">
            <label for="pv-bod" class="label">Bodega de despacho</label>
            <select id="pv-bod" v-model="bodegaSel" class="input"><option v-for="e in cat.establecimientos" :key="e.id" :value="e.id">{{ e.codigo }} · {{ e.nombre }}</option></select>
          </div>
          <p v-else-if="proforma && proforma.bodega" class="flex items-end rounded-ctl bg-brand-tint px-3 py-2 text-[13px] font-medium text-brand-deep">Se descuenta de la bodega de la orden: {{ proforma.bodega }}.</p>
          <p v-else-if="modoBodega === 'CENTRAL'" class="flex items-end rounded-ctl bg-brand-tint px-3 py-2 text-[13px] font-medium text-brand-deep">Despacha desde la bodega central: {{ nombreBodega(cat.bodega_central_id) }}.</p>
          <div>
            <label for="pv-vend" class="label">Vendedor <span v-if="modoEmpleado" class="text-bad-ink" aria-hidden="true">*</span></label>
            <select id="pv-vend" v-model="vendSel" class="input" @change="vendedorTocado = true">
              <option v-if="modoEmpleado" value="">Seleccione el vendedor…</option>
              <option v-else value="mi">{{ cat.mi_vendedor?.nombre }} (yo)</option>
              <option v-if="proforma && vendSel === 'orden'" value="orden">{{ proforma.vendedor }} (vendedor de la orden)</option>
              <option v-for="v in cat.vendedores" :key="v.id" :value="`e${v.id}`">{{ v.nombre }}</option>
              <option v-if="!modoEmpleado" value="otro">Otro nombre…</option>
            </select>
            <p v-if="proforma && !vendedorTocado" class="mt-1 text-xs text-muted">Se usará el vendedor de la orden ({{ proforma.vendedor }}). Puede cambiarlo.</p>
            <input v-if="vendSel === 'otro'" v-model="vendOtro" class="input mt-2" maxlength="150" placeholder="Nombre del vendedor" aria-label="Nombre del vendedor" />
            <p v-if="modoEmpleado && !cat.vendedores?.length" class="mt-1 text-xs font-medium text-warn-ink" role="alert">No hay empleados con cargo de vendedor. Regístrelos en Configuración › Empleados y cargos.</p>
          </div>
          <div>
            <label for="pv-obs" class="label">Observación <span class="font-normal text-muted">(opcional)</span></label>
            <input id="pv-obs" v-model="obsVenta" class="input" maxlength="300" placeholder="Se imprime en la factura" autocomplete="off" />
          </div>
        </div>
      </section>

      <!-- Productos: escáner / búsqueda, filtros y listado en un solo panel -->
      <section class="card flex min-h-0 flex-1 flex-col overflow-hidden" aria-label="Productos">
        <div class="flex shrink-0 flex-wrap items-end gap-3 border-b border-line bg-surface p-3">
          <div class="min-w-[240px] flex-1">
            <label for="p-q" class="label">Escanear código de barras o buscar producto</label>
            <div class="relative">
              <Icon name="barcode" :size="20" class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-brand" />
              <input id="p-q" ref="buscador" v-model="q" class="input h-12 border-2 border-brand/40 pl-11 focus:border-brand" placeholder="Código de barras, código o nombre" autocomplete="off" @keyup.enter="onEnterBusqueda" />
            </div>
          </div>
          <div class="w-full sm:w-56">
            <label for="p-cat" class="label">Categoría</label>
            <select id="p-cat" v-model="categoriaId" class="input h-12">
              <option value="">Todas las categorías</option>
              <option v-for="c in cat.categorias.filter((x) => x.productos > 0)" :key="c.id" :value="c.id">{{ c.nombre }}</option>
            </select>
          </div>
        </div>
      <div class="flex shrink-0 flex-wrap items-center justify-between gap-2 border-b border-line px-3 py-2">
        <div class="inline-flex rounded-ctl border border-line p-1 text-sm font-semibold" role="tablist" aria-label="Productos">
          <button v-for="[id, n] in [['todos', 'Todos'], ['vendidos', 'Más vendidos'], ['favoritos', 'Favoritos']]" :key="id" type="button" role="tab" :aria-selected="pestana === id"
            class="cursor-pointer rounded-lg px-3 py-1.5" :class="pestana === id ? 'bg-brand text-white' : 'text-ink-2'" @click="pestana = id">{{ n }}</button>
        </div>
        <label class="flex h-10 cursor-pointer items-center gap-2 text-sm font-medium"><input v-model="soloStock" type="checkbox" class="size-[18px] accent-brand" @change="cambiarSoloStock" /> Solo con stock</label>
        <div class="inline-flex rounded-ctl border border-line p-1" role="group" aria-label="Vista">
          <button type="button" class="cursor-pointer rounded-lg px-2.5 py-1.5 text-sm font-semibold" :class="vista === 'tarjetas' ? 'bg-brand text-white' : 'text-ink-2'" :aria-pressed="vista === 'tarjetas'" @click="cambiarVista('tarjetas')">Tarjetas</button>
          <button type="button" class="cursor-pointer rounded-lg px-2.5 py-1.5 text-sm font-semibold" :class="vista === 'lista' ? 'bg-brand text-white' : 'text-ink-2'" :aria-pressed="vista === 'lista'" @click="cambiarVista('lista')">Lista</button>
        </div>
      </div>

      <div class="flex min-h-[320px] flex-col gap-3 bg-canvas/50 p-3 xl:min-h-0 xl:flex-1 xl:overflow-y-auto">
      <p v-if="!cargando && !productos.length" class="card p-8 text-center text-muted">{{ pestana === 'favoritos' ? 'Aún no hay favoritos: marque con la estrella los productos que más vende.' : pestana === 'vendidos' ? 'Todavía no hay ventas recientes para mostrar.' : 'No hay productos que coincidan.' }}</p>

      <div v-if="vista === 'tarjetas'" class="grid grid-cols-2 items-stretch gap-2 sm:grid-cols-3 lg:grid-cols-4 2xl:grid-cols-5">
        <div v-for="p in productos" :key="p.id" class="relative flex">
          <button
            type="button" class="card flex w-full cursor-pointer flex-col items-start gap-1 p-2.5 text-left transition-colors hover:border-brand disabled:opacity-50"
            :disabled="!sinStockOk && p.tipo === 'BIEN' && Number(p.stock) <= 0" @click="agregar(p)"
          >
            <ProductoImagen :url="p.imagen_url" :nombre="p.nombre" class="mb-1 h-20 w-full text-3xl" />
            <span class="num pr-6 text-[11px] text-muted">{{ p.codigo }}<template v-if="p.marca"> · {{ p.marca }}</template></span>
            <span class="min-h-8 break-words text-[13px] font-medium leading-4">{{ p.nombre }}</span>
            <span class="mt-auto flex w-full items-end justify-between gap-2">
              <span class="num text-[15px] font-medium">{{ fmtMoney(pvp(p)) }}</span>
              <span v-if="p.tipo === 'BIEN' && Number(p.stock) <= 0" class="badge bg-bad-tint text-bad-ink">Sin stock</span>
              <span v-else-if="p.tipo === 'BIEN'" class="badge" :class="Number(p.stock) <= Number(p.stock_minimo) ? 'bg-accent-tint text-accent-ink' : 'bg-ok-tint text-ok-ink'">{{ Number(p.stock) }} u.</span>
              <span v-else class="badge bg-brand-tint text-brand-deep">Servicio</span>
            </span>
          </button>
          <button type="button" class="absolute right-1 top-1 grid size-8 cursor-pointer place-items-center rounded-full bg-surface/80 hover:bg-surface" :aria-label="esFavorito(p) ? `Quitar ${p.nombre} de favoritos` : `Marcar ${p.nombre} como favorito`" :aria-pressed="esFavorito(p)" @click="alternarFavorito(p)">
            <Icon name="star" :size="16" :class="esFavorito(p) ? 'fill-amber stroke-amber text-amber' : 'text-muted'" />
          </button>
        </div>
      </div>

      <ul v-else class="card divide-y divide-line">
        <li v-for="p in productos" :key="p.id" class="flex items-center">
          <button type="button" class="flex min-h-14 flex-1 cursor-pointer items-center gap-3 px-3 py-2 text-left hover:bg-canvas disabled:cursor-not-allowed disabled:opacity-50" :disabled="!sinStockOk && p.tipo === 'BIEN' && Number(p.stock) <= 0" @click="agregar(p)">
            <ProductoImagen :url="p.imagen_url" :nombre="p.nombre" class="size-10 shrink-0 text-base" />
            <span class="min-w-0 flex-1"><span class="block break-words text-sm font-medium">{{ p.nombre }}</span><span class="num text-xs text-muted">{{ p.codigo }}<template v-if="p.marca"> · {{ p.marca }}</template></span></span>
            <span v-if="p.tipo === 'BIEN' && Number(p.stock) <= 0" class="badge bg-bad-tint text-bad-ink">Sin stock</span>
            <span v-else-if="p.tipo === 'BIEN'" class="badge" :class="Number(p.stock) <= Number(p.stock_minimo) ? 'bg-accent-tint text-accent-ink' : 'bg-ok-tint text-ok-ink'">{{ Number(p.stock) }} u.</span>
            <span class="num w-20 shrink-0 text-right text-[15px] font-medium">{{ fmtMoney(pvp(p)) }}</span>
          </button>
          <button type="button" class="grid size-12 shrink-0 cursor-pointer place-items-center" :aria-label="esFavorito(p) ? `Quitar ${p.nombre} de favoritos` : `Marcar ${p.nombre} como favorito`" :aria-pressed="esFavorito(p)" @click="alternarFavorito(p)">
            <Icon name="star" :size="18" :class="esFavorito(p) ? 'fill-amber stroke-amber text-amber' : 'text-muted'" />
          </button>
        </li>
      </ul>
      </div>
      <nav v-if="total > PAGE_SIZE" class="flex shrink-0 items-center justify-between gap-3 border-t border-line px-3 py-2 text-sm" aria-label="Paginación de productos">
        <span class="text-muted">{{ total }} productos · página {{ page }} de {{ totalPages }}</span>
        <div class="flex gap-2">
          <button type="button" class="btn-outline h-10 px-3" :disabled="page <= 1" @click="page--">Anterior</button>
          <button type="button" class="btn-outline h-10 px-3" :disabled="page >= totalPages" @click="page++">Siguiente</button>
        </div>
      </nav>
      </section>
    </section>

    <!-- Carrito -->
    <aside class="relative flex flex-col gap-4 xl:sticky xl:top-32 xl:max-h-[calc(100vh-9rem)]">
      <!-- Divisor: arrastre para ajustar el ancho de productos y detalle (doble clic o Intro: ancho original) -->
      <div class="absolute -left-4 bottom-0 top-0 z-10 hidden w-3 cursor-col-resize touch-none items-center justify-center xl:flex" role="separator" aria-orientation="vertical" tabindex="0"
        aria-label="Ajustar el ancho del detalle de venta (flechas izquierda y derecha)" title="Arrastre para ajustar el ancho · doble clic para restablecer"
        @pointerdown="iniciarAjuste" @dblclick="anchoDetalle = ANCHO_DET" @keydown.left.prevent="ajustarAncho(24)" @keydown.right.prevent="ajustarAncho(-24)" @keydown.enter.prevent="anchoDetalle = ANCHO_DET">
        <span class="h-16 w-1 rounded-full bg-line-3 transition-colors hover:bg-brand" :class="ajustando ? '!bg-brand' : ''"></span>
      </div>
      <section class="card flex min-h-0 flex-1 flex-col">
        <!-- Agencia y caja, sobre el cliente -->
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5 border-b border-line bg-canvas/60 px-4 py-2.5">
          <span class="flex min-w-0 items-center gap-2 text-[13px] font-semibold">
            <img v-if="caja.logo_url" :src="assetUrl(caja.logo_url)" :alt="`Logo ${caja.agencia}`" class="size-7 shrink-0 rounded-full bg-surface object-contain" />
            <span class="truncate">{{ caja.agencia }}</span><span class="num shrink-0 font-normal text-muted">{{ caja.establecimiento }}-{{ caja.punto_emision }}</span>
          </span>
          <span v-if="usaCaja" class="badge bg-ok-tint text-ok-ink" :title="`${caja.num_ventas} ventas en esta caja`">Caja abierta<template v-if="!caja.ciego"> · {{ fmtMoney(caja.total_ventas) }}</template></span>
          <span class="ml-auto flex gap-1">
            <button v-if="usaCaja" type="button" class="cursor-pointer rounded-lg px-2 py-1 text-[13px] font-semibold text-brand-deep hover:bg-brand-tint" @click="abrirVales">Vales</button>
            <button v-if="usaCaja" type="button" class="cursor-pointer rounded-lg px-2 py-1 text-[13px] font-semibold text-brand-deep hover:bg-brand-tint" @click="abrirCierre">Cerrar caja</button>
            <button v-else-if="elegirAgencia" type="button" class="cursor-pointer rounded-lg px-2 py-1 text-[13px] font-semibold text-brand-deep hover:bg-brand-tint" @click="cambiarAgencia">Cambiar agencia</button>
          </span>
        </div>
        <ClienteArea :cliente="cliente" :bloqueado="!!proforma" :permitir-consumidor-final="!cat.exigir_cliente" @elegir="elegirCliente" />

        <div v-if="credito && cliente.tipo_identificacion !== '07'" class="flex flex-wrap items-center gap-x-3 gap-y-1 border-b border-line px-4 py-2 text-xs" role="status">
          <span v-if="credito.activo && !credito.bloqueado" class="font-semibold text-ok-ink">Crédito: cupo disponible {{ fmtMoney(credito.disponible) }} de {{ fmtMoney(credito.limite) }} · {{ credito.plazo_dias }} días</span>
          <span v-else-if="credito.bloqueado" class="font-semibold text-bad-ink">Crédito bloqueado</span>
          <span v-else class="text-muted">Sin crédito asignado</span>
          <span v-if="credito.facturas_vencidas > 0" class="font-semibold text-bad-ink">{{ credito.facturas_vencidas }} factura(s) vencida(s) · {{ fmtMoney(credito.vencido) }}</span>
          <span v-else-if="credito.deuda > 0" class="text-muted">Debe {{ fmtMoney(credito.deuda) }}</span>
        </div>

        <div v-if="proforma" class="flex items-center justify-between gap-2 border-b border-line bg-brand-tint px-4 py-2.5 text-sm">
          <span class="font-semibold text-brand-deep">Orden <span class="num">{{ proforma.orden_numero }}</span> <span class="font-normal text-ink-2">· {{ proforma.numero }} · {{ proforma.vendedor }}</span></span>
          <span class="flex items-center gap-3"><button type="button" class="cursor-pointer text-[13px] font-semibold text-bad-ink hover:underline" @click="quitarProforma">Quitar</button><button type="button" class="relative grid size-8 shrink-0 cursor-pointer place-items-center rounded-lg border hover:bg-canvas" :class="ordenCompra || ordenArchivo ? 'border-brand bg-brand-tint text-brand-deep' : 'border-line-3 text-muted'" :title="ordenCompra || ordenArchivo ? `Orden de compra${ordenCompra ? ': ' + ordenCompra : ''}${ordenArchivo ? ' · con archivo' : ''}` : 'Orden de compra del cliente (opcional)'" aria-label="Orden de compra del cliente" @click="modal = 'orden'"> <Icon name="factura" :size="16" /> <span v-if="ordenCompra || ordenArchivo" class="absolute -right-1 -top-1 size-2.5 rounded-full bg-ok ring-2 ring-surface"></span> </button> </span>
        </div>
        <div v-else class="flex items-center justify-between gap-2 border-b border-line px-4 py-2">
          <button v-if="!esNota" type="button" class="cursor-pointer text-[13px] font-semibold text-brand-deep hover:underline" @click="abrirOrdenes">Cargar orden de venta…</button><span v-else class="text-[13px] font-semibold text-brand-deep">Nota de venta</span>
          <button type="button" class="relative grid size-8 shrink-0 cursor-pointer place-items-center rounded-lg border hover:bg-canvas" :class="ordenCompra || ordenArchivo ? 'border-brand bg-brand-tint text-brand-deep' : 'border-line-3 text-muted'" :title="ordenCompra || ordenArchivo ? `Orden de compra${ordenCompra ? ': ' + ordenCompra : ''}${ordenArchivo ? ' · con archivo' : ''}` : 'Orden de compra del cliente (opcional)'" aria-label="Orden de compra del cliente" @click="modal = 'orden'"> <Icon name="factura" :size="16" /> <span v-if="ordenCompra || ordenArchivo" class="absolute -right-1 -top-1 size-2.5 rounded-full bg-ok ring-2 ring-surface"></span> </button> 
        </div>

        <ul class="min-h-[240px] flex-1 divide-y divide-line/60 overflow-y-auto">
          <li v-if="!carrito.length" class="p-8 text-center text-sm text-muted">Agregue productos para iniciar la venta.</li>
          <li v-for="l in carrito" :key="l.producto.id" class="flex items-center gap-3 p-3">
            <div class="min-w-0 flex-1">
              <div class="flex items-start gap-1"><ProductoImagen v-if="l.producto.imagen_url" :url="l.producto.imagen_url" :nombre="l.producto.nombre" class="mr-1 size-9 shrink-0" /><div class="break-words text-sm font-medium leading-snug">{{ l.producto.nombre }}</div>
                <button v-if="!proforma" type="button" class="mt-0.5 grid size-7 shrink-0 cursor-pointer place-items-center rounded-md text-muted opacity-40 transition-opacity hover:bg-canvas hover:opacity-100 focus-visible:opacity-100" aria-label="Ajustar precio" title="Ajustar precio" @click="lineaAjuste = l"><Icon name="tag" :size="15" /></button></div>
              <div class="num text-xs text-muted">{{ fmtMoney(importeLinea(l) / l.cantidad) }} · IVA {{ Number(l.producto.tarifa) }}%</div>
              <div v-if="l.descuento > 0" class="num text-xs font-medium text-accent-ink">Lista {{ fmtMoney(descuentoLinea(l).lista) }} · Descuento {{ descuentoLinea(l).pct.toFixed(2) }}% (−{{ fmtMoney(descuentoLinea(l).valor) }})</div>
              <div v-if="l.producto.controla_stock == 1 && l.cantidad > Number(l.producto.stock)" class="text-xs font-semibold" :class="sinStockOk ? 'text-warn-ink' : 'text-bad-ink'">{{ sinStockOk ? `Se factura sin stock suficiente (disponible: ${Number(l.producto.stock)})` : `Sin stock suficiente (disponible: ${Number(l.producto.stock)})` }}</div>
            </div>
            <div v-if="!proforma" class="flex items-center gap-1">
              <button type="button" class="grid size-8 cursor-pointer place-items-center rounded-lg border border-line-3 hover:bg-canvas" aria-label="Menos" @click="cambiarCantidad(l, -1)"><Icon name="minus" :size="14" /></button>
              <input class="num h-8 w-12 rounded-lg border border-line-3 text-center text-sm" :value="l.cantidad" inputmode="decimal" :aria-label="`Cantidad de ${l.producto.nombre}`" @change="fijarCantidad(l, $event)" />
              <button type="button" class="grid size-8 cursor-pointer place-items-center rounded-lg border border-line-3 hover:bg-canvas" aria-label="Más" @click="cambiarCantidad(l, 1)"><Icon name="plus" :size="14" /></button>
            </div>
            <div v-else class="num text-sm text-muted">× {{ l.cantidad }}</div>
            <div class="num w-[70px] text-right text-sm font-medium">{{ fmtMoney(importeLinea(l)) }}</div>
            <button type="button" class="grid size-8 cursor-pointer place-items-center rounded-lg text-muted hover:bg-bad-tint hover:text-bad" aria-label="Quitar" :disabled="!!proforma" :class="proforma ? 'invisible' : ''" @click="quitar(l)"><Icon name="trash" :size="16" /></button>
          </li>
        </ul>
      </section>

      <section class="flex flex-col gap-2 rounded-card bg-navy p-5 text-white">
        <p v-if="esNota" class="rounded-lg bg-white/10 px-3 py-2 text-[13px] text-[#c9d0de]"><b class="text-white">Nota de venta</b>: documento interno, sin factura electrónica. El total es el precio final de los productos (IVA incluido, sin desglose).</p>
        <div v-for="g in (esNota ? [] : totales.porTarifa)" :key="g.tarifa" class="flex justify-between text-sm text-[#c9d0de]">
          <span>Subtotal {{ g.tarifa }}%</span><span class="num">{{ fmtMoney(g.base) }}</span>
        </div>
        <div v-if="totales.descuento" class="flex justify-between text-sm text-[#ffd9c4]"><span>Descuento aplicado ({{ ((totales.descuento / (totales.sinImpuestos + totales.descuento)) * 100).toFixed(2) }}%)</span><span class="num">−{{ fmtMoney(totales.descuento) }}</span></div>
        <div v-if="!esNota" class="flex justify-between text-sm text-[#c9d0de]"><span>IVA</span><span class="num">{{ fmtMoney(totales.iva) }}</span></div>
        <div class="my-1 h-px bg-white/15" />
        <div class="flex items-baseline justify-between"><span class="flex items-center gap-1.5 text-base font-semibold">{{ esNota ? 'Total (IVA incluido)' : 'Total' }}<button v-if="!proforma && carrito.length" type="button" class="grid size-7 cursor-pointer place-items-center rounded-md text-white/50 hover:bg-white/10 hover:text-white focus-visible:text-white" aria-label="Descuento sobre el total" title="Descuento sobre el total" @click="ajusteTotal = true"><Icon name="tag" :size="15" /></button></span><span class="num text-3xl">{{ fmtMoney(totales.total) }}</span></div>
        <p v-if="sinStock.length" class="mt-1 rounded-lg bg-accent/20 px-3 py-2 text-[13px] text-[#ffd9c4]" role="alert">
          No hay stock suficiente de: {{ sinStock.map((l) => l.producto.nombre).join(', ') }}. No se pueden vender productos sin existencias.
        </p>
        <p v-else-if="exigeCliente && carrito.length" class="mt-1 rounded-lg bg-accent/20 px-3 py-2 text-[13px] text-[#ffd9c4]" role="alert">
          Seleccione un cliente identificado (cédula o RUC): no se admite consumidor final.
        </p>
        <p v-else-if="vendedorFalta && carrito.length" class="mt-1 rounded-lg bg-accent/20 px-3 py-2 text-[13px] text-[#ffd9c4]" role="alert">Seleccione el vendedor en «Datos de la venta» (debajo de los productos).</p>
        <p v-else-if="excedeCF" class="mt-1 rounded-lg bg-accent/20 px-3 py-2 text-[13px] text-[#ffd9c4]">
          Consumidor final no puede superar {{ fmtMoney(cat.limite_consumidor_final) }}. Identifique al cliente.
        </p>
        <button type="button" class="btn-accent mt-2 h-[52px] text-base" :disabled="!carrito.length || excedeCF || exigeCliente || vendedorFalta || sinStock.length > 0" @click="abrirCobro">Cobrar {{ fmtMoney(totales.total) }}</button>
      </section>
    </aside>
  </div>

  <!-- Modales -->
  <ModalDialog v-if="modal === 'proforma'" title="Órdenes de venta pendientes" width="680px" @close="modal = null">
    <form id="form-pf" class="flex flex-col gap-3" @submit.prevent="cargarEscrita">
      <div>
        <label for="pf-num" class="label">Filtrar por N° de orden, cliente, cédula/RUC o vendedor</label>
        <input id="pf-num" v-model="numProforma" class="input" autofocus autocomplete="off" placeholder="Ej. OV-000005, García, 1391234567001…" />
      </div>
    </form>
    <p v-if="buscandoOrdenes && !ordenes.length" class="py-8 text-center text-sm text-muted">Buscando…</p>
    <p v-else-if="!ordenes.length" class="py-8 text-center text-sm text-muted">No hay órdenes pendientes{{ numProforma.trim() ? ' que coincidan con el filtro' : '' }}.</p>
    <ul v-else class="mt-3 divide-y divide-line rounded-ctl border border-line" aria-label="Órdenes pendientes">
      <li v-for="o in ordenes" :key="o.id">
        <button type="button" class="flex w-full cursor-pointer items-center gap-3 px-4 py-3 text-left hover:bg-brand-tint disabled:opacity-60" :disabled="cargandoPf" @click="cargarProforma(o.numero)">
          <span class="min-w-0 flex-1">
            <span class="flex flex-wrap items-center gap-x-2"><span class="num font-semibold text-brand-deep">{{ o.numero }}</span><span class="num text-xs text-muted">{{ o.proforma }}</span></span>
            <span class="block break-words text-sm font-medium">{{ o.cliente }}</span>
            <span class="block text-xs text-muted"><span class="num">{{ o.identificacion }}</span> · Vendedor: {{ o.vendedor }} · {{ new Date(String(o.fecha).replace(' ', 'T')).toLocaleDateString('es-EC', { day: '2-digit', month: 'short' }) }}</span>
          </span>
          <span class="num shrink-0 text-base font-medium">{{ fmtMoney(o.importe_total) }}</span>
        </button>
      </li>
    </ul>
    <p v-if="totalOrdenes > ordenes.length" class="mt-2 text-xs text-muted">Se muestran {{ ordenes.length }} de {{ totalOrdenes }}: escriba para filtrar.</p>
    <template #footer><button type="button" class="btn-ghost" @click="modal = null">Cerrar</button></template>
  </ModalDialog>

  <ModalDialog v-if="modal === 'cobro'" title="Cobrar venta" width="640px" @close="modal = null">
    <div class="mb-4 flex items-baseline justify-between rounded-ctl bg-navy px-4 py-3 text-white">
      <span class="font-semibold">Total a cobrar</span><span class="num text-2xl">{{ fmtMoney(totales.total) }}</span>
    </div>
    <p v-if="exigeFinanciero" class="mb-4 rounded-ctl bg-brand-tint px-4 py-3 text-sm font-medium text-brand-deep" role="status">
      El total es de {{ fmtMoney(cat.monto_sistema_financiero) }} o más: debe pagarse por el sistema financiero (transferencia, depósito u otra forma bancaria). No se admite efectivo.
    </p>
    <div class="flex flex-col gap-3">
      <div v-for="(p, i) in pagos" :key="i" class="flex flex-col gap-3 rounded-ctl" :class="requiereDoc(p) ? 'border border-line bg-canvas/60 p-3' : ''">
        <div class="flex flex-col gap-3 rounded-ctl border-2 p-3" :class="pagoActivo === i ? 'border-brand' : 'border-line'" @click="pagoActivo = i">
          <div class="flex items-center justify-between gap-2">
            <span class="text-sm font-semibold">Pago {{ i + 1 }}</span>
            <button v-if="pagos.length > 1" type="button" class="btn-ghost h-9 px-2 text-bad-ink" aria-label="Quitar pago" @click.stop="pagos.splice(i, 1); pagoActivo = 0"><Icon name="trash" :size="16" /> Quitar</button>
          </div>
          <div class="grid grid-cols-2 gap-2 sm:grid-cols-3" role="radiogroup" aria-label="Forma de pago">
            <button v-for="f in formasDisponibles" :key="f.codigo" type="button" role="radio" :aria-checked="p.codigo === f.codigo"
              class="flex min-h-14 cursor-pointer flex-col items-center justify-center gap-1 rounded-ctl border-2 px-2 py-2 text-center text-[13px] font-semibold leading-tight"
              :class="p.codigo === f.codigo ? 'border-brand bg-brand-tint text-brand-deep' : 'border-line text-ink-2 hover:bg-canvas'" @click="elegirForma(p, f.codigo)">
              <Icon :name="iconoForma(f)" :size="20" />{{ f.nombre }}
            </button>
          </div>
          <div>
            <label :for="`pg-m-${i}`" class="label">Monto recibido</label>
            <input :id="`pg-m-${i}`" v-model="p.monto" class="input num h-14 text-right text-2xl" inputmode="decimal" @focus="pagoActivo = i" />
          </div>
          <div class="flex flex-wrap gap-2">
            <button type="button" class="btn-outline h-10 px-3" @click="p.monto = restoSin(i).toFixed(2)">Exacto {{ fmtMoney(restoSin(i)) }}</button>
            <template v-if="esEfectivo(p)">
              <button v-for="b in BILLETES" :key="b" type="button" class="btn-outline h-10 px-3" @click="p.monto = String(b)">{{ fmtMoney(b) }}</button>
            </template>
          </div>
        </div>

        <fieldset v-if="esTarjeta(p) && p.tarjeta" class="grid gap-3 sm:grid-cols-2">
          <legend class="sr-only">Datos de la tarjeta</legend>
          <div><label :for="`tt-${i}`" class="label">Marca de la tarjeta <span class="text-bad-ink" aria-hidden="true">*</span></label>
            <select :id="`tt-${i}`" v-model="p.tarjeta.tipo" class="input"><option value="">Seleccione…</option><option v-for="t in cat.tipos_tarjeta" :key="t" :value="t">{{ t }}</option></select></div>
          <div><label :for="`tb-${i}`" class="label">Banco emisor <span v-if="tarjetaObligatoria(p)" class="text-bad-ink" aria-hidden="true">*</span><span v-else class="font-normal text-muted">(opcional)</span></label>
            <select :id="`tb-${i}`" v-model="p.tarjeta.banco_id" class="input"><option value="">Seleccione…</option><option v-for="e in cat.entidades_financieras" :key="e.id" :value="e.id">{{ e.nombre }}</option></select></div>
          <div><label :for="`tv-${i}`" class="label">N° de voucher <span v-if="tarjetaObligatoria(p)" class="text-bad-ink" aria-hidden="true">*</span><span v-else class="font-normal text-muted">(opcional)</span></label><input :id="`tv-${i}`" v-model="p.tarjeta.voucher" class="input num" maxlength="40" autocomplete="off" /></div>
          <div><label :for="`tl-${i}`" class="label">Lote <span v-if="tarjetaObligatoria(p)" class="text-bad-ink" aria-hidden="true">*</span><span v-else class="font-normal text-muted">(opcional)</span></label><input :id="`tl-${i}`" v-model="p.tarjeta.lote" class="input num" maxlength="20" autocomplete="off" /></div>
        </fieldset>

        <fieldset v-if="requiereDoc(p) && p.doc" class="grid gap-3 sm:grid-cols-2">
          <legend class="sr-only">Datos del documento bancario</legend>
          <div v-if="p.codigo !== 'CH'" role="group" aria-label="Tipo de documento" class="flex gap-2 sm:col-span-2">
            <label class="flex h-10 flex-1 cursor-pointer items-center justify-center rounded-ctl border text-sm font-semibold has-[:checked]:border-brand has-[:checked]:bg-brand-tint has-[:checked]:text-brand-deep has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-brand"><input v-model="p.doc.tipo" type="radio" :name="`tp-${i}`" value="TRANSFERENCIA" class="sr-only" />Transferencia</label>
            <label class="flex h-10 flex-1 cursor-pointer items-center justify-center rounded-ctl border text-sm font-semibold has-[:checked]:border-brand has-[:checked]:bg-brand-tint has-[:checked]:text-brand-deep has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-brand"><input v-model="p.doc.tipo" type="radio" :name="`tp-${i}`" value="DEPOSITO" class="sr-only" />Depósito</label>
          </div>
          <div><label :for="`dn-${i}`" class="label">N° de {{ p.doc.tipo === 'CHEQUE' ? 'cheque' : p.doc.tipo === 'DEPOSITO' ? 'papeleta / depósito' : 'transferencia' }}</label><input :id="`dn-${i}`" v-model="p.doc.numero" class="input num" maxlength="40" autocomplete="off" /></div>
          <div><label :for="`df-${i}`" class="label">{{ p.doc.tipo === 'CHEQUE' ? 'Fecha del cheque' : 'Fecha del documento' }}</label><input :id="`df-${i}`" v-model="p.doc.fecha" type="date" :max="p.doc.tipo === 'CHEQUE' ? undefined : hoy()" class="input" /></div>
          <div class="sm:col-span-2"><label :for="`de-${i}`" class="label">{{ p.doc.tipo === 'CHEQUE' ? 'Banco emisor del cheque' : 'Entidad financiera de origen' }}</label>
            <select :id="`de-${i}`" v-model="p.doc.entidad_origen_id" class="input"><option value="">Seleccione…</option><option v-for="e in cat.entidades_financieras" :key="e.id" :value="e.id">{{ e.nombre }}</option></select></div>
          <div v-if="p.codigo !== 'CH'" class="sm:col-span-2"><label :for="`dc-${i}`" class="label">Cuenta de la empresa que recibe</label>
            <select :id="`dc-${i}`" v-model="p.doc.cuenta_empresa_id" class="input"><option value="">Seleccione…</option><option v-for="c in cat.cuentas_empresa" :key="c.id" :value="c.id">{{ c.entidad }} · {{ c.tipo_cuenta === 'AHORROS' ? 'Ahorros' : 'Corriente' }} {{ c.numero }}{{ c.alias ? ` (${c.alias})` : '' }}</option></select></div>
          <div class="sm:col-span-2">
            <label :for="`da-${i}`" class="label">Imagen del comprobante <span class="font-normal text-muted">(JPG, PNG o PDF, opcional)</span></label>
            <input :id="`da-${i}`" type="file" accept="image/jpeg,image/png,image/webp,application/pdf" class="block w-full text-sm file:mr-3 file:h-10 file:cursor-pointer file:rounded-ctl file:border file:border-line-3 file:bg-surface file:px-3 file:text-sm file:font-semibold" @change="elegirArchivo(p, $event)" />
          </div>
        </fieldset>
      </div>
      <button type="button" class="btn-ghost self-start" @click="agregarPago(); pagoActivo = pagos.length - 1"><Icon name="plus" :size="16" /> Dividir pago</button>

      <div class="grid grid-cols-3 gap-2" role="group" aria-label="Teclado numérico">
        <button v-for="k in ['7','8','9','4','5','6','1','2','3','.','0','<']" :key="k" type="button" class="h-14 cursor-pointer rounded-ctl border border-line-3 bg-surface text-xl font-semibold hover:bg-canvas active:bg-brand-tint" :aria-label="k === '<' ? 'Borrar' : k === '.' ? 'Punto decimal' : k" @click="teclear(k)">{{ k === '<' ? '⌫' : k }}</button>
        <button type="button" class="col-span-3 h-11 cursor-pointer rounded-ctl border border-line-3 text-sm font-semibold text-ink-2 hover:bg-canvas" @click="teclear('C')">Borrar monto</button>
      </div>
    </div>
    <dl class="mt-4 grid grid-cols-2 gap-2 border-t border-line pt-4 text-sm">
      <dt class="text-muted">Recibido</dt><dd class="num text-right">{{ fmtMoney(pagado) }}</dd>
      <dt class="text-muted">Falta</dt><dd class="num text-right" :class="faltante ? 'font-semibold text-bad-ink' : ''">{{ fmtMoney(faltante) }}</dd>
      <dt class="font-semibold">Vuelto</dt><dd class="num text-right text-xl font-medium text-ok-ink">{{ fmtMoney(vuelto) }}</dd>
    </dl>
    <p v-if="creditoExcede" class="mt-2 rounded-ctl bg-warn-tint px-3 py-2 text-[13px] font-medium text-warn-ink" role="status">
      Este crédito requiere la autorización de un supervisor: {{ !credito.activo ? 'el cliente no tiene crédito asignado' : credito.bloqueado ? 'el crédito está bloqueado' : credito.facturas_vencidas > 0 ? 'tiene facturas vencidas' : `excede el cupo disponible (${fmtMoney(credito.disponible)})` }}. Se la pediremos al emitir.
    </p>
    <p v-if="montoCredito > 0 && credito" class="mt-2 text-[13px] text-muted">A crédito: {{ fmtMoney(montoCredito) }} a {{ credito.plazo_dias }} días plazo. Quedará como cuenta por cobrar del cliente.</p>
    <p v-if="sinCuentas" class="mt-2 rounded-ctl bg-warn-tint px-3 py-2 text-[13px] font-medium text-warn-ink" role="alert">No hay cuentas bancarias de la empresa registradas. Un administrador debe agregarlas en Configuración › Bancos y cuentas.</p>
    <p v-if="vuelto > 0 && !hayEfectivo" class="mt-2 text-[13px] text-bad-ink">El excedente solo puede devolverse si parte del pago es en efectivo.</p>
    <template #footer>
      <button type="button" class="btn-ghost" @click="modal = null">Cancelar</button>
      <button type="button" class="btn-accent" :disabled="!pagoValido || !docsValidos || !formasValidas || enviando" @click="confirmarVenta">
        <Icon name="send" :size="18" /> {{ enviando ? 'Emitiendo…' : 'Emitir factura' }}
      </button>
    </template>
  </ModalDialog>

  <ModalDialog v-if="modal === 'recibo' && recibo" title="Venta registrada" width="500px" :closable="false">
    <div class="flex flex-col items-center gap-1 text-center">
      <span class="mb-2 grid size-14 place-items-center rounded-full bg-ok-tint text-ok"><Icon name="check" :size="28" /></span>
      <div class="num text-lg font-medium">{{ recibo.esNota ? 'Nota de venta' : 'Factura' }} {{ recibo.numero }}</div>
      <div class="num text-4xl">{{ fmtMoney(recibo.importe_total) }}</div>
      <div v-if="recibo.vuelto > 0" class="mt-1 text-lg">Vuelto: <b class="num text-ok-ink">{{ fmtMoney(recibo.vuelto) }}</b></div>
      <div class="mt-3 text-sm text-muted">{{ recibo.cliente }}</div>
    </div>
    <div v-if="recibo.esNota" class="mt-5 rounded-ctl bg-canvas p-3 text-center text-sm text-ink-2">Documento interno sin valor tributario. Imprima el recibo para el cliente.</div>
    <div v-else class="mt-5 rounded-ctl bg-canvas p-3">
      <div class="text-xs font-semibold uppercase tracking-wider text-muted">Clave de acceso</div>
      <div class="num mt-1 break-all text-[13px]">{{ recibo.clave_acceso }}</div>
      <div class="mt-2"><span class="badge bg-warn-tint text-warn-ink">Pendiente de autorización SRI</span></div>
    </div>
    <template #footer>
      <button type="button" class="btn-outline" data-atajo="imprimir" @click="imprimirRecibo(recibo.id)"><Icon name="factura" :size="16" /> Imprimir recibo</button>
      <RouterLink v-if="auth.user?.modulos?.includes('entregas') && auth.can('admin', 'supervisor', 'cajero')" :to="`/entregas/${recibo.id}`" class="btn-outline"><Icon name="inventario" :size="16" /> Registrar entrega</RouterLink>
      <button v-if="!recibo.esNota" type="button" class="btn-outline" @click="abrirRide(recibo.id)"><Icon name="download" :size="16" /> RIDE (PDF)</button>
      <button data-atajo="nuevo" type="button" class="btn-primary w-full sm:w-auto" autofocus @click="nuevaVenta">Nueva venta</button>
    </template>
  </ModalDialog>

  <ModalDialog v-if="modal === 'vales' && caja" title="Vales de caja" width="560px" @close="modal = null">
    <p class="text-sm text-muted">Los depósitos y gastos reducen el efectivo de la caja y se reflejan en el cuadre y el arqueo del cierre.</p>
    <form id="form-vale" class="mt-3 grid gap-3 sm:grid-cols-2" @submit.prevent="guardarVale">
      <div role="alert" v-if="valeError" class="rounded-ctl bg-bad-tint px-3 py-2 text-sm font-medium text-bad-ink sm:col-span-2">{{ valeError }}</div>
      <div><label for="vc-t" class="label">Tipo</label><select id="vc-t" v-model="valeForm.tipo" class="input"><option v-for="(n, k) in TIPOS_VALE" :key="k" :value="k">{{ n }}</option></select></div>
      <div><label for="vc-m" class="label">Monto</label><input id="vc-m" v-model="valeForm.monto" class="input num" inputmode="decimal" required /></div>
      <template v-if="valeForm.tipo === 'DEPOSITO'">
        <div><label for="vc-b" class="label">Banco</label><input id="vc-b" v-model="valeForm.banco" class="input" maxlength="100" required /></div>
        <div><label for="vc-r" class="label">N° de papeleta</label><input id="vc-r" v-model="valeForm.referencia" class="input num" maxlength="60" /></div>
      </template>
      <div v-if="valeForm.tipo === 'AUTORIZACION_GERENCIA'" class="sm:col-span-2"><label for="vc-a" class="label">Autorizado por</label><input id="vc-a" v-model="valeForm.autorizado_por" class="input" maxlength="150" required placeholder="Nombre de quien en gerencia autorizó" /></div>
      <div class="sm:col-span-2"><label for="vc-c" class="label">Concepto</label><input id="vc-c" v-model="valeForm.concepto" class="input" maxlength="300" required /></div>
      <button type="submit" class="btn-primary sm:col-span-2">Registrar vale</button>
    </form>
    <h3 class="mt-5 text-sm font-bold">Vales de esta caja</h3>
    <p v-if="!vales.length" class="mt-1 text-sm text-muted">Aún no hay vales.</p>
    <ul v-else class="mt-2 divide-y divide-line rounded-ctl border border-line">
      <li v-for="v in vales" :key="v.id" class="flex items-start justify-between gap-3 px-3 py-2 text-sm" :class="v.estado === 'ANULADO' ? 'opacity-50' : ''">
        <span class="min-w-0"><b class="num">{{ v.numero }}</b> · {{ TIPOS_VALE[v.tipo] }}<span v-if="v.estado === 'ANULADO'" class="badge ml-2 bg-bad-tint text-bad-ink">Anulado</span>
          <span class="block break-words text-xs text-muted">{{ v.concepto }}<template v-if="v.banco"> · {{ v.banco }}</template><template v-if="v.referencia"> · Pap. {{ v.referencia }}</template><template v-if="v.autorizado_por"> · Autorizó: {{ v.autorizado_por }}</template></span></span>
        <span class="shrink-0 text-right"><span class="num block font-semibold" :class="v.tipo === 'INGRESO' ? 'text-ok-ink' : ''">{{ v.tipo === 'INGRESO' ? '+' : '−' }}{{ fmtMoney(Number(v.monto)) }}</span>
          <button v-if="v.estado === 'REGISTRADO'" type="button" class="cursor-pointer text-xs font-semibold text-bad hover:underline" @click="anularVale(v)">Anular</button></span>
      </li>
    </ul>
    <template #footer><button type="button" class="btn-ghost" @click="modal = null">Cerrar</button></template>
  </ModalDialog>

  <ModalDialog v-if="modal === 'orden'" title="Orden de compra del cliente" width="460px" @close="modal = null">
    <p class="text-sm text-muted">Opcional. El número va en el XML de la factura y el archivo queda como respaldo de la venta.</p>
    <div class="mt-3">
      <label for="pv-oc" class="label">N° de orden de compra <span class="font-normal text-muted">(alfanumérico, hasta 20)</span></label>
      <input id="pv-oc" v-model="ordenCompra" class="input num uppercase" maxlength="20" autocomplete="off" autofocus :aria-invalid="!ordenCompraOk" @input="ordenCompra = ordenCompra.replace(/[^A-Za-z0-9]/g, '')" />
    </div>
    <div class="mt-3">
      <span class="label">Archivo de la orden <span class="font-normal text-muted">(imagen o PDF)</span></span>
      <label class="btn-outline h-11 cursor-pointer px-3"><Icon name="plus" :size="16" />{{ ordenArchivo ? 'Cambiar archivo' : 'Adjuntar archivo' }}<input type="file" accept="image/jpeg,image/png,image/webp,application/pdf" class="sr-only" @change="elegirOrdenArchivo" /></label>
      <p v-if="ordenArchivo" class="mt-2 flex min-w-0 items-center gap-1 text-sm text-ok-ink"><span class="truncate">{{ ordenArchivo.name }}</span><button type="button" class="cursor-pointer text-bad-ink" aria-label="Quitar archivo" @click="ordenArchivo = null"><Icon name="x" :size="14" /></button></p>
    </div>
    <template #footer>
      <button type="button" class="btn-ghost" @click="ordenCompra = ''; ordenArchivo = null; modal = null">Quitar datos</button>
      <button type="button" class="btn-primary" :disabled="!ordenCompraOk" @click="modal = null">Listo</button>
    </template>
  </ModalDialog>

  <ModalDialog v-if="modal === 'cerrar'" title="Cerrar caja" width="520px" @close="modal = null">
    <template v-if="!resumenCierre && caja">
      <dl class="grid grid-cols-2 gap-2 text-sm">
        <template v-if="!caja.ciego"><dt class="text-muted">Ventas</dt><dd class="num text-right">{{ caja.num_ventas }} · {{ fmtMoney(caja.total_ventas) }}</dd></template>
        <template v-for="f in caja.por_forma_pago.filter((x) => x.es_efectivo != 1)" :key="`o-${f.codigo}-${f.nombre}`"><dt class="text-muted">{{ f.nombre }}</dt><dd class="num text-right">{{ fmtMoney(f.total) }}</dd></template>
        <template v-if="!caja.ciego">
        <dt class="text-muted">Efectivo inicial</dt><dd class="num text-right">{{ fmtMoney(caja.monto_apertura) }}</dd>
        <template v-for="f in caja.por_forma_pago.filter((x) => x.es_efectivo == 1)" :key="`e-${f.codigo}-${f.nombre}`"><dt class="text-muted">+ {{ f.nombre }}<span v-if="Number(caja.vuelto_ventas) > 0"> (recibido)</span></dt><dd class="num text-right">{{ fmtMoney(Number(f.total) + (f === efectivoVentas ? Number(caja.vuelto_ventas) : 0)) }}</dd></template>
        <template v-if="Number(caja.vuelto_ventas) > 0"><dt class="text-muted">− Vuelto entregado</dt><dd class="num text-right">{{ fmtMoney(-Number(caja.vuelto_ventas)) }}</dd></template>
        <template v-if="Number(caja.vales_ingreso) > 0"><dt class="text-muted">+ Vales de ingreso</dt><dd class="num text-right">{{ fmtMoney(Number(caja.vales_ingreso)) }}</dd></template>
        <template v-if="Number(caja.vales_salida) > 0"><dt class="text-muted">− Vales (depósitos y retiros)</dt><dd class="num text-right">{{ fmtMoney(-Number(caja.vales_salida)) }}</dd></template>
        <template v-if="Number(caja.efectivo_devuelto) > 0"><dt class="text-muted">− Devoluciones en efectivo</dt><dd class="num text-right">{{ fmtMoney(-Number(caja.efectivo_devuelto)) }}</dd></template>
        <dt class="font-semibold">Efectivo esperado</dt><dd class="num text-right font-semibold">{{ fmtMoney(caja.efectivo_esperado) }}</dd>
        </template>
      </dl>
      <h3 class="mt-5 text-sm font-bold">Arqueo de efectivo</h3>
      <div v-if="usaCaja" class="mt-2 flex gap-2 text-[13px]">
        <button type="button" class="cursor-pointer rounded-full px-3 py-1 font-semibold" :class="arqueoPorDenom ? 'bg-brand text-white' : 'bg-canvas text-ink-2'" @click="arqueoPorDenom = true">Por denominaciones</button>
        <button type="button" class="cursor-pointer rounded-full px-3 py-1 font-semibold" :class="!arqueoPorDenom ? 'bg-brand text-white' : 'bg-canvas text-ink-2'" @click="arqueoPorDenom = false">Total contado</button>
      </div>
      <div v-if="arqueoPorDenom" class="mt-3 grid grid-cols-2 gap-x-4 gap-y-2 sm:grid-cols-3">
        <label v-for="v in DENOM" :key="v" class="flex items-center gap-2 text-sm">
          <span class="num w-14 shrink-0 text-right font-medium">{{ fmtMoney(Number(v)) }}</span>
          <span class="text-muted">×</span>
          <input v-model.number="denom[v]" type="number" min="0" step="1" inputmode="numeric" class="input num h-9 min-w-0 px-2" :aria-label="`Cantidad de ${fmtMoney(Number(v))}`" />
        </label>
      </div>
      <div v-else class="mt-3"><label for="cc" class="label">Efectivo contado</label><input id="cc" v-model="efectivoContado" class="input num" inputmode="decimal" autofocus /></div>
      <dl class="mt-3 grid grid-cols-2 gap-1 rounded-ctl bg-canvas p-3 text-sm">
        <dt class="text-muted">Efectivo contado</dt><dd class="num text-right font-semibold">{{ totalContado === null ? '—' : fmtMoney(totalContado) }}</dd>
        <template v-if="!caja.ciego"><dt class="text-muted">Diferencia</dt>
        <dd class="num text-right font-semibold" :class="difEfectivo === null ? '' : difEfectivo === 0 ? 'text-ok-ink' : 'text-bad-ink'">{{ difEfectivo === null ? '—' : fmtMoney(difEfectivo) }}</dd></template>
      </dl>

      <template v-if="otrasFormas.length">
        <h3 class="mt-5 text-sm font-bold">Otras formas de pago</h3>
        <p class="text-xs text-muted">Valor de vouchers, cheques o transferencias verificados. Vienen llenos con lo esperado: ajuste los que difieran.</p>
        <div v-for="o in otrasFormas" :key="o.codigo" class="mt-2 grid grid-cols-[1fr_7rem] items-center gap-x-3 gap-y-0.5">
          <label :for="`ot-${o.codigo}`" class="text-sm font-medium">{{ o.nombre }} <span class="num font-normal text-muted">(esperado {{ fmtMoney(o.esperado) }})</span></label>
          <input :id="`ot-${o.codigo}`" v-model="otrosContado[o.codigo]" class="input num h-9 px-2" inputmode="decimal" :placeholder="String(o.esperado)" />
          <span v-if="otrosContado[o.codigo] !== undefined && otrosContado[o.codigo] !== '' && difOtro(o) !== 0" class="col-span-2 text-xs font-semibold text-bad-ink">Diferencia: {{ fmtMoney(difOtro(o)) }}</span>
        </div>
      </template>
      <div class="mt-4"><label for="co" class="label">Observaciones</label><input id="co" v-model="observaciones" class="input" /></div>
    </template>
    <template v-else-if="resumenCierre">
      <dl class="grid grid-cols-2 gap-2 text-sm">
        <dt class="text-muted">Efectivo esperado</dt><dd class="num text-right">{{ fmtMoney(resumenCierre.efectivo_esperado) }}</dd>
        <dt class="text-muted">Efectivo contado</dt><dd class="num text-right">{{ fmtMoney(resumenCierre.efectivo_contado) }}</dd>
        <dt class="font-semibold">Diferencia</dt>
        <dd class="num text-right font-semibold" :class="resumenCierre.diferencia === 0 ? 'text-ok-ink' : 'text-bad-ink'">{{ fmtMoney(resumenCierre.diferencia) }}</dd>
        <template v-for="o in resumenCierre.otros" :key="o.codigo">
          <dt class="text-muted">{{ o.nombre }}: esperado {{ fmtMoney(o.esperado) }} · contado {{ fmtMoney(o.contado) }}</dt>
          <dd class="num text-right" :class="o.diferencia === 0 ? 'text-ok-ink' : 'text-bad-ink'">{{ fmtMoney(o.diferencia) }}</dd>
        </template>
      </dl>
    </template>
    <template #footer>
      <template v-if="!resumenCierre">
        <button type="button" class="btn-ghost" @click="modal = null">Cancelar</button>
        <button type="button" class="btn-primary" :disabled="totalContado === null" @click="cerrarCaja">Cerrar caja</button>
      </template>
      <template v-else>
        <button type="button" class="btn-outline" data-atajo="imprimir" @click="imprimirCierreCaja(resumenCierre.sesion_id)"><Icon name="factura" :size="16" /> Imprimir recibo</button>
        <button type="button" class="btn-primary" @click="modal = null">Listo</button>
      </template>
    </template>
  </ModalDialog>

  <AjustePrecioModal
    v-if="ajusteTotal" titulo="Descuento sobre el total" :nombre="`Total de ${carrito.length} ítem(s): se aplica el mismo % a todos`" :lista="totalLista" :minimo="totalMinimo" :pvp="totales.total"
    etiqueta="Total con IVA" etiquetaLista="Total a precios de lista" etiquetaMinimo="Total mínimo" boton="Aplicar descuento"
    @close="ajusteTotal = false" @aplicar="aplicarTotal"
  />
  <AjustePrecioModal
    v-if="lineaAjuste" :nombre="lineaAjuste.producto.nombre" :lista="conIvaLinea(lineaAjuste.producto.precio, lineaAjuste)"
    :minimo="controlaMinimo ? conIvaLinea(lineaAjuste.producto.precio_minimo_efectivo ?? lineaAjuste.producto.precio, lineaAjuste) : 0"
    :pvp="conIvaLinea(lineaAjuste.producto.precio, lineaAjuste) * (1 - lineaAjuste.pct / 100)"
    @close="lineaAjuste = null" @aplicar="(v) => aplicarPrecio(lineaAjuste, v)"
  />

  <ModalDialog v-if="autorizar" title="Autorización de supervisor" width="460px" @close="autorizar = null">
    <form id="form-aut" class="flex flex-col gap-3" @submit.prevent="enviarAutorizacion">
      <p class="rounded-ctl bg-warn-tint px-4 py-3 text-sm font-medium text-warn-ink">{{ autorizar.mensaje }}</p>
      <div role="alert" v-if="autorizar.error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink">{{ autorizar.error }}</div>
      <div><label for="aut-u" class="label">Usuario del supervisor</label><input id="aut-u" v-model="autorizar.usuario" class="input" autocomplete="off" required autofocus /></div>
      <div><label for="aut-c" class="label">Contraseña</label><input id="aut-c" v-model="autorizar.clave" type="password" class="input" autocomplete="off" required /></div>
    </form>
    <template #footer>
      <button type="button" class="btn-ghost" @click="autorizar = null">Cancelar</button>
      <button type="submit" form="form-aut" class="btn-primary" :disabled="autorizar.enviando">{{ autorizar.enviando ? 'Verificando…' : 'Autorizar y emitir' }}</button>
    </template>
  </ModalDialog>
</template>
