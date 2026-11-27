<script setup>
import { onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { fmtMoney } from '../lib/format'
import { useAuth } from '../stores/auth'
import { useToast } from '../stores/toast'

const router = useRouter()
const toast = useToast()
const auth = useAuth()
const p = ref(null)
const cargando = ref(false)
async function cargar() { try { p.value = (await api.get('/contabilidad/panel')).data } catch (e) { toast.error(errorMessage(e)) } }
onMounted(cargar)
async function contabilizar() {
  cargando.value = true
  try { const { data } = await api.post('/contabilidad/contabilizar'); toast.ok(`Contabilización lista: ${data.creados} asiento(s) nuevo(s), ${data.reversados} reverso(s).`); await cargar() } catch (e) { toast.error(errorMessage(e)) } finally { cargando.value = false }
}
const nombreOrigen = { BANCO: 'Comprobante bancario', CAJA: 'Ventas de la caja', VENTA: 'Factura de venta', NOTA_CRED: 'Nota de crédito', COBRO: 'Cobro de cliente', COMPRA: 'Compra o gasto', PAGO_PROV: 'Pago a proveedor', RETENCION: 'Retención emitida', PLAN: 'Abono de plan', VALE: 'Vale de caja' }
const tipoClase = { MANUAL: 'bg-brand-tint text-brand-deep', AUTOMATICO: 'bg-canvas text-ink-2', REVERSO: 'bg-warn-tint text-warn-ink', CIERRE: 'bg-ok-tint text-ok-ink' }
</script>

<template>
  <section v-if="p" class="flex flex-col gap-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <p class="text-sm text-muted">Año {{ new Date().getFullYear() }} · las ventas, compras, cobros y pagos se contabilizan solos al abrir esta pantalla y los reportes.</p>
      <div class="flex gap-2"><button type="button" class="btn-outline" :disabled="cargando" @click="contabilizar">{{ cargando ? 'Contabilizando…' : 'Contabilizar ahora' }}</button><button data-atajo="nuevo" type="button" class="btn-primary" @click="router.push('/contabilidad/asientos/nuevo')"><Icon name="plus" :size="18" /> Nuevo asiento</button></div>
    </div>

    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
      <div class="card p-4"><p class="text-xs text-muted">Ingresos del año</p><p class="num text-xl font-medium">{{ fmtMoney(p.anio.ingresos) }}</p></div>
      <div class="card p-4"><p class="text-xs text-muted">Costos y gastos</p><p class="num text-xl font-medium">{{ fmtMoney(p.anio.costos + p.anio.gastos) }}</p></div>
      <div class="card p-4"><p class="text-xs text-muted">Utilidad del año</p><p class="num text-xl font-medium" :class="p.anio.utilidad < 0 ? 'text-bad-ink' : 'text-ok-ink'">{{ fmtMoney(p.anio.utilidad) }}</p></div>
      <div class="card p-4"><p class="text-xs text-muted">Activo · Pasivo · Patrimonio</p><p class="num text-sm font-medium">{{ fmtMoney(p.balance.activo) }} · {{ fmtMoney(p.balance.pasivo) }} · {{ fmtMoney(p.balance.patrimonio) }}</p><p v-if="Math.abs(p.balance.diferencia) > 0.004" class="text-xs font-medium text-bad-ink">Descuadre {{ fmtMoney(p.balance.diferencia) }}</p></div>
    </div>

    <div v-if="p.sincronizacion.errores.length || p.pendientes.length" class="card border-warn-ink/40 bg-warn-tint p-4 text-sm text-warn-ink" role="alert">
      <p class="font-semibold">Hay documentos que no se pudieron contabilizar ({{ p.pendientes.length }})</p>
      <ul class="mt-2 list-disc pl-5">
        <li v-for="(e, i) in p.sincronizacion.errores.slice(0, 8)" :key="i">{{ nombreOrigen[e.origen] }} #{{ e.id }} del {{ e.fecha }}: {{ e.motivo }}</li>
      </ul>
      <p class="mt-2 text-xs">Revise la configuración contable o reabra el período indicado y pulse «Contabilizar ahora».</p>
      <button v-if="auth.can('admin')" type="button" class="btn-outline mt-2 h-9" @click="router.push('/contabilidad/configuracion')">Ir a configuración contable</button>
    </div>

    <div class="card p-4 sm:p-5">
      <div class="flex items-center justify-between"><h2 class="text-base font-bold">Últimos asientos</h2><button type="button" class="btn-ghost h-9 px-3" @click="router.push('/contabilidad/asientos')">Ver todos</button></div>
      <ul class="mt-2 divide-y divide-line text-sm">
        <li v-for="a in p.asientos" :key="a.id" class="flex cursor-pointer flex-wrap items-center justify-between gap-2 py-2 hover:bg-canvas" @click="router.push(`/contabilidad/asientos/${a.id}`)">
          <span class="min-w-0"><span class="num text-xs text-muted">{{ a.numero }} · {{ a.fecha }}</span> <span class="badge ml-1" :class="tipoClase[a.tipo]">{{ a.tipo.toLowerCase() }}</span><span class="block break-words">{{ a.concepto }}</span></span>
          <span class="num font-medium">{{ fmtMoney(a.total) }}</span>
        </li>
        <li v-if="!p.asientos.length" class="py-6 text-center text-muted">Aún no hay asientos.</li>
      </ul>
    </div>
  </section>
  <p v-else class="text-muted">Cargando…</p>
</template>
