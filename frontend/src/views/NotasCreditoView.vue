<script setup>
import { onMounted, ref, watch } from 'vue'
import Icon from '../components/Icon.vue'
import ModalDialog from '../components/ModalDialog.vue'
import NotaCreditoModal from '../components/NotaCreditoModal.vue'
import { api } from '../lib/api'
import { abrirRideNota } from '../lib/documentos'
import { errorMessage } from '../lib/api'
import { fmtDateTime, fmtMoney } from '../lib/format'
import { useToast } from '../stores/toast'

const items = ref([])
const total = ref(0)
const page = ref(1)
const limit = 20
const q = ref('')
const toast = useToast()

// ---- Nueva nota: se busca la factura autorizada y se abre el formulario de la nota
const eligiendo = ref(false)
const qf = ref('')
const facturas = ref([])
const buscandoF = ref(false)
const ventaId = ref(null)
async function buscarFacturas() {
  buscandoF.value = true
  try { facturas.value = (await api.get('/ventas', { params: { para_nc: 1, q: qf.value.trim() || undefined, limit: 10 } })).data.items } catch (e) { toast.error(errorMessage(e)) } finally { buscandoF.value = false }
}
function nueva() { qf.value = ''; eligiendo.value = true; buscarFacturas() }
let tf
watch(qf, () => { clearTimeout(tf); tf = setTimeout(buscarFacturas, 250) })
const elegir = (f) => { ventaId.value = f.id; eligiendo.value = false }
function emitida(n) {
  ventaId.value = null
  toast.ok(`Nota de crédito ${n.numero} emitida por ${fmtMoney(n.importe_total)}. Envíela al SRI desde Comprobantes electrónicos.`)
  cargar()
}

async function cargar() {
  const { data } = await api.get('/notas-credito', { params: { page: page.value, limit, q: q.value || undefined } })
  items.value = data.items
  total.value = data.total
}
onMounted(cargar)
let t
watch(q, () => { page.value = 1; clearTimeout(t); t = setTimeout(cargar, 300) })
watch(page, cargar)

const estado = {
  PENDIENTE: ['Por enviar', 'bg-warn-tint text-warn-ink'], FIRMADO: ['Firmada', 'bg-warn-tint text-warn-ink'], RECIBIDO: ['En el SRI', 'bg-accent-tint text-accent-ink'],
  AUTORIZADO: ['Autorizada', 'bg-ok-tint text-ok-ink'], NO_AUTORIZADO: ['No autorizada', 'bg-bad-tint text-bad-ink'], DEVUELTO: ['Devuelta', 'bg-bad-tint text-bad-ink'], ERROR: ['Error', 'bg-bad-tint text-bad-ink'],
}
async function descargarXml(n) {
  const { data } = await api.get(`/notas-credito/${n.id}/xml`, { responseType: 'blob' })
  const a = document.createElement('a')
  a.href = URL.createObjectURL(data)
  a.download = `${n.clave_acceso || n.numero}.xml`
  a.click()
  URL.revokeObjectURL(a.href)
}
</script>

<template>
  <section class="card flex flex-col gap-4 p-4 sm:p-5">
    <div class="flex flex-wrap items-end gap-3">
      <div class="w-full flex-1 sm:min-w-[240px]"><label for="nc-q" class="label">Buscar</label><input id="nc-q" v-model="q" class="input" placeholder="N° de nota, factura, cliente o cédula/RUC" /></div>
      <button data-atajo="nuevo" type="button" class="btn-primary h-11 w-full sm:w-auto" @click="nueva"><Icon name="plus" :size="18" /> Nueva nota de crédito</button>
    </div>
    <p class="text-sm text-muted">También puede emitirla desde el detalle de una factura en Ventas y facturación. Se envían al SRI desde Comprobantes electrónicos.</p>

    <div class="overflow-x-auto">
      <table class="w-full min-w-[820px] border-collapse text-sm">
        <thead class="bg-canvas"><tr><th class="th">Nota</th><th class="th">Fecha</th><th class="th">Factura</th><th class="th">Cliente</th><th class="th">Tipo / motivo</th><th class="th text-right">Total</th><th class="th">SRI</th><th class="th"><span class="sr-only">Acciones</span></th></tr></thead>
        <tbody>
          <tr v-if="!items.length"><td colspan="8" class="td py-10 text-center text-muted">Aún no hay notas de crédito.</td></tr>
          <tr v-for="n in items" :key="n.id">
            <td class="td num font-medium">{{ n.numero }}</td>
            <td class="td">{{ fmtDateTime(n.fecha_emision) }}</td>
            <td class="td num">{{ n.factura }}</td>
            <td class="td"><div class="font-medium">{{ n.cliente }}</div><div class="num text-xs text-muted">{{ n.identificacion }}</div></td>
            <td class="td"><span class="badge bg-brand-tint text-brand-deep">{{ n.tipo === 'VALOR' ? 'Por valor' : 'Productos' }}</span><div class="mt-0.5 max-w-xs break-words text-xs text-muted">{{ n.motivo }}</div></td>
            <td class="td num text-right">{{ fmtMoney(n.importe_total) }}</td>
            <td class="td"><span v-if="n.estado_sri" class="badge" :class="estado[n.estado_sri]?.[1]">{{ estado[n.estado_sri]?.[0] ?? n.estado_sri }}</span></td>
            <td class="td whitespace-nowrap text-right">
              <button type="button" class="btn-outline h-9 px-3" @click="abrirRideNota(n.id)"><Icon name="download" :size="16" /> RIDE</button>
              <button type="button" class="btn-ghost h-9 px-3" @click="descargarXml(n)">XML</button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <div class="flex items-center justify-between text-sm text-muted">
      <span>{{ total }} notas</span>
      <div class="flex gap-2">
        <button type="button" class="btn-outline h-9 px-3" :disabled="page <= 1" @click="page--">Anterior</button>
        <button type="button" class="btn-outline h-9 px-3" :disabled="page * limit >= total" @click="page++">Siguiente</button>
      </div>
    </div>
  </section>

  <ModalDialog v-if="eligiendo" title="Seleccione la factura" width="640px" @close="eligiendo = false">
    <label for="nc-f" class="label">Buscar por N° de factura, cliente o cédula/RUC</label>
    <input id="nc-f" v-model="qf" class="input" autofocus autocomplete="off" />
    <p class="mt-2 text-xs text-muted">Solo facturas autorizadas por el SRI, de clientes identificados.</p>
    <p v-if="buscandoF && !facturas.length" class="py-6 text-center text-sm text-muted">Buscando…</p>
    <p v-else-if="!facturas.length" class="py-6 text-center text-sm text-muted">No hay facturas autorizadas que coincidan.</p>
    <ul v-else class="mt-3 divide-y divide-line rounded-ctl border border-line">
      <li v-for="f in facturas" :key="f.id">
        <button type="button" class="flex w-full cursor-pointer items-center justify-between gap-3 px-4 py-3 text-left hover:bg-canvas" @click="elegir(f)">
          <span class="min-w-0"><span class="num block font-medium">{{ f.numero }}</span><span class="block break-words text-sm">{{ f.cliente }} <span class="num text-xs text-muted">{{ f.identificacion }}</span></span></span>
          <span class="shrink-0 text-right"><span class="num block font-medium">{{ fmtMoney(f.importe_total) }}</span><span class="block text-xs text-muted">{{ fmtDateTime(f.fecha_emision) }}</span></span>
        </button>
      </li>
    </ul>
  </ModalDialog>

  <NotaCreditoModal v-if="ventaId" :venta-id="ventaId" @close="ventaId = null" @emitida="emitida" />
</template>
