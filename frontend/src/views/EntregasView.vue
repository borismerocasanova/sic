<script setup>
import { onMounted, ref, watch } from 'vue'
import { api, errorMessage } from '../lib/api'
import { ESTADOS_INSTALACION, iso } from '../lib/entregas'
import { fmtDateTime, fmtMoney } from '../lib/format'
import { useToast } from '../stores/toast'

/** Ventas emitidas y el estado de su entrega. Al buscar no se limita por fecha (sirve para ubicar una serie por garantía). */
const toast = useToast()
const items = ref([])
const total = ref(0)
const page = ref(1)
const limit = 20
const vista = ref('pendientes')
const hace30 = new Date(); hace30.setDate(hace30.getDate() - 30)
const desde = ref(iso(hace30))
const hasta = ref(iso())
const q = ref('')
const cargando = ref(true)
const VISTAS = [['pendientes', 'Por entregar'], ['por_agendar', 'Instalación por agendar'], ['entregadas', 'Entregadas'], ['todas', 'Todas']]
let consulta = 0

async function cargar() {
  const actual = ++consulta
  cargando.value = true
  try {
    const { data } = await api.get('/entregas', { params: { page: page.value, limit, vista: vista.value, desde: desde.value || undefined, hasta: hasta.value || undefined, q: q.value.trim() || undefined } })
    if (actual !== consulta) return
    items.value = data.items
    total.value = data.total
  } catch (e) { toast.error(errorMessage(e)) } finally { if (actual === consulta) cargando.value = false }
}
onMounted(cargar)
let espera
watch(q, () => { clearTimeout(espera); espera = setTimeout(() => { page.value = 1; cargar() }, 300) })
watch([vista, desde, hasta], () => { page.value = 1; cargar() })
watch(page, cargar)

const instalacion = (x) => {
  if (!x.instalacion) return null
  const [estado, inicio, ...nombre] = x.instalacion.split('|')
  return { estado, inicio, instalador: nombre.join('|') }
}
</script>

<template>
  <section class="flex flex-col gap-4">
    <div class="flex flex-wrap items-end gap-3">
      <div class="w-full flex-1 sm:min-w-[240px]"><label for="en-q" class="label">Buscar</label><input id="en-q" v-model="q" class="input" placeholder="N.º de venta, cliente, cédula o número de serie" /></div>
      <div><label for="en-d" class="label">Desde</label><input id="en-d" v-model="desde" type="date" class="input" :disabled="!!q.trim()" /></div>
      <div><label for="en-h" class="label">Hasta</label><input id="en-h" v-model="hasta" type="date" class="input" :disabled="!!q.trim()" /></div>
      <RouterLink to="/instalaciones" class="btn-outline h-11">Agenda de instalaciones</RouterLink>
    </div>
    <div class="flex flex-wrap gap-2" role="radiogroup" aria-label="Mostrar">
      <button v-for="[v, n] in VISTAS" :key="v" type="button" role="radio" :aria-checked="vista === v" class="cursor-pointer rounded-full border px-4 py-1.5 text-sm font-semibold" :class="vista === v ? 'border-brand bg-brand text-white' : 'border-line text-ink-2'" @click="vista = v">{{ n }}</button>
    </div>

    <div class="card overflow-x-auto">
      <table class="w-full min-w-[820px] border-collapse text-sm">
        <thead class="bg-canvas"><tr><th class="th">Venta</th><th class="th">Cliente</th><th class="th text-right">Total</th><th class="th">Entrega</th><th class="th">Instalación</th><th class="th"><span class="sr-only">Acciones</span></th></tr></thead>
        <tbody>
          <tr v-if="!items.length"><td colspan="6" class="td py-10 text-center text-muted">{{ cargando ? 'Cargando…' : q.trim() ? 'Sin resultados en esta vista. Pruebe con «Todas».' : 'No hay ventas en esta vista para esas fechas.' }}</td></tr>
          <tr v-for="x in items" :key="x.venta_id" class="hover:bg-canvas">
            <td class="td"><span class="num font-medium">{{ x.numero }}</span><div class="text-xs text-muted">{{ x.tipo_comprobante === 'NV' ? 'Nota de venta · ' : '' }}{{ fmtDateTime(x.fecha_emision) }}</div></td>
            <td class="td">{{ x.cliente }}<div class="num text-xs text-muted">{{ x.identificacion }}</div></td>
            <td class="td num text-right">{{ fmtMoney(x.importe_total) }}</td>
            <td class="td"><span class="badge" :class="x.entrega_estado === 'ENTREGADA' ? 'bg-ok-tint text-ok-ink' : x.entrega_estado ? 'bg-warn-tint text-warn-ink' : 'bg-canvas text-muted'">{{ x.entrega_estado === 'ENTREGADA' ? 'Entregada' : x.entrega_estado ? 'En proceso' : 'Pendiente' }}</span></td>
            <td class="td">
              <template v-if="instalacion(x)"><span class="badge" :class="ESTADOS_INSTALACION[instalacion(x).estado][1]">{{ ESTADOS_INSTALACION[instalacion(x).estado][0] }}</span><div class="text-xs text-muted">{{ fmtDateTime(instalacion(x).inicio) }} · {{ instalacion(x).instalador }}</div></template>
              <span v-else-if="x.sin_agendar == 1" class="badge bg-bad-tint text-bad-ink">Por agendar</span><span v-else class="text-muted">—</span>
            </td>
            <td class="td text-right"><RouterLink :to="`/entregas/${x.venta_id}`" class="btn-outline h-9 px-3">{{ x.entrega_estado === 'ENTREGADA' ? 'Ver' : 'Gestionar' }}</RouterLink></td>
          </tr>
        </tbody>
      </table>
    </div>
    <div class="flex items-center justify-between text-sm text-muted"><span>{{ total }} venta(s)</span><div class="flex gap-2"><button type="button" class="btn-outline h-9 px-3" :disabled="page <= 1" @click="page--">Anterior</button><button type="button" class="btn-outline h-9 px-3" :disabled="page * limit >= total" @click="page++">Siguiente</button></div></div>
  </section>
</template>
