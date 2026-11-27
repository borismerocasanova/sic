<script setup>
import { onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { fmtMoney } from '../lib/format'
import { useToast } from '../stores/toast'

const router = useRouter()
const toast = useToast()
const estado = ref('')
const q = ref('')
const data = ref(null)
const estados = [['', 'Todas'], ['RESERVADA', 'Reservadas'], ['EN_CASA', 'En casa'], ['FINALIZADA', 'Finalizadas'], ['CANCELADA', 'Canceladas']]
const clase = { RESERVADA: 'bg-brand-tint text-brand-deep', EN_CASA: 'bg-ok-tint text-ok-ink', FINALIZADA: 'bg-canvas text-ink-2', CANCELADA: 'bg-bad-tint text-bad-ink' }
const txt = { RESERVADA: 'Reservada', EN_CASA: 'En casa', FINALIZADA: 'Finalizada', CANCELADA: 'Cancelada' }
async function cargar() { try { data.value = (await api.get('/hotel/reservas', { params: { estado: estado.value || undefined, q: q.value.trim() || undefined, limit: 100 } })).data } catch (e) { toast.error(errorMessage(e)) } }
let timer
onMounted(cargar)
watch(estado, cargar)
watch(q, () => { clearTimeout(timer); timer = setTimeout(cargar, 300) })
</script>

<template>
  <section class="flex flex-col gap-4">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div class="flex flex-wrap items-end gap-3">
        <div class="flex gap-1" role="tablist"><button v-for="[v, l] in estados" :key="v" type="button" role="tab" :aria-selected="estado === v" class="h-10 cursor-pointer rounded-ctl border px-3 text-sm font-medium" :class="estado === v ? 'border-brand bg-brand-tint text-brand-deep' : 'border-line'" @click="estado = v">{{ l }}</button></div>
        <div><label for="hr-q" class="label">Buscar</label><input id="hr-q" v-model="q" class="input" placeholder="Huésped, cédula, N° o habitación" autocomplete="off" /></div>
      </div>
      <button data-atajo="nuevo" type="button" class="btn-primary" @click="router.push('/hotel/reservas/nueva')"><Icon name="plus" :size="18" /> Nueva reserva</button>
    </div>
    <div class="card overflow-x-auto p-2 sm:p-4">
      <p v-if="data && !data.items.length" class="py-8 text-center text-sm text-muted">No hay reservas con ese criterio.</p>
      <table v-else-if="data" class="w-full min-w-[720px] border-collapse text-sm">
        <thead class="bg-canvas"><tr><th class="th">N°</th><th class="th">Huésped</th><th class="th">Hab.</th><th class="th">Entrada</th><th class="th">Salida</th><th class="th text-right">Tarifa/noche</th><th class="th">Estado</th></tr></thead>
        <tbody>
          <tr v-for="r in data.items" :key="r.id" class="cursor-pointer hover:bg-canvas" @click="router.push(`/hotel/reservas/${r.id}`)">
            <td class="td num">{{ r.numero }}</td><td class="td"><span class="block break-words font-medium">{{ r.huesped }}</span><span class="num text-xs text-muted">{{ r.identificacion }}</span></td>
            <td class="td">{{ r.habitacion }}<span class="block text-xs text-muted">{{ r.tipo }}</span></td><td class="td">{{ r.fecha_entrada }}</td><td class="td">{{ r.fecha_salida }}</td>
            <td class="td num text-right">{{ fmtMoney(r.tarifa_noche) }}</td><td class="td"><span class="badge" :class="clase[r.estado]">{{ txt[r.estado] }}</span></td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</template>
