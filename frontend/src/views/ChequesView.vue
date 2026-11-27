<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { imprimirCheques } from '../lib/cheques'
import { fmtMoney, r2 } from '../lib/format'
import { useAuth } from '../stores/auth'
import { useToast } from '../stores/toast'

/** Cheques girados (desde egresos o pagos directos): imprimir uno o varios y configurar el formato de cada chequera. */
const auth = useAuth()
const toast = useToast()
const puedeFormato = computed(() => !auth.user?.alcance_establecimiento_id)
const items = ref([])
const total = ref(0)
const page = ref(1)
const limit = 50
const q = ref('')
const cuentaId = ref('')
const filtro = ref('por_imprimir')
const cuentas = ref([])
const elegidos = ref([])
const cargando = ref(true)
let consulta = 0

async function cargar() {
  const actual = ++consulta
  cargando.value = true
  try {
    const { data } = await api.get('/cheques', {
      params: { page: page.value, limit, q: q.value.trim() || undefined, cuenta_bancaria_id: cuentaId.value || undefined, por_imprimir: filtro.value === 'por_imprimir' ? 1 : undefined, estado: ['EMITIDO', 'ANULADO'].includes(filtro.value) ? filtro.value : undefined },
    })
    if (actual !== consulta) return
    items.value = data.items
    total.value = data.total
    elegidos.value = elegidos.value.filter((id) => data.items.some((c) => c.id == id && c.estado === 'EMITIDO'))
  } catch (e) { toast.error(errorMessage(e)) } finally { if (actual === consulta) cargando.value = false }
}
let espera
watch(q, () => { clearTimeout(espera); espera = setTimeout(() => { page.value = 1; cargar() }, 250) })
watch([cuentaId, filtro], () => { page.value = 1; cargar() })
watch(page, cargar)
onMounted(async () => {
  cargar()
  try { cuentas.value = (await api.get('/cheques/cuentas')).data.items } catch (e) { toast.error(errorMessage(e)) }
})

const vigentes = computed(() => items.value.filter((c) => c.estado === 'EMITIDO'))
const todos = computed({ get: () => vigentes.value.length > 0 && elegidos.value.length === vigentes.value.length, set: (v) => { elegidos.value = v ? vigentes.value.map((c) => c.id) : [] } })
const totalElegido = computed(() => r2(items.value.filter((c) => elegidos.value.includes(c.id)).reduce((s, c) => s + Number(c.monto), 0)))

async function imprimir(ids) {
  if (!ids.length) { toast.error('Seleccione al menos un cheque.'); return }
  if (await imprimirCheques(ids, toast)) { elegidos.value = []; cargar() }
}
</script>

