<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { api, errorMessage } from '../lib/api'
import { fmtMoney, r2 } from '../lib/format'
import { useToast } from '../stores/toast'

/** Nuevo pago grupal: se elige la cuenta bancaria y los egresos pendientes que se pagarán juntos. */
const router = useRouter()
const toast = useToast()
const cuentas = ref([])
const cuentaId = ref('')
const egresos = ref([]) // { ...egreso, sel }
const cargando = ref(false)
const guardando = ref(false)
const error = ref('')

onMounted(async () => {
  cuentas.value = (await api.get('/contabilidad/comprobantes/catalogo')).data.cuentas_bancarias
  if (cuentas.value.length === 1) cuentaId.value = cuentas.value[0].id
})
watch(cuentaId, async (id) => {
  egresos.value = []
  if (!id) return
  cargando.value = true
  try {
    const { data } = await api.get('/contabilidad/comprobantes', { params: { tipo: 'EGRESO', estado: 'PENDIENTE', sin_lote: 1, cuenta_bancaria_id: id, limit: 100 } })
    egresos.value = data.items.map((x) => ({ ...x, sel: false }))
  } catch (e) { error.value = errorMessage(e) } finally { cargando.value = false }
})
const elegidos = computed(() => egresos.value.filter((x) => x.sel))
const total = computed(() => r2(elegidos.value.reduce((s, x) => s + Number(x.total), 0)))
const todos = computed({ get: () => egresos.value.length > 0 && elegidos.value.length === egresos.value.length, set: (v) => egresos.value.forEach((x) => { x.sel = v }) })

async function crear() {
  error.value = ''
  guardando.value = true
  try {
    const { data } = await api.post('/contabilidad/lotes', { cuenta_bancaria_id: cuentaId.value, comprobante_ids: elegidos.value.map((x) => x.id) })
    toast.ok(`${data.numero} creado. Descargue el archivo para el banco y confirme el pago cuando se ejecute.`)
    router.replace(`/contabilidad/pagos-grupales/${data.id}`)
  } catch (e) { error.value = errorMessage(e) } finally { guardando.value = false }
}
</script>

<template>
  <div class="mx-auto flex max-w-4xl flex-col gap-5 pb-6">
    <div class="flex items-center gap-3"><button type="button" class="btn-ghost h-10 px-3" @click="router.push('/contabilidad/pagos-grupales')">← Pagos grupales</button><h1 class="text-xl font-bold">Nuevo pago grupal</h1></div>

    <section class="card p-4 sm:p-5">
      <div class="sm:max-w-md"><label for="lp-c" class="label">Cuenta bancaria desde la que se paga</label>
        <select id="lp-c" v-model="cuentaId" class="input"><option value="">Seleccione…</option><option v-for="c in cuentas" :key="c.id" :value="c.id">{{ c.entidad }} · {{ c.tipo_cuenta }} {{ c.numero }}</option></select></div>
      <p v-if="cuentaId && !cargando && !egresos.length" class="mt-4 text-sm text-muted">No hay egresos pendientes de esta cuenta que no estén ya en otro pago grupal. Los egresos en efectivo se pagan de forma individual.</p>
      <div v-if="egresos.length" class="mt-4 overflow-x-auto">
        <table class="w-full min-w-[620px] border-collapse text-sm">
          <thead class="bg-canvas"><tr><th class="th w-10"><input v-model="todos" type="checkbox" class="size-[18px] accent-brand" aria-label="Seleccionar todos" /></th><th class="th">Egreso</th><th class="th">Beneficiario</th><th class="th">Concepto</th><th class="th text-right">Valor</th></tr></thead>
          <tbody><tr v-for="x in egresos" :key="x.id" class="hover:bg-canvas">
            <td class="td"><input v-model="x.sel" type="checkbox" class="size-[18px] accent-brand" :aria-label="`Incluir ${x.numero}`" /></td>
            <td class="td num font-medium">{{ x.numero }}<div class="text-xs font-normal text-muted">{{ x.fecha }}</div></td><td class="td">{{ x.beneficiario || '—' }}</td><td class="td">{{ x.concepto }}</td><td class="td num text-right">{{ fmtMoney(x.total) }}</td>
          </tr></tbody>
        </table>
      </div>
      <p v-if="error" class="mt-3 rounded-ctl bg-bad-tint px-3 py-2 text-sm font-medium text-bad-ink" role="alert">{{ error }}</p>
    </section>

    <div class="flex flex-wrap items-center justify-between gap-3">
      <p class="text-sm">{{ elegidos.length }} egreso(s) · Total: <b class="num text-lg">{{ fmtMoney(total) }}</b></p>
      <button type="button" class="btn-primary" :disabled="!elegidos.length || guardando" @click="crear">{{ guardando ? 'Creando…' : 'Crear pago grupal' }}</button>
    </div>
  </div>
</template>
