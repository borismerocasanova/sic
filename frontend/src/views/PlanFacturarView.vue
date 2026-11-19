<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import AjustePrecioModal from '../components/AjustePrecioModal.vue'
import Icon from '../components/Icon.vue'
import PagosEditor from '../components/PagosEditor.vue'
import { api, errorMessage } from '../lib/api'
import { fmtMoney, r2 } from '../lib/format'
import { nuevoPago, pagoCompleto, pagoPayload, sumaPagos } from '../lib/pagos'
import { calcularTotales, repartirTotal } from '../lib/totales'
import { useToast } from '../stores/toast'

/**
 * Factura de un retiro contra un plan acumulativo: el cliente se lleva los productos que indique (los del plan u otros) y el total
 * se descuenta de lo acumulado; si lo acumulado no alcanza, el resto se cobra ahora. Un plan admite varias facturas.
 */
const route = useRoute()
const router = useRouter()
const toast = useToast()
const plan = ref(null)
const volver = () => router.push(`/planes/${route.params.id}`)

const cat = ref({ formas_pago: [], entidades_financieras: [], cuentas_empresa: [], tipos_tarjeta: [], vendedores: [], vendedor_modo: 'USUARIO' })
const controlaMinimo = computed(() => cat.value.controlar_descuento_maximo !== false)
const disponible = ref(0)
const lineas = ref([]) // { producto_id, codigo, nombre, producto:{tarifa}, cantidad, pvp (texto, con IVA), lista, minimo, delPlan }
const lineaAjuste = ref(null)
const ajusteTotal = ref(false)

const conIva = (sinIva, t) => r2(Number(sinIva) * (1 + Number(t) / 100))
const pct = (l) => (l.lista > 0 ? Math.max(0, (1 - Number(l.pvp) / l.lista) * 100) : 0)
const bajoMinimo = (l) => controlaMinimo.value && pct(l) > 0 && Number(l.pvp) < l.minimo - 0.004
const totales = computed(() => calcularTotales(lineas.value.map((l) => ({
  producto: l.producto, cantidad: Number(l.cantidad) || 0, descuento: 0,
  precio: Math.round((Number(l.pvp) / (1 + Number(l.producto.tarifa) / 100)) * 1e6) / 1e6, pvp: Number(l.pvp),
}))))
const total = computed(() => totales.value.total)
const aplicado = computed(() => r2(Math.min(disponible.value, total.value)))
const resto = computed(() => r2(total.value - aplicado.value))
const saldoFinal = computed(() => r2(Math.max(0, disponible.value - total.value)))
const totalLista = computed(() => r2(lineas.value.reduce((s, l) => s + r2((Number(l.cantidad) || 0) * l.lista), 0)))
const totalMinimo = computed(() => (controlaMinimo.value ? r2(lineas.value.reduce((s, l) => s + r2((Number(l.cantidad) || 0) * l.minimo), 0)) : 0))
function aplicarTotal(deseado) {
  const r = repartirTotal(lineas.value.map((l) => ({ cantidad: Number(l.cantidad) || 0, lista: l.lista, minimo: l.minimo })), Number(deseado), controlaMinimo.value)
  lineas.value.forEach((l, i) => { l.pvp = Number(r.pvps[i]).toFixed(2) })
  ajusteTotal.value = false
  toast.ok(r.pct > 0 ? `Descuento de ${r.pct.toFixed(2)}% aplicado. Total: ${fmtMoney(r.total)}.` : 'Descuentos quitados.')
}

let detallePor = {}
// Productos del plan que aún no se retiran por completo (atajo para agregarlos con su descuento acordado)
const pendientes = computed(() => (plan.value?.detalles ?? [])
  .map((d) => ({ ...d, falta: Math.max(0, Number(d.cantidad) - Number(d.retirado || 0)) }))
  .filter((d) => d.falta > 0.00005 && !lineas.value.some((l) => l.producto_id === d.producto_id)))
function agregarDelPlan(d) {
  const lista = plan.value.precio_congelado == 1 ? conIva(d.precio_unitario, d.tarifa) : conIva(d.precio_actual, d.tarifa_actual)
  const pvp = r2(lista * (1 - (Number(d.descuento_pct) || 0) / 100))
  lineas.value.push({ producto_id: d.producto_id, codigo: d.codigo, nombre: d.descripcion, producto: { tarifa: Number(d.tarifa_actual) }, cantidad: d.falta, pvp: pvp.toFixed(2), lista, minimo: conIva(d.precio_minimo ?? d.precio_actual, d.tarifa_actual), delPlan: true })
}

