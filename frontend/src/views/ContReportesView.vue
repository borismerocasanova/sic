<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import CuentaSelect from '../components/CuentaSelect.vue'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { descargarCsv } from '../lib/documentos'
import { fmtMoney } from '../lib/format'
import { useToast } from '../stores/toast'

const toast = useToast()
const hoy = new Date().toLocaleDateString('en-CA')
const tabs = [['balance', 'Balance general'], ['resultados', 'Estado de resultados'], ['comprobacion', 'Balance de comprobación'], ['mayor', 'Libro mayor'], ['diario', 'Libro diario']]
const tab = ref('balance')
const desde = ref(hoy.slice(0, 8) + '01')
const hasta = ref(hoy)
const cuenta = ref('')
const centro = ref('')
const centros = ref([])
const d = ref(null)
const cargando = ref(false)
onMounted(async () => { centros.value = (await api.get('/contabilidad/centros')).data })

const ruta = computed(() => `/contabilidad/reportes/${tab.value}`)
const params = computed(() => tab.value === 'balance' ? { al: hasta.value } : { desde: desde.value, hasta: hasta.value, cuenta_id: tab.value === 'mayor' ? cuenta.value || undefined : undefined, centro_id: ['mayor', 'resultados'].includes(tab.value) ? centro.value || undefined : undefined })
async function cargar() {
  if (tab.value === 'mayor' && !cuenta.value) { d.value = null; return }
  cargando.value = true
  try { d.value = (await api.get(ruta.value, { params: params.value })).data } catch (e) { d.value = null; toast.error(errorMessage(e)) } finally { cargando.value = false }
}
watch([tab, desde, hasta, cuenta, centro], cargar)
onMounted(cargar)
const sangria = (n) => ({ paddingLeft: `${(n - 1) * 16 + 12}px` })
</script>

