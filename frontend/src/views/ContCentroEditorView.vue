<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, errorMessage } from '../lib/api'
import { useToast } from '../stores/toast'

const route = useRoute()
const router = useRouter()
const toast = useToast()
const id = computed(() => (route.params.id ? Number(route.params.id) : null))
const volver = () => router.push('/contabilidad/centros')
const f = ref({ codigo: '', nombre: '', activo: true })
const error = ref('')
onMounted(async () => {
  if (!id.value) return
  try { const c = (await api.get('/contabilidad/centros')).data.find((x) => x.id == id.value); if (!c) throw new Error('Centro no encontrado.'); f.value = { codigo: c.codigo, nombre: c.nombre, activo: c.activo == 1 } } catch (e) { toast.error(errorMessage(e)); volver() }
})
async function guardar() {
  error.value = ''
  try { id.value ? await api.put(`/contabilidad/centros/${id.value}`, f.value) : await api.post('/contabilidad/centros', f.value); toast.ok('Centro de costo guardado.'); volver() } catch (e) { error.value = errorMessage(e) }
}
</script>

<template>
  <div class="mx-auto flex max-w-xl flex-col gap-5">
    <div class="flex items-center gap-3"><button type="button" class="btn-ghost h-10 px-3" @click="volver">← Centros</button><h1 class="text-xl font-bold">{{ id ? 'Centro de costo' : 'Nuevo centro de costo' }}</h1></div>
    <section class="card grid gap-4 p-4 sm:grid-cols-[160px_1fr] sm:p-5">
      <div><label for="ce-c" class="label">Código</label><input id="ce-c" v-model="f.codigo" class="input num uppercase" maxlength="20" /></div>
      <div><label for="ce-n" class="label">Nombre</label><input id="ce-n" v-model="f.nombre" class="input" maxlength="100" /></div>
      <label class="flex items-center gap-2 text-sm sm:col-span-2"><input v-model="f.activo" type="checkbox" class="size-[18px] accent-brand" /> Activo</label>
      <p v-if="error" class="rounded-ctl bg-bad-tint px-3 py-2 text-sm font-medium text-bad-ink sm:col-span-2" role="alert">{{ error }}</p>
    </section>
    <div class="flex justify-end gap-2"><button type="button" class="btn-outline" @click="volver">Cancelar</button><button type="button" class="btn-primary" :disabled="!f.codigo.trim() || !f.nombre.trim()" @click="guardar">Guardar</button></div>
  </div>
</template>
