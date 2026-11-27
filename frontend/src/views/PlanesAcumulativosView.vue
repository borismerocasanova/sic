<script setup>
import { onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { fmtDateTime, fmtMoney } from '../lib/format'
import { useToast } from '../stores/toast'

const toast = useToast()
const router = useRouter()

const items = ref([])
const total = ref(0)
const page = ref(1)
const limit = 20
const q = ref('')
const estado = ref('ACTIVO')
const estados = { ACTIVO: ['Activo', 'bg-brand-tint text-brand-deep'], COMPLETADO: ['Completado', 'bg-ok-tint text-ok-ink'], CANCELADO: ['Cancelado', 'bg-bad-tint text-bad-ink'] }

async function cargar() {
  try {
    const { data } = await api.get('/planes', { params: { page: page.value, limit, q: q.value || undefined, estado: estado.value || undefined } })
    items.value = data.items
    total.value = data.total
  } catch (e) { toast.error(errorMessage(e)) }
}
onMounted(cargar)
let t
watch([q, estado], () => { page.value = 1; clearTimeout(t); t = setTimeout(cargar, 300) })
watch(page, cargar)

</script>

<template>
  <section class="card flex flex-col gap-4 p-5">
    <div class="flex flex-wrap items-end gap-3">
      <div class="min-w-[240px] flex-1"><label for="pa-q" class="label">Buscar</label><input id="pa-q" v-model="q" class="input" placeholder="Número, cliente o identificación" /></div>
      <div><label for="pa-e" class="label">Estado</label><select id="pa-e" v-model="estado" class="input"><option value="">Todos</option><option value="ACTIVO">Activos</option><option value="COMPLETADO">Completados</option><option value="CANCELADO">Cancelados</option></select></div>
      <button data-atajo="nuevo" type="button" class="btn-primary h-11" @click="router.push('/planes/nuevo')"><Icon name="plus" :size="16" /> Nuevo plan</button>
    </div>

    <div class="overflow-x-auto">
      <table class="w-full min-w-[720px] border-collapse text-sm">
        <thead class="bg-canvas"><tr><th class="th">Plan</th><th class="th">Fecha</th><th class="th">Cliente</th><th class="th">Vendedor</th><th class="th text-right">Valor de los productos</th><th class="th text-right">Saldo disponible</th><th class="th">Estado</th></tr></thead>
        <tbody>
          <tr v-if="!items.length"><td colspan="7" class="td py-10 text-center text-muted">Sin planes acumulativos.</td></tr>
          <tr v-for="p in items" :key="p.id" class="cursor-pointer hover:bg-canvas" @click="router.push(`/planes/${p.id}`)">
            <td class="td num font-medium">{{ p.numero }}</td>
            <td class="td text-muted">{{ fmtDateTime(p.fecha) }}</td>
            <td class="td"><div class="font-medium">{{ p.cliente }}</div><div class="num text-xs text-muted">{{ p.identificacion }}</div></td>
            <td class="td">{{ p.vendedor || '—' }}</td>
            <td class="td num text-right">{{ fmtMoney(p.total_referencial) }}</td>
            <td class="td num text-right font-medium">{{ fmtMoney(Number(p.acumulado) - Number(p.aplicado)) }}</td>
            <td class="td"><span class="badge" :class="estados[p.estado][1]">{{ estados[p.estado][0] }}</span><span v-if="Number(p.num_facturas)" class="ml-2 text-xs text-muted">{{ p.num_facturas }} factura{{ Number(p.num_facturas) === 1 ? '' : 's' }}</span></td>
          </tr>
        </tbody>
      </table>
    </div>
    <div v-if="total > limit" class="flex items-center justify-between text-sm">
      <span class="text-muted">{{ total }} planes</span>
      <div class="flex gap-2"><button type="button" class="btn-outline h-9 px-3" :disabled="page <= 1" @click="page--">Anterior</button><button type="button" class="btn-outline h-9 px-3" :disabled="page * limit >= total" @click="page++">Siguiente</button></div>
    </div>
  </section>

</template>
