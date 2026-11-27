<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { api, errorMessage } from '../lib/api'
import { ESTADOS_INSTALACION, fechaLarga, hora, iso } from '../lib/entregas'
import { fmtDateTime } from '../lib/format'
import { useAuth } from '../stores/auth'
import { useToast } from '../stores/toast'

/** Agenda semanal de instalaciones, por instalador. */
const auth = useAuth()
const toast = useToast()
const lunesDe = (f) => { const d = new Date(`${f}T12:00:00`); d.setDate(d.getDate() - ((d.getDay() + 6) % 7)); return iso(d) }
const sumar = (f, n) => { const d = new Date(`${f}T12:00:00`); d.setDate(d.getDate() + n); return iso(d) }
const lunes = ref(lunesDe(iso()))
const instaladorId = ref('')
const instaladores = ref([])
const datos = ref({ instalaciones: [], ausencias: [] })
const cargando = ref(true)
let consulta = 0

async function cargar() {
  const n = ++consulta
  cargando.value = true
  try {
    const { data } = await api.get('/instalaciones', { params: { desde: lunes.value, hasta: sumar(lunes.value, 6), instalador_id: instaladorId.value || undefined } })
    if (n === consulta) datos.value = data
  } catch (e) { toast.error(errorMessage(e)) } finally { if (n === consulta) cargando.value = false }
}
onMounted(async () => {
  cargar()
  try { instaladores.value = (await api.get('/instaladores')).data.items } catch (e) { toast.error(errorMessage(e)) }
})
watch([lunes, instaladorId], cargar)

const dias = computed(() => Array.from({ length: 7 }, (_, i) => {
  const fecha = sumar(lunes.value, i)
  return { fecha, instalaciones: datos.value.instalaciones.filter((x) => x.inicio.startsWith(fecha)), ausencias: datos.value.ausencias.filter((a) => a.desde.slice(0, 10) <= fecha && a.hasta.slice(0, 10) >= fecha) }
}))
</script>

<template>
  <section class="flex flex-col gap-4">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div class="flex flex-wrap items-end gap-2">
        <button type="button" class="btn-outline h-11" @click="lunes = sumar(lunes, -7)">← Semana anterior</button>
        <button type="button" class="btn-outline h-11" @click="lunes = lunesDe(iso())">Hoy</button>
        <button type="button" class="btn-outline h-11" @click="lunes = sumar(lunes, 7)">Semana siguiente →</button>
        <div><label for="ai-f" class="label">Ir a la fecha</label><input id="ai-f" :value="lunes" type="date" class="input" @change="$event.target.value && (lunes = lunesDe($event.target.value))" /></div>
        <div><label for="ai-i" class="label">Instalador</label><select id="ai-i" v-model="instaladorId" class="input"><option value="">Todos</option><option v-for="i in instaladores" :key="i.id" :value="i.id">{{ i.nombre }}</option></select></div>
      </div>
      <div class="flex gap-2"><RouterLink to="/entregas" class="btn-outline h-11">Entregas</RouterLink><RouterLink v-if="auth.can('admin', 'supervisor')" to="/instalaciones/instaladores" class="btn-outline h-11">Instaladores y horarios</RouterLink></div>
    </div>
    <p class="text-sm text-muted" role="status">{{ cargando ? 'Cargando…' : `Semana del ${fechaLarga(lunes)} · ${datos.instalaciones.length} instalación(es)` }}</p>
    <p class="text-sm text-muted">Para agendar, abra la venta desde <RouterLink to="/entregas" class="text-brand underline">Entregas</RouterLink>.</p>

    <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-4">
      <div v-for="dia in dias" :key="dia.fecha" class="card flex flex-col gap-2 p-3" :class="dia.fecha === iso() ? 'ring-2 ring-brand' : ''">
        <h2 class="text-sm font-bold first-letter:uppercase">{{ fechaLarga(dia.fecha) }}</h2>
        <p v-for="a in dia.ausencias" :key="`a${a.id}`" class="rounded-ctl bg-canvas px-2 py-1.5 text-xs text-muted"><b>{{ a.instalador }}</b> no disponible<span v-if="a.motivo"> · {{ a.motivo }}</span><br />{{ fmtDateTime(a.desde) }} a {{ fmtDateTime(a.hasta) }}</p>
        <RouterLink v-for="x in dia.instalaciones" :key="x.id" :to="`/entregas/${x.venta_id}`" class="block rounded-ctl border border-line p-2 text-xs hover:bg-canvas" :class="x.venta_estado !== 'EMITIDA' ? 'opacity-60' : ''">
          <span class="flex items-center justify-between gap-2"><b class="num text-sm">{{ hora(x.inicio) }}–{{ hora(x.fin) }}</b><span class="badge" :class="ESTADOS_INSTALACION[x.estado][1]">{{ ESTADOS_INSTALACION[x.estado][0] }}</span></span>
          <span class="mt-1 block font-semibold">{{ x.instalador }}</span>
          <span class="block break-words">{{ x.cliente }} · <span class="num">{{ x.numero }}</span></span>
          <span class="block break-words text-muted">{{ x.direccion }}</span>
          <span v-if="x.venta_estado !== 'EMITIDA'" class="block font-semibold text-bad-ink">Venta anulada</span>
        </RouterLink>
        <p v-if="!dia.instalaciones.length" class="text-xs text-muted">Sin instalaciones.</p>
      </div>
    </div>
  </section>
</template>
