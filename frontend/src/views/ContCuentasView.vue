<script setup>
import { onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { useToast } from '../stores/toast'

const router = useRouter()
const toast = useToast()
const cuentas = ref([])
const q = ref('')
onMounted(async () => { try { cuentas.value = (await api.get('/contabilidad/cuentas')).data } catch (e) { toast.error(errorMessage(e)) } })
const visibles = () => cuentas.value.filter((c) => !q.value.trim() || `${c.codigo} ${c.nombre}`.toLowerCase().includes(q.value.trim().toLowerCase()))
const tipoClase = { ACTIVO: 'text-brand-deep', PASIVO: 'text-warn-ink', PATRIMONIO: 'text-ink-2', INGRESO: 'text-ok-ink', COSTO: 'text-accent-ink', GASTO: 'text-bad-ink' }
</script>

<template>
  <section class="flex flex-col gap-4">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div><label for="pc-q" class="label">Buscar cuenta</label><input id="pc-q" v-model="q" class="input" placeholder="Código o nombre" autocomplete="off" /></div>
      <button data-atajo="nuevo" type="button" class="btn-primary" @click="router.push('/contabilidad/cuentas/nueva')"><Icon name="plus" :size="18" /> Nueva cuenta</button>
    </div>
    <div class="card overflow-x-auto p-2 sm:p-4">
      <table class="w-full min-w-[560px] border-collapse text-sm">
        <thead class="bg-canvas"><tr><th class="th">Código</th><th class="th">Nombre</th><th class="th">Tipo</th><th class="th">Movimiento</th><th class="th" /></tr></thead>
        <tbody>
          <tr v-for="c in visibles()" :key="c.id" :class="c.activo == 1 ? '' : 'opacity-50'">
            <td class="td num">{{ c.codigo }}</td>
            <td class="td" :style="{ paddingLeft: `${(c.nivel - 1) * 16 + 12}px` }" :class="c.acepta_movimiento == 1 ? '' : 'font-semibold'">{{ c.nombre }}<span v-if="c.es_banco == 1" class="badge ml-2 bg-brand-tint text-brand-deep">Se concilia</span></td>
            <td class="td text-xs font-medium" :class="tipoClase[c.tipo]">{{ c.tipo }}</td><td class="td text-muted">{{ c.acepta_movimiento == 1 ? 'Sí' : 'Grupo' }}</td>
            <td class="td text-right"><button type="button" class="btn-ghost h-9 px-3" @click="router.push(`/contabilidad/cuentas/${c.id}`)">Editar</button></td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</template>
