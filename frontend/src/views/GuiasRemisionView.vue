<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import DrawerDialog from '../components/DrawerDialog.vue'
import Icon from '../components/Icon.vue'
import IdentificacionPersona from '../components/IdentificacionPersona.vue'
import ModalDialog from '../components/ModalDialog.vue'
import { api, errorMessage } from '../lib/api'
import { abrirPdf } from '../lib/documentos'
import { fmtDateTime } from '../lib/format'
import { useToast } from '../stores/toast'
import { useDialogo } from '../stores/dialogo'

const toast = useToast()
const dialogo = useDialogo()
const route = useRoute()
const router = useRouter()

const items = ref([])
const total = ref(0)
const page = ref(1)
const limit = 20
const q = ref('')

async function cargar() {
  const { data } = await api.get('/guias-remision', { params: { page: page.value, limit, q: q.value || undefined } })
  items.value = data.items
  total.value = data.total
}
let t
watch(q, () => { page.value = 1; clearTimeout(t); t = setTimeout(cargar, 300) })
watch(page, cargar)

const estado = {
  PENDIENTE: ['Por enviar', 'bg-warn-tint text-warn-ink'], FIRMADO: ['Firmada', 'bg-warn-tint text-warn-ink'], RECIBIDO: ['En el SRI', 'bg-accent-tint text-accent-ink'],
  AUTORIZADO: ['Autorizada', 'bg-ok-tint text-ok-ink'], NO_AUTORIZADO: ['No autorizada', 'bg-bad-tint text-bad-ink'], DEVUELTO: ['Devuelta', 'bg-bad-tint text-bad-ink'], ERROR: ['Error', 'bg-bad-tint text-bad-ink'],
}

// ---------- formulario
const hoy = new Date().toISOString().slice(0, 10)
const form = ref(null)
const error = ref('')
const guardando = ref(false)
const transportistas = ref([])
const porVenta = computed(() => !!form.value?.venta_id)
const facturas = ref([])
const qf = ref('')
const buscandoF = ref(false)
const eligiendoFactura = ref(false)
async function buscarFacturas() {
  buscandoF.value = true
  try { facturas.value = (await api.get('/ventas', { params: { q: qf.value.trim() || undefined, limit: 8 } })).data.items.filter((v) => v.estado === 'EMITIDA') } finally { buscandoF.value = false }
}
let tf
watch(qf, () => { clearTimeout(tf); tf = setTimeout(buscarFacturas, 250) })
function abrirFacturas() { qf.value = ''; eligiendoFactura.value = true; buscarFacturas() }
async function cargarFactura(v) {
  eligiendoFactura.value = false
  error.value = ''
  try {
    const d = (await api.get(`/guias-remision/factura/${v.id}`)).data
    Object.assign(form.value, { venta_id: d.venta_id, motivo_traslado: 'Venta', destinatario: d.destinatario, doc_sustento: d.doc_sustento, lineas: d.lineas.filter((l) => l.disponible > 0) })
    if (!form.value.dir_partida) form.value.dir_partida = d.dir_partida
    if (!form.value.lineas.length) error.value = 'Todos los productos de esta factura ya fueron enviados en otras guías.'
  } catch (e) { error.value = errorMessage(e) }
}
function quitarFactura() {
  Object.assign(form.value, { venta_id: null, doc_sustento: { numero: '', fecha: '', autorizacion: '' }, lineas: [{ producto_id: null, codigo: '', descripcion: '', cantidad: 1 }] })
}
const excede = (l) => porVenta.value && Number(l.cantidad) > Number(l.disponible) + 0.00005
const motivos = ['Venta', 'Traslado entre establecimientos', 'Devolución', 'Consignación', 'Importación', 'Exportación', 'Otros']

