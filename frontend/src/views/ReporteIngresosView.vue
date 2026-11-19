<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import FiltrosDrawer from '../components/FiltrosDrawer.vue'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { descargarCsv } from '../lib/documentos'
import { fmtMoney, fmtPeriodo } from '../lib/format'
import { useToast } from '../stores/toast'

const toast = useToast()
const hoy = new Date().toISOString().slice(0, 10)
const f = ref({ desde: hoy.slice(0, 8) + '01', hasta: hoy, origen: '', forma: '', establecimiento_id: '' })
const vacio = { ...f.value }
const data = ref(null)
const cat = ref({ formas_pago: [], establecimientos: [] })
const page = ref(1)
const vista = ref('resumen')
const verAgencias = computed(() => (cat.value.establecimientos?.length ?? 0) > 1)

const params = () => Object.fromEntries(Object.entries(f.value).filter(([, v]) => v !== ''))
async function cargar() {
  try { data.value = (await api.get('/caja/ingresos', { params: { ...params(), page: page.value, limit: 50 } })).data } catch (e) { toast.error(errorMessage(e)) }
}
let t
watch(f, () => { page.value = 1; clearTimeout(t); t = setTimeout(cargar, 250) }, { deep: true })
onMounted(async () => { cat.value = (await api.get('/catalogos')).data; cargar() })

const paginas = computed(() => Math.max(1, Math.ceil((data.value?.total ?? 0) / 50)))
const origenes = computed(() => data.value?.origenes ?? {})
const formasUsadas = computed(() => (data.value?.por.forma ?? []))
const celda = (o, forma) => Number(data.value?.cruce.find((c) => c.origen === o && c.forma === forma)?.total ?? 0)
const totalOrigen = (o) => Number(data.value?.por.origen.find((x) => x.clave === o)?.total ?? 0)
const describir = (k, v) => ({
  desde: fmtPeriodo(f.value.desde, f.value.hasta), hasta: null,
  origen: origenes.value[v], forma: cat.value.formas_pago.find((x) => x.codigo === v)?.nombre,
  establecimiento_id: cat.value.establecimientos.find((a) => a.id == v)?.nombre,
}[k] ?? null)
const pct = (v) => (data.value?.totales.total ? `${((Number(v) / data.value.totales.total) * 100).toFixed(1)}%` : '')
</script>