// Búsqueda de otros productos
const qProd = ref('')
const resultados = ref([])
const abierto = ref(false)
const raiz = ref(null)
let t
watch(qProd, () => {
  clearTimeout(t)
  t = setTimeout(async () => {
    resultados.value = qProd.value.trim().length < 2 ? [] : (await api.get('/productos', { params: { q: qProd.value.trim(), limit: 8 } })).data.items
    abierto.value = true
  }, 250)
})
const fuera = (e) => { if (raiz.value && !raiz.value.contains(e.target)) abierto.value = false }
onBeforeUnmount(() => document.removeEventListener('mousedown', fuera))
function agregar(p) {
  const e = lineas.value.find((l) => l.producto_id === p.id)
  if (e) e.cantidad = Number(e.cantidad) + 1
  else {
    const d = detallePor[p.id]
    const lista = d && plan.value.precio_congelado == 1 ? conIva(d.precio_unitario, d.tarifa) : conIva(p.precio, p.tarifa)
    const pvp = d ? r2(lista * (1 - (Number(d.descuento_pct) || 0) / 100)) : lista
    lineas.value.push({ producto_id: p.id, codigo: p.codigo, nombre: p.nombre, producto: { tarifa: Number(p.tarifa) }, cantidad: 1, pvp: pvp.toFixed(2), lista, minimo: conIva(p.precio_minimo_efectivo ?? p.precio, p.tarifa), delPlan: !!d })
  }
  qProd.value = ''
  resultados.value = []
  abierto.value = false
}

// Pagos de lo que falta: el monto acompaña al faltante mientras haya un solo pago
const pagos = ref([])
const vendedor = ref('')
watch([resto, () => cat.value.formas_pago.length], () => {
  if (!cat.value.formas_pago.length) return
  if (resto.value > 0.004 && !pagos.value.length) pagos.value = [nuevoPago(cat.value, '01', resto.value.toFixed(2))]
  else if (resto.value <= 0.004) pagos.value = []
  else if (pagos.value.length === 1) pagos.value[0].monto = resto.value.toFixed(2)
}, { immediate: true })
const faltante = computed(() => r2(resto.value - sumaPagos(pagos.value)))
const modoEmpleado = computed(() => cat.value.vendedor_modo === 'EMPLEADO')
const lineasOk = computed(() => lineas.value.length > 0 && lineas.value.every((l) => Number(l.cantidad) > 0 && Number(l.pvp) > 0 && !bajoMinimo(l)))
const listo = computed(() => lineasOk.value && total.value > 0 && faltante.value <= 0.004 && pagos.value.every((p) => !(Number(p.monto) > 0) || pagoCompleto(p, cat.value)) && (!modoEmpleado.value || !!vendedor.value))

const error = ref('')
const enviando = ref(false)
async function guardar() {
  error.value = ''
  enviando.value = true
  try {
    const { data } = await api.post(`/planes/${plan.value.id}/facturar`, {
      items: lineas.value.map((l) => ({ producto_id: l.producto_id, cantidad: Number(l.cantidad), descuento_pct: pct(l) })),
      pagos: pagos.value.filter((p) => Number(p.monto) > 0).map((p) => ({ ...pagoPayload(p, cat.value), total: Number(p.monto) })),
      vendedor_empleado_id: vendedor.value || undefined,
    })
    toast.ok(`Factura ${data.numero} emitida. ${data.plan_completado ? 'El plan quedó completado.' : `Saldo del plan: ${fmtMoney(data.saldo)}.`}`)
    router.push(`/planes/${plan.value.id}`)
  } catch (e) { error.value = errorMessage(e) } finally { enviando.value = false }
}

onMounted(async () => {
  document.addEventListener('mousedown', fuera)
  try {
    ;[cat.value, plan.value] = (await Promise.all([api.get('/catalogos'), api.get(`/planes/${route.params.id}`)])).map((r) => r.data)
  } catch (e) { toast.error(errorMessage(e)); return volver() }
  if (plan.value.estado !== 'ACTIVO' || plan.value.disponible <= 0.004) { toast.error('El plan no tiene saldo disponible: registre un abono antes de facturar.'); return volver() }
  disponible.value = Number(plan.value.disponible)
  detallePor = Object.fromEntries(plan.value.detalles.map((d) => [d.producto_id, d]))
  const mi = cat.value.mi_vendedor?.empleado_id
  if (cat.value.vendedor_modo === 'EMPLEADO' && mi && cat.value.vendedores?.some((v) => v.id === mi)) vendedor.value = mi
})
</script>

