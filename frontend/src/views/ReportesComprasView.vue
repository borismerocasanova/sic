<script setup>
import { onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import Icon from '../components/Icon.vue'
import { api } from '../lib/api'
import { descargarCsv } from '../lib/documentos'
import { fmtMoney } from '../lib/format'

const route = useRoute()
const hoy = new Date().toISOString().slice(0, 10)
const mes = hoy.slice(0, 8) + '01'
const tab = ref(route.query.proveedor ? 'cuenta' : 'resumen')

// ---- Resumen
const r = ref({ desde: mes, hasta: hoy, agrupar: 'proveedor', tipo: '' })
const resumen = ref(null)
async function cargarResumen() { resumen.value = (await api.get('/reportes/compras-gastos', { params: { ...r.value, tipo: r.value.tipo || undefined } })).data }
watch(r, cargarResumen, { deep: true })

// ---- Estado de cuenta
const proveedores = ref([])
const c = ref({ proveedor: route.query.proveedor ? Number(route.query.proveedor) : '', desde: mes, hasta: hoy })
const cuenta = ref(null)
async function cargarCuenta() {
  if (!c.value.proveedor) { cuenta.value = null; return }
  cuenta.value = (await api.get(`/reportes/estado-cuenta/${c.value.proveedor}`, { params: { desde: c.value.desde, hasta: c.value.hasta } })).data
}
watch(c, cargarCuenta, { deep: true })

onMounted(async () => {
  proveedores.value = (await api.get('/proveedores', { params: { limit: 200, activos: 0 } })).data.items
  cargarResumen()
  cargarCuenta()
})
const imprimir = () => window.print()
const agrupaciones = { proveedor: 'Proveedor', categoria: 'Categoría', mes: 'Mes', tipo: 'Tipo (compra/gasto)' }
</script>

<template>
  <section class="card flex flex-col gap-4 p-4 sm:p-5">
    <div class="inline-flex self-start rounded-ctl border border-line p-1 text-sm font-semibold print:hidden" role="tablist">
      <button type="button" role="tab" :aria-selected="tab === 'resumen'" class="rounded-lg px-4 py-2" :class="tab === 'resumen' ? 'bg-brand text-white' : 'text-ink-2'" @click="tab = 'resumen'">Compras y gastos</button>
      <button type="button" role="tab" :aria-selected="tab === 'cuenta'" class="rounded-lg px-4 py-2" :class="tab === 'cuenta' ? 'bg-brand text-white' : 'text-ink-2'" @click="tab = 'cuenta'">Estado de cuenta</button>
    </div>

    <template v-if="tab === 'resumen'">
      <div class="flex flex-wrap items-end gap-3">
        <div><label for="rp-d" class="label">Desde</label><input id="rp-d" v-model="r.desde" type="date" class="input" /></div>
        <div><label for="rp-h" class="label">Hasta</label><input id="rp-h" v-model="r.hasta" type="date" class="input" /></div>
        <div><label for="rp-a" class="label">Agrupar por</label><select id="rp-a" v-model="r.agrupar" class="input"><option v-for="(n, k) in agrupaciones" :key="k" :value="k">{{ n }}</option></select></div>
        <div><label for="rp-t" class="label">Tipo</label><select id="rp-t" v-model="r.tipo" class="input"><option value="">Todos</option><option value="COMPRA">Ingreso de mercadería</option><option value="GASTO">Gastos</option></select></div>
        <button type="button" class="btn-outline" @click="descargarCsv('/reportes/compras-gastos', { ...r, tipo: r.tipo || undefined }, `compras-gastos-${r.desde}-${r.hasta}`)"><Icon name="download" :size="16" /> CSV</button>
      </div>
      <div class="overflow-x-auto">
        <table class="w-full min-w-[720px] border-collapse text-sm">
          <thead class="bg-canvas"><tr><th class="th">{{ agrupaciones[r.agrupar] }}</th><th class="th text-right">Docs.</th><th class="th text-right">Subtotal</th><th class="th text-right">IVA</th><th class="th text-right">Total</th><th class="th text-right">Retenido</th><th class="th text-right">Pagado</th><th class="th text-right">Saldo</th></tr></thead>
          <tbody>
            <tr v-if="!resumen?.items.length"><td colspan="8" class="td py-8 text-center text-muted">Sin movimientos en el período.</td></tr>
            <tr v-for="f in resumen?.items" :key="f.grupo"><td class="td font-medium">{{ f.grupo }}</td><td class="td num text-right">{{ f.n }}</td><td class="td num text-right">{{ fmtMoney(f.sin_impuestos) }}</td><td class="td num text-right">{{ fmtMoney(f.iva) }}</td><td class="td num text-right font-medium">{{ fmtMoney(f.total) }}</td><td class="td num text-right">{{ fmtMoney(f.retenido) }}</td><td class="td num text-right">{{ fmtMoney(f.pagado) }}</td><td class="td num text-right">{{ fmtMoney(f.saldo) }}</td></tr>
          </tbody>
          <tfoot v-if="resumen?.items.length"><tr class="bg-canvas font-semibold"><td class="td">Total</td><td class="td num text-right">{{ resumen.totales.n }}</td><td class="td num text-right">{{ fmtMoney(resumen.totales.sin_impuestos) }}</td><td class="td num text-right">{{ fmtMoney(resumen.totales.iva) }}</td><td class="td num text-right">{{ fmtMoney(resumen.totales.total) }}</td><td class="td num text-right">{{ fmtMoney(resumen.totales.retenido) }}</td><td class="td num text-right">{{ fmtMoney(resumen.totales.pagado) }}</td><td class="td num text-right">{{ fmtMoney(resumen.totales.saldo) }}</td></tr></tfoot>
        </table>
      </div>
    </template>

    <template v-else>
      <div class="flex flex-wrap items-end gap-3 print:hidden">
        <div class="w-full sm:w-72"><label for="ec-p" class="label">Proveedor</label>
          <select id="ec-p" v-model="c.proveedor" class="input"><option value="">Seleccione…</option><option v-for="p in proveedores" :key="p.id" :value="p.id">{{ p.razon_social }}</option></select></div>
        <div><label for="ec-d" class="label">Desde</label><input id="ec-d" v-model="c.desde" type="date" class="input" /></div>
        <div><label for="ec-h" class="label">Hasta</label><input id="ec-h" v-model="c.hasta" type="date" class="input" /></div>
        <button type="button" class="btn-outline" :disabled="!cuenta" @click="descargarCsv(`/reportes/estado-cuenta/${c.proveedor}`, { desde: c.desde, hasta: c.hasta }, `estado-cuenta-${cuenta.proveedor.identificacion}`)"><Icon name="download" :size="16" /> CSV</button>
        <button type="button" class="btn-outline" :disabled="!cuenta" data-atajo="imprimir" @click="imprimir">Imprimir</button>
      </div>
      <p v-if="!cuenta" class="py-8 text-center text-sm text-muted">Seleccione un proveedor.</p>
      <template v-else>
        <div><h2 class="text-lg font-bold">{{ cuenta.proveedor.razon_social }}</h2><p class="num text-sm text-muted">{{ cuenta.proveedor.identificacion }} · del {{ cuenta.desde }} al {{ cuenta.hasta }}</p></div>
        <div class="overflow-x-auto">
          <table class="w-full min-w-[640px] border-collapse text-sm">
            <thead class="bg-canvas"><tr><th class="th">Fecha</th><th class="th">Tipo</th><th class="th">Detalle</th><th class="th text-right">Cargo</th><th class="th text-right">Abono</th><th class="th text-right">Saldo</th></tr></thead>
            <tbody>
              <tr class="bg-canvas/60"><td class="td" colspan="5">Saldo inicial</td><td class="td num text-right font-medium">{{ fmtMoney(cuenta.saldo_inicial) }}</td></tr>
              <tr v-for="(m, i) in cuenta.movimientos" :key="i"><td class="td">{{ m.fecha }}</td><td class="td">{{ m.tipo }}</td><td class="td break-words">{{ m.detalle }}</td><td class="td num text-right">{{ m.cargo ? fmtMoney(m.cargo) : '' }}</td><td class="td num text-right">{{ m.abono ? fmtMoney(m.abono) : '' }}</td><td class="td num text-right">{{ fmtMoney(m.saldo) }}</td></tr>
            </tbody>
            <tfoot><tr class="bg-canvas font-semibold"><td class="td" colspan="3">Totales del período</td><td class="td num text-right">{{ fmtMoney(cuenta.cargos) }}</td><td class="td num text-right">{{ fmtMoney(cuenta.abonos) }}</td><td class="td num text-right">{{ fmtMoney(cuenta.saldo_final) }}</td></tr></tfoot>
          </table>
        </div>
      </template>
    </template>
  </section>
</template>