<template>
  <section class="flex flex-col gap-4">
    <FiltrosDrawer v-model="f" :defaults="vacio" :describir="describir" :fijos="['desde']">
      <template #default="{ f: x }">
        <div class="grid grid-cols-2 gap-3"><div><label for="ri-d" class="label">Desde</label><input id="ri-d" v-model="x.desde" type="date" class="input" /></div><div><label for="ri-h" class="label">Hasta</label><input id="ri-h" v-model="x.hasta" type="date" class="input" /></div></div>
        <div><label for="ri-o" class="label">Origen</label><select id="ri-o" v-model="x.origen" class="input"><option value="">Todos</option><option v-for="(n, k) in origenes" :key="k" :value="k">{{ n }}</option></select></div>
        <div><label for="ri-f" class="label">Forma de pago</label><select id="ri-f" v-model="x.forma" class="input"><option value="">Todas</option><option v-for="y in cat.formas_pago" :key="y.codigo" :value="y.codigo">{{ y.nombre }}</option></select></div>
        <div v-if="verAgencias"><label for="ri-a" class="label">Agencia</label><select id="ri-a" v-model="x.establecimiento_id" class="input"><option value="">Todas</option><option v-for="a in cat.establecimientos" :key="a.id" :value="a.id">{{ a.codigo }} · {{ a.nombre }}</option></select></div>
      </template>
      <template #acciones><button type="button" class="btn-outline h-10 px-3" :disabled="!data?.items.length" aria-label="Exportar CSV" @click="descargarCsv('/caja/ingresos', params(), `ingresos-${f.desde}-${f.hasta}`)"><Icon name="download" :size="16" /> <span class="max-sm:hidden">CSV</span></button></template>
    </FiltrosDrawer>

    <div v-if="data" class="grid grid-cols-2 gap-3 lg:grid-cols-5">
      <div class="card col-span-2 p-4 lg:col-span-1"><p class="text-xs text-muted">Total recibido</p><p class="num text-2xl font-medium">{{ fmtMoney(data.totales.total) }}</p><p class="text-xs text-muted">{{ data.totales.pagos }} pago(s)</p></div>
      <div v-for="(n, k) in origenes" :key="k" class="card p-4"><p class="text-xs text-muted">{{ n }}</p><p class="num text-xl font-medium" :class="totalOrigen(k) ? '' : 'text-muted'">{{ fmtMoney(totalOrigen(k)) }}</p><p class="num text-xs text-muted">{{ pct(totalOrigen(k)) }}</p></div>
      <div class="card p-4"><p class="text-xs text-muted">Efectivo / otras formas</p><p class="num text-sm font-medium">{{ fmtMoney(data.totales.efectivo) }}</p><p class="num text-sm text-muted">{{ fmtMoney(data.totales.otras_formas) }}</p></div>
    </div>

    <div class="flex gap-2" role="tablist">
      <button type="button" role="tab" :aria-selected="vista === 'resumen'" :class="vista === 'resumen' ? 'btn-primary' : 'btn-outline'" @click="vista = 'resumen'">Resumen</button>
      <button type="button" role="tab" :aria-selected="vista === 'detalle'" :class="vista === 'detalle' ? 'btn-primary' : 'btn-outline'" @click="vista = 'detalle'">Detalle de pagos</button>
    </div>

    <template v-if="data && vista === 'resumen'">
      <div class="card overflow-x-auto p-4 sm:p-5">
        <h2 class="text-base font-bold">Origen por forma de pago</h2>
        <p v-if="!formasUsadas.length" class="py-4 text-sm text-muted">No hay ingresos en el período.</p>
        <table v-else class="mt-2 w-full min-w-[520px] text-sm">
          <thead><tr class="text-left text-xs text-muted"><th class="py-2 pr-3">Forma de pago</th><th v-for="(n, k) in origenes" :key="k" class="pr-3 text-right">{{ n }}</th><th class="text-right">Total</th></tr></thead>
          <tbody class="divide-y divide-line">
            <tr v-for="x in formasUsadas" :key="x.clave"><td class="py-2 pr-3">{{ x.forma_pago }}</td><td v-for="(n, k) in origenes" :key="k" class="num pr-3 text-right" :class="celda(k, x.clave) ? '' : 'text-muted'">{{ celda(k, x.clave) ? fmtMoney(celda(k, x.clave)) : '—' }}</td><td class="num text-right font-medium">{{ fmtMoney(x.total) }}</td></tr>
          </tbody>
          <tfoot><tr class="border-t border-line font-semibold"><td class="py-2 pr-3">Total</td><td v-for="(n, k) in origenes" :key="k" class="num pr-3 text-right">{{ fmtMoney(totalOrigen(k)) }}</td><td class="num text-right">{{ fmtMoney(data.totales.total) }}</td></tr></tfoot>
        </table>
      </div>

      <div class="grid gap-4 lg:grid-cols-2">
        <div class="card p-4 sm:p-5">
          <h2 class="text-base font-bold">Por día</h2>
          <p v-if="!data.por.dia.length" class="py-4 text-sm text-muted">Sin movimientos.</p>
          <ul v-else class="mt-2 max-h-80 divide-y divide-line overflow-auto text-sm"><li v-for="d in data.por.dia" :key="d.clave" class="flex justify-between py-1.5"><span>{{ d.clave }} <span class="text-xs text-muted">{{ d.n }} pago(s)</span></span><span class="num font-medium">{{ fmtMoney(d.total) }}</span></li></ul>
        </div>
        <div class="card p-4 sm:p-5">
          <h2 class="text-base font-bold">Por cajero</h2>
          <ul class="mt-2 divide-y divide-line text-sm"><li v-for="c in data.por.cajero" :key="c.clave" class="flex justify-between py-1.5"><span>{{ c.cajero || 'Sin usuario' }} <span class="text-xs text-muted">{{ c.n }} pago(s)</span></span><span class="num font-medium">{{ fmtMoney(c.total) }}</span></li></ul>
          <template v-if="data.por.agencia.length > 1">
            <h2 class="mt-4 text-base font-bold">Por agencia</h2>
            <ul class="mt-2 divide-y divide-line text-sm"><li v-for="a in data.por.agencia" :key="a.clave" class="flex justify-between py-1.5"><span>{{ a.agencia || 'Sin agencia' }}</span><span class="num font-medium">{{ fmtMoney(a.total) }}</span></li></ul>
          </template>
        </div>
      </div>
      <p class="text-xs text-muted">Incluye solo dinero recibido: no cuenta lo vendido a crédito ni los pagos hechos con saldo de un plan (ya contados como abonos). Los abonos de planes se muestran netos de devoluciones; las facturas y cobros anulados no entran. No descuenta las devoluciones en efectivo de notas de crédito.</p>
    </template>

    <div v-if="data && vista === 'detalle'" class="card p-4 sm:p-5">
      <p v-if="!data.items.length" class="py-8 text-center text-sm text-muted">No hay pagos en el período.</p>
      <div v-else class="overflow-x-auto">
        <table class="w-full min-w-[760px] text-sm">
          <thead><tr class="text-left text-xs text-muted"><th class="py-2 pr-3">Fecha</th><th class="pr-3">Origen</th><th class="pr-3">Referencia</th><th class="pr-3">Cliente</th><th class="pr-3">Forma de pago</th><th class="pr-3 text-right">Monto</th><th class="pr-3">Cajero</th></tr></thead>
          <tbody class="divide-y divide-line">
            <tr v-for="i in data.items" :key="i.origen + i.origen_id">
              <td class="py-2 pr-3 whitespace-nowrap">{{ i.fecha }}</td><td class="pr-3">{{ origenes[i.origen] }}</td><td class="num pr-3">{{ i.referencia }}</td><td class="pr-3">{{ i.cliente }}</td>
              <td class="pr-3">{{ i.forma_pago }}<span v-if="i.documento" class="num block text-xs text-muted">{{ i.documento }}</span></td>
              <td class="num pr-3 text-right" :class="Number(i.monto) < 0 ? 'text-bad-ink' : ''">{{ fmtMoney(i.monto) }}</td><td class="pr-3">{{ i.cajero }}</td>
            </tr>
          </tbody>
        </table>
        <div class="mt-3 flex items-center justify-between text-sm text-muted">
          <span>{{ data.total }} pago(s)</span>
          <span class="flex items-center gap-2"><button type="button" class="btn-outline h-8 px-3" :disabled="page <= 1" @click="page--; cargar()">Anterior</button>{{ page }} / {{ paginas }}<button type="button" class="btn-outline h-8 px-3" :disabled="page >= paginas" @click="page++; cargar()">Siguiente</button></span>
        </div>
      </div>
    </div>
  </section>
</template>
