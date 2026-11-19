<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, errorMessage } from '../lib/api'
import { useToast } from '../stores/toast'

const route = useRoute()
const router = useRouter()
const toast = useToast()
const tipo = computed(() => route.meta.tipo)
const marca = computed(() => tipo.value === 'marcas')
const id = computed(() => route.params.id || null)
const volver = () => router.push(`/${tipo.value}`)
const f = ref({ id: '', nombre: '', activo: true })
const productos = ref(0)
const error = ref('')
const guardando = ref(false)
onMounted(async () => {
  if (!id.value) return
  try { const g = (await api.get(`/${tipo.value}/${encodeURIComponent(id.value)}`)).data; f.value = { id: g.id, nombre: g.nombre, activo: g.activo == 1 }; productos.value = Number(g.productos) } catch (e) { toast.error(errorMessage(e)); volver() }
})
async function guardar() {
  error.value = ''
  guardando.value = true
  try {
    if (id.value) await api.put(`/${tipo.value}/${encodeURIComponent(id.value)}`, f.value)
    else await api.post(`/${tipo.value}`, { id: f.value.id, nombre: f.value.nombre })
    toast.ok(marca.value ? 'Marca guardada.' : 'Categoría guardada.')
    volver()
  } catch (e) { error.value = errorMessage(e) } finally { guardando.value = false }
}
</script>

<template>
  <div class="mx-auto flex max-w-xl flex-col gap-5">
    <div class="flex items-center gap-3"><button type="button" class="btn-ghost h-10 px-3" @click="volver">← {{ marca ? 'Marcas' : 'Categorías' }}</button>
      <h1 class="text-xl font-bold">{{ id ? (marca ? 'Editar marca' : 'Editar categoría') : (marca ? 'Nueva marca' : 'Nueva categoría') }}</h1></div>
    <form class="card grid gap-4 p-4 sm:grid-cols-[160px_1fr] sm:p-5" @submit.prevent="guardar">
      <div><label for="gp-c" class="label">Código</label>
        <input id="gp-c" v-model="f.id" class="input num uppercase" maxlength="10" :disabled="!!id" :placeholder="id ? '' : 'Automático'" />
        <p v-if="!id" class="mt-1 text-xs text-muted">Déjelo vacío para generarlo ({{ marca ? 'M' : 'G' }}00001…).</p></div>
      <div><label for="gp-n" class="label">Nombre <span class="text-bad-ink" aria-hidden="true">*</span></label><input id="gp-n" v-model="f.nombre" class="input" maxlength="100" required /></div>
      <template v-if="id">
        <label class="flex items-center gap-2 text-sm sm:col-span-2"><input v-model="f.activo" type="checkbox" class="size-[18px] accent-brand" /> Activa</label>
        <p class="text-xs text-muted sm:col-span-2">{{ productos }} producto(s) con {{ marca ? 'esta marca' : 'esta categoría' }}.</p>
      </template>
      <p v-if="error" class="rounded-ctl bg-bad-tint px-3 py-2 text-sm font-medium text-bad-ink sm:col-span-2" role="alert">{{ error }}</p>
      <div class="flex justify-end gap-2 sm:col-span-2"><button type="button" class="btn-outline" @click="volver">Cancelar</button><button type="submit" class="btn-primary" :disabled="!f.nombre.trim() || guardando">Guardar</button></div>
    </form>
  </div>
</template>