<template>
  <p v-if="!plan" class="text-muted">Cargando…</p>
  <div v-else class="mx-auto flex max-w-5xl flex-col gap-5">
    <div class="flex items-center gap-3">
      <button type="button" class="btn-ghost h-10 px-3" @click="volver">← Volver al plan</button>
      <h1 class="text-xl font-bold">Facturar contra el plan <span class="num">{{ plan.numero }}</span></h1>
    </div>
    <section class="card p-4 sm:p-5">
      <p class="text-sm text-ink-2">Cliente <b>{{ plan.cliente }}</b> · saldo disponible <b class="num">{{ fmtMoney(disponible) }}</b>. El total de la factura se descuenta de ese saldo; el plan sigue abierto para los siguientes retiros.</p>

      <div v-if="pendientes.length" class="mt-4">
        <p class="label">Pendientes de retirar del plan</p>
        <div class="flex flex-wrap gap-2">
          <button v-for="d in pendientes" :key="d.id" type="button" class="btn-outline h-9 px-3 text-[13px]" @click="agregarDelPlan(d)">+ {{ d.descripcion }} <span class="num text-muted">× {{ Number(d.falta) }}</span></button>
        </div>
      </div>

      <div ref="raiz" class="relative mt-4">
        <label for="pf-bp" class="sr-only">Agregar producto</label>
        <Icon name="search" :size="18" class="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-muted" />
        <input id="pf-bp" v-model="qProd" class="input h-11 pl-10" placeholder="Buscar otro producto por nombre o código…" autocomplete="off" @focus="abierto = resultados.length > 0" />
        <ul v-if="abierto && resultados.length" class="card absolute left-0 right-0 top-full z-20 mt-1 max-h-60 overflow-y-auto p-1 shadow-xl" role="listbox">
          <li v-for="p in resultados" :key="p.id"><button type="button" class="flex w-full cursor-pointer items-center justify-between gap-3 rounded-lg px-3 py-2 text-left hover:bg-brand-tint" @click="agregar(p)"><span class="min-w-0"><span class="block break-words text-sm font-medium">{{ p.nombre }}</span><span class="num text-xs text-muted">{{ p.codigo }} · stock {{ Number(p.stock) }}</span></span><span class="num text-sm">{{ fmtMoney(conIva(p.precio, p.tarifa)) }}</span></button></li>
        </ul>
      </div>

      <div class="mt-3 overflow-x-auto">
        <table class="w-full min-w-[720px] border-collapse text-sm">
          <thead class="bg-canvas"><tr><th class="th">Producto</th><th class="th text-right">Cantidad</th><th class="th text-right">Precio de lista</th><th class="th text-right">Descuento</th><th class="th text-right">PVP</th><th class="th text-right">Total</th><th class="th"><span class="sr-only">Quitar</span></th></tr></thead>
          <tbody>
            <tr v-if="!lineas.length"><td colspan="7" class="td py-6 text-center text-muted">Agregue los productos que se lleva el cliente.</td></tr>
            <tr v-for="(l, i) in lineas" :key="l.producto_id">
              <td class="td"><div class="flex items-start gap-1"><span class="min-w-0 flex-1"><span class="num text-xs text-muted">{{ l.codigo }}</span> {{ l.nombre }}<span v-if="l.delPlan" class="badge ml-1 bg-brand-tint text-brand-deep">Del plan</span></span><button type="button" class="mt-0.5 grid size-7 shrink-0 cursor-pointer place-items-center rounded-md text-muted opacity-40 transition-opacity hover:bg-canvas hover:opacity-100 focus-visible:opacity-100" aria-label="Ajustar precio" title="Ajustar precio" @click="lineaAjuste = l"><Icon name="tag" :size="15" /></button></div><p v-if="bajoMinimo(l)" class="text-xs font-medium text-bad-ink" role="alert">Precio por debajo del mínimo permitido ({{ fmtMoney(l.minimo) }}).</p></td>
              <td class="td text-right"><input v-model.number="l.cantidad" type="number" min="0.0001" step="any" class="input num h-9 w-24 text-right" :aria-label="`Cantidad de ${l.nombre}`" /></td>
              <td class="td num text-right">{{ fmtMoney(l.lista) }}</td>
              <td class="td num text-right"><template v-if="pct(l) >= 0.005"><span class="font-medium text-brand-deep">−{{ pct(l).toFixed(2) }}%</span><div class="text-xs text-muted">−{{ fmtMoney(r2((l.lista - Number(l.pvp)) * (Number(l.cantidad) || 0))) }}</div></template><span v-else class="text-muted">—</span></td>
              <td class="td num text-right">{{ fmtMoney(Number(l.pvp)) }}</td>
              <td class="td num text-right font-medium">{{ fmtMoney(r2(Number(l.pvp) * (Number(l.cantidad) || 0))) }}</td>
              <td class="td text-right"><button type="button" class="btn-ghost h-8 px-2 text-xs text-bad-ink" @click="lineas.splice(i, 1)">Quitar</button></td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-if="plan.precio_congelado == 1" class="mt-1 text-xs text-muted">Los productos del plan se facturan al precio acordado; los demás, al precio vigente.</p>

      <dl class="mt-3 ml-auto grid max-w-sm grid-cols-2 gap-1.5 text-sm">
        <dt class="text-muted">Subtotal</dt><dd class="num text-right">{{ fmtMoney(totales.sinImpuestos) }}</dd>
        <dt class="text-muted">IVA</dt><dd class="num text-right">{{ fmtMoney(totales.iva) }}</dd>
        <dt class="flex items-center gap-1 font-semibold">Total de la factura<button v-if="lineas.length" type="button" class="grid size-7 cursor-pointer place-items-center rounded-md text-muted hover:bg-canvas hover:text-ink" aria-label="Descuento sobre el total" title="Descuento sobre el total" @click="ajusteTotal = true"><Icon name="tag" :size="15" /></button></dt><dd class="num text-right text-lg font-medium">{{ fmtMoney(total) }}</dd>
        <dt class="text-muted">Descontado del saldo del plan</dt><dd class="num text-right">{{ fmtMoney(aplicado) }}</dd>
        <template v-if="resto > 0.004"><dt class="font-semibold">Falta por cobrar ahora</dt><dd class="num text-right font-semibold text-bad-ink">{{ fmtMoney(resto) }}</dd></template>
        <dt class="text-muted">Saldo que queda en el plan</dt><dd class="num text-right font-medium text-ok-ink">{{ fmtMoney(saldoFinal) }}</dd>
      </dl>

      <template v-if="resto > 0.004">
        <h3 class="mt-4 text-sm font-semibold">Cobro de lo que falta</h3>
        <p class="text-xs text-muted">El saldo del plan no alcanza para esta factura: la diferencia se cobra ahora.</p>
        <div class="mt-2"><PagosEditor :pagos="pagos" :cat="cat" prefijo="lq" /></div>
        <p v-if="faltante > 0.004" class="mt-1 text-sm font-medium text-bad-ink" aria-live="polite">Falta cubrir {{ fmtMoney(faltante) }}</p>
      </template>
      <div v-if="modoEmpleado" class="mt-4 max-w-sm">
        <label for="pl-vend" class="label">Vendedor</label>
        <select id="pl-vend" v-model="vendedor" class="input"><option value="">Seleccione…</option><option v-for="v in cat.vendedores" :key="v.id" :value="v.id">{{ v.nombre }}</option></select>
      </div>

      <p v-if="error" class="mt-3 rounded-ctl bg-bad-tint px-3 py-2 text-sm font-medium text-bad-ink" role="alert">{{ error }}</p>
    </section>
    <div class="flex flex-wrap justify-end gap-2">
      <button type="button" class="btn-outline" @click="volver">Cancelar</button>
      <button type="button" class="btn-primary" :disabled="!listo || enviando" @click="guardar">{{ enviando ? 'Emitiendo…' : 'Emitir factura' }}</button>
    </div>
  </div>

  <AjustePrecioModal
    v-if="ajusteTotal" titulo="Descuento sobre el total" :nombre="`Total de ${lineas.length} ítem(s): se aplica el mismo % a todos`" :lista="totalLista" :minimo="totalMinimo" :pvp="total"
    etiqueta="Total con IVA" etiquetaLista="Total a precios de lista" etiquetaMinimo="Total mínimo" boton="Aplicar descuento"
    @close="ajusteTotal = false" @aplicar="aplicarTotal"
  />
  <AjustePrecioModal
    v-if="lineaAjuste" :nombre="lineaAjuste.nombre" :lista="lineaAjuste.lista" :minimo="controlaMinimo ? lineaAjuste.minimo : 0" :pvp="lineaAjuste.pvp"
    @close="lineaAjuste = null" @aplicar="(v) => { lineaAjuste.pvp = Number(v).toFixed(2); lineaAjuste = null }"
  />
</template>
