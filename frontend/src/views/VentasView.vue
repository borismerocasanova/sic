<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import FiltrosDrawer from '../components/FiltrosDrawer.vue'
import Icon from '../components/Icon.vue'
import ModalDialog from '../components/ModalDialog.vue'
import FacturaEdicionModal from '../components/FacturaEdicionModal.vue'
import NotaCreditoModal from '../components/NotaCreditoModal.vue'
import { api, errorMessage } from '../lib/api'
import { abrirRide, imprimirRecibo, subirComprobante, subirOrdenCompra, verComprobante, verOrdenCompra } from '../lib/documentos'
import { fmtDateTime, fmtMoney, fmtPeriodo } from '../lib/format'
import { useRouter } from 'vue-router'
import { useAuth } from '../stores/auth'
import { useDialogo } from '../stores/dialogo'
import { useToast } from '../stores/toast'

const toast = useToast()
const dialogo = useDialogo()
const router = useRouter()
const auth = useAuth()
const devolucion = ref(false)
const puedeDevolver = (v) => auth.can('admin', 'supervisor', 'cajero') && v.estado === 'EMITIDA' // el motivo si aún no procede lo explica la ventana
async function notaEmitida(n) {
  devolucion.value = false
  toast.ok(`Nota de crédito ${n.numero} emitida por ${fmtMoney(n.importe_total)}. Envíela al SRI desde Comprobantes electrónicos.`)
}
const items = ref([])
const total = ref(0)
const page = ref(1)
const limit = 20
const q = ref('')
const hoy = () => { const d = new Date(); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}` }
// Filtros del panel: el reporte abre con las ventas del día; se puede ampliar el rango. «por_confirmar»: anuladas que estaban autorizadas y falta confirmar su anulación en el SRI
const props = defineProps({ tipoFijo: { type: String, default: '' } }) // «Notas de venta» abre este listado ya filtrado a ese documento
const f = ref({ desde: hoy(), hasta: hoy(), establecimiento_id: '', estado: '', tipo: props.tipoFijo, por_confirmar: false })
const esNotas = props.tipoFijo === 'NOTA_VENTA'
const vacio = { ...f.value }
const desde = computed(() => (f.value.por_confirmar ? '' : f.value.desde)) // las anuladas por confirmar suelen ser de días anteriores
const hasta = computed(() => (f.value.por_confirmar ? '' : f.value.hasta))
const agencias = ref([])
const soloLectura = computed(() => !auth.can('admin', 'supervisor', 'cajero')) // gerencia: consulta sin acciones
const verAgencias = computed(() => auth.can('admin', 'supervisor', 'gerencia') && !auth.user?.alcance_establecimiento_id && agencias.value.length > 1)
const describir = (k, v) => ({
  desde: f.value.por_confirmar ? 'Todas las fechas' : fmtPeriodo(f.value.desde, f.value.hasta), hasta: null,
  establecimiento_id: agencias.value.find((a) => a.id == v)?.nombre, estado: { EMITIDA: 'Solo emitidas', ANULADA: 'Solo anuladas' }[v], tipo: { FACTURA: 'Solo facturas', NOTA_VENTA: 'Solo notas de venta' }[v], por_confirmar: v ? 'Anuladas por confirmar en el SRI' : null,
}[k] ?? null)
const detalle = ref(null)
const resumen = ref(null) // conteos de todo lo filtrado (no solo de la página)
let abrirTras = null // al cambiar de página desde el detalle: abrir la primera o la última venta de la nueva página
const firma = ref(true) // firma electrónica registrada y vigente: habilita el envío al SRI
const sinFirma = 'Registre una firma electrónica vigente en Empresa y SRI para enviar comprobantes.'

async function cargar() {
  const { data } = await api.get('/ventas', { params: { page: page.value, limit, q: q.value || undefined, desde: desde.value || undefined, hasta: hasta.value || undefined, tipo: f.value.tipo || undefined, establecimiento_id: f.value.establecimiento_id || undefined, estado: f.value.estado || undefined, anulacion_sri_pendiente: f.value.por_confirmar ? 1 : undefined } })
  items.value = data.items
  total.value = data.total
  firma.value = data.firma !== false
  resumen.value = data.resumen ?? null
  if (abrirTras) {
    const v = abrirTras === 'primero' ? items.value[0] : items.value[items.value.length - 1]
    abrirTras = null
    if (v) await ver(v)
  }
}

// --- Navegación entre ventas desde el detalle (en el orden de la lista, respetando los filtros)
const indice = computed(() => (detalle.value ? items.value.findIndex((v) => v.id === detalle.value.id) : -1))
const posicion = computed(() => (page.value - 1) * limit + indice.value + 1)
const hayAnterior = computed(() => indice.value > 0 || (indice.value === 0 && page.value > 1))
const haySiguiente = computed(() => indice.value >= 0 && (indice.value < items.value.length - 1 || page.value * limit < total.value))
async function irA(delta) {
  const j = indice.value + delta
  if (indice.value < 0) return
  if (j < 0 || j >= items.value.length) { abrirTras = delta < 0 ? 'ultimo' : 'primero'; page.value += delta; return } // el watcher de la página recarga y abre la venta
  await ver(items.value[j])
}
const unDia = computed(() => !!desde.value && desde.value === hasta.value)
onMounted(async () => { cargar(); if (auth.can('admin', 'supervisor', 'gerencia')) agencias.value = (await api.get('/catalogos')).data.establecimientos ?? [] })
let t
watch([q, f], () => { page.value = 1; clearTimeout(t); t = setTimeout(cargar, 300) })
watch(page, cargar)

const estadoSri = {
  PENDIENTE: ['Pendiente', 'bg-warn-tint text-warn-ink'], FIRMADO: ['Firmado', 'bg-brand-tint text-brand-deep'],
  RECIBIDO: ['Recibido', 'bg-brand-tint text-brand-deep'], AUTORIZADO: ['Autorizado', 'bg-ok-tint text-ok-ink'],
  NO_AUTORIZADO: ['No autorizado', 'bg-bad-tint text-bad-ink'], DEVUELTO: ['Devuelto', 'bg-bad-tint text-bad-ink'], ERROR: ['Error', 'bg-bad-tint text-bad-ink'],
}

const enviandoSri = ref(new Set())
const puedeEnviar = (v) => auth.can('admin', 'supervisor') && v.estado !== 'ANULADA' && v.comprobante_id && v.estado_sri && v.estado_sri !== 'AUTORIZADO'
const mensajesSri = (m) => (m ?? []).map((x) => [x.identificador, x.mensaje, x.informacion].filter(Boolean).join(' · ')).join(' | ')
async function enviarSri(v) {
  enviandoSri.value = new Set(enviandoSri.value).add(v.id)
  try {
    const { data } = await api.post(`/comprobantes/${v.comprobante_id}/enviar`)
    if (data.estado === 'AUTORIZADO') toast.ok(`Factura ${v.numero} autorizada por el SRI.`)
    else toast.error(data.error || `Factura ${v.numero}: ${estadoSri[data.estado]?.[0] ?? data.estado}${data.mensajes?.length ? ' — ' + mensajesSri(data.mensajes) : ''}`)
  } catch (e) { toast.error(errorMessage(e)) } finally {
    const s = new Set(enviandoSri.value); s.delete(v.id); enviandoSri.value = s
    await cargar()
    if (detalle.value?.id === v.id) detalle.value = (await api.get(`/ventas/${v.id}`)).data
  }
}

// --- Edición y anulación (administrador)
const editando = ref(false)
const esAdmin = () => auth.can('admin', 'supervisor')
async function recargarDetalle() {
  await cargar()
  if (detalle.value) detalle.value = (await api.get(`/ventas/${detalle.value.id}`)).data
}
async function facturaEditada() {
  editando.value = false
  await recargarDetalle()
}
async function anularFactura(v) {
  const nota = v.tipo_comprobante === 'NV'
  const autorizada = v.estado_sri === 'AUTORIZADO'
  const aviso = nota
    ? `Se anulará la nota de venta ${v.numero} y se devolverá el stock.`
    : autorizada
    ? `La factura ${v.numero} ya está AUTORIZADA por el SRI. Al anularla en el sistema se devuelve el stock, pero deberá anularla también en el portal del SRI y confirmarlo aquí.`
    : `Se anulará la factura ${v.numero} y se devolverá el stock. No se enviará al SRI.`
  const motivo = await dialogo.pedirTexto(`${aviso}\n\nMotivo de la anulación:`, { titulo: nota ? 'Anular nota de venta' : 'Anular factura', etiqueta: 'Motivo', aceptar: nota ? 'Anular nota de venta' : 'Anular factura', peligro: true })
  if (!motivo) return
  try {
    const { data } = await api.post(`/ventas/${v.id}/anular`, { motivo })
    if (data.anular_en_sri) toast.ok(`Factura ${data.numero} anulada. Como ya estaba autorizada, anúlela en el portal del SRI y confirme aquí que lo hizo.`)
    else toast.ok(`Factura ${data.numero} anulada.`)
    await recargarDetalle()
  } catch (e) { toast.error(errorMessage(e)) }
}
async function confirmarAnuladaSri(v) {
  if (!(await dialogo.confirmar(`¿Confirma que la factura ${v.numero} ya fue anulada en el portal del SRI?`, { titulo: 'Confirmar anulación en el SRI', aceptar: 'Sí, ya la anulé', peligro: false }))) return
  try {
    await api.post(`/ventas/${v.id}/anulacion-sri`)
    toast.ok(`Anulación de ${v.numero} confirmada en el SRI.`)
    await recargarDetalle()
  } catch (e) { toast.error(errorMessage(e)) }
}

async function ver(v) {
  try { detalle.value = (await api.get(`/ventas/${v.id}`)).data } catch (e) { toast.error(errorMessage(e)) }
}
async function adjuntar(pago, ev) {
  const file = ev.target.files[0]
  ev.target.value = ''
  if (!file) return
  try {
    await subirComprobante(detalle.value.id, pago.id, file)
    toast.ok('Comprobante guardado.')
    detalle.value = (await api.get(`/ventas/${detalle.value.id}`)).data
  } catch (e) { toast.error(errorMessage(e)) }
}
async function adjuntarOrden(ev) {
  const file = ev.target.files[0]
  ev.target.value = ''
  if (!file) return
  try {
    await subirOrdenCompra(detalle.value.id, file)
    toast.ok('Orden de compra guardada.')
    detalle.value = (await api.get(`/ventas/${detalle.value.id}`)).data
  } catch (e) { toast.error(errorMessage(e)) }
}
async function descargarXml(v) {
  const { data } = await api.get(`/ventas/${v.id}/xml`, { responseType: 'blob' })
  const a = document.createElement('a')
  a.href = URL.createObjectURL(data)
  a.download = `${v.clave_acceso || v.numero}.xml`
  a.click()
  URL.revokeObjectURL(a.href)
}
</script>

<template>
  <section class="card flex min-w-0 flex-col gap-4 p-4 sm:p-5">
    <div class="flex flex-col gap-3">
      <div v-if="esNotas && auth.can('admin', 'supervisor', 'cajero')" class="flex justify-end"><button data-atajo="nuevo" type="button" class="btn-primary" @click="router.push('/notas-venta/nueva')"><Icon name="plus" :size="18" /> Nueva nota de venta</button></div>
      <div><label for="v-q" class="label">Buscar</label><input id="v-q" v-model="q" class="input" placeholder="Número, cliente o identificación" /></div>
      <FiltrosDrawer v-model="f" :defaults="vacio" :describir="describir" :fijos="['desde']" sin-tarjeta>
        <template #default="{ f: x }">
          <div class="grid grid-cols-2 gap-3"><div><label for="v-d" class="label">Desde</label><input id="v-d" v-model="x.desde" type="date" class="input" :disabled="x.por_confirmar" /></div><div><label for="v-h" class="label">Hasta</label><input id="v-h" v-model="x.hasta" type="date" class="input" :disabled="x.por_confirmar" /></div></div>
          <button type="button" class="btn-outline h-11 self-start px-3" :disabled="x.desde === hoy() && x.hasta === hoy() && !x.por_confirmar" @click="x.desde = hoy(); x.hasta = hoy(); x.por_confirmar = false">Solo hoy</button>
          <div v-if="verAgencias"><label for="v-a" class="label">Agencia</label><select id="v-a" v-model="x.establecimiento_id" class="input"><option value="">Todas</option><option v-for="a in agencias" :key="a.id" :value="a.id">{{ a.codigo }} · {{ a.nombre }}</option></select></div>
          <div v-if="!tipoFijo"><label for="v-t" class="label">Documento</label><select id="v-t" v-model="x.tipo" class="input"><option value="">Facturas y notas de venta</option><option value="FACTURA">Solo facturas</option><option value="NOTA_VENTA">Solo notas de venta</option></select></div>
          <div><label for="v-e" class="label">Estado</label><select id="v-e" v-model="x.estado" class="input"><option value="">Todas</option><option value="EMITIDA">Solo emitidas</option><option value="ANULADA">Solo anuladas</option></select></div>
          <label v-if="esAdmin() && !tipoFijo" class="flex min-h-11 cursor-pointer items-center gap-2 text-sm"><input v-model="x.por_confirmar" type="checkbox" class="size-4" /> Anuladas por confirmar en el SRI</label>
        </template>
      </FiltrosDrawer>
    </div>

    <p v-if="resumen" class="flex flex-wrap items-center gap-x-4 gap-y-1 rounded-ctl bg-canvas px-3 py-2 text-[13px]" aria-live="polite">
      <span><b class="num">{{ resumen.ventas }}</b> ventas{{ unDia ? ' del día' : '' }}</span>
      <span v-if="!esNotas" class="text-ok-ink"><b class="num">{{ resumen.autorizadas }}</b> autorizadas</span>
      <span v-if="!esNotas" :class="resumen.por_autorizar ? 'text-warn-ink' : 'text-muted'"><b class="num">{{ resumen.por_autorizar }}</b> por autorizar</span>
      <span :class="resumen.anuladas ? 'text-bad-ink' : 'text-muted'"><b class="num">{{ resumen.anuladas }}</b> anuladas</span>
      <span class="sm:ml-auto">Vendido (sin anuladas): <b class="num">{{ fmtMoney(resumen.vendido) }}</b></span>
    </p>

    <p v-if="!items.length" class="py-10 text-center text-sm text-muted md:hidden">Sin ventas para mostrar.</p>
    <ul class="divide-y divide-line md:hidden">
      <li v-for="v in items" :key="v.id">
        <button type="button" class="flex w-full cursor-pointer flex-col gap-1 py-3 text-left" @click="ver(v)">
          <span class="flex items-center justify-between gap-2"><span class="num font-medium">{{ v.numero }}<span v-if="v.tipo_comprobante === 'NV'" class="badge ml-1.5 bg-brand-tint font-sans text-brand-deep">Nota de venta</span></span><span class="num font-semibold" :class="v.estado === 'ANULADA' ? 'text-muted line-through' : ''">{{ fmtMoney(v.importe_total) }}</span></span>
          <span class="min-w-0 truncate text-sm">{{ v.cliente }}</span>
          <span class="flex flex-wrap items-center gap-1.5 text-xs text-muted">{{ fmtDateTime(v.fecha_emision) }}<template v-if="verAgencias"> · {{ v.agencia }}</template> · {{ v.vendedor }}
            <span v-if="v.estado === 'ANULADA'" class="badge bg-bad-tint text-bad-ink">Anulada</span><span v-if="v.anular_en_sri" class="badge bg-warn-tint text-warn-ink">Anular en SRI</span><span v-else-if="v.estado !== 'ANULADA' && v.estado_sri" class="badge" :class="estadoSri[v.estado_sri][1]">{{ estadoSri[v.estado_sri][0] }}</span></span>
        </button>
      </li>
    </ul>
    <div class="hidden overflow-x-auto md:block">
      <table class="w-full min-w-[860px] border-collapse text-sm">
        <thead class="bg-canvas"><tr><th class="th">Número</th><th class="th">Fecha</th><th class="th">Establecimiento</th><th class="th">Cliente</th><th class="th">Vendedor</th><th class="th text-right">Total</th><th class="th">SRI</th><th class="th"><span class="sr-only">Acciones</span></th></tr></thead>
        <tbody>
          <tr v-if="!items.length"><td colspan="8" class="td py-10 text-center text-muted">Sin ventas para mostrar.</td></tr>
          <tr v-for="v in items" :key="v.id">
            <td class="td num">{{ v.numero }}<span v-if="v.tipo_comprobante === 'NV'" class="badge ml-1.5 bg-brand-tint font-sans text-brand-deep">Nota de venta</span></td>
            <td class="td">{{ fmtDateTime(v.fecha_emision) }}</td>
            <td class="td"><div>{{ v.agencia || '—' }}</div><div class="num text-xs text-muted">{{ v.establecimiento }}-{{ v.punto_emision }}</div></td>
            <td class="td"><div class="font-medium">{{ v.cliente }}</div><div class="num text-xs text-muted">{{ v.identificacion }}</div></td>
            <td class="td text-muted">{{ v.vendedor }}</td>
            <td class="td num text-right">{{ fmtMoney(v.importe_total) }}</td>
            <td class="td"><span v-if="v.estado === 'ANULADA'" class="badge bg-bad-tint text-bad-ink">Anulada</span><span v-if="v.anular_en_sri" class="badge ml-1 bg-warn-tint text-warn-ink" title="Estaba autorizada: falta anularla en el portal del SRI">Anular en SRI</span><span v-else-if="v.estado_sri" class="badge" :class="estadoSri[v.estado_sri][1]">{{ estadoSri[v.estado_sri][0] }}</span></td>
            <td class="td whitespace-nowrap text-right">
              <button type="button" class="btn-outline h-9 px-3" @click="ver(v)">Ver</button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <div class="flex items-center justify-between text-sm text-muted">
      <span>{{ total }} ventas</span>
      <div class="flex gap-2">
        <button type="button" class="btn-outline h-9 px-3" :disabled="page <= 1" @click="page--">Anterior</button>
        <button type="button" class="btn-outline h-9 px-3" :disabled="page * limit >= total" @click="page++">Siguiente</button>
      </div>
    </div>
  </section>

  <ModalDialog v-if="detalle" :title="`${detalle.tipo_comprobante === 'NV' ? 'Nota de venta' : 'Factura'} ${detalle.numero}`" width="720px" @close="detalle = null">
    <div v-if="indice >= 0" class="mb-3 flex items-center justify-between gap-2 rounded-ctl bg-canvas px-2 py-1.5">
      <button type="button" class="btn-outline h-9 px-3" :disabled="!hayAnterior" @click="irA(-1)">← Anterior</button>
      <span class="text-center text-[13px] text-ink-2" aria-live="polite">Venta <b class="num">{{ posicion }}</b> de <b class="num">{{ total }}</b><template v-if="unDia"> del día</template><template v-else> de la lista</template></span>
      <button type="button" class="btn-outline h-9 px-3" :disabled="!haySiguiente" @click="irA(1)">Siguiente →</button>
    </div>
    <dl class="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
      <div><dt class="text-muted">Cliente</dt><dd class="font-medium">{{ detalle.cliente }} <span class="num text-xs text-muted">{{ detalle.identificacion }}</span></dd></div>
      <div><dt class="text-muted">Fecha</dt><dd>{{ fmtDateTime(detalle.fecha_emision) }}</dd></div>
      <div><dt class="text-muted">Establecimiento que facturó</dt><dd>{{ detalle.agencia || '—' }} <span class="num text-xs text-muted">{{ detalle.establecimiento }}-{{ detalle.punto_emision }}</span></dd></div>
      <div><dt class="text-muted">Emitida por</dt><dd>{{ detalle.vendedor }}</dd></div>
      <div v-if="detalle.vendedor_nombre"><dt class="text-muted">Vendedor</dt><dd>{{ detalle.vendedor_nombre }}</dd></div>
      <div><dt class="text-muted">Orden de compra</dt>
        <dd class="flex flex-wrap items-center gap-2">
          <span class="num">{{ detalle.orden_compra_numero || '—' }}</span>
          <button v-if="detalle.tiene_orden_compra_archivo" type="button" class="btn-outline h-8 px-2 text-xs" @click="verOrdenCompra(detalle.id)">Ver archivo</button>
          <label v-if="!soloLectura" class="btn-ghost h-8 cursor-pointer px-2 text-xs">{{ detalle.tiene_orden_compra_archivo ? 'Reemplazar' : 'Adjuntar' }}<input type="file" accept="image/jpeg,image/png,image/webp,application/pdf" class="sr-only" @change="adjuntarOrden" /></label>
        </dd></div>
      <div v-if="detalle.observaciones" class="sm:col-span-2"><dt class="text-muted">Observación</dt><dd class="break-words">{{ detalle.observaciones }}</dd></div>
      <div v-if="detalle.tipo_comprobante === 'NV'" class="sm:col-span-2"><dt class="text-muted">Tipo de documento</dt><dd class="flex flex-wrap items-center gap-2"><span class="badge bg-brand-tint text-brand-deep">Nota de venta</span><span v-if="detalle.estado === 'ANULADA'" class="badge bg-bad-tint text-bad-ink">Anulada</span><span class="text-[13px] text-ink-2">Documento interno sin valor tributario: no se envía al SRI.</span></dd></div>
      <div v-else class="sm:col-span-2"><dt class="text-muted">Estado en el SRI</dt>
        <dd class="flex flex-wrap items-center gap-2">
          <span v-if="detalle.estado === 'ANULADA'" class="badge bg-bad-tint text-bad-ink">Anulada</span>
          <span v-if="detalle.estado === 'ANULADA' && detalle.estado_sri === 'AUTORIZADO'" class="badge" :class="detalle.anular_en_sri ? 'bg-warn-tint text-warn-ink' : 'bg-ok-tint text-ok-ink'">{{ detalle.anular_en_sri ? 'Pendiente de anular en el SRI' : 'Anulada en el SRI' }}</span>
          <span v-else-if="detalle.estado !== 'ANULADA' && detalle.estado_sri" class="badge" :class="estadoSri[detalle.estado_sri][1]">{{ estadoSri[detalle.estado_sri][0] }}</span>
          <span v-if="detalle.estado_sri === 'AUTORIZADO'" class="text-[13px] text-ink-2">Autorización <span class="num">{{ detalle.numero_autorizacion }}</span> · {{ fmtDateTime(detalle.fecha_autorizacion) }}</span>
          <button v-if="puedeEnviar(detalle)" type="button" class="btn-primary h-9 px-3" :disabled="enviandoSri.has(detalle.id) || !firma" :title="firma ? '' : sinFirma" @click="enviarSri(detalle)">{{ enviandoSri.has(detalle.id) ? 'Enviando…' : detalle.estado_sri === 'RECIBIDO' ? 'Consultar autorización' : 'Enviar al SRI' }}</button>
        </dd>
        <dd v-if="detalle.estado === 'ANULADA'" class="mt-1 text-xs text-ink-2">Anulada el {{ fmtDateTime(detalle.anulada_at) }}<template v-if="detalle.motivo_anulacion"> · {{ detalle.motivo_anulacion }}</template><template v-if="detalle.anulacion_sri_confirmada_at"> · Confirmada en el SRI el {{ fmtDateTime(detalle.anulacion_sri_confirmada_at) }}</template></dd>
        <dd v-if="detalle.anular_en_sri" class="mt-2 rounded-ctl bg-warn-tint px-3 py-2 text-sm text-warn-ink">
          Esta factura estaba autorizada: debe anularla también en el portal del SRI (con la clave de acceso o el número de autorización). Cuando lo haya hecho, confírmelo aquí.
          <button v-if="esAdmin()" type="button" class="btn-primary mt-2 h-9 px-3" @click="confirmarAnuladaSri(detalle)">Confirmar que ya se anuló en el SRI</button>
        </dd>
        <dd v-if="detalle.ediciones > 0" class="mt-1 text-xs text-muted">Editada {{ detalle.ediciones }} {{ detalle.ediciones === 1 ? 'vez' : 'veces' }}; última edición {{ fmtDateTime(detalle.editada_at) }}.</dd>
        <dd v-if="puedeEnviar(detalle) && !firma" class="mt-1 text-xs font-medium text-warn-ink">{{ sinFirma }}</dd>
        <dd v-if="mensajesSri(detalle.mensajes) && detalle.estado_sri !== 'AUTORIZADO'" class="mt-1 break-words text-xs font-medium text-bad-ink">{{ mensajesSri(detalle.mensajes) }}</dd></div>
      <div v-if="detalle.tipo_comprobante !== 'NV'" class="sm:col-span-2"><dt class="text-muted">Clave de acceso</dt><dd class="num break-all text-[13px]">{{ detalle.clave_acceso }}</dd></div>
    </dl>
    <ul class="mt-4 divide-y divide-line rounded-ctl border border-line sm:hidden">
      <li v-for="d in detalle.detalles" :key="d.id" class="flex items-start justify-between gap-3 px-3 py-2.5 text-sm">
        <div class="min-w-0"><p class="break-words">{{ d.descripcion }}</p><p class="num text-xs text-muted">{{ Number(d.cantidad) }} × {{ fmtMoney(d.precio_unitario) }}<template v-if="Number(d.descuento) > 0"> · desc. {{ fmtMoney(d.descuento) }} ({{ Number(d.descuento_pct) }}%)</template></p></div>
        <span class="num shrink-0 font-medium">{{ fmtMoney(d.base_imponible) }}</span>
      </li>
    </ul>
    <div class="mt-4 hidden overflow-x-auto sm:block">
      <table class="w-full min-w-[620px] border-collapse text-sm">
        <thead class="bg-canvas"><tr><th class="th">Descripción</th><th class="th text-right">Cant.</th><th class="th text-right">P. unit.</th><th class="th text-right">Descuento</th><th class="th text-right">Subtotal</th><th class="th">IVA</th></tr></thead>
        <tbody>
          <tr v-for="d in detalle.detalles" :key="d.id"><td class="td">{{ d.descripcion }}</td><td class="td num text-right">{{ Number(d.cantidad) }}</td><td class="td num text-right">{{ fmtMoney(d.precio_unitario) }}</td><td class="td num text-right">{{ Number(d.descuento) > 0 ? `${fmtMoney(d.descuento)} (${Number(d.descuento_pct)}%)` : '—' }}</td><td class="td num text-right">{{ fmtMoney(d.base_imponible) }}</td><td class="td"><span class="badge bg-brand-tint text-brand-deep">{{ Number(d.tarifa) }}%</span></td></tr>
        </tbody>
      </table>
    </div>
    <dl class="mt-4 ml-auto grid max-w-xs grid-cols-2 gap-1.5 text-sm">
      <dt class="text-muted">Subtotal</dt><dd class="num text-right">{{ fmtMoney(detalle.total_sin_impuestos) }}</dd>
      <dt class="text-muted">IVA</dt><dd class="num text-right">{{ fmtMoney(detalle.total_iva) }}</dd>
      <dt class="font-semibold">Total</dt><dd class="num text-right text-lg font-medium">{{ fmtMoney(detalle.importe_total) }}</dd>
    </dl>
    <h3 class="mt-5 text-sm font-semibold">Pagos</h3>
    <ul class="mt-2 divide-y divide-line rounded-ctl border border-line text-sm">
      <li v-for="p in detalle.pagos" :key="p.id" class="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
        <div class="min-w-0">
          <div class="font-medium">{{ p.nombre }}</div>
          <div v-if="p.tarjeta_tipo" class="mt-1 text-[13px] text-ink-2">{{ p.tarjeta_tipo }}<template v-if="p.banco_tarjeta"> · {{ p.banco_tarjeta }}</template><template v-if="p.numero_voucher"> · Voucher <span class="num">{{ p.numero_voucher }}</span></template><template v-if="p.tarjeta_lote"> · Lote <span class="num">{{ p.tarjeta_lote }}</span></template></div>
          <div v-if="p.numero_documento" class="mt-1 space-y-0.5 text-[13px] text-ink-2">
            <div><span class="font-semibold">{{ ({ DEPOSITO: 'Depósito', CHEQUE: 'Cheque' })[p.tipo_documento] ?? 'Transferencia' }}</span> N° <span class="num">{{ p.numero_documento }}</span> · {{ p.fecha_documento }}</div>
            <div>{{ p.tipo_documento === "CHEQUE" ? "Banco" : "Origen" }}: {{ p.entidad_origen }}</div>
            <div v-if="p.cuenta_numero">Destino: {{ p.entidad_cuenta }} · {{ p.cuenta_tipo === 'AHORROS' ? 'Ahorros' : 'Corriente' }} <span class="num">{{ p.cuenta_numero }}</span></div>
          </div>
        </div>
        <div class="flex items-center gap-2">
          <span class="num font-medium">{{ fmtMoney(p.total) }}</span>
          <template v-if="p.numero_documento">
            <button v-if="p.tiene_comprobante == 1" type="button" class="btn-outline h-9 px-3" @click="verComprobante(detalle.id, p.id)">Ver comprobante</button>
            <label v-if="!soloLectura" class="btn-ghost h-9 cursor-pointer px-3">{{ p.tiene_comprobante == 1 ? 'Reemplazar' : 'Adjuntar imagen' }}<input type="file" accept="image/jpeg,image/png,image/webp,application/pdf" class="sr-only" @change="adjuntar(p, $event)" /></label>
          </template>
        </div>
      </li>
    </ul>
    <template #footer>
      <button v-if="!soloLectura" type="button" class="btn-outline" data-atajo="imprimir" @click="imprimirRecibo(detalle.id)"><Icon name="factura" :size="16" /> Recibo</button>
      <button v-if="detalle.tipo_comprobante !== 'NV'" type="button" class="btn-outline" @click="abrirRide(detalle.id)"><Icon name="download" :size="16" /> RIDE (PDF)</button>
      <button v-if="!soloLectura && detalle.tipo_comprobante !== 'NV'" type="button" class="btn-outline" @click="descargarXml(detalle)"><Icon name="download" :size="16" /> XML</button>
      <button v-if="!soloLectura && detalle.estado === 'EMITIDA' && detalle.tipo_comprobante !== 'NV'" type="button" class="btn-outline" @click="router.push({ path: '/guias-remision', query: { factura: detalle.id } })">Guía de remisión…</button>
      <button v-if="puedeDevolver(detalle)" type="button" class="btn-outline" @click="devolucion = true">Nota de crédito…</button>
      <button v-if="esAdmin() && detalle.estado === 'EMITIDA' && detalle.tipo_comprobante !== 'NV'" type="button" class="btn-outline" :disabled="!!detalle.impedimento_edicion" :title="detalle.impedimento_edicion || ''" @click="editando = true">Editar factura…</button>
      <button v-if="esAdmin() && detalle.estado === 'EMITIDA'" type="button" class="btn-outline text-bad-ink" :disabled="!!detalle.impedimento_anulacion" :title="detalle.impedimento_anulacion || ''" @click="anularFactura(detalle)">{{ detalle.tipo_comprobante === 'NV' ? 'Anular nota de venta…' : 'Anular factura…' }}</button>
      <button type="button" class="btn-primary" @click="detalle = null">Cerrar</button>
    </template>
  </ModalDialog>

  <FacturaEdicionModal v-if="editando && detalle" :venta="detalle" @close="editando = false" @guardada="facturaEditada" />
  <NotaCreditoModal v-if="devolucion && detalle" :venta-id="detalle.id" @close="devolucion = false" @emitida="notaEmitida" />
</template>
