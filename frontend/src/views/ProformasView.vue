<script setup>
import { onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { abrirProformaPdf } from '../lib/documentos'
import { fmtMoney } from '../lib/format'
import { useToast } from '../stores/toast'
import { useDialogo } from '../stores/dialogo'
import { useAuth } from '../stores/auth'

const toast = useToast()
const dialogo = useDialogo()
const auth = useAuth()
const router = useRouter()
const items = ref([])
const total = ref(0)
const page = ref(1)
const limit = 20
const q = ref('')
const estado = ref('')

async function cargar() {
  const { data } = await api.get('/proformas', { params: { page: page.value, limit, q: q.value || undefined, estado: estado.value || undefined } })
  items.value = data.items
  total.value = data.total
}
onMounted(cargar)
let t
watch([q, estado], () => { page.value = 1; clearTimeout(t); t = setTimeout(cargar, 250) })
watch(page, cargar)

const fecha = (d) => new Date(d + 'T00:00:00').toLocaleDateString('es-EC', { day: '2-digit', month: 'short', year: 'numeric' })
const badge = (p) => {
  if (p.estado === 'CON_ORDEN') return [`Orden ${p.orden_numero}`, 'bg-accent-tint text-accent-ink']
  if (p.estado === 'CONVERTIDA') return ['Facturada', 'bg-ok-tint text-ok-ink']
  if (p.estado === 'ANULADA') return ['Anulada', 'bg-bad-tint text-bad-ink']
  return p.vencida == 1 ? ['Vencida', 'bg-warn-tint text-warn-ink'] : ['Abierta', 'bg-brand-tint text-brand-deep']
}
const puedeAnularOrden = () => auth.can('admin', 'supervisor')
async function generarOrden(p) {
  if (!(await dialogo.confirmar(`Se generará la orden de venta de la proforma ${p.numero}. Después de esto la proforma ya no se podrá modificar. ¿Continuar?`))) return
  try {
    const { data } = await api.post(`/proformas/${p.id}/orden`)
    toast.ok(`Orden ${data.orden_numero} generada. Ya puede facturarse en el punto de venta.`)
    cargar()
  } catch (e) { toast.error(errorMessage(e)) }
}
async function anularOrden(p) {
  if (!(await dialogo.confirmar(`¿Anular la orden ${p.orden_numero}? La proforma ${p.numero} también quedará anulada.`))) return
  try { await api.post(`/ordenes/${p.orden_id}/anular`); toast.ok('Orden anulada.'); cargar() } catch (e) { toast.error(errorMessage(e)) }
}
async function anular(p) {
  if (!(await dialogo.confirmar(`¿Anular la proforma ${p.numero}?`))) return
  try { await api.post(`/proformas/${p.id}/anular`); toast.ok('Proforma anulada.'); cargar() } catch (e) { toast.error(errorMessage(e)) }
}
</script>

<template>
  <section class="card flex flex-col gap-4 p-5">
    <div class="flex flex-wrap items-end gap-3">
      <div class="w-full flex-1 sm:min-w-[240px]"><label for="pf-q" class="label">Buscar</label><input id="pf-q" v-model="q" class="input" placeholder="N° de proforma, cliente o cédula/RUC" /></div>
      <div class="w-full sm:w-48"><label for="pf-est" class="label">Estado</label>
        <select id="pf-est" v-model="estado" class="input"><option value="">Todas</option><option value="ABIERTA">Abiertas</option><option value="VENCIDA">Vencidas</option><option value="CON_ORDEN">Con orden (por facturar)</option><option value="CONVERTIDA">Facturadas</option><option value="ANULADA">Anuladas</option></select></div>
      <button data-atajo="nuevo" type="button" class="btn-primary h-11 w-full sm:w-auto" @click="router.push('/proformas/nueva')"><Icon name="plus" :size="18" /> Nueva proforma</button>
    </div>

    <div class="hidden overflow-x-auto md:block">
      <table class="w-full min-w-[820px] border-collapse text-sm">
        <thead class="bg-canvas"><tr><th class="th">Número</th><th class="th">Fecha</th><th class="th">Válida hasta</th><th class="th">Cliente</th><th v-if="auth.can('admin', 'supervisor')" class="th">Vendedor</th><th class="th text-right">Total</th><th class="th">Estado</th><th class="th"><span class="sr-only">Acciones</span></th></tr></thead>
        <tbody>
          <tr v-if="!items.length"><td colspan="8" class="td py-10 text-center text-muted">Aún no hay proformas.</td></tr>
          <tr v-for="p in items" :key="p.id">
            <td class="td num font-medium">{{ p.numero }}<div v-if="p.orden_numero" class="text-xs font-normal text-muted">{{ p.orden_numero }}</div></td>
            <td class="td">{{ fecha(p.fecha) }}</td>
            <td class="td" :class="p.vencida == 1 ? 'font-semibold text-warn-ink' : ''">{{ fecha(p.valida_hasta) }}</td>
            <td class="td font-medium">{{ p.cliente }}</td>
            <td v-if="auth.can('admin', 'supervisor')" class="td text-muted">{{ p.vendedor }}</td>
            <td class="td num text-right">{{ fmtMoney(p.importe_total) }}</td>
            <td class="td"><span class="badge" :class="badge(p)[1]">{{ badge(p)[0] }}</span></td>
            <td class="td whitespace-nowrap text-right">
              <button type="button" class="btn-outline h-9 px-3" title="Ver PDF" @click="abrirProformaPdf(p.id)"><Icon name="download" :size="16" /> PDF</button>
              <button v-if="p.estado === 'ABIERTA' && p.vencida != 1" type="button" class="btn-primary h-9 px-3" title="Cerrar la proforma con una orden de venta" @click="generarOrden(p)"><Icon name="check" :size="16" /> Generar orden</button>
              <button v-if="p.estado === 'CON_ORDEN' && puedeAnularOrden()" type="button" class="btn-ghost h-9 px-3 text-bad-ink" @click="anularOrden(p)">Anular orden</button>
              <button v-if="p.estado === 'ABIERTA'" type="button" class="btn-ghost h-9 px-3" aria-label="Editar" @click="router.push(`/proformas/${p.id}`)"><Icon name="edit" :size="16" /></button>
              <button v-if="p.estado === 'ABIERTA'" type="button" class="btn-ghost h-9 px-3 text-bad-ink" aria-label="Anular" @click="anular(p)"><Icon name="trash" :size="16" /></button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- Celular: una tarjeta por proforma -->
    <ul class="flex flex-col gap-3 md:hidden">
      <li v-if="!items.length" class="py-8 text-center text-sm text-muted">Aún no hay proformas.</li>
      <li v-for="p in items" :key="p.id" class="rounded-ctl border border-line p-4">
        <div class="flex items-start justify-between gap-3">
          <div class="min-w-0"><p class="num font-medium">{{ p.numero }}<span v-if="p.orden_numero" class="ml-2 text-xs font-normal text-muted">{{ p.orden_numero }}</span></p>
            <p class="break-words text-sm font-semibold">{{ p.cliente }}</p></div>
          <span class="badge shrink-0" :class="badge(p)[1]">{{ badge(p)[0] }}</span>
        </div>
        <div class="mt-2 flex items-end justify-between gap-3 text-sm">
          <div class="text-muted"><p>{{ fecha(p.fecha) }}</p><p :class="p.vencida == 1 ? 'font-semibold text-warn-ink' : ''">Válida hasta {{ fecha(p.valida_hasta) }}</p></div>
          <p class="num text-lg font-medium">{{ fmtMoney(p.importe_total) }}</p>
        </div>
        <div class="mt-3 flex flex-wrap gap-2">
          <button type="button" class="btn-outline h-11 flex-1 px-3" @click="abrirProformaPdf(p.id)"><Icon name="download" :size="16" /> PDF</button>
          <button v-if="p.estado === 'ABIERTA'" type="button" class="btn-outline h-11 flex-1 px-3" @click="router.push(`/proformas/${p.id}`)"><Icon name="edit" :size="16" /> Editar</button>
          <button v-if="p.estado === 'ABIERTA' && p.vencida != 1" type="button" class="btn-primary h-11 w-full px-3" @click="generarOrden(p)"><Icon name="check" :size="16" /> Generar orden</button>
          <button v-if="p.estado === 'CON_ORDEN' && puedeAnularOrden()" type="button" class="btn-ghost h-11 px-3 text-bad-ink" @click="anularOrden(p)">Anular orden</button>
          <button v-if="p.estado === 'ABIERTA'" type="button" class="btn-ghost h-11 px-3 text-bad-ink" aria-label="Anular" @click="anular(p)"><Icon name="trash" :size="16" /></button>
        </div>
      </li>
    </ul>
    <div class="flex items-center justify-between text-sm text-muted">
      <span>{{ total }} proformas</span>
      <div class="flex gap-2">
        <button type="button" class="btn-outline h-9 px-3" :disabled="page <= 1" @click="page--">Anterior</button>
        <button type="button" class="btn-outline h-9 px-3" :disabled="page * limit >= total" @click="page++">Siguiente</button>
      </div>
    </div>
  </section>
</template>
