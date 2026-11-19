<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, errorMessage } from '../lib/api'
import { useAuth } from '../stores/auth'
import { useToast } from '../stores/toast'

const route = useRoute()
const router = useRouter()
const toast = useToast()
const auth = useAuth()
const id = computed(() => (route.params.id ? Number(route.params.id) : null))
const volver = () => router.push('/hotel/habitaciones')
const f = ref({ establecimiento_id: '', tipo_id: '', numero: '', piso: '', notas: '', activo: true })
const tipos = ref([])
const establecimientos = ref([])
const error = ref('')
const guardando = ref(false)
const local = computed(() => !!auth.user.alcance_establecimiento_id)
onMounted(async () => {
  try {
    const [t, c] = await Promise.all([api.get('/hotel/tipos', { params: { activos: 1 } }), api.get('/catalogos')])
    tipos.value = t.data
    establecimientos.value = c.data.establecimientos ?? []
    f.value.establecimiento_id = auth.user.alcance_establecimiento_id || c.data.agencia_id || establecimientos.value[0]?.id || ''
    if (id.value) {
      const h = (await api.get('/hotel/habitaciones', { params: { activas: 0 } })).data.find((x) => x.id == id.value)
      if (!h) throw new Error('Habitación no encontrada.')
      f.value = { establecimiento_id: h.establecimiento_id, tipo_id: h.tipo_id, numero: h.numero, piso: h.piso ?? '', notas: h.notas ?? '', activo: h.activo == 1 }
    }
  } catch (e) { toast.error(errorMessage(e)); volver() }
})
const listo = computed(() => f.value.establecimiento_id && f.value.tipo_id && f.value.numero.trim())
async function guardar() {
  error.value = ''
  guardando.value = true
  try {
    id.value ? await api.put(`/hotel/habitaciones/${id.value}`, f.value) : await api.post('/hotel/habitaciones', f.value)
    toast.ok('Habitación guardada.')
    volver()
  } catch (e) { error.value = errorMessage(e) } finally { guardando.value = false }
}
</script>

<template>
  <div class="mx-auto flex max-w-2xl flex-col gap-5">
    <div class="flex items-center gap-3"><button type="button" class="btn-ghost h-10 px-3" @click="volver">← Habitaciones</button><h1 class="text-xl font-bold">{{ id ? 'Habitación' : 'Nueva habitación' }}</h1></div>
    <section class="card grid gap-4 p-4 sm:grid-cols-2 sm:p-5">
      <div><label for="hb-e" class="label">Agencia</label><select id="hb-e" v-model="f.establecimiento_id" class="input" :disabled="local"><option v-for="e in establecimientos" :key="e.id" :value="e.id">{{ e.codigo }} · {{ e.nombre }}</option></select></div>
      <div><label for="hb-t" class="label">Tipo</label><select id="hb-t" v-model="f.tipo_id" class="input"><option value="">Seleccione…</option><option v-for="t in tipos" :key="t.id" :value="t.id">{{ t.nombre }}</option></select></div>
      <div><label for="hb-n" class="label">Número o nombre</label><input id="hb-n" v-model="f.numero" class="input" maxlength="20" placeholder="101" /></div>
      <div><label for="hb-p" class="label">Piso</label><input id="hb-p" v-model="f.piso" class="input" maxlength="20" /></div>
      <div class="sm:col-span-2"><label for="hb-o" class="label">Notas <span class="font-normal text-muted">(opcional)</span></label><input id="hb-o" v-model="f.notas" class="input" maxlength="300" placeholder="Vista, camas, observaciones…" /></div>
      <label class="flex items-center gap-2 text-sm sm:col-span-2"><input v-model="f.activo" type="checkbox" class="size-[18px] accent-brand" /> Activa (se puede reservar)</label>
      <p v-if="error" class="rounded-ctl bg-bad-tint px-3 py-2 text-sm font-medium text-bad-ink sm:col-span-2" role="alert">{{ error }}</p>
    </section>
    <div class="flex justify-end gap-2"><button type="button" class="btn-outline" @click="volver">Cancelar</button><button type="button" class="btn-primary" :disabled="!listo || guardando" @click="guardar">{{ guardando ? 'Guardando…' : 'Guardar' }}</button></div>
  </div>
</template>
