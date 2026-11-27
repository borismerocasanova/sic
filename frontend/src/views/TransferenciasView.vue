<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import FiltrosDrawer from '../components/FiltrosDrawer.vue'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { fmtDateTime } from '../lib/format'
import { useAuth } from '../stores/auth'
import { useToast } from '../stores/toast'

const router = useRouter()
const route = useRoute()
const toast = useToast()
const auth = useAuth()
const puedeCrear = computed(() => auth.can('admin', 'supervisor'))
const estados = { BORRADOR: ['Borrador', 'bg-canvas text-ink-2'], ENVIADA: ['En tránsito', 'bg-accent-tint text-accent-ink'], RECIBIDA: ['Recibida', 'bg-ok-tint text-ok-ink'], ANULADA: ['Anulada', 'bg-bad-tint text-bad-ink'] }
const items = ref([])
const total = ref(0)
const page = ref(1)
const limit = 25
const q = ref('')
const defaults = { estado: '', revision: '', origen_id: '', destino_id: '', desde: '', hasta: '' }
const f = ref({ ...defaults, ...Object.fromEntries(['estado', 'revision'].filter((k) => typeof route.query[k] === 'string').map((k) => [k, route.query[k]])) }) // los avisos de la campana llegan con ?estado= / ?revision=
const ests = ref([])
const cargando = ref(false)
async function cargar() {
  cargando.value = true
  try {
    const params = { page: page.value, limit, q: q.value || undefined }
    for (const [k, v] of Object.entries(f.value)) if (v) params[k] = v
    const { data } = await api.get('/transferencias', { params })
    items.value = data.items; total.value = data.total
  } catch (e) { toast.error(errorMessage(e)) } finally { cargando.value = false }
}
let t
watch(q, () => { page.value = 1; clearTimeout(t); t = setTimeout(cargar, 300) })
onMounted(async () => { ests.value = (await api.get('/catalogos')).data.establecimientos; cargar() })
watch(f, () => { page.value = 1; cargar() })
const describir = (k, v) => ({ estado: `Estado: ${estados[v]?.[0]}`, revision: v === 'PENDIENTE' ? 'Con revisión pendiente' : 'Revisión atendida', origen_id: `Origen: ${ests.value.find((e) => e.id == v)?.nombre}`, destino_id: `Destino: ${ests.value.find((e) => e.id == v)?.nombre}`, desde: `Desde ${v}`, hasta: `Hasta ${v}` })[k]
const paginas = computed(() => Math.max(1, Math.ceil(total.value / limit)))
const ir = (id) => router.push(`/transferencias/${id}`)
</script>

<template>
  <section class="flex min-w-0 flex-col gap-4">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div class="flex min-w-0 flex-1 flex-wrap items-end gap-2">
        <div class="w-full sm:w-64"><label for="tr-q" class="label">Buscar</label><input id="tr-q" v-model="q" type="search" class="input" placeholder="N° de transferencia o de guía" /></div>
        <FiltrosDrawer v-model="f" :defaults="defaults" :describir="describir" sin-tarjeta>
          <template #default="{ f: draft }">
            <div><label for="tf-e" class="label">Estado</label><select id="tf-e" v-model="draft.estado" class="input"><option value="">Todos</option><option v-for="(e, k) in estados" :key="k" :value="k">{{ e[0] }}</option></select></div>
            <div><label for="tf-r" class="label">Revisión</label><select id="tf-r" v-model="draft.revision" class="input"><option value="">Todas</option><option value="PENDIENTE">Pendiente de atender</option><option value="ATENDIDA">Atendida</option></select></div>
            <div><label for="tf-o" class="label">Origen</label><select id="tf-o" v-model="draft.origen_id" class="input"><option value="">Todos</option><option v-for="e in ests" :key="e.id" :value="e.id">{{ e.codigo }} · {{ e.nombre }}</option></select></div>
            <div><label for="tf-d" class="label">Destino</label><select id="tf-d" v-model="draft.destino_id" class="input"><option value="">Todos</option><option v-for="e in ests" :key="e.id" :value="e.id">{{ e.codigo }} · {{ e.nombre }}</option></select></div>
            <div class="grid grid-cols-2 gap-2"><div><label for="tf-ds" class="label">Desde</label><input id="tf-ds" v-model="draft.desde" type="date" class="input" /></div><div><label for="tf-hs" class="label">Hasta</label><input id="tf-hs" v-model="draft.hasta" type="date" class="input" /></div></div>
          </template>
        </FiltrosDrawer>
      </div>
      <button data-atajo="nuevo" v-if="puedeCrear" type="button" class="btn-primary" @click="router.push('/transferencias/nueva')"><Icon name="plus" :size="18" /> Nueva transferencia</button>
    </div>

    <p v-if="!items.length" class="card py-10 text-center text-sm text-muted">{{ cargando ? 'Cargando…' : 'No hay transferencias.' }}</p>
    <div v-else class="card overflow-hidden">
      <ul class="divide-y divide-line md:hidden">
        <li v-for="x in items" :key="x.id"><button type="button" class="flex w-full cursor-pointer flex-col gap-1 px-4 py-3 text-left" @click="ir(x.id)">
          <span class="flex items-center justify-between gap-2"><b class="num">{{ x.numero }}</b><span class="badge" :class="estados[x.estado][1]">{{ estados[x.estado][0] }}</span></span>
          <span class="text-sm">{{ x.origen }} → {{ x.destino }}</span>
          <span class="text-xs text-muted">{{ x.lineas }} producto(s) · {{ Number(x.unidades) }} u. · {{ fmtDateTime(x.created_at) }}</span>
          <span v-if="x.revision === 'PENDIENTE'" class="text-xs font-medium text-bad-ink">Revisión pendiente</span>
        </button></li>
      </ul>
      <table class="hidden w-full border-collapse text-sm md:table">
        <thead class="bg-canvas"><tr><th class="th">Transferencia</th><th class="th">Origen</th><th class="th">Destino</th><th class="th text-right">Productos</th><th class="th text-right">Unidades</th><th class="th">Guía</th><th class="th">Estado</th><th class="th">Fecha</th></tr></thead>
        <tbody><tr v-for="x in items" :key="x.id" class="cursor-pointer hover:bg-canvas" @click="ir(x.id)">
          <td class="td num font-medium">{{ x.numero }}</td><td class="td">{{ x.origen }}</td><td class="td">{{ x.destino }}</td>
          <td class="td num text-right">{{ x.lineas }}</td><td class="td num text-right">{{ Number(x.unidades) }}</td>
          <td class="td num text-xs">{{ x.guia_numero ?? '—' }}</td>
          <td class="td"><span class="badge" :class="estados[x.estado][1]">{{ estados[x.estado][0] }}</span><span v-if="x.revision === 'PENDIENTE'" class="badge ml-1 bg-bad-tint text-bad-ink">Revisión</span></td>
          <td class="td text-xs text-muted">{{ fmtDateTime(x.created_at) }}</td>
        </tr></tbody>
      </table>
    </div>
    <div v-if="paginas > 1" class="flex items-center justify-center gap-3 text-sm">
      <button type="button" class="btn-outline h-9" :disabled="page <= 1" @click="page--; cargar()">Anterior</button><span>Página {{ page }} de {{ paginas }}</span><button type="button" class="btn-outline h-9" :disabled="page >= paginas" @click="page++; cargar()">Siguiente</button>
    </div>
  </section>
</template>
