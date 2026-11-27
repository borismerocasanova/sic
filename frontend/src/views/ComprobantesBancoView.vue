<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import FiltrosDrawer from '../components/FiltrosDrawer.vue'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { ESTADOS, ESTADOS_DE, TIPOS } from '../lib/comprobantesBanco'
import { fmtMoney } from '../lib/format'
import { useToast } from '../stores/toast'

/** Lista de comprobantes de egreso, de ingreso o de notas bancarias según la ruta (meta.tipos). */
const route = useRoute()
const router = useRouter()
const toast = useToast()
const tipos = computed(() => route.meta.tipos)
const titulo = computed(() => route.meta.titulo)
const items = ref([])
const total = ref(0)
const page = ref(1)
const limit = 25
const q = ref('')
const defaults = { estado: '', cuenta_bancaria_id: '', desde: '', hasta: '' }
const f = ref({ ...defaults })
const cuentas = ref([])
const cargando = ref(false)
async function cargar() {
  cargando.value = true
  try {
    const params = { tipo: tipos.value, page: page.value, limit, q: q.value || undefined }
    for (const [k, v] of Object.entries(f.value)) if (v) params[k] = v
    const { data } = await api.get('/contabilidad/comprobantes', { params })
    items.value = data.items; total.value = data.total
  } catch (e) { toast.error(errorMessage(e)) } finally { cargando.value = false }
}
let t
watch(q, () => { page.value = 1; clearTimeout(t); t = setTimeout(cargar, 300) })
watch(f, () => { page.value = 1; cargar() })
watch(() => route.path, () => { page.value = 1; q.value = ''; f.value = { ...defaults }; cargar() })
onMounted(async () => { cuentas.value = (await api.get('/contabilidad/comprobantes/catalogo')).data.cuentas_bancarias; cargar() })
const describir = (k, v) => ({ estado: `Estado: ${ESTADOS[v]?.[0]}`, cuenta_bancaria_id: `Cuenta: ${cuentas.value.find((c) => c.id == v)?.entidad ?? ''}`, desde: `Desde ${v}`, hasta: `Hasta ${v}` }[k])
const paginas = computed(() => Math.max(1, Math.ceil(total.value / limit)))
const ir = (id) => router.push(`/contabilidad/comprobantes/${id}`)
const signo = (x) => (TIPOS[x.tipo].signo < 0 ? '−' : '+')
</script>

<template>
  <section class="flex min-w-0 flex-col gap-4">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div class="flex min-w-0 flex-1 flex-wrap items-end gap-2">
        <div class="w-full sm:w-64"><label for="cb-q" class="label">Buscar</label><input id="cb-q" v-model="q" type="search" class="input" placeholder="Número, concepto, beneficiario o referencia" /></div>
        <FiltrosDrawer v-model="f" :defaults="defaults" :describir="describir" sin-tarjeta>
          <template #default="{ f: draft }">
            <div><label for="cbf-e" class="label">Estado</label><select id="cbf-e" v-model="draft.estado" class="input"><option value="">Todos</option><option v-for="k in ESTADOS_DE(tipos)" :key="k" :value="k">{{ ESTADOS[k][0] }}</option></select></div>
            <div><label for="cbf-c" class="label">Cuenta bancaria</label><select id="cbf-c" v-model="draft.cuenta_bancaria_id" class="input"><option value="">Todas</option><option v-for="c in cuentas" :key="c.id" :value="c.id">{{ c.entidad }} · {{ c.numero }}</option></select></div>
            <div class="grid grid-cols-2 gap-2"><div><label for="cbf-d" class="label">Desde</label><input id="cbf-d" v-model="draft.desde" type="date" class="input" /></div><div><label for="cbf-h" class="label">Hasta</label><input id="cbf-h" v-model="draft.hasta" type="date" class="input" /></div></div>
          </template>
        </FiltrosDrawer>
      </div>
      <div class="flex flex-wrap gap-2">
        <button v-if="tipos === 'EGRESO'" type="button" class="btn-outline" @click="router.push('/contabilidad/pagos-grupales')">Pagos grupales</button>
        <button data-atajo="nuevo" type="button" class="btn-primary" @click="router.push(route.meta.nuevo)"><Icon name="plus" :size="18" /> {{ route.meta.nuevoTexto }}</button>
      </div>
    </div>

    <p v-if="!items.length" class="card py-10 text-center text-sm text-muted">{{ cargando ? 'Cargando…' : `No hay ${titulo.toLowerCase()}.` }}</p>
    <div v-else class="card overflow-hidden">
      <ul class="divide-y divide-line md:hidden">
        <li v-for="x in items" :key="x.id"><button type="button" class="flex w-full cursor-pointer flex-col gap-1 px-4 py-3 text-left" @click="ir(x.id)">
          <span class="flex items-center justify-between gap-2"><b class="num">{{ x.numero }}</b><span class="badge" :class="ESTADOS[x.estado][1]">{{ ESTADOS[x.estado][0] }}</span></span>
          <span class="text-sm">{{ x.concepto }}</span>
          <span class="flex items-center justify-between text-xs text-muted"><span>{{ x.fecha }} · {{ x.beneficiario || x.cuenta_bancaria || 'Caja' }}</span><b class="num text-sm text-ink" :class="x.estado === 'ANULADO' ? 'line-through' : ''">{{ signo(x) }}{{ fmtMoney(x.total) }}</b></span>
        </button></li>
      </ul>
      <table class="hidden w-full border-collapse text-sm md:table">
        <thead class="bg-canvas"><tr><th class="th">Número</th><th class="th">Fecha</th><th v-if="tipos.includes(',')" class="th">Tipo</th><th class="th">Concepto</th><th class="th">Beneficiario / origen</th><th class="th">Cuenta</th><th class="th text-right">Valor</th><th class="th">Estado</th></tr></thead>
        <tbody><tr v-for="x in items" :key="x.id" class="cursor-pointer hover:bg-canvas" @click="ir(x.id)">
          <td class="td num font-medium">{{ x.numero }}</td><td class="td num">{{ x.fecha }}</td>
          <td v-if="tipos.includes(',')" class="td"><span class="badge" :class="TIPOS[x.tipo].clase">{{ TIPOS[x.tipo].corto }}</span></td>
          <td class="td">{{ x.concepto }}<div v-if="x.referencia" class="num text-xs text-muted">Ref. {{ x.referencia }}</div></td>
          <td class="td">{{ x.beneficiario || '—' }}</td><td class="td text-xs">{{ x.cuenta_bancaria || 'Caja (efectivo)' }}</td>
          <td class="td num text-right font-medium" :class="x.estado === 'ANULADO' ? 'text-muted line-through' : ''">{{ signo(x) }}{{ fmtMoney(x.total) }}</td>
          <td class="td"><span class="badge" :class="ESTADOS[x.estado][1]">{{ ESTADOS[x.estado][0] }}</span></td>
        </tr></tbody>
      </table>
    </div>
    <div v-if="paginas > 1" class="flex items-center justify-center gap-3 text-sm">
      <button type="button" class="btn-outline h-9" :disabled="page <= 1" @click="page--; cargar()">Anterior</button><span>Página {{ page }} de {{ paginas }}</span><button type="button" class="btn-outline h-9" :disabled="page >= paginas" @click="page++; cargar()">Siguiente</button>
    </div>
  </section>
</template>
