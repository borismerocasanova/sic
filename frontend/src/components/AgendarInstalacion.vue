<script setup>
import { computed, ref, watch } from 'vue'
import { api, errorMessage } from '../lib/api'
import { iso, TIPOS_DOCUMENTO } from '../lib/entregas'

/** Agendar o reprogramar: se elige fecha, hora y duración, y se muestra la disponibilidad de cada instalador. */
const props = defineProps({
  actual: { type: Object, default: null }, // instalación que se reprograma
  sugeridos: { type: Object, required: true }, // { direccion, contacto, telefono }
  guardando: { type: Boolean, default: false },
})
const emit = defineEmits(['guardar', 'cancelar'])
const a = props.actual
const minutosActual = a ? Math.round((new Date(a.fin.replace(' ', 'T')) - new Date(a.inicio.replace(' ', 'T'))) / 60000) : 120
const f = ref({
  fecha: a ? a.inicio.slice(0, 10) : iso(), hora: a ? a.inicio.slice(11, 16) : '09:00', minutos: minutosActual,
  instalador_id: a ? Number(a.instalador_id) : null,
  direccion: a?.direccion ?? props.sugeridos.direccion ?? '', contacto: a?.contacto ?? props.sugeridos.contacto ?? '', telefono: a?.telefono ?? props.sugeridos.telefono ?? '', notas: a?.notas ?? '',
})
const DURACIONES = [[30, '30 minutos'], [60, '1 hora'], [90, '1 h 30 min'], [120, '2 horas'], [180, '3 horas'], [240, '4 horas'], [360, '6 horas'], [480, '8 horas']]
const duraciones = computed(() => (DURACIONES.some(([m]) => m === minutosActual) ? DURACIONES : [...DURACIONES, [minutosActual, `${minutosActual} minutos`]]))

const lista = ref([])
const rango = ref(null) // { inicio, fin }
const error = ref('')
const consultando = ref(false)
let consulta = 0
async function consultar() {
  const n = ++consulta
  rango.value = null
  error.value = ''
  if (!f.value.fecha || !f.value.hora) { lista.value = []; return }
  consultando.value = true
  try {
    const { data } = await api.get('/instalaciones/disponibilidad', { params: { fecha: f.value.fecha, hora: f.value.hora, minutos: f.value.minutos, excepto: props.actual?.id } })
    if (n !== consulta) return
    lista.value = data.items
    rango.value = { inicio: data.inicio, fin: data.fin }
    if (!data.items.some((i) => i.libre && i.id === f.value.instalador_id)) f.value.instalador_id = null
  } catch (e) { if (n === consulta) { lista.value = []; error.value = errorMessage(e) } } finally { if (n === consulta) consultando.value = false }
}
watch(() => [f.value.fecha, f.value.hora, f.value.minutos], consultar, { immediate: true })

const elegido = computed(() => lista.value.find((i) => i.id === f.value.instalador_id))
const listo = computed(() => !!rango.value && !!f.value.instalador_id && f.value.direccion.trim() !== '')
function enviar() {
  if (listo.value) emit('guardar', { instalacion_id: props.actual?.id, instalador_id: f.value.instalador_id, ...rango.value, direccion: f.value.direccion, contacto: f.value.contacto, telefono: f.value.telefono, notas: f.value.notas })
}
</script>

