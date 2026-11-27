<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import FiltrosDrawer from '../components/FiltrosDrawer.vue'
import FacturaCambios from '../components/FacturaCambios.vue'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { descargarCsv } from '../lib/documentos'
import { fmtMoney, fmtPeriodo } from '../lib/format'
import { useToast } from '../stores/toast'

const toast = useToast()
const hoy = new Date().toISOString().slice(0, 10)
const pestana = ref('descuentos')
const f = ref({ desde: hoy.slice(0, 8) + '01', hasta: hoy, establecimiento_id: '', usuario_id: '', pct_min: '', alerta: '', q: '', tipo: '', orden: 'importe' })
const vacio = { ...f.value }
const data = ref(null)
const ordenTop = ref('importe') // orden del cuadro de más vendidos de la pestaña de descuentos
const top = ref([]) // más vendidos del período (resumen dentro de la pestaña de descuentos)
const cat = ref({ establecimientos: [] })
const page = ref(1)
const cargando = ref(false)

const ruta = computed(() => ({ descuentos: '/ventas/reportes/descuentos', anulaciones: '/ventas/reportes/anulaciones', productos: '/ventas/reportes/productos' })[pestana.value])
const params = () => {
  const p = { desde: f.value.desde, hasta: f.value.hasta, establecimiento_id: f.value.establecimiento_id || undefined }
  if (pestana.value === 'descuentos') Object.assign(p, { usuario_id: f.value.usuario_id || undefined, pct_min: f.value.pct_min || undefined, alerta: f.value.alerta || undefined, q: f.value.q.trim() || undefined })
  else if (pestana.value === 'productos') Object.assign(p, { q: f.value.q.trim() || undefined, orden: f.value.orden, limit: 50 })
  else p.tipo = f.value.tipo || undefined
  return p
}
async function cargarTop() {
  top.value = (await api.get('/ventas/reportes/productos', { params: { desde: f.value.desde, hasta: f.value.hasta, establecimiento_id: f.value.establecimiento_id || undefined, orden: ordenTop.value, limit: 10 } })).data.items
}
watch(ordenTop, () => cargarTop().catch((e) => toast.error(errorMessage(e))))
async function cargar() {
  cargando.value = true
  try {
    data.value = (await api.get(ruta.value, { params: { ...params(), page: page.value, limit: 50 } })).data
    if (pestana.value === 'descuentos' && page.value === 1) await cargarTop()
  } catch (e) { toast.error(errorMessage(e)) } finally { cargando.value = false }
}
let t
watch([f, pestana], () => { page.value = 1; data.value = null; clearTimeout(t); t = setTimeout(cargar, 250) }, { deep: true })
onMounted(async () => { cat.value = (await api.get('/catalogos')).data; cargar() })

const describir = (k, v) => ({
  desde: fmtPeriodo(f.value.desde, f.value.hasta), hasta: null,
  establecimiento_id: cat.value.establecimientos.find((a) => a.id == v)?.nombre,
  usuario_id: null, pct_min: pestana.value === 'descuentos' && v ? `Desde ${v}%` : null,
  alerta: pestana.value === 'descuentos' ? { minimo: 'Bajo el precio mínimo', costo: 'Bajo el costo' }[v] : null,
  q: ['descuentos', 'productos'].includes(pestana.value) && v ? `«${v}»` : null,
  orden: pestana.value === 'productos' ? ({ importe: 'Por total vendido', cantidad: 'Por cantidad vendida', stock_asc: 'Por stock (menor primero)', stock_desc: 'Por stock (mayor primero)' })[v] : null,
  tipo: pestana.value === 'anulaciones' ? { anuladas: 'Solo anuladas', editadas: 'Solo editadas' }[v] : null,
}[k] ?? null)
const maxImporte = computed(() => Math.max(1, ...(data.value?.items ?? []).map((i) => Number(pestana.value === 'productos' && f.value.orden === 'cantidad' ? i.cantidad : i.importe))))
const paginas = computed(() => Math.max(1, Math.ceil((data.value?.total ?? 0) / 50)))
const verAgencias = computed(() => (cat.value.establecimientos?.length ?? 0) > 1)
// Detalle desplegable de cada factura anulada / editada (se consulta al abrirlo)
const abiertos = ref({})
const detalles = ref({})
async function alternar(id) {
  abiertos.value = { ...abiertos.value, [id]: !abiertos.value[id] }
  if (abiertos.value[id] && !detalles.value[id]) {
    try { detalles.value = { ...detalles.value, [id]: (await api.get(`/ventas/reportes/anulaciones/${id}`)).data } } catch (e) { abiertos.value = { ...abiertos.value, [id]: false }; toast.error(errorMessage(e)) }
  }
}
const fecha = (s) => (s ? String(s).slice(0, 10) : '')
const maxPct = computed(() => Math.max(1, ...(data.value?.por?.cajero ?? []).map((x) => Number(x.pct))))
const orden = ['0-5', '5-10', '10-20', '20-30', '30+']
const rangos = computed(() => orden.map((r) => data.value?.por.rango.find((x) => x.rango === r) ?? { rango: r, lineas: 0, descuento: 0 }))
const maxRango = computed(() => Math.max(1, ...rangos.value.map((r) => Number(r.descuento))))
</script>

