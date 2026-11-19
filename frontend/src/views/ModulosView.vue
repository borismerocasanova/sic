<script setup>
import { computed, onMounted, ref } from 'vue'
import { api, errorMessage } from '../lib/api'
import { useAuth } from '../stores/auth'
import { useToast } from '../stores/toast'

const toast = useToast()
const auth = useAuth()
const modulos = ref([])
const activos = ref([])
const original = ref('')
const error = ref('')
const guardando = ref(false)

onMounted(async () => {
  try {
    modulos.value = (await api.get('/modulos')).data.modulos
    activos.value = modulos.value.filter((m) => m.activo).map((m) => m.codigo)
    original.value = [...activos.value].sort().join()
  } catch (e) { toast.error(errorMessage(e)) }
})
const nombre = (c) => modulos.value.find((m) => m.codigo === c)?.nombre ?? c
const cambiado = computed(() => [...activos.value].sort().join() !== original.value)
// Un módulo que otro necesita no se puede apagar mientras ese otro esté activo; al encender uno se encienden sus requisitos
const dependientes = (c) => modulos.value.filter((m) => m.requiere.includes(c) && activos.value.includes(m.codigo))
function alternar(m) {
  error.value = ''
  if (activos.value.includes(m.codigo)) {
    const d = dependientes(m.codigo)
    if (d.length) { error.value = `«${m.nombre}» lo necesita ${d.map((x) => `«${x.nombre}»`).join(', ')}: deshabilítelo primero.`; return }
    activos.value = activos.value.filter((c) => c !== m.codigo)
  } else {
    const add = new Set([m.codigo])
    const visitar = (c) => modulos.value.find((x) => x.codigo === c)?.requiere.forEach((r) => { add.add(r); visitar(r) })
    visitar(m.codigo)
    activos.value = [...new Set([...activos.value, ...add])]
  }
}
async function guardar() {
  error.value = ''
  guardando.value = true
  try {
    await api.put('/modulos', { activos: activos.value })
    await auth.refrescar()
    original.value = [...activos.value].sort().join()
    toast.ok('Módulos actualizados. El menú ya refleja los cambios.')
  } catch (e) { error.value = errorMessage(e) } finally { guardando.value = false }
}
</script>

<template>
  <div class="mx-auto flex max-w-3xl flex-col gap-5">
    <div><h1 class="text-xl font-bold">Módulos del sistema</h1><p class="mt-1 text-sm text-muted">Habilite solo lo que usa la empresa. Los módulos deshabilitados desaparecen del menú y sus funciones quedan bloqueadas; los datos ya registrados se conservan.</p></div>
    <ul class="flex flex-col gap-3">
      <li v-for="m in modulos" :key="m.codigo" class="card flex items-start justify-between gap-4 p-4 sm:p-5" :class="activos.includes(m.codigo) ? '' : 'bg-canvas'">
        <div class="min-w-0">
          <h2 class="text-base font-bold">{{ m.nombre }}</h2>
          <p class="mt-1 text-sm text-ink-2">{{ m.descripcion }}</p>
          <p v-if="m.requiere.length" class="mt-1 text-xs text-muted">Requiere: {{ m.requiere.map(nombre).join(', ') }}</p>
        </div>
        <label class="flex shrink-0 cursor-pointer items-center gap-2 text-sm font-medium">
          <input type="checkbox" role="switch" class="size-5 accent-brand" :checked="activos.includes(m.codigo)" :aria-label="`${activos.includes(m.codigo) ? 'Deshabilitar' : 'Habilitar'} ${m.nombre}`" @change="alternar(m)" />
          <span :class="activos.includes(m.codigo) ? 'text-ok-ink' : 'text-muted'">{{ activos.includes(m.codigo) ? 'Habilitado' : 'Deshabilitado' }}</span>
        </label>
      </li>
    </ul>
    <p v-if="error" class="rounded-ctl bg-bad-tint px-3 py-2 text-sm font-medium text-bad-ink" role="alert">{{ error }}</p>
    <div class="flex justify-end"><button type="button" class="btn-primary" :disabled="!cambiado || guardando" @click="guardar">{{ guardando ? 'Guardando…' : 'Guardar cambios' }}</button></div>
  </div>
</template>
