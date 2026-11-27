<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { hoy } from '../lib/pagos'
import { useAuth } from '../stores/auth'
import { useToast } from '../stores/toast'

const router = useRouter()
const toast = useToast()
const auth = useAuth()
const desde = ref(hoy())
const dias = ref(14)
const estab = ref('')
const establecimientos = ref([])
const t = ref(null)
const cargando = ref(false)

const sumar = (f, n) => { const d = new Date(`${f}T12:00:00`); d.setDate(d.getDate() + n); return d.toLocaleDateString('en-CA') }
const diff = (a, b) => Math.round((new Date(`${b}T12:00:00`) - new Date(`${a}T12:00:00`)) / 86400000)
const columnas = computed(() => Array.from({ length: dias.value }, (_, i) => sumar(desde.value, i)))
const nombreDia = (f) => new Date(`${f}T12:00:00`).toLocaleDateString('es-EC', { weekday: 'short' }).replace('.', '')
const numDia = (f) => f.slice(8)

async function cargar() {
  cargando.value = true
  try { t.value = (await api.get('/hotel/tablero', { params: { desde: desde.value, dias: dias.value, establecimiento_id: estab.value || undefined } })).data } catch (e) { toast.error(errorMessage(e)) } finally { cargando.value = false }
}
onMounted(async () => {
  establecimientos.value = ((await api.get('/catalogos')).data.establecimientos ?? [])
  cargar()
})
watch([desde, dias, estab], cargar)

const barras = (hid) => (t.value?.reservas ?? []).filter((r) => r.habitacion_id == hid).map((r) => {
  const ini = Math.max(0, diff(desde.value, r.fecha_entrada))
  const fin = Math.min(dias.value, diff(desde.value, r.fecha_salida))
  return { ...r, col: ini + 1, span: Math.max(1, fin - ini) }
})
const estadoClase = { OCUPADA: 'bg-ok-tint text-ok-ink', LIMPIEZA: 'bg-warn-tint text-warn-ink', MANTENIMIENTO: 'bg-bad-tint text-bad-ink', DISPONIBLE: 'bg-brand-tint text-brand-deep' }
const estadoTxt = { OCUPADA: 'Ocupada', LIMPIEZA: 'Limpieza', MANTENIMIENTO: 'Mantenimiento', DISPONIBLE: 'Disponible' }
const nueva = (h, f) => router.push({ path: '/hotel/reservas/nueva', query: { habitacion: h.id, entrada: f } })
const porAgencia = computed(() => {
  const g = {}
  for (const h of t.value?.habitaciones ?? []) (g[h.agencia] ??= []).push(h)
  return Object.entries(g)
})
const globalUser = computed(() => auth.can('admin', 'supervisor') && !auth.user.alcance_establecimiento_id)
</script>

