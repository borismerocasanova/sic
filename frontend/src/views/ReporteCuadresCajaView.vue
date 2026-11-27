<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import DrawerDialog from '../components/DrawerDialog.vue'
import FiltrosDrawer from '../components/FiltrosDrawer.vue'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { descargarCsv, imprimirCierreCaja } from '../lib/documentos'
import { fmtDateTime, fmtMoney, fmtPeriodo } from '../lib/format'
import { useAuth } from '../stores/auth'
import { useToast } from '../stores/toast'

const toast = useToast()
const auth = useAuth()
const hoy = new Date().toISOString().slice(0, 10)
const f = ref({ desde: hoy.slice(0, 8) + '01', hasta: hoy, establecimiento_id: '', q: '', diferencia: false })
const vacio = { ...f.value }
const data = ref(null)
const agencias = ref([])
const detalle = ref(null)
const verAgencias = computed(() => auth.can('admin', 'supervisor') && agencias.value.length > 1)
const verCajero = computed(() => auth.can('admin', 'supervisor'))

const params = () => ({ desde: f.value.desde, hasta: f.value.hasta, establecimiento_id: f.value.establecimiento_id || undefined, q: f.value.q.trim() || undefined, diferencia: f.value.diferencia ? 1 : undefined })
async function cargar() {
  try { data.value = (await api.get('/caja/cierres', { params: params() })).data } catch (e) { toast.error(errorMessage(e)) }
}
let t
watch(f, () => { clearTimeout(t); t = setTimeout(cargar, 250) }, { deep: true })
onMounted(async () => { cargar(); agencias.value = (await api.get('/catalogos')).data.establecimientos ?? [] })

async function ver(id) {
  try { detalle.value = (await api.get(`/caja/cierres/${id}`)).data } catch (e) { toast.error(errorMessage(e)) }
}
const describir = (k, v) => ({
  desde: fmtPeriodo(f.value.desde, f.value.hasta), hasta: null, q: v ? `Cajero: ${v}` : null, diferencia: 'Solo con diferencia',
  establecimiento_id: agencias.value.find((a) => a.id == v)?.nombre,
}[k] ?? null)
const claseDif = (d) => (Math.abs(Number(d)) < 0.005 ? 'text-muted' : Number(d) > 0 ? 'text-warn-ink' : 'text-bad-ink')
const txtDif = (d) => (Math.abs(Number(d)) < 0.005 ? 'Cuadra' : Number(d) > 0 ? `Sobra ${fmtMoney(d)}` : `Falta ${fmtMoney(-d)}`)
</script>

