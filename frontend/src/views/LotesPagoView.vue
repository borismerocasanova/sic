<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { fmtMoney } from '../lib/format'
import { useToast } from '../stores/toast'

const router = useRouter()
const toast = useToast()
const estados = { BORRADOR: ['En preparación', 'bg-warn-tint text-warn-ink'], PAGADO: ['Pagado', 'bg-ok-tint text-ok-ink'], ANULADO: ['Descartado', 'bg-bad-tint text-bad-ink'] }
const items = ref([])
const total = ref(0)
const page = ref(1)
const limit = 25
const q = ref('')
const estado = ref('')
const cargando = ref(false)
async function cargar() {
  cargando.value = true
  try { const { data } = await api.get('/contabilidad/lotes', { params: { page: page.value, limit, q: q.value || undefined, estado: estado.value || undefined } }); items.value = data.items; total.value = data.total } catch (e) { toast.error(errorMessage(e)) } finally { cargando.value = false }
}
let t
watch(q, () => { page.value = 1; clearTimeout(t); t = setTimeout(cargar, 300) })
watch(estado, () => { page.value = 1; cargar() })
onMounted(cargar)
const paginas = computed(() => Math.max(1, Math.ceil(total.value / limit)))
const ir = (id) => router.push(`/contabilidad/pagos-grupales/${id}`)
</script>

<template>
  <section class="flex min-w-0 flex-col gap-4">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div class="flex flex-wrap items-end gap-2">
        <div class="w-full sm:w-64"><label for="lp-q" class="label">Buscar</label><input id="lp-q" v-model="q" type="search" class="input" placeholder="Número o referencia" /></div>
        <div><label for="lp-e" class="label">Estado</label><select id="lp-e" v-model="estado" class="input"><option value="">Todos</option><option v-for="(e, k) in estados" :key="k" :value="k">{{ e[0] }}</option></select></div>
      </div>
      <button data-atajo="nuevo" type="button" class="btn-primary" @click="router.push('/contabilidad/pagos-grupales/nuevo')"><Icon name="plus" :size="18" /> Nuevo pago grupal</button>
    </div>
    <p class="text-sm text-muted">Un pago grupal reúne egresos pendientes de una misma cuenta bancaria para pagarlos juntos: un solo débito en el banco y un solo asiento contable.</p>

    <p v-if="!items.length" class="card py-10 text-center text-sm text-muted">{{ cargando ? 'Cargando…' : 'No hay pagos grupales.' }}</p>
    <div v-else class="card overflow-x-auto">
      <table class="w-full min-w-[640px] border-collapse text-sm">
        <thead class="bg-canvas"><tr><th class="th">Pago grupal</th><th class="th">Cuenta</th><th class="th">Fecha de pago</th><th class="th text-right">Egresos</th><th class="th text-right">Total</th><th class="th">Estado</th></tr></thead>
        <tbody><tr v-for="x in items" :key="x.id" class="cursor-pointer hover:bg-canvas" @click="ir(x.id)">
          <td class="td num font-medium">{{ x.numero }}<div v-if="x.referencia" class="text-xs font-normal text-muted">Ref. {{ x.referencia }}</div></td><td class="td text-xs">{{ x.cuenta_bancaria }}</td>
          <td class="td num">{{ x.fecha || '—' }}</td><td class="td num text-right">{{ x.egresos }}</td><td class="td num text-right font-medium">{{ fmtMoney(x.total) }}</td>
          <td class="td"><span class="badge" :class="estados[x.estado][1]">{{ estados[x.estado][0] }}</span></td>
        </tr></tbody>
      </table>
    </div>
    <div v-if="paginas > 1" class="flex items-center justify-center gap-3 text-sm">
      <button type="button" class="btn-outline h-9" :disabled="page <= 1" @click="page--; cargar()">Anterior</button><span>Página {{ page }} de {{ paginas }}</span><button type="button" class="btn-outline h-9" :disabled="page >= paginas" @click="page++; cargar()">Siguiente</button>
    </div>
  </section>
</template>