<template>
  <section class="flex flex-col gap-4">
    <div class="flex flex-wrap gap-1" role="tablist"><button v-for="[v, l] in tabs" :key="v" type="button" role="tab" :aria-selected="tab === v" class="h-10 cursor-pointer rounded-ctl border px-3 text-sm font-medium" :class="tab === v ? 'border-brand bg-brand-tint text-brand-deep' : 'border-line'" @click="tab = v">{{ l }}</button></div>
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div class="flex flex-wrap items-end gap-3">
        <div v-if="tab !== 'balance'"><label for="rp-d" class="label">Desde</label><input id="rp-d" v-model="desde" type="date" class="input" /></div>
        <div><label for="rp-h" class="label">{{ tab === 'balance' ? 'Al' : 'Hasta' }}</label><input id="rp-h" v-model="hasta" type="date" class="input" /></div>
        <div v-if="tab === 'mayor'" class="min-w-[260px]"><label for="rp-c" class="label">Cuenta</label><CuentaSelect id="rp-c" v-model="cuenta" /></div>
        <div v-if="['mayor', 'resultados'].includes(tab)"><label for="rp-ce" class="label">Centro de costo</label><select id="rp-ce" v-model="centro" class="input"><option value="">Todos</option><option v-for="c in centros" :key="c.id" :value="c.id">{{ c.codigo }} · {{ c.nombre }}</option></select></div>
      </div>
      <button type="button" class="btn-outline" :disabled="!d" @click="descargarCsv(ruta, params, `${tab}-${hasta}`)"><Icon name="download" :size="16" /> CSV</button>
    </div>

    <div class="card overflow-x-auto p-3 sm:p-5">
      <p v-if="!d" class="py-8 text-center text-sm text-muted">{{ cargando ? 'Cargando…' : tab === 'mayor' ? 'Seleccione una cuenta.' : '' }}</p>

      <template v-else-if="tab === 'balance'">
        <p class="mb-3 text-sm text-muted">Situación al {{ d.al }}</p>
        <table class="w-full min-w-[480px] border-collapse text-sm">
          <template v-for="[t, k, tot] in [['ACTIVO', 'activo', d.total_activo], ['PASIVO', 'pasivo', d.total_pasivo], ['PATRIMONIO', 'patrimonio', null]]" :key="k">
            <tr class="bg-canvas"><th class="th" colspan="3">{{ t }}</th></tr>
            <tr v-for="l in d[k]" :key="l.id" :class="l.grupo ? 'font-semibold' : ''"><td class="td num text-xs text-muted">{{ l.codigo }}</td><td class="td" :style="sangria(l.nivel)">{{ l.nombre }}</td><td class="td num text-right">{{ fmtMoney(l.saldo) }}</td></tr>
            <tr v-if="k === 'patrimonio'"><td class="td" /><td class="td" :style="sangria(2)">Resultado del ejercicio en curso</td><td class="td num text-right">{{ fmtMoney(d.resultado_ejercicio) }}</td></tr>
            <tr class="font-semibold"><td class="td" colspan="2">Total {{ t.toLowerCase() }}</td><td class="td num text-right">{{ fmtMoney(k === 'patrimonio' ? d.total_patrimonio : tot) }}</td></tr>
          </template>
        </table>
        <p class="mt-3 text-sm font-medium" :class="Math.abs(d.diferencia) < 0.005 ? 'text-ok-ink' : 'text-bad-ink'">{{ Math.abs(d.diferencia) < 0.005 ? 'Activo = Pasivo + Patrimonio ✓' : `Descuadre: ${fmtMoney(d.diferencia)}` }}</p>
      </template>

      <template v-else-if="tab === 'resultados'">
        <table class="w-full min-w-[480px] border-collapse text-sm">
          <template v-for="[t, k] in [['INGRESOS', 'ingresos'], ['COSTOS', 'costos'], ['GASTOS', 'gastos']]" :key="k">
            <tr class="bg-canvas"><th class="th" colspan="3">{{ t }}</th></tr>
            <tr v-for="l in d[k]" :key="l.id" :class="l.grupo ? 'font-semibold' : ''"><td class="td num text-xs text-muted">{{ l.codigo }}</td><td class="td" :style="sangria(l.nivel)">{{ l.nombre }}</td><td class="td num text-right">{{ fmtMoney(l.saldo) }}</td></tr>
            <tr v-if="k === 'costos'" class="font-semibold"><td class="td" colspan="2">Utilidad bruta</td><td class="td num text-right">{{ fmtMoney(d.utilidad_bruta) }}</td></tr>
          </template>
          <tr class="bg-canvas text-base font-bold"><td class="td" colspan="2">Utilidad neta del período</td><td class="td num text-right" :class="d.utilidad_neta < 0 ? 'text-bad-ink' : 'text-ok-ink'">{{ fmtMoney(d.utilidad_neta) }}</td></tr>
        </table>
      </template>

      <template v-else-if="tab === 'comprobacion'">
        <table class="w-full min-w-[760px] border-collapse text-sm">
          <thead class="bg-canvas"><tr><th class="th">Cuenta</th><th class="th text-right">Saldo ini. deudor</th><th class="th text-right">Saldo ini. acreedor</th><th class="th text-right">Debe</th><th class="th text-right">Haber</th><th class="th text-right">Saldo deudor</th><th class="th text-right">Saldo acreedor</th></tr></thead>
          <tbody><tr v-for="c in d.cuentas" :key="c.codigo"><td class="td"><span class="num text-xs text-muted">{{ c.codigo }}</span> {{ c.nombre }}</td><td class="td num text-right">{{ c.ini_d ? fmtMoney(c.ini_d) : '' }}</td><td class="td num text-right">{{ c.ini_h ? fmtMoney(c.ini_h) : '' }}</td><td class="td num text-right">{{ fmtMoney(c.debe) }}</td><td class="td num text-right">{{ fmtMoney(c.haber) }}</td><td class="td num text-right">{{ c.fin_d ? fmtMoney(c.fin_d) : '' }}</td><td class="td num text-right">{{ c.fin_h ? fmtMoney(c.fin_h) : '' }}</td></tr></tbody>
          <tfoot><tr class="bg-canvas font-semibold"><td class="td">Totales</td><td class="td num text-right">{{ fmtMoney(d.totales.ini_d) }}</td><td class="td num text-right">{{ fmtMoney(d.totales.ini_h) }}</td><td class="td num text-right">{{ fmtMoney(d.totales.debe) }}</td><td class="td num text-right">{{ fmtMoney(d.totales.haber) }}</td><td class="td num text-right">{{ fmtMoney(d.totales.fin_d) }}</td><td class="td num text-right">{{ fmtMoney(d.totales.fin_h) }}</td></tr></tfoot>
        </table>
      </template>

      <template v-else-if="tab === 'mayor'">
        <p class="mb-2 text-sm"><b>{{ d.cuenta.codigo }} · {{ d.cuenta.nombre }}</b> · saldo inicial <span class="num">{{ fmtMoney(d.saldo_inicial) }}</span></p>
        <table class="w-full min-w-[640px] border-collapse text-sm">
          <thead class="bg-canvas"><tr><th class="th">Fecha</th><th class="th">Asiento</th><th class="th">Concepto</th><th class="th text-right">Debe</th><th class="th text-right">Haber</th><th class="th text-right">Saldo</th></tr></thead>
          <tbody><tr v-for="(m, i) in d.movimientos" :key="i"><td class="td">{{ m.fecha }}</td><td class="td num">{{ m.numero }}</td><td class="td break-words">{{ m.concepto }}</td><td class="td num text-right">{{ Number(m.debe) ? fmtMoney(m.debe) : '' }}</td><td class="td num text-right">{{ Number(m.haber) ? fmtMoney(m.haber) : '' }}</td><td class="td num text-right">{{ fmtMoney(m.saldo) }}</td></tr></tbody>
          <tfoot><tr class="bg-canvas font-semibold"><td class="td" colspan="3">Totales del período</td><td class="td num text-right">{{ fmtMoney(d.total_debe) }}</td><td class="td num text-right">{{ fmtMoney(d.total_haber) }}</td><td class="td num text-right">{{ fmtMoney(d.saldo_final) }}</td></tr></tfoot>
        </table>
      </template>

      <template v-else>
        <p v-if="!d.asientos.length" class="py-6 text-center text-sm text-muted">No hay asientos en el rango.</p>
        <div v-for="a in d.asientos" :key="a.id" class="mb-4">
          <p class="text-sm font-semibold"><span class="num text-xs text-muted">{{ a.numero }} · {{ a.fecha }}</span> {{ a.concepto }}</p>
          <table class="mt-1 w-full min-w-[480px] border-collapse text-sm"><tbody><tr v-for="l in a.lineas" :key="l.id"><td class="td num w-28 text-xs text-muted">{{ l.codigo }}</td><td class="td" :style="Number(l.haber) ? { paddingLeft: '32px' } : {}">{{ l.cuenta }}</td><td class="td num w-28 text-right">{{ Number(l.debe) ? fmtMoney(l.debe) : '' }}</td><td class="td num w-28 text-right">{{ Number(l.haber) ? fmtMoney(l.haber) : '' }}</td></tr></tbody></table>
        </div>
        <p v-if="d.asientos.length" class="border-t border-line pt-2 text-right text-sm font-semibold">Totales: debe <span class="num">{{ fmtMoney(d.total_debe) }}</span> · haber <span class="num">{{ fmtMoney(d.total_haber) }}</span></p>
      </template>
    </div>
  </section>
</template>
