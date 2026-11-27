<script setup>
import { onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { fmtMoney } from '../lib/format'
import { useToast } from '../stores/toast'

const router = useRouter()
const toast = useToast()
const hoy = new Date().toLocaleDateString('en-CA')
const f = ref({ desde: hoy.slice(0, 8) + '01', hasta: hoy, tipo: '', q: '' })
const data = ref(null)
async function cargar() { try { data.value = (await api.get('/contabilidad/asientos', { params: { ...f.value, limit: 100 } })).data } catch (e) { toast.error(errorMessage(e)) } }
onMounted(cargar)
let t
watch(f, () => { clearTimeout(t); t = setTimeout(cargar, 300) }, { deep: true })
const clase = { MANUAL: 'bg-brand-tint text-brand-deep', AUTOMATICO: 'bg-canvas text-ink-2', REVERSO: 'bg-warn-tint text-warn-ink', CIERRE: 'bg-ok-tint text-ok-ink' }
</script>

<template>
  <section class="flex flex-col gap-4">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div class="flex flex-wrap items-end gap-3">
        <div><label for="as-d" class="label">Desde</label><input id="as-d" v-model="f.desde" type="date" class="input" /></div>
        <div><label for="as-h" class="label">Hasta</label><input id="as-h" v-model="f.hasta" type="date" class="input" /></div>
        <div><label for="as-t" class="label">Tipo</label><select id="as-t" v-model="f.tipo" class="input"><option value="">Todos</option><option value="MANUAL">Manuales</option><option value="AUTOMATICO">Automáticos</option><option value="REVERSO">Reversos</option><option value="CIERRE">Cierres</option></select></div>
        <div><label for="as-q" class="label">Buscar</label><input id="as-q" v-model="f.q" class="input" placeholder="N° o concepto" autocomplete="off" /></div>
      </div>
      <button data-atajo="nuevo" type="button" class="btn-primary" @click="router.push('/contabilidad/asientos/nuevo')"><Icon name="plus" :size="18" /> Nuevo asiento</button>
    </div>
    <div class="card overflow-x-auto p-2 sm:p-4">
      <p v-if="data && !data.items.length" class="py-8 text-center text-sm text-muted">No hay asientos en ese rango.</p>
      <table v-else-if="data" class="w-full min-w-[640px] border-collapse text-sm">
        <thead class="bg-canvas"><tr><th class="th">N°</th><th class="th">Fecha</th><th class="th">Concepto</th><th class="th">Tipo</th><th class="th text-right">Valor</th></tr></thead>
        <tbody><tr v-for="a in data.items" :key="a.id" class="cursor-pointer hover:bg-canvas" :class="a.estado === 'ANULADO' ? 'opacity-50' : ''" @click="router.push(`/contabilidad/asientos/${a.id}`)">
          <td class="td num">{{ a.numero }}</td><td class="td">{{ a.fecha }}</td><td class="td break-words">{{ a.concepto }}<span v-if="a.estado === 'ANULADO'" class="badge ml-2 bg-bad-tint text-bad-ink">Anulado</span></td>
          <td class="td"><span class="badge" :class="clase[a.tipo]">{{ a.tipo.toLowerCase() }}</span></td><td class="td num text-right">{{ fmtMoney(a.total) }}</td>
        </tr></tbody>
      </table>
    </div>
  </section>
</template>
