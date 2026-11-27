<script setup>
import { onMounted, ref, watch } from 'vue'
import Icon from '../components/Icon.vue'
import { api } from '../lib/api'
import { errorMessage } from '../lib/api'
import { fmtMoney } from '../lib/format'
import { useToast } from '../stores/toast'

const toast = useToast()
const ant = new Date(new Date().getFullYear(), new Date().getMonth() - 1, 1)
const anio = ref(ant.getFullYear())
const mes = ref(ant.getMonth() + 1)
const meses = ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre']
const datos = ref(null)
const cargando = ref(false)
const tab = ref('compras')

async function cargar() {
  cargando.value = true
  try {
    datos.value = (await api.get('/ats', { params: { anio: anio.value, mes: mes.value } })).data
  } catch (e) {
    datos.value = null
    toast.error(errorMessage(e))
  } finally {
    cargando.value = false
  }
}
watch([anio, mes], cargar)
onMounted(cargar)

async function descargar(formato) {
  try {
    const { data } = await api.get('/ats/xml', { params: { anio: anio.value, mes: mes.value, formato }, responseType: 'blob' })
    const a = document.createElement('a')
    a.href = URL.createObjectURL(data)
    a.download = `AT${String(mes.value).padStart(2, '0')}${anio.value}.${formato === 'zip' ? 'zip' : 'xml'}`
    a.click()
    URL.revokeObjectURL(a.href)
  } catch (e) {
    toast.error(errorMessage(e))
  }
}
const tipoCmp = { 18: 'Factura', '04': 'Nota de crédito', '01': 'Factura', '07': 'Retención' }
</script>