const vacio = () => ({
  venta_id: null, dir_partida: '', motivo_traslado: 'Venta', ruta: '', cod_estab_destino: '',
  fecha_ini_transporte: hoy, fecha_fin_transporte: hoy, placa: '',
  transportista_id: null, transportista: { tipo_identificacion: '05', identificacion: '', razon_social: '' }, guardar_transportista: false,
  destinatario: { tipo_identificacion: '05', identificacion: '', razon_social: '', direccion: '' },
  doc_sustento: { numero: '', fecha: '', autorizacion: '' }, lineas: [{ producto_id: null, codigo: '', descripcion: '', cantidad: 1 }],
})
async function nueva(ventaId = null) {
  error.value = ''
  form.value = vacio()
  if (ventaId) {
    try {
      const d = (await api.get(`/guias-remision/factura/${ventaId}`)).data
      Object.assign(form.value, { venta_id: d.venta_id, dir_partida: d.dir_partida, motivo_traslado: d.motivo_traslado, destinatario: d.destinatario, doc_sustento: d.doc_sustento, lineas: d.lineas.filter((l) => l.disponible > 0) })
    } catch (e) { error.value = errorMessage(e) }
  } else {
    // Dirección de partida sugerida: la de la agencia del usuario
    const c = (await api.get('/catalogos')).data
    form.value.dir_partida = c.establecimientos?.find((e) => e.id == c.establecimiento_id)?.direccion ?? ''
  }
}
async function buscarTransportistas() { transportistas.value = (await api.get('/transportistas')).data }
function elegirTransportista(id) {
  const x = transportistas.value.find((p) => p.id == id)
  form.value.transportista_id = x ? x.id : null
  if (x) { form.value.transportista = { tipo_identificacion: x.tipo_identificacion, identificacion: x.identificacion, razon_social: x.razon_social }; if (x.placa) form.value.placa = x.placa }
}
// Si se cambia el número, deja de ser el transportista guardado seleccionado
watch(() => form.value?.transportista.identificacion, (v) => {
  const x = transportistas.value.find((t) => t.id === form.value?.transportista_id)
  if (x && x.identificacion !== v) form.value.transportista_id = null
})
// Al reconocer a un transportista guardado se completa también su placa
function alEncontrarTransportista(x) {
  // Solo es un transportista guardado si viene de ese catálogo (un cliente encontrado también trae `id`, pero no es transportista)
  const guardado = transportistas.value.find((t) => t.identificacion === x.identificacion && t.id === x.id)
  if (!guardado) return
  if (guardado.placa && !form.value.placa) form.value.placa = guardado.placa
  form.value.transportista_id = guardado.id
}
const valido = computed(() => {
  if (form.value?.lineas.some(excede)) return false
  const f = form.value
  return !!f && f.dir_partida.trim() && f.motivo_traslado.trim() && f.placa.trim() && f.transportista.identificacion.trim() && f.transportista.razon_social.trim()
    && f.destinatario.identificacion.trim() && f.destinatario.razon_social.trim() && f.destinatario.direccion.trim()
    && f.fecha_ini_transporte >= hoy && f.fecha_fin_transporte >= f.fecha_ini_transporte
    && f.lineas.length > 0 && f.lineas.every((l) => l.descripcion.trim() && Number(l.cantidad) > 0)
})

async function guardar() {
  error.value = ''
  guardando.value = true
  try {
    const f = form.value
    if (f.guardar_transportista && !f.transportista_id) {
      try { f.transportista_id = (await api.post('/transportistas', { ...f.transportista, placa: f.placa })).data.id } catch { /* si ya existe se usa solo en la guía */ }
    }
    const body = { ...f, doc_sustento: f.doc_sustento.numero ? f.doc_sustento : undefined, lineas: f.lineas.map((l) => ({ ...l, cantidad: Number(l.cantidad) })) }
    const { data } = await api.post('/guias-remision', body)
    toast.ok(`Guía de remisión ${data.numero} emitida. Envíela al SRI desde Comprobantes electrónicos.`)
    form.value = null
    cargar()
    abrirPdf(`/guias-remision/${data.id}/ride`)
  } catch (e) { error.value = errorMessage(e) } finally { guardando.value = false }
}
async function anular(g) {
  const motivo = await dialogo.pedirTexto(`Motivo para anular la guía ${g.numero}:`, { titulo: 'Anulación', etiqueta: 'Motivo', peligro: true })
  if (!motivo?.trim()) return
  try {
    const { data } = await api.post(`/guias-remision/${g.id}/anular`, { motivo })
    toast.ok(data.anular_en_sri ? 'Guía anulada. Como ya estaba autorizada, anúlela también en el portal del SRI.' : 'Guía anulada.')
    cargar()
  } catch (e) { toast.error(errorMessage(e)) }
}
async function descargarXml(g) {
  const { data } = await api.get(`/guias-remision/${g.id}/xml`, { responseType: 'blob' })
  const a = document.createElement('a')
  a.href = URL.createObjectURL(data)
  a.download = `${g.clave_acceso || g.numero}.xml`
  a.click()
  URL.revokeObjectURL(a.href)
}