<template>
  <section class="flex flex-col gap-4">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div class="flex flex-wrap items-end gap-3">
        <div><label for="ht-d" class="label">Desde</label><input id="ht-d" v-model="desde" type="date" class="input" /></div>
        <div><label for="ht-n" class="label">Días</label><select id="ht-n" v-model.number="dias" class="input"><option :value="7">7</option><option :value="14">14</option><option :value="21">21</option><option :value="31">31</option></select></div>
        <div v-if="globalUser && establecimientos.length > 1"><label for="ht-e" class="label">Agencia</label><select id="ht-e" v-model="estab" class="input"><option value="">Todas</option><option v-for="e in establecimientos" :key="e.id" :value="e.id">{{ e.nombre }}</option></select></div>
        <div class="flex gap-1"><button type="button" class="btn-outline h-11 px-3" aria-label="Anterior" @click="desde = sumar(desde, -dias)">‹</button><button type="button" class="btn-outline h-11 px-3" @click="desde = hoy()">Hoy</button><button type="button" class="btn-outline h-11 px-3" aria-label="Siguiente" @click="desde = sumar(desde, dias)">›</button></div>
      </div>
      <button data-atajo="nuevo" type="button" class="btn-primary" @click="router.push('/hotel/reservas/nueva')"><Icon name="plus" :size="18" /> Nueva reserva</button>
    </div>

    <div v-if="t" class="grid grid-cols-2 gap-3 lg:grid-cols-4">
      <div class="card p-4"><p class="text-xs text-muted">Habitaciones</p><p class="num text-2xl font-medium">{{ t.resumen.habitaciones }}</p></div>
      <div class="card p-4"><p class="text-xs text-muted">Ocupadas ahora</p><p class="num text-2xl font-medium text-ok-ink">{{ t.resumen.ocupadas }}</p></div>
      <div class="card p-4"><p class="text-xs text-muted">Llegadas de hoy</p><p class="num text-2xl font-medium text-brand-deep">{{ t.resumen.llegadas_hoy }}</p></div>
      <div class="card p-4"><p class="text-xs text-muted">Salidas por registrar</p><p class="num text-2xl font-medium" :class="t.resumen.salidas_hoy ? 'text-warn-ink' : ''">{{ t.resumen.salidas_hoy }}</p></div>
    </div>

    <div class="card overflow-x-auto p-3 sm:p-4">
      <p v-if="t && !t.habitaciones.length" class="py-8 text-center text-sm text-muted">Aún no hay habitaciones. Cree los tipos y las habitaciones en «Habitaciones y tarifas».</p>
      <div v-else-if="t" class="min-w-[720px]">
        <div class="flex">
          <div class="w-40 shrink-0" />
          <div class="grid flex-1" :style="{ gridTemplateColumns: `repeat(${dias}, minmax(34px, 1fr))` }">
            <div v-for="f in columnas" :key="f" class="border-l border-line px-1 pb-1 text-center text-[11px]" :class="f === hoy() ? 'font-bold text-brand-deep' : 'text-muted'"><span class="block capitalize">{{ nombreDia(f) }}</span><span class="num block text-sm">{{ numDia(f) }}</span></div>
          </div>
        </div>
        <template v-for="[agencia, hs] in porAgencia" :key="agencia">
          <p v-if="porAgencia.length > 1" class="mt-3 text-xs font-semibold uppercase text-muted">{{ agencia }}</p>
          <div v-for="h in hs" :key="h.id" class="flex border-t border-line">
            <div class="flex w-40 shrink-0 flex-col justify-center py-1.5 pr-2">
              <span class="text-sm font-semibold">{{ h.numero }} <span class="text-xs font-normal text-muted">· {{ h.tipo }}</span></span>
              <span class="badge w-fit text-[11px]" :class="estadoClase[h.estado_actual]">{{ estadoTxt[h.estado_actual] }}</span>
            </div>
            <div class="relative grid min-h-[48px] flex-1" :style="{ gridTemplateColumns: `repeat(${dias}, minmax(34px, 1fr))` }">
              <button v-for="(f, i) in columnas" :key="f" type="button" class="cursor-pointer border-l border-line hover:bg-brand-tint/50" :class="f === hoy() ? 'bg-brand-tint/30' : ''" :style="{ gridColumn: i + 1, gridRow: 1 }" :aria-label="`Reservar ${h.numero} el ${f}`" @click="nueva(h, f)" />
              <button v-for="b in barras(h.id)" :key="b.id" type="button" class="z-10 m-1 min-w-0 cursor-pointer truncate rounded-ctl px-2 text-left text-xs font-medium" :class="b.estado === 'EN_CASA' ? 'bg-ok-tint text-ok-ink ring-1 ring-ok-ink/30' : 'bg-brand-tint text-brand-deep ring-1 ring-brand-deep/30'" :style="{ gridColumn: `${b.col} / span ${b.span}`, gridRow: 1 }" :title="`${b.numero} · ${b.huesped}`" @click="router.push(`/hotel/reservas/${b.id}`)">{{ b.huesped }}</button>
            </div>
          </div>
        </template>
      </div>
      <p v-else class="py-8 text-center text-sm text-muted">{{ cargando ? 'Cargando…' : '' }}</p>
    </div>
    <p class="flex flex-wrap gap-4 text-xs text-muted"><span><span class="mr-1 inline-block size-3 rounded-sm bg-brand-tint ring-1 ring-brand-deep/30" />Reservada</span><span><span class="mr-1 inline-block size-3 rounded-sm bg-ok-tint ring-1 ring-ok-ink/30" />En casa</span><span>Toque un día libre para crear una reserva.</span></p>
  </section>
</template>
