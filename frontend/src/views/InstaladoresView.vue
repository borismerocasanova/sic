<script setup>
import { onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { useToast } from '../stores/toast'

/** Directorio de instaladores externos. */
const router = useRouter()
const toast = useToast()
const items = ref([])
const q = ref('')
const inactivos = ref(false)
const cargando = ref(true)
let consulta = 0
async function cargar() {
  const n = ++consulta
  cargando.value = true
  try {
    const { data } = await api.get('/instaladores', { params: { gestion: 1, q: q.value.trim() || undefined, inactivos: inactivos.value ? 1 : undefined } })
    if (n === consulta) items.value = data.items
  } catch (e) { toast.error(errorMessage(e)) } finally { if (n === consulta) cargando.value = false }
}
onMounted(cargar)
let espera
watch(q, () => { clearTimeout(espera); espera = setTimeout(cargar, 300) })
watch(inactivos, cargar)
</script>

<template>
  <section class="flex flex-col gap-4">
    <div class="flex flex-wrap items-end gap-3">
      <div class="w-full flex-1 sm:min-w-[240px]"><label for="is-q" class="label">Buscar</label><input id="is-q" v-model="q" class="input" placeholder="Nombre, cédula o RUC, especialidad o ciudad" /></div>
      <label class="flex h-11 items-center gap-2 text-sm"><input v-model="inactivos" type="checkbox" class="size-[18px] accent-brand" /> Incluir inactivos</label>
      <RouterLink to="/instalaciones" class="btn-outline h-11">Agenda</RouterLink>
      <button data-atajo="nuevo" type="button" class="btn-primary h-11" @click="router.push('/instalaciones/instaladores/nuevo')"><Icon name="plus" :size="18" /> Nuevo instalador</button>
    </div>
    <div class="card overflow-x-auto">
      <table class="w-full min-w-[820px] border-collapse text-sm">
        <thead class="bg-canvas"><tr><th class="th">Instalador</th><th class="th">Contacto</th><th class="th">Especialidades</th><th class="th">Documentos</th><th class="th"><span class="sr-only">Acciones</span></th></tr></thead>
        <tbody>
          <tr v-if="!items.length"><td colspan="5" class="td py-10 text-center text-muted">{{ cargando ? 'Cargando…' : 'No hay instaladores registrados.' }}</td></tr>
          <tr v-for="i in items" :key="i.id" class="hover:bg-canvas" :class="i.activo != 1 ? 'text-muted' : ''">
            <td class="td"><span class="font-medium">{{ i.nombre }}</span><span v-if="i.activo != 1" class="badge ml-2 bg-canvas text-muted">Inactivo</span><div class="text-xs text-muted"><span class="num">{{ i.identificacion }}</span><span v-if="i.nombre_comercial"> · {{ i.nombre_comercial }}</span></div></td>
            <td class="td"><div class="num">{{ i.telefono }}</div><div class="text-xs text-muted">{{ [i.email, i.ciudad].filter(Boolean).join(' · ') }}</div></td>
            <td class="td">{{ i.especialidades || '—' }}</td>
            <td class="td">
              <span v-if="i.vencidos > 0" class="badge mr-1 bg-bad-tint text-bad-ink">{{ i.vencidos }} vencido(s)</span><span v-if="i.por_vencer > 0" class="badge bg-warn-tint text-warn-ink">{{ i.por_vencer }} por vencer</span>
              <span v-if="i.documentos == 0" class="badge bg-warn-tint text-warn-ink">Sin documentos</span><span v-else-if="i.vencidos == 0 && i.por_vencer == 0" class="badge bg-ok-tint text-ok-ink">Al día</span>
            </td>
            <td class="td text-right"><RouterLink :to="`/instalaciones/instaladores/${i.id}`" class="btn-outline h-9 px-3">Ver ficha</RouterLink></td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</template>
