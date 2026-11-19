<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import ProductoBuscador from '../components/ProductoBuscador.vue'
import { api, errorMessage } from '../lib/api'
import { useToast } from '../stores/toast'

const route = useRoute()
const router = useRouter()
const toast = useToast()
const id = computed(() => (route.params.id ? Number(route.params.id) : null))
const volver = () => router.push('/hotel/habitaciones')
const f = ref({ nombre: '', descripcion: '', capacidad: 2, tarifa_noche: '', activo: true })
const servicio = ref(null)
const error = ref('')
const guardando = ref(false)
onMounted(async () => {
  if (!id.value) return
  try {
    const t = (await api.get('/hotel/tipos')).data.find((x) => x.id == id.value)
    if (!t) throw new Error('Tipo no encontrado.')
    f.value = { nombre: t.nombre, descripcion: t.descripcion ?? '', capacidad: Number(t.capacidad), tarifa_noche: Number(t.tarifa_noche).toFixed(2), activo: t.activo == 1 }
    servicio.value = { id: t.producto_id, codigo: t.producto_codigo, nombre: t.producto }
  } catch (e) { toast.error(errorMessage(e)); volver() }
})
const listo = computed(() => f.value.nombre.trim() && servicio.value && Number(f.value.tarifa_noche) >= 0)
async function guardar() {
  error.value = ''
  guardando.value = true
  try {
    const body = { ...f.value, tarifa_noche: Number(f.value.tarifa_noche) || 0, producto_id: servicio.value.id }
    id.value ? await api.put(`/hotel/tipos/${id.value}`, body) : await api.post('/hotel/tipos', body)
    toast.ok('Tipo de habitación guardado.')
    volver()
  } catch (e) { error.value = errorMessage(e) } finally { guardando.value = false }
}
</script>

<template>
  <div class="mx-auto flex max-w-2xl flex-col gap-5">
    <div class="flex items-center gap-3"><button type="button" class="btn-ghost h-10 px-3" @click="volver">← Habitaciones</button><h1 class="text-xl font-bold">{{ id ? 'Tipo de habitación' : 'Nuevo tipo de habitación' }}</h1></div>
    <section class="card grid gap-4 p-4 sm:grid-cols-2 sm:p-5">
      <div class="sm:col-span-2"><label for="ht-n" class="label">Nombre</label><input id="ht-n" v-model="f.nombre" class="input" maxlength="80" placeholder="Sencilla, Doble, Suite…" /></div>
      <div><label for="ht-c" class="label">Capacidad (personas)</label><input id="ht-c" v-model.number="f.capacidad" type="number" min="1" max="20" class="input num" /></div>
      <div><label for="ht-t" class="label">Tarifa por noche (con IVA)</label><input id="ht-t" v-model="f.tarifa_noche" type="number" min="0" step="0.01" class="input num text-right" /></div>
      <div class="sm:col-span-2"><span class="label">Servicio de hospedaje que se factura</span><ProductoBuscador id="ht-s" v-model="servicio" solo-servicios />
        <p class="mt-1 text-xs text-muted">Cree en Productos un servicio (p. ej. «Hospedaje») con su IVA: es el concepto que aparece en la factura. Puede ser el mismo para todos los tipos.</p></div>
      <div class="sm:col-span-2"><label for="ht-d" class="label">Descripción <span class="font-normal text-muted">(opcional)</span></label><input id="ht-d" v-model="f.descripcion" class="input" maxlength="300" /></div>
      <label class="flex items-center gap-2 text-sm sm:col-span-2"><input v-model="f.activo" type="checkbox" class="size-[18px] accent-brand" /> Activo</label>
      <p v-if="error" class="rounded-ctl bg-bad-tint px-3 py-2 text-sm font-medium text-bad-ink sm:col-span-2" role="alert">{{ error }}</p>
    </section>
    <div class="flex justify-end gap-2"><button type="button" class="btn-outline" @click="volver">Cancelar</button><button type="button" class="btn-primary" :disabled="!listo || guardando" @click="guardar">{{ guardando ? 'Guardando…' : 'Guardar' }}</button></div>
  </div>
</template>