<template>
  <section class="flex flex-col gap-4">
    <FiltrosDrawer v-model="f" :defaults="vacio" :describir="describir" :fijos="['desde']">
      <template #default="{ f: x }">
        <div class="grid grid-cols-2 gap-3"><div><label for="cq-d" class="label">Desde</label><input id="cq-d" v-model="x.desde" type="date" class="input" /></div><div><label for="cq-h" class="label">Hasta</label><input id="cq-h" v-model="x.hasta" type="date" class="input" /></div></div>
        <div v-if="verAgencias"><label for="cq-a" class="label">Agencia</label>
          <select id="cq-a" v-model="x.establecimiento_id" class="input"><option value="">Todas</option><option v-for="a in agencias" :key="a.id" :value="a.id">{{ a.codigo }} · {{ a.nombre }}</option></select></div>
        <div v-if="verCajero"><label for="cq-q" class="label">Cajero</label><input id="cq-q" v-model="x.q" class="input" placeholder="Nombre" /></div>
        <label class="flex h-11 items-center gap-2 text-sm"><input v-model="x.diferencia" type="checkbox" class="size-[18px] accent-brand" /> Solo con diferencia</label>
      </template>
      <template #acciones><button type="button" class="btn-outline h-10 px-3" :disabled="!data?.items.length" aria-label="Exportar CSV" @click="descargarCsv('/caja/cierres', params(), `cuadres-caja-${f.desde}-${f.hasta}`)"><Icon name="download" :size="16" /> <span class="max-sm:hidden">CSV</span></button></template>
    </FiltrosDrawer>

    <div v-if="data" class="grid grid-cols-2 gap-3 lg:grid-cols-5">
      <div class="card p-4"><p class="text-xs text-muted">Cierres</p><p class="num text-xl font-medium">{{ data.totales.cierres }}</p></div>
      <div class="card p-4"><p class="text-xs text-muted">Efectivo esperado</p><p class="num text-xl font-medium">{{ fmtMoney(data.totales.esperado) }}</p></div>
      <div class="card p-4"><p class="text-xs text-muted">Efectivo contado</p><p class="num text-xl font-medium">{{ fmtMoney(data.totales.contado) }}</p></div>
      <div class="card p-4"><p class="text-xs text-muted">Sobrantes</p><p class="num text-xl font-medium" :class="data.totales.sobrantes > 0 ? 'text-warn-ink' : 'text-muted'">{{ fmtMoney(data.totales.sobrantes) }}</p></div>
      <div class="card p-4"><p class="text-xs text-muted">Faltantes</p><p class="num text-xl font-medium" :class="data.totales.faltantes > 0 ? 'text-bad-ink' : 'text-muted'">{{ fmtMoney(data.totales.faltantes) }}</p><p class="text-xs text-muted">{{ data.totales.con_diferencia }} con diferencia</p></div>
    </div>

    <div class="card p-4 sm:p-5">
      <p v-if="!data?.items.length" class="py-8 text-center text-sm text-muted">No hay cierres de caja en el período.</p>
      <div v-else class="overflow-x-auto">
        <table class="w-full text-sm">
          <thead><tr class="text-left text-xs text-muted"><th class="py-2 pr-3">Cierre</th><th class="pr-3">Fecha de cierre</th><th class="pr-3">Agencia</th><th v-if="verCajero" class="pr-3">Cajero</th><th class="pr-3 text-right">Ventas</th><th class="pr-3 text-right">Esperado</th><th class="pr-3 text-right">Contado</th><th class="pr-3 text-right">Resultado</th><th></th></tr></thead>
          <tbody class="divide-y divide-line">
            <tr v-for="c in data.items" :key="c.id">
              <td class="num py-2 pr-3">{{ c.numero }}</td><td class="pr-3">{{ fmtDateTime(c.fecha_cierre) }}</td>
              <td class="pr-3">{{ c.agencia }} <span class="text-xs text-muted">{{ c.establecimiento }}-{{ c.punto_emision }}</span></td>
              <td v-if="verCajero" class="pr-3">{{ c.cajero }}</td>
              <td class="num pr-3 text-right">{{ fmtMoney(c.total_ventas) }}</td><td class="num pr-3 text-right">{{ fmtMoney(c.efectivo_esperado) }}</td><td class="num pr-3 text-right">{{ fmtMoney(c.efectivo_contado) }}</td>
              <td class="pr-3 text-right font-medium" :class="claseDif(c.diferencia)">{{ txtDif(c.diferencia) }}<span v-if="Math.abs(c.dif_otras) > 0.004" class="block text-xs font-normal text-warn-ink">Otras formas: {{ fmtMoney(c.dif_otras) }}</span></td>
              <td class="text-right"><button type="button" class="btn-ghost h-8 px-2" @click="ver(c.id)">Detalle</button></td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </section>

  <DrawerDialog v-if="detalle" :title="`Cierre ${detalle.numero}`" width="640px" @close="detalle = null">
    <dl class="grid grid-cols-2 gap-x-4 gap-y-2 text-sm">
      <div><dt class="text-muted">Cajero</dt><dd>{{ detalle.usuario.nombre }}</dd></div>
      <div><dt class="text-muted">Agencia / punto</dt><dd>{{ detalle.agencia }} · {{ detalle.establecimiento }}-{{ detalle.punto_emision }}</dd></div>
      <div><dt class="text-muted">Apertura</dt><dd>{{ fmtDateTime(detalle.fecha_apertura) }}</dd></div>
      <div><dt class="text-muted">Cierre</dt><dd>{{ fmtDateTime(detalle.fecha_cierre) }}</dd></div>
      <div><dt class="text-muted">Fondo inicial</dt><dd class="num">{{ fmtMoney(detalle.efectivo_inicial) }}</dd></div>
      <div><dt class="text-muted">Ventas</dt><dd class="num">{{ detalle.num_ventas }} · {{ fmtMoney(detalle.total_ventas) }}</dd></div>
    </dl>

    <h3 class="mt-4 text-sm font-bold">Cuadre de efectivo</h3>
    <ul class="mt-1 divide-y divide-line rounded-ctl border border-line text-sm">
      <li class="flex justify-between px-4 py-2"><span>Efectivo esperado</span><span class="num">{{ fmtMoney(detalle.efectivo_esperado) }}</span></li>
      <li class="flex justify-between px-4 py-2"><span>Efectivo contado</span><span class="num">{{ fmtMoney(detalle.efectivo_contado) }}</span></li>
      <li class="flex justify-between px-4 py-2 font-medium" :class="claseDif(detalle.diferencia)"><span>Resultado</span><span class="num">{{ txtDif(detalle.diferencia) }}</span></li>
    </ul>
    <p v-if="Number(detalle.vuelto_entregado) || Number(detalle.devoluciones_efectivo) || Number(detalle.vales_ingreso) || Number(detalle.vales_salida)" class="mt-2 text-xs text-muted">
      Vuelto entregado {{ fmtMoney(detalle.vuelto_entregado) }} · devoluciones en efectivo {{ fmtMoney(detalle.devoluciones_efectivo) }} · vales: ingresos {{ fmtMoney(detalle.vales_ingreso) }}, salidas {{ fmtMoney(detalle.vales_salida) }}
    </p>

    <template v-if="detalle.por_forma_pago?.length">
      <h3 class="mt-4 text-sm font-bold">Cobros por forma de pago</h3>
      <ul class="mt-1 divide-y divide-line rounded-ctl border border-line text-sm">
        <li v-for="(p, i) in detalle.por_forma_pago" :key="i" class="flex justify-between gap-3 px-4 py-2"><span>{{ p.nombre }} <span class="text-xs text-muted">{{ p.categoria }}</span></span><span class="num">{{ fmtMoney(p.total) }}</span></li>
      </ul>
    </template>

    <template v-if="detalle.cobros_credito?.length">
      <h3 class="mt-4 text-sm font-bold">Pagos de crédito recibidos en esta caja</h3>
      <ul class="mt-1 divide-y divide-line rounded-ctl border border-line text-sm">
        <li v-for="m in detalle.cobros_credito" :key="m.id" class="flex flex-wrap justify-between gap-3 px-4 py-2" :class="m.estado === 'ANULADO' ? 'text-muted line-through' : ''">
          <span>{{ m.cliente }} · factura <span class="num">{{ m.factura }}</span><span class="block text-xs text-muted">{{ m.fecha }} · {{ m.tipo === 'COBRO' ? 'Cobro' : m.tipo === 'RETENCION' ? 'Retención' : 'Nota de crédito' }}<template v-if="m.forma_pago"> · {{ m.forma_pago }}</template><template v-if="m.referencia"> · {{ m.referencia }}</template></span></span>
          <span class="num">{{ fmtMoney(m.monto) }}</span>
        </li>
      </ul>
    </template>

    <template v-if="detalle.otras_formas?.length">
      <h3 class="mt-4 text-sm font-bold">Otras formas de pago (esperado vs. contado)</h3>
      <ul class="mt-1 divide-y divide-line rounded-ctl border border-line text-sm">
        <li v-for="o in detalle.otras_formas" :key="o.codigo" class="flex flex-wrap justify-between gap-3 px-4 py-2"><span>{{ o.nombre }}</span><span class="num">{{ fmtMoney(o.esperado) }} → {{ fmtMoney(o.contado) }} <b :class="claseDif(o.diferencia)">({{ txtDif(o.diferencia) }})</b></span></li>
      </ul>
    </template>

    <template v-if="detalle.vales?.length">
      <h3 class="mt-4 text-sm font-bold">Vales</h3>
      <ul class="mt-1 divide-y divide-line rounded-ctl border border-line text-sm">
        <li v-for="v in detalle.vales" :key="v.numero" class="flex flex-wrap justify-between gap-3 px-4 py-2" :class="v.estado === 'ANULADO' ? 'text-muted line-through' : ''"><span><span class="num">{{ v.numero }}</span> · {{ v.tipo }} · {{ v.concepto }}</span><span class="num">{{ fmtMoney(v.monto) }}</span></li>
      </ul>
    </template>

    <p v-if="detalle.observaciones" class="mt-4 text-sm"><span class="text-muted">Observaciones:</span> {{ detalle.observaciones }}</p>
    <div class="mt-5 flex justify-end"><button type="button" class="btn-outline" data-atajo="imprimir" @click="imprimirCierreCaja(detalle.sesion_id)">Imprimir recibo del cierre</button></div>
  </DrawerDialog>
</template>