<template>
  <section class="card flex flex-col gap-4 p-4 sm:p-5">
    <div>
      <h2 class="text-lg font-bold">Anexo Transaccional Simplificado (ATS)</h2>
      <p class="text-sm text-muted">Informe mensual de compras, ventas, retenciones y comprobantes anulados para el SRI. Descargue el XML y cárguelo en el DIMM Formularios o en el portal del SRI.</p>
    </div>

    <div class="flex flex-wrap items-end gap-3">
      <div><label for="ats-m" class="label">Mes</label><select id="ats-m" v-model.number="mes" class="input"><option v-for="(n, i) in meses" :key="i" :value="i + 1">{{ n }}</option></select></div>
      <div><label for="ats-a" class="label">Año</label><input id="ats-a" v-model.number="anio" type="number" min="2000" max="2100" class="input w-28" /></div>
      <button type="button" class="btn-outline" :disabled="!datos" @click="descargar('xml')"><Icon name="download" :size="16" /> XML</button>
      <button type="button" class="btn-outline" :disabled="!datos" @click="descargar('zip')"><Icon name="download" :size="16" /> ZIP</button>
    </div>

    <p v-if="cargando" class="py-6 text-center text-sm text-muted">Calculando…</p>
    <template v-else-if="datos">
      <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
        <div class="rounded-ctl border border-line p-3"><div class="text-xs text-muted">Compras registradas</div><div class="text-lg font-bold">{{ datos.resumen.compras }}</div><div class="num text-xs text-muted">Base {{ fmtMoney(datos.resumen.compras_base) }} · IVA {{ fmtMoney(datos.resumen.compras_iva) }}</div></div>
        <div class="rounded-ctl border border-line p-3"><div class="text-xs text-muted">Compras con retención</div><div class="text-lg font-bold">{{ datos.resumen.retenciones }}</div></div>
        <div class="rounded-ctl border border-line p-3"><div class="text-xs text-muted">Ventas netas (sin IVA)</div><div class="num text-lg font-bold">{{ fmtMoney(datos.resumen.ventas_neto) }}</div><div class="text-xs text-muted">{{ datos.resumen.comprobantes_venta }} comprobantes</div></div>
        <div class="rounded-ctl border border-line p-3"><div class="text-xs text-muted">Anulados</div><div class="text-lg font-bold">{{ datos.resumen.anulados }}</div></div>
      </div>

      <div v-if="datos.advertencias.length" class="rounded-ctl bg-warn-tint p-3 text-sm text-warn-ink" role="status">
        <div class="mb-1 font-semibold">Revise antes de enviar al SRI ({{ datos.advertencias.length }})</div>
        <ul class="list-disc pl-5"><li v-for="(a, i) in datos.advertencias" :key="i">{{ a }}</li></ul>
      </div>

      <div class="inline-flex self-start rounded-ctl border border-line p-1 text-sm font-semibold" role="tablist">
        <button v-for="[k, n] in [['compras', 'Compras'], ['ventas', 'Ventas'], ['anulados', 'Anulados']]" :key="k" type="button" role="tab" :aria-selected="tab === k" class="rounded-lg px-4 py-2" :class="tab === k ? 'bg-brand text-white' : 'text-ink-2'" @click="tab = k">{{ n }}</button>
      </div>

      <div v-if="tab === 'compras'" class="overflow-x-auto">
        <table class="w-full min-w-[860px] border-collapse text-sm">
          <thead class="bg-canvas"><tr><th class="th">Fecha</th><th class="th">Proveedor</th><th class="th">Documento</th><th class="th">Sustento</th><th class="th text-right">Base 0 / exenta / no obj.</th><th class="th text-right">Base gravada</th><th class="th text-right">IVA</th><th class="th">Retención</th></tr></thead>
          <tbody>
            <tr v-if="!datos.compras.length"><td colspan="8" class="td py-8 text-center text-muted">Sin compras en el mes.</td></tr>
            <tr v-for="c in datos.compras" :key="c.transaccion_id">
              <td class="td num">{{ c.fechaRegistro }}</td><td class="td">{{ c.proveedor }}<div class="num text-xs text-muted">{{ c.idProv }}</div></td>
              <td class="td num">{{ c.establecimiento }}-{{ c.puntoEmision }}-{{ c.secuencial }}</td><td class="td num">{{ c.codSustento }}</td>
              <td class="td num text-right">{{ fmtMoney(c.baseImponible + c.baseImpExe + c.baseNoGraIva) }}</td><td class="td num text-right">{{ fmtMoney(c.baseImpGrav) }}</td><td class="td num text-right">{{ fmtMoney(c.montoIva) }}</td>
              <td class="td num">{{ c.retencion ? `${c.retencion.estab}-${c.retencion.pto}-${c.retencion.sec}` : '—' }}</td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-else-if="tab === 'ventas'" class="overflow-x-auto">
        <table class="w-full min-w-[820px] border-collapse text-sm">
          <thead class="bg-canvas"><tr><th class="th">Cliente</th><th class="th">Tipo</th><th class="th text-right">Comprob.</th><th class="th text-right">Base 0 / no obj.</th><th class="th text-right">Base gravada</th><th class="th text-right">IVA</th><th class="th text-right">Ret. IVA</th><th class="th text-right">Ret. renta</th></tr></thead>
          <tbody>
            <tr v-if="!datos.ventas.length"><td colspan="8" class="td py-8 text-center text-muted">Sin ventas en el mes.</td></tr>
            <tr v-for="(v, i) in datos.ventas" :key="i">
              <td class="td">{{ v.cliente }}<div class="num text-xs text-muted">{{ v.idCliente }}</div></td><td class="td">{{ tipoCmp[v.tipoComprobante] }}</td><td class="td num text-right">{{ v.numeroComprobantes }}</td>
              <td class="td num text-right">{{ fmtMoney(v.baseImponible + v.baseNoGraIva) }}</td><td class="td num text-right">{{ fmtMoney(v.baseImpGrav) }}</td><td class="td num text-right">{{ fmtMoney(v.montoIva) }}</td>
              <td class="td num text-right">{{ fmtMoney(v.valorRetIva) }}</td><td class="td num text-right">{{ fmtMoney(v.valorRetRenta) }}</td>
            </tr>
          </tbody>
        </table>
        <p class="mt-2 text-xs text-muted">Las notas de crédito se informan como tipo 04 con valores positivos; el SRI las resta. Ventas por establecimiento: <span v-for="e in datos.ventas_establecimiento" :key="e.codEstab" class="num mr-2">{{ e.codEstab }}: {{ fmtMoney(e.ventas) }}</span></p>
      </div>

      <div v-else class="overflow-x-auto">
        <table class="w-full min-w-[640px] border-collapse text-sm">
          <thead class="bg-canvas"><tr><th class="th">Comprobante</th><th class="th">Número</th><th class="th">Autorización</th></tr></thead>
          <tbody>
            <tr v-if="!datos.anulados.length"><td colspan="3" class="td py-8 text-center text-muted">Sin comprobantes anulados en el mes.</td></tr>
            <tr v-for="(x, i) in datos.anulados" :key="i"><td class="td">{{ tipoCmp[x.tipoComprobante] }}</td><td class="td num">{{ x.establecimiento }}-{{ x.puntoEmision }}-{{ x.secuencialInicio }}</td><td class="td num break-all">{{ x.autorizacion || '—' }}</td></tr>
          </tbody>
        </table>
      </div>
    </template>
  </section>
</template>