onMounted(async () => {
  cargar()
  buscarTransportistas()
  if (route.query.factura) {
    await nueva(Number(route.query.factura))
    router.replace({ path: route.path }) // evita reabrir al recargar
  }
})
</script>

<template>
  <section class="card flex flex-col gap-4 p-4 sm:p-5">
    <div class="flex flex-wrap items-end gap-3">
      <div class="w-full flex-1 sm:min-w-[240px]"><label for="gr-q" class="label">Buscar</label><input id="gr-q" v-model="q" class="input" placeholder="N° de guía, destinatario, transportista, placa o factura" /></div>
      <button data-atajo="nuevo" type="button" class="btn-primary h-11 w-full sm:w-auto" @click="nueva()"><Icon name="plus" :size="18" /> Nueva guía de remisión</button>
    </div>
    <p class="text-sm text-muted">Para una venta, también puede crearla desde el detalle de la factura en Ventas y facturación. Se envían al SRI desde Comprobantes electrónicos.</p>

    <div class="overflow-x-auto">
      <table class="w-full min-w-[760px] border-collapse text-sm">
        <thead class="bg-canvas"><tr><th class="th">Guía</th><th class="th">Fecha</th><th class="th">Destinatario</th><th class="th">Transporte</th><th class="th">Motivo</th><th class="th">SRI</th><th class="th"><span class="sr-only">Acciones</span></th></tr></thead>
        <tbody>
          <tr v-if="!items.length"><td colspan="7" class="td py-10 text-center text-muted">Aún no hay guías de remisión.</td></tr>
          <tr v-for="g in items" :key="g.id">
            <td class="td num font-medium">{{ g.numero }}<div v-if="g.doc_sustento_numero" class="text-xs font-normal text-muted">Fact. {{ g.doc_sustento_numero }}</div></td>
            <td class="td">{{ fmtDateTime(g.fecha_emision) }}</td>
            <td class="td font-medium">{{ g.dest_razon_social }}</td>
            <td class="td"><div>{{ g.transp_razon_social }}</div><div class="num text-xs text-muted">{{ g.placa }}</div></td>
            <td class="td">{{ g.motivo_traslado }}</td>
            <td class="td"><span v-if="g.estado === 'ANULADA'" class="badge bg-bad-tint text-bad-ink">Anulada</span><span v-else-if="g.estado_sri" class="badge" :class="estado[g.estado_sri]?.[1]">{{ estado[g.estado_sri]?.[0] ?? g.estado_sri }}</span></td>
            <td class="td whitespace-nowrap text-right">
              <button type="button" class="btn-outline h-9 px-3" @click="abrirPdf(`/guias-remision/${g.id}/ride`)"><Icon name="download" :size="16" /> RIDE</button>
              <button type="button" class="btn-ghost h-9 px-3" @click="descargarXml(g)">XML</button>
              <button v-if="g.estado === 'EMITIDA'" type="button" class="btn-ghost h-9 px-3 text-bad-ink" @click="anular(g)">Anular</button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <div class="flex items-center justify-between text-sm text-muted">
      <span>{{ total }} guías</span>
      <div class="flex gap-2">
        <button type="button" class="btn-outline h-9 px-3" :disabled="page <= 1" @click="page--">Anterior</button>
        <button type="button" class="btn-outline h-9 px-3" :disabled="page * limit >= total" @click="page++">Siguiente</button>
      </div>
    </div>
  </section>

  <DrawerDialog v-if="form" title="Nueva guía de remisión" width="760px" @close="form = null">
    <form id="form-gr" class="flex flex-col gap-6" @submit.prevent="guardar">
      <div role="alert" v-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink">{{ error }}</div>
      <fieldset>
        <legend class="mb-2 text-base font-bold">Factura de venta</legend>
        <div v-if="form.venta_id" class="flex flex-wrap items-center justify-between gap-3 rounded-ctl border border-line p-3">
          <span class="text-sm"><span class="num font-semibold">{{ form.doc_sustento.numero }}</span> · {{ form.destinatario.razon_social }}<span class="block text-xs text-muted">Se cargaron los productos vendidos; quite o ajuste lo que no viaja en esta guía.</span></span>
          <span class="flex gap-2"><button type="button" class="btn-outline h-9 px-3" @click="abrirFacturas">Cambiar</button><button type="button" class="btn-ghost h-9 px-3" @click="quitarFactura">Quitar</button></span>
        </div>
        <div v-else class="flex flex-wrap items-center gap-3">
          <button type="button" class="btn-outline" @click="abrirFacturas"><Icon name="factura" :size="16" /> Seleccionar factura de venta</button>
          <span class="text-xs text-muted">Para guías por venta. Sin factura: traslados entre establecimientos u otros motivos.</span>
        </div>
      </fieldset>

      <fieldset class="grid gap-3 sm:grid-cols-2">
        <legend class="mb-2 text-base font-bold">Traslado</legend>
        <div class="sm:col-span-2"><label for="gr-dp" class="label">Punto de partida</label><input id="gr-dp" v-model="form.dir_partida" class="input" maxlength="300" required /></div>
        <div><label for="gr-mo" class="label">Motivo del traslado</label><input id="gr-mo" v-model="form.motivo_traslado" class="input" list="gr-motivos" maxlength="300" required /><datalist id="gr-motivos"><option v-for="m in motivos" :key="m" :value="m" /></datalist></div>
        <div><label for="gr-ru" class="label">Ruta (opcional)</label><input id="gr-ru" v-model="form.ruta" class="input" maxlength="300" placeholder="Guayaquil - Quito" /></div>
        <div><label for="gr-fi" class="label">Inicio del transporte</label><input id="gr-fi" v-model="form.fecha_ini_transporte" type="date" :min="hoy" class="input" required /></div>
        <div><label for="gr-ff" class="label">Fin del transporte</label><input id="gr-ff" v-model="form.fecha_fin_transporte" type="date" :min="form.fecha_ini_transporte" class="input" required /></div>
      </fieldset>

      <fieldset class="grid gap-3 sm:grid-cols-2">
        <legend class="mb-2 text-base font-bold">Transportista</legend>
        <div v-if="transportistas.length" class="sm:col-span-2"><label for="gr-tr" class="label">Transportistas guardados</label>
          <select id="gr-tr" class="input" @change="elegirTransportista($event.target.value)"><option value="">Seleccione o ingrese uno nuevo…</option><option v-for="x in transportistas" :key="x.id" :value="x.id">{{ x.razon_social }} · {{ x.identificacion }}</option></select></div>
        <div class="sm:col-span-2">
          <IdentificacionPersona
            id="gr-ti" v-model:identificacion="form.transportista.identificacion" v-model:tipo="form.transportista.tipo_identificacion" v-model:nombre="form.transportista.razon_social"
            etiqueta="Cédula del transportista" :locales="transportistas" @encontrado="alEncontrarTransportista"
          />
        </div>
        <div><label for="gr-pl" class="label">Placa del vehículo</label><input id="gr-pl" v-model="form.placa" class="input num uppercase" maxlength="20" required /></div>
        <label v-if="!form.transportista_id" class="flex items-end gap-2 pb-2 text-sm"><input v-model="form.guardar_transportista" type="checkbox" class="size-[18px] accent-brand" /> Guardar transportista para próximas guías</label>
      </fieldset>

      <fieldset class="grid gap-3 sm:grid-cols-2">
        <legend class="mb-2 text-base font-bold">Destinatario</legend>
        <div class="sm:col-span-2">
          <IdentificacionPersona
            id="gr-di" v-model:identificacion="form.destinatario.identificacion" v-model:tipo="form.destinatario.tipo_identificacion" v-model:nombre="form.destinatario.razon_social"
            v-model:direccion="form.destinatario.direccion" :con-direccion="true" etiqueta="Cédula o RUC del destinatario"
          />
        </div>
        <div><label for="gr-ce" class="label">Código de establecimiento de destino (opcional)</label><input id="gr-ce" v-model="form.cod_estab_destino" class="input num" maxlength="3" inputmode="numeric" placeholder="001" /></div>
      </fieldset>

      <fieldset class="grid gap-3 sm:grid-cols-2">
        <legend class="mb-2 text-base font-bold">Documento de sustento (opcional)</legend>
        <div><label for="gr-sn" class="label">Factura N°</label><input id="gr-sn" v-model="form.doc_sustento.numero" class="input num" placeholder="001-001-000000123" :disabled="!!form.venta_id" /></div>
        <div><label for="gr-sf" class="label">Fecha de emisión</label><input id="gr-sf" v-model="form.doc_sustento.fecha" type="date" class="input" :disabled="!!form.venta_id" /></div>
        <div class="sm:col-span-2"><label for="gr-sa" class="label">N° de autorización</label><input id="gr-sa" v-model="form.doc_sustento.autorizacion" class="input num" maxlength="49" :disabled="!!form.venta_id" /></div>
      </fieldset>

      <fieldset>
        <legend class="mb-2 text-base font-bold">Productos a trasladar</legend>
        <ul class="flex flex-col gap-2">
          <li v-for="(l, i) in form.lineas" :key="i" class="grid items-end gap-2 sm:grid-cols-[120px_minmax(0,1fr)_100px_auto]">
            <div><label :for="`gr-lc${i}`" class="label">Código</label><input :id="`gr-lc${i}`" v-model="l.codigo" class="input num" maxlength="25" :disabled="porVenta" /></div>
            <div><label :for="`gr-ld${i}`" class="label">Descripción</label><input :id="`gr-ld${i}`" v-model="l.descripcion" class="input" maxlength="300" :disabled="porVenta" required /></div>
            <div><label :for="`gr-lq${i}`" class="label">Cantidad</label><input :id="`gr-lq${i}`" v-model="l.cantidad" type="number" min="0" :max="porVenta ? l.disponible : undefined" step="any" class="input num text-right" :aria-invalid="excede(l)" required />
              <span v-if="porVenta" class="mt-0.5 block text-right text-[11px]" :class="excede(l) ? 'font-semibold text-bad-ink' : 'text-muted'">Vendidas {{ Number(l.vendida) }}<template v-if="l.guiada > 0"> · enviadas {{ Number(l.guiada) }}</template> · máx. {{ Number(l.disponible) }}</span></div>
            <button v-if="form.lineas.length > 1" type="button" class="btn-ghost h-11 text-bad-ink" aria-label="Quitar línea" @click="form.lineas.splice(i, 1)"><Icon name="trash" :size="16" /></button>
          </li>
        </ul>
        <button v-if="!porVenta" type="button" class="btn-outline mt-3" @click="form.lineas.push({ producto_id: null, codigo: '', descripcion: '', cantidad: 1 })"><Icon name="plus" :size="16" /> Agregar línea</button>
      </fieldset>
    </form>
    <template #footer>
      <button type="button" class="btn-ghost" @click="form = null">Cancelar</button>
      <button type="submit" form="form-gr" class="btn-primary" :disabled="!valido || guardando">{{ guardando ? 'Emitiendo…' : 'Emitir guía de remisión' }}</button>
    </template>
  </DrawerDialog>

  <ModalDialog v-if="eligiendoFactura" title="Factura de venta" width="640px" @close="eligiendoFactura = false">
    <label for="gr-f" class="label">Buscar por N° de factura, cliente o cédula/RUC</label>
    <input id="gr-f" v-model="qf" class="input" autofocus autocomplete="off" />
    <p v-if="buscandoF && !facturas.length" class="py-6 text-center text-sm text-muted">Buscando…</p>
    <p v-else-if="!facturas.length" class="py-6 text-center text-sm text-muted">No hay facturas emitidas que coincidan.</p>
    <ul v-else class="mt-3 divide-y divide-line rounded-ctl border border-line">
      <li v-for="v in facturas" :key="v.id">
        <button type="button" class="flex w-full cursor-pointer items-center justify-between gap-3 px-4 py-3 text-left hover:bg-canvas" @click="cargarFactura(v)">
          <span class="min-w-0"><span class="num block font-medium">{{ v.numero }}</span><span class="block break-words text-sm">{{ v.cliente }} <span class="num text-xs text-muted">{{ v.identificacion }}</span></span></span>
          <span class="shrink-0 text-xs text-muted">{{ fmtDateTime(v.fecha_emision) }}</span>
        </button>
      </li>
    </ul>
  </ModalDialog>
</template>