<template>
  <section class="flex flex-col gap-4">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div class="flex flex-wrap items-end gap-3">
        <div><label for="ch-ver" class="label">Mostrar</label><select id="ch-ver" v-model="filtro" class="input"><option value="por_imprimir">Pendientes de imprimir</option><option value="EMITIDO">Vigentes</option><option value="ANULADO">Anulados</option><option value="">Todos</option></select></div>
        <div><label for="ch-cta" class="label">Cuenta bancaria</label><select id="ch-cta" v-model="cuentaId" class="input"><option value="">Todas</option><option v-for="c in cuentas" :key="c.id" :value="c.id">{{ c.entidad }} · {{ c.numero }}</option></select></div>
        <div><label for="ch-q" class="label">Buscar</label><input id="ch-q" v-model="q" class="input" placeholder="N.º, beneficiario o egreso" /></div>
      </div>
      <button data-atajo="imprimir" type="button" class="btn-primary" :disabled="!elegidos.length" @click="imprimir(elegidos)"><Icon name="factura" :size="16" /> Imprimir {{ elegidos.length ? `${elegidos.length} · ${fmtMoney(totalElegido)}` : 'seleccionados' }}</button>
    </div>

    <p class="text-sm text-muted">Para girar un cheque, elija la forma de pago «Cheque» en un comprobante de egreso o al pagar a un proveedor.</p>

    <div class="card overflow-x-auto">
      <table class="w-full min-w-[820px] border-collapse text-sm">
        <thead class="bg-canvas"><tr><th class="th w-10"><input v-model="todos" type="checkbox" class="size-[18px] accent-brand" aria-label="Seleccionar todos" /></th><th class="th">Cheque</th><th class="th">Cuenta</th><th class="th">A la orden de</th><th class="th">Origen</th><th class="th text-right">Valor</th><th class="th">Estado</th><th class="th"><span class="sr-only">Acciones</span></th></tr></thead>
        <tbody>
          <tr v-if="!items.length"><td colspan="8" class="td py-8 text-center text-muted">{{ cargando ? 'Cargando…' : 'No hay cheques con estos filtros.' }}</td></tr>
          <tr v-for="c in items" :key="c.id" class="hover:bg-canvas">
            <td class="td"><input v-model="elegidos" :value="c.id" type="checkbox" class="size-[18px] accent-brand" :disabled="c.estado !== 'EMITIDO'" :aria-label="`Seleccionar el cheque ${c.numero}`" /></td>
            <td class="td num font-medium">{{ c.numero }}<div class="text-xs font-normal text-muted">{{ c.fecha }}</div></td>
            <td class="td text-xs">{{ c.cuenta_bancaria }}</td>
            <td class="td">{{ c.beneficiario }}<div v-if="c.concepto" class="text-xs text-muted">{{ c.concepto }}</div></td>
            <td class="td"><RouterLink v-if="c.comprobante_id && puedeFormato" :to="`/contabilidad/comprobantes/${c.comprobante_id}`" class="num text-brand underline">{{ c.comprobante_numero }}</RouterLink><span v-else>{{ c.comprobante_numero || 'Pago directo' }}</span></td>
            <td class="td num text-right">{{ fmtMoney(c.monto) }}</td>
            <td class="td"><span class="badge" :class="c.estado === 'ANULADO' ? 'bg-bad-tint text-bad-ink' : Number(c.impresiones) ? 'bg-ok-tint text-ok-ink' : 'bg-warn-tint text-warn-ink'">{{ c.estado === 'ANULADO' ? 'Anulado' : Number(c.impresiones) ? `Impreso${c.impresiones > 1 ? ` ×${c.impresiones}` : ''}` : 'Por imprimir' }}</span></td>
            <td class="td text-right"><button v-if="c.estado === 'EMITIDO'" type="button" class="btn-ghost h-8 px-2" @click="imprimir([c.id])">Imprimir</button></td>
          </tr>
        </tbody>
      </table>
    </div>
    <div v-if="total > limit" class="flex items-center justify-end gap-2 text-sm"><button type="button" class="btn-outline h-9" :disabled="page === 1" @click="page--">Anterior</button><span>Página {{ page }} de {{ Math.ceil(total / limit) }}</span><button type="button" class="btn-outline h-9" :disabled="page * limit >= total" @click="page++">Siguiente</button></div>

    <section v-if="puedeFormato" class="card p-4 sm:p-5">
      <h2 class="text-base font-bold">Formato de impresión por cuenta</h2>
      <p class="mt-1 text-sm text-muted">Cada banco ubica los datos en un lugar distinto: ajuste las posiciones una vez por chequera.</p>
      <ul class="mt-3 divide-y divide-line text-sm">
        <li v-for="c in cuentas" :key="c.id" class="flex flex-wrap items-center justify-between gap-2 py-2"><span>{{ c.entidad }} · {{ c.tipo_cuenta }} {{ c.numero }} <span class="badge ml-1" :class="c.configurado ? 'bg-ok-tint text-ok-ink' : 'bg-warn-tint text-warn-ink'">{{ c.configurado ? 'Configurado' : 'Sin configurar' }}</span></span><RouterLink :to="`/cheques/formato/${c.id}`" class="btn-outline h-9 px-3">Configurar formato</RouterLink></li>
        <li v-if="!cuentas.length" class="py-2 text-muted">No hay cuentas bancarias activas (Configuración › Bancos y cuentas).</li>
      </ul>
    </section>
  </section>
</template>