<template>
  <section class="flex min-w-0 flex-col gap-4 overflow-x-clip">
    <div class="flex gap-2" role="tablist">
      <button type="button" role="tab" :aria-selected="pestana === 'descuentos'" :class="pestana === 'descuentos' ? 'btn-primary' : 'btn-outline'" @click="pestana = 'descuentos'">Descuentos</button>
      <button type="button" role="tab" :aria-selected="pestana === 'anulaciones'" :class="pestana === 'anulaciones' ? 'btn-primary' : 'btn-outline'" @click="pestana = 'anulaciones'">Anulaciones y ediciones</button>
      <button type="button" role="tab" :aria-selected="pestana === 'productos'" :class="pestana === 'productos' ? 'btn-primary' : 'btn-outline'" @click="pestana = 'productos'">Más vendidos</button>
    </div>

    <FiltrosDrawer v-model="f" :defaults="vacio" :describir="describir" :fijos="['desde']">
      <template #default="{ f: x }">
        <div class="grid grid-cols-2 gap-3"><div><label for="rv-d" class="label">Desde</label><input id="rv-d" v-model="x.desde" type="date" class="input" /></div><div><label for="rv-h" class="label">Hasta</label><input id="rv-h" v-model="x.hasta" type="date" class="input" /></div></div>
        <div v-if="verAgencias"><label for="rv-a" class="label">Agencia</label><select id="rv-a" v-model="x.establecimiento_id" class="input"><option value="">Todas</option><option v-for="a in cat.establecimientos" :key="a.id" :value="a.id">{{ a.codigo }} · {{ a.nombre }}</option></select></div>
        <template v-if="pestana === 'descuentos'">
          <div><label for="rv-p" class="label">Descuento desde (%)</label><input id="rv-p" v-model="x.pct_min" type="number" min="0" max="100" step="1" class="input" inputmode="decimal" /></div>
          <div><label for="rv-l" class="label">Alerta</label><select id="rv-l" v-model="x.alerta" class="input"><option value="">Todos</option><option value="minimo">Bajo el precio mínimo</option><option value="costo">Bajo el costo</option></select></div>
          <div><label for="rv-q" class="label">Buscar</label><input id="rv-q" v-model="x.q" class="input" placeholder="Factura, cliente o producto" /></div>
        </template>
        <template v-else-if="pestana === 'productos'">
          <div><label for="rv-pq" class="label">Producto</label><input id="rv-pq" v-model="x.q" class="input" placeholder="Nombre, código o código de barras" /></div>
          <div><label for="rv-po" class="label">Ordenar por</label><select id="rv-po" v-model="x.orden" class="input"><option value="importe">Total vendido</option><option value="cantidad">Cantidad vendida</option><option value="stock_asc">Stock: menor primero</option><option value="stock_desc">Stock: mayor primero</option></select></div>
        </template>
        <div v-else><label for="rv-t" class="label">Mostrar</label><select id="rv-t" v-model="x.tipo" class="input"><option value="">Anuladas y editadas</option><option value="anuladas">Solo anuladas</option><option value="editadas">Solo editadas</option></select></div>
      </template>
      <template #acciones><button type="button" class="btn-outline h-10 px-3" :disabled="!data?.items.length" aria-label="Exportar CSV" @click="descargarCsv(ruta, params(), pestana + `-${f.desde}-${f.hasta}`)"><Icon name="download" :size="16" /> <span class="max-sm:hidden">CSV</span></button></template>
    </FiltrosDrawer>

    <p v-if="!data" class="text-muted">{{ cargando ? 'Cargando…' : '' }}</p>

    <template v-else-if="pestana === 'descuentos'">
      <div class="grid grid-cols-2 gap-3 lg:grid-cols-5">
        <div class="card col-span-2 p-4 lg:col-span-1"><p class="text-xs text-muted">Total descontado</p><p class="num text-2xl font-medium">{{ fmtMoney(data.totales.descuento) }}</p><p class="num text-xs text-muted">{{ data.totales.pct }}% de {{ fmtMoney(data.totales.bruto) }} vendido</p></div>
        <div class="card p-4"><p class="text-xs text-muted">Facturas con descuento</p><p class="num text-xl font-medium">{{ data.totales.facturas_con_descuento }}</p><p class="text-xs text-muted">de {{ data.totales.facturas }}</p></div>
        <div class="card p-4"><p class="text-xs text-muted">Líneas con descuento</p><p class="num text-xl font-medium">{{ data.totales.lineas }}</p></div>
        <div class="card p-4"><p class="text-xs text-muted">Bajo el precio mínimo</p><p class="num text-xl font-medium" :class="data.totales.bajo_minimo ? 'text-warn-ink' : 'text-muted'">{{ data.totales.bajo_minimo }}</p></div>
        <div class="card p-4"><p class="text-xs text-muted">Bajo el costo</p><p class="num text-xl font-medium" :class="data.totales.bajo_costo ? 'text-bad-ink' : 'text-muted'">{{ data.totales.bajo_costo }}</p></div>
      </div>

      <div class="grid grid-cols-[minmax(0,1fr)] gap-4 lg:grid-cols-2">
        <div class="card min-w-0 p-4 sm:p-5">
          <h2 class="text-base font-bold">Por cajero <span class="text-xs font-normal text-muted">(% sobre lo que vendió)</span></h2>
          <p v-if="!data.por.cajero.length" class="py-4 text-sm text-muted">Sin descuentos en el período.</p>
          <ul v-else class="mt-2 flex flex-col gap-2 text-sm">
            <li v-for="c in data.por.cajero" :key="c.clave">
              <div class="flex justify-between gap-2"><span class="min-w-0 truncate">{{ c.nombre }} <span class="text-xs text-muted">{{ c.facturas }} fact.</span></span><span class="num shrink-0 font-medium">{{ fmtMoney(c.descuento) }} · {{ c.pct }}%</span></div>
              <div class="mt-1 h-1.5 rounded bg-canvas"><div class="h-1.5 rounded bg-brand" :style="{ width: (Number(c.pct) / maxPct) * 100 + '%' }"></div></div>
            </li>
          </ul>
        </div>
        <div class="card min-w-0 p-4 sm:p-5">
          <h2 class="text-base font-bold">Por vendedor</h2>
          <ul class="mt-2 divide-y divide-line text-sm"><li v-for="v in data.por.vendedor" :key="v.clave" class="flex justify-between gap-2 py-1.5"><span class="min-w-0 truncate">{{ v.clave }} <span class="text-xs text-muted">{{ v.facturas }} fact.</span></span><span class="num shrink-0 font-medium">{{ fmtMoney(v.descuento) }} · {{ v.pct }}%</span></li></ul>
          <h2 class="mt-4 text-base font-bold">Por tramo de descuento</h2>
          <ul class="mt-2 flex flex-col gap-1.5 text-sm">
            <li v-for="r in rangos" :key="r.rango" class="flex min-w-0 items-center gap-2"><span class="w-12 shrink-0 text-xs sm:w-14 sm:text-sm">{{ r.rango }}%</span><div class="h-2 min-w-0 flex-1 rounded bg-canvas"><div class="h-2 rounded bg-accent" :style="{ width: (Number(r.descuento) / maxRango) * 100 + '%' }"></div></div><span class="num w-24 shrink-0 text-right text-xs sm:w-28 sm:text-sm">{{ fmtMoney(r.descuento) }} <span class="text-xs text-muted">({{ r.lineas }})</span></span></li>
          </ul>
        </div>
        <div v-if="data.por.agencia.length > 1" class="card min-w-0 p-4 sm:p-5">
          <h2 class="text-base font-bold">Por agencia</h2>
          <ul class="mt-2 divide-y divide-line text-sm"><li v-for="a in data.por.agencia" :key="a.clave" class="flex justify-between gap-2 py-1.5"><span class="min-w-0 truncate">{{ a.nombre }}</span><span class="num shrink-0 font-medium">{{ fmtMoney(a.descuento) }} · {{ a.pct }}%</span></li></ul>
        </div>
        <div class="card min-w-0 p-4 sm:p-5">
          <h2 class="text-base font-bold">Productos con más descuento</h2>
          <ul class="mt-2 divide-y divide-line text-sm"><li v-for="p in data.por.producto" :key="p.clave" class="flex justify-between gap-2 py-1.5"><span class="min-w-0 truncate">{{ p.descripcion ?? p.nombre }}</span><span class="num shrink-0 font-medium">{{ fmtMoney(p.descuento) }} · {{ p.pct }}%</span></li></ul>
        </div>
        <div class="card min-w-0 p-4 sm:p-5">
          <div class="flex flex-wrap items-center justify-between gap-2"><h2 class="text-base font-bold">Productos más vendidos</h2><button type="button" class="btn-ghost h-8 shrink-0 px-2 text-xs" @click="pestana = 'productos'">Ver todos</button></div>
          <div class="mt-2"><label for="rv-ot" class="sr-only">Ordenar por</label><select id="rv-ot" v-model="ordenTop" class="input h-10 text-sm"><option value="importe">Ordenar: total vendido</option><option value="cantidad">Ordenar: cantidad vendida</option><option value="stock_asc">Ordenar: stock, menor primero</option><option value="stock_desc">Ordenar: stock, mayor primero</option></select></div>
          <p v-if="!top.length" class="py-4 text-sm text-muted">Sin ventas en el período.</p>
          <ol v-else class="mt-2 divide-y divide-line text-sm">
            <li v-for="(p, n) in top" :key="p.id" class="py-1.5">
              <div class="flex items-start gap-2"><span class="num w-5 shrink-0 text-xs text-muted">{{ n + 1 }}</span><span class="min-w-0 flex-1 truncate">{{ p.nombre }}</span><span class="num shrink-0 font-medium">{{ fmtMoney(p.importe) }}</span></div>
              <p class="num ml-7 text-xs text-muted">{{ Number(p.cantidad) }} vendidas · <span v-if="p.controla_stock" :class="p.bajo_minimo ? 'font-semibold text-bad-ink' : ''">stock {{ Number(p.stock) }}<template v-if="p.bajo_minimo"> (bajo mínimo)</template></span><span v-else>no controla stock</span></p>
            </li>
          </ol>
        </div>
      </div>

      <div class="card p-4 sm:p-5">
        <h2 class="text-base font-bold">Detalle <span class="text-xs font-normal text-muted">(mayor descuento primero)</span></h2>
        <p v-if="!data.items.length" class="py-8 text-center text-sm text-muted">No hay descuentos con esos filtros.</p>
        <template v-else>
          <ul class="mt-2 divide-y divide-line md:hidden">
            <li v-for="i in data.items" :key="i.venta_id + i.codigo + i.precio_neto" class="py-3 text-sm">
              <div class="flex justify-between gap-2"><span class="num font-medium">{{ i.numero }}</span><span class="num font-semibold" :class="Number(i.pct) >= 20 ? 'text-bad-ink' : ''">{{ Number(i.pct).toFixed(1) }}%</span></div>
              <p>{{ i.producto }}</p>
              <p class="text-xs text-muted">{{ fecha(i.fecha_emision) }} · {{ i.cliente }} · Cajero {{ i.cajero }}</p>
              <p class="num text-xs">{{ fmtMoney(i.precio_lista) }} → {{ fmtMoney(i.precio_neto) }} (−{{ fmtMoney(i.descuento) }})</p>
              <p v-if="i.bajo_minimo || Number(i.bajo_costo)" class="mt-1 flex gap-1.5"><span v-if="i.bajo_minimo && Number(i.bajo_minimo)" class="badge bg-warn-tint text-warn-ink">Bajo mínimo</span><span v-if="Number(i.bajo_costo)" class="badge bg-bad-tint text-bad-ink">Bajo costo</span></p>
            </li>
          </ul>
          <div class="mt-2 hidden overflow-x-auto md:block">
            <table class="w-full min-w-[860px] text-sm">
              <thead><tr class="text-left text-xs text-muted"><th class="py-2 pr-3">Fecha</th><th class="pr-3">Factura</th><th class="pr-3">Cliente</th><th class="pr-3">Producto</th><th class="pr-3">Cajero / vendedor</th><th class="pr-3 text-right">Lista</th><th class="pr-3 text-right">Neto</th><th class="pr-3 text-right">Desc.</th><th>Alerta</th></tr></thead>
              <tbody class="divide-y divide-line">
                <tr v-for="i in data.items" :key="i.venta_id + i.codigo + i.precio_neto">
                  <td class="py-2 pr-3 whitespace-nowrap">{{ fecha(i.fecha_emision) }}</td><td class="num pr-3">{{ i.numero }}</td><td class="pr-3">{{ i.cliente }}</td><td class="pr-3">{{ i.producto }}</td>
                  <td class="pr-3">{{ i.cajero }}<span v-if="i.vendedor !== i.cajero" class="block text-xs text-muted">{{ i.vendedor }}</span></td>
                  <td class="num pr-3 text-right">{{ fmtMoney(i.precio_lista) }}</td><td class="num pr-3 text-right">{{ fmtMoney(i.precio_neto) }}</td>
                  <td class="num pr-3 text-right"><b :class="Number(i.pct) >= 20 ? 'text-bad-ink' : ''">{{ Number(i.pct).toFixed(1) }}%</b><span class="block text-xs text-muted">{{ fmtMoney(i.descuento) }}</span></td>
                  <td><span v-if="Number(i.bajo_minimo)" class="badge bg-warn-tint text-warn-ink">Bajo mínimo</span> <span v-if="Number(i.bajo_costo)" class="badge bg-bad-tint text-bad-ink">Bajo costo</span></td>
                </tr>
              </tbody>
            </table>
          </div>
          <div class="mt-3 flex items-center justify-between text-sm text-muted">
            <span>{{ data.total }} línea(s)</span>
            <span class="flex items-center gap-2"><button type="button" class="btn-outline h-8 px-3" :disabled="page <= 1" @click="page--; cargar()">Anterior</button>{{ page }} / {{ paginas }}<button type="button" class="btn-outline h-8 px-3" :disabled="page >= paginas" @click="page++; cargar()">Siguiente</button></span>
          </div>
        </template>
        <p class="mt-3 text-xs text-muted">Se revisan facturas emitidas (no anuladas), con el descuento aplicado en cada línea. «Bajo mínimo» y «bajo costo» comparan el precio neto con el precio mínimo y el costo actuales del producto.</p>
      </div>
    </template>

    <template v-else-if="pestana === 'productos'">
      <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="card col-span-2 p-4 lg:col-span-1"><p class="text-xs text-muted">Total vendido (sin IVA)</p><p class="num text-2xl font-medium">{{ fmtMoney(data.totales.importe) }}</p><p class="text-xs text-muted">{{ data.totales.productos }} producto(s) distintos</p></div>
        <div class="card p-4"><p class="text-xs text-muted">Unidades vendidas</p><p class="num text-xl font-medium">{{ Number(data.totales.cantidad) }}</p></div>
        <div class="card p-4"><p class="text-xs text-muted">Mostrados</p><p class="num text-xl font-medium">{{ fmtMoney(data.totales.importe_mostrado) }}</p><p class="num text-xs text-muted">{{ data.totales.importe ? ((data.totales.importe_mostrado / data.totales.importe) * 100).toFixed(0) : 0 }}% del total</p></div>
        <div class="card p-4"><p class="text-xs text-muted">Con stock bajo</p><p class="num text-xl font-medium" :class="data.totales.bajo_minimo ? 'text-bad-ink' : 'text-muted'">{{ data.totales.bajo_minimo }}</p><p class="text-xs text-muted">en el mínimo o menos</p></div>
      </div>
      <div class="card p-4 sm:p-5">
        <h2 class="text-base font-bold">Productos más vendidos <span class="text-xs font-normal text-muted">({{ ({ cantidad: 'por cantidad vendida', stock_asc: 'por stock, menor primero', stock_desc: 'por stock, mayor primero' })[f.orden] ?? 'por total vendido' }})</span></h2>
        <p v-if="!data.items.length" class="py-8 text-center text-sm text-muted">No hay ventas con esos filtros.</p>
        <template v-else>
          <ol class="mt-2 divide-y divide-line md:hidden">
            <li v-for="(i, n) in data.items" :key="i.id" class="py-3 text-sm">
              <div class="flex items-start gap-2"><span class="num grid size-6 shrink-0 place-items-center rounded-lg bg-brand-tint text-xs text-brand-deep">{{ n + 1 }}</span><p class="min-w-0 flex-1 break-words font-medium">{{ i.nombre }}</p><span class="num shrink-0 font-semibold">{{ fmtMoney(i.importe) }}</span></div>
              <div class="mt-1.5 h-1.5 rounded bg-canvas"><div class="h-1.5 rounded bg-brand" :style="{ width: (Number(f.orden === 'cantidad' ? i.cantidad : i.importe) / maxImporte) * 100 + '%' }"></div></div>
              <p class="num mt-1.5 flex flex-wrap items-center gap-x-3 text-xs text-muted"><span>{{ Number(i.cantidad) }} vendidas</span><span>{{ i.facturas }} fact.</span>
                <span v-if="i.controla_stock" :class="i.bajo_minimo ? 'font-semibold text-bad-ink' : ''">Stock {{ Number(i.stock) }}<template v-if="i.bajo_minimo"> · bajo mínimo</template></span><span v-else>No controla stock</span></p>
            </li>
          </ol>
          <div class="mt-2 hidden overflow-x-auto md:block">
            <table class="w-full min-w-[720px] text-sm">
              <thead><tr class="text-left text-xs text-muted"><th class="py-2 pr-3">#</th><th class="pr-3">Producto</th><th class="pr-3 text-right"><button type="button" class="cursor-pointer font-semibold hover:text-ink" :class="f.orden === 'cantidad' ? 'text-brand-deep' : ''" @click="f = { ...f, orden: 'cantidad' }">Vendidas{{ f.orden === 'cantidad' ? ' ↓' : '' }}</button></th>
                  <th class="pr-3 text-right"><button type="button" class="cursor-pointer font-semibold hover:text-ink" :class="f.orden === 'importe' ? 'text-brand-deep' : ''" @click="f = { ...f, orden: 'importe' }">Total vendido{{ f.orden === 'importe' ? ' ↓' : '' }}</button></th><th class="pr-3 text-right">Facturas</th>
                  <th class="text-right"><button type="button" class="cursor-pointer font-semibold hover:text-ink" :class="f.orden.startsWith('stock') ? 'text-brand-deep' : ''" @click="f = { ...f, orden: f.orden === 'stock_asc' ? 'stock_desc' : 'stock_asc' }">Stock actual{{ f.orden === 'stock_asc' ? ' ↑' : f.orden === 'stock_desc' ? ' ↓' : '' }}</button></th></tr></thead>
              <tbody class="divide-y divide-line">
                <tr v-for="(i, n) in data.items" :key="i.id">
                  <td class="num py-2 pr-3 text-muted">{{ n + 1 }}</td>
                  <td class="pr-3"><span class="font-medium">{{ i.nombre }}</span><span class="num block text-xs text-muted">{{ i.codigo }}</span><div class="mt-1 h-1 w-40 rounded bg-canvas"><div class="h-1 rounded bg-brand" :style="{ width: (Number(f.orden === 'cantidad' ? i.cantidad : i.importe) / maxImporte) * 100 + '%' }"></div></div></td>
                  <td class="num pr-3 text-right">{{ Number(i.cantidad) }}</td><td class="num pr-3 text-right font-medium">{{ fmtMoney(i.importe) }}</td><td class="num pr-3 text-right">{{ i.facturas }}</td>
                  <td class="num text-right"><template v-if="i.controla_stock"><span :class="i.bajo_minimo ? 'font-semibold text-bad-ink' : ''">{{ Number(i.stock) }}</span><span v-if="i.bajo_minimo" class="badge ml-1.5 bg-bad-tint text-bad-ink">Bajo mínimo</span></template><span v-else class="text-xs text-muted">No controla</span></td>
                </tr>
              </tbody>
            </table>
          </div>
        </template>
        <p class="mt-3 text-xs text-muted">Facturas emitidas (no anuladas), importes sin IVA y sin descontar devoluciones por nota de crédito. El stock es el actual{{ f.establecimiento_id ? ' de la agencia elegida' : ' de toda la empresa' }}; «bajo mínimo» significa en el stock mínimo del producto o por debajo.</p>
      </div>
    </template>

    <template v-else>
      <div class="grid grid-cols-3 gap-3">
        <div class="card p-4"><p class="text-xs text-muted">Anuladas</p><p class="num text-xl font-medium">{{ data.totales.anuladas }}</p></div>
        <div class="card p-4"><p class="text-xs text-muted">Monto anulado</p><p class="num text-xl font-medium">{{ fmtMoney(data.totales.monto_anulado) }}</p></div>
        <div class="card p-4"><p class="text-xs text-muted">Editadas</p><p class="num text-xl font-medium">{{ data.totales.editadas }}</p></div>
      </div>
      <div class="card p-4 sm:p-5">
        <p v-if="!data.items.length" class="py-8 text-center text-sm text-muted">No hay facturas anuladas ni editadas en el período.</p>
        <ul v-else class="divide-y divide-line">
          <li v-for="i in data.items" :key="i.id" class="py-3 text-sm">
            <div class="flex flex-wrap items-center justify-between gap-2"><span><span class="num font-medium">{{ i.numero }}</span> <span class="badge" :class="i.estado === 'ANULADA' ? 'bg-bad-tint text-bad-ink' : 'bg-warn-tint text-warn-ink'">{{ i.estado === 'ANULADA' ? 'Anulada' : `Editada (${i.ediciones})` }}</span></span><span class="num font-medium">{{ fmtMoney(i.importe_total) }}</span></div>
            <p class="text-xs text-muted">{{ fecha(i.fecha_emision) }} · {{ i.cliente }} · Cajero {{ i.cajero }}<template v-if="verAgencias"> · {{ i.agencia }}</template></p>
            <p v-if="i.estado === 'ANULADA'" class="mt-1">Anulada el {{ fecha(i.anulada_at) }} por <b>{{ i.anulada_por || '—' }}</b>: {{ i.motivo_anulacion || 'sin motivo' }}</p>
            <p v-else class="mt-1">Última edición {{ fecha(i.editada_at) }} por <b>{{ i.editada_por || '—' }}</b></p>
            <button type="button" class="mt-1 cursor-pointer text-sm font-medium text-brand-deep underline" :aria-expanded="!!abiertos[i.id]" @click="alternar(i.id)">{{ abiertos[i.id] ? 'Ocultar detalle' : i.estado === 'ANULADA' ? 'Ver datos de la factura' : 'Ver qué se cambió' }}</button>
            <FacturaCambios v-if="abiertos[i.id] && detalles[i.id]" :d="detalles[i.id]" />
            <p v-else-if="abiertos[i.id]" class="mt-2 text-xs text-muted">Cargando…</p>
          </li>
        </ul>
      </div>
    </template>
  </section>
</template>