<template>
  <form class="flex flex-col gap-4 rounded-ctl border border-line p-4" @submit.prevent="enviar">
    <h3 class="font-semibold">{{ actual ? 'Reprogramar instalación' : 'Agendar instalación' }}</h3>
    <div class="grid gap-3 sm:grid-cols-3">
      <div><label for="ag-f" class="label">Fecha</label><input id="ag-f" v-model="f.fecha" type="date" :min="iso()" class="input" required /></div>
      <div><label for="ag-h" class="label">Hora de inicio</label><input id="ag-h" v-model="f.hora" type="time" step="900" class="input" required /></div>
      <div><label for="ag-d" class="label">Duración estimada</label><select id="ag-d" v-model.number="f.minutos" class="input"><option v-for="[m, n] in duraciones" :key="m" :value="m">{{ n }}</option></select></div>
    </div>

    <fieldset>
      <legend class="label">Instalador</legend>
      <p v-if="error" class="text-sm text-bad-ink" role="alert">{{ error }}</p>
      <p v-else-if="consultando" class="text-sm text-muted" role="status">Consultando disponibilidad…</p>
      <p v-else-if="!lista.length" class="text-sm text-muted">No hay instaladores activos. Un administrador o supervisor puede registrarlos en «Instaladores».</p>
      <div v-else class="grid gap-2 sm:grid-cols-2">
        <label v-for="i in lista" :key="i.id" class="flex items-start gap-2 rounded-ctl border border-line px-3 py-2 text-sm has-[:checked]:border-brand has-[:checked]:bg-brand-tint" :class="i.libre ? 'cursor-pointer' : 'bg-canvas'">
          <input v-model="f.instalador_id" type="radio" name="ag-inst" :value="i.id" :disabled="!i.libre" class="mt-1 accent-brand" />
          <span class="min-w-0 flex-1">
            <span class="flex items-center justify-between gap-2"><b class="break-words">{{ i.nombre }}</b><span class="badge" :class="i.libre ? 'bg-ok-tint text-ok-ink' : 'bg-bad-tint text-bad-ink'">{{ i.libre ? 'Libre' : 'No disponible' }}</span></span>
            <span v-if="i.especialidades || i.cobertura" class="block break-words text-xs">{{ [i.especialidades, i.cobertura].filter(Boolean).join(' · ') }}</span>
            <span v-if="i.vencidos.length" class="block text-xs font-semibold text-bad-ink">Documentos vencidos para esa fecha: {{ i.vencidos.map((t) => TIPOS_DOCUMENTO[t]).join(', ') }}</span>
            <span v-if="i.motivo" class="block text-xs text-bad-ink">{{ i.motivo }}</span>
            <span class="block text-xs text-muted">Turno: {{ i.turnos.length ? i.turnos.map((t) => `${t.desde}–${t.hasta}`).join(', ') : 'no trabaja ese día' }}</span>
            <span v-if="i.ocupado.length" class="block text-xs text-muted">Agendado: {{ i.ocupado.map((o) => `${o.desde}–${o.hasta}`).join(', ') }}</span>
          </span>
        </label>
      </div>
      <p v-if="elegido?.vencidos.length" class="mt-2 rounded-ctl bg-warn-tint px-3 py-2 text-sm text-warn-ink" role="alert">{{ elegido.nombre }} tiene documentos vencidos. Puede agendarlo, pero verifique su respaldo antes de la visita.</p>
    </fieldset>

    <div class="grid gap-3 sm:grid-cols-2">
      <div class="sm:col-span-2"><label for="ag-dir" class="label">Dirección de la instalación</label><input id="ag-dir" v-model="f.direccion" class="input" maxlength="300" required /></div>
      <div><label for="ag-con" class="label">Persona de contacto</label><input id="ag-con" v-model="f.contacto" class="input" maxlength="200" /></div>
      <div><label for="ag-tel" class="label">Teléfono</label><input id="ag-tel" v-model="f.telefono" class="input" maxlength="30" /></div>
      <div class="sm:col-span-2"><label for="ag-no" class="label">Indicaciones para el instalador <span class="font-normal text-muted">(opcional)</span></label><input id="ag-no" v-model="f.notas" class="input" maxlength="500" /></div>
    </div>
    <div class="flex justify-end gap-2"><button type="button" class="btn-ghost" @click="emit('cancelar')">Cancelar</button><button type="submit" class="btn-primary" :disabled="!listo || guardando">{{ guardando ? 'Guardando…' : actual ? 'Reprogramar' : 'Agendar' }}</button></div>
  </form>
</template>
