<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import AjustePrecioModal from '../components/AjustePrecioModal.vue'
import ClienteSelector from '../components/ClienteSelector.vue'
import DivisorAncho from '../components/DivisorAncho.vue'
import Icon from '../components/Icon.vue'
import ProductoImagen from '../components/ProductoImagen.vue'
import { api, errorMessage } from '../lib/api'
import { abrirProformaPdf } from '../lib/documentos'
import { fmtMoney, r2 } from '../lib/format'
import { useAnchoPanel } from '../lib/anchoPanel'
import { calcularTotales, repartirTotal } from '../lib/totales'
import { useAuth } from '../stores/auth'
import { useToast } from '../stores/toast'
import { useDialogo } from '../stores/dialogo'

const route = useRoute()
const router = useRouter()
const auth = useAuth()
const panelResumen = useAnchoPanel(`sic_proforma_ancho_resumen_${auth.user.id}`, 360)
const toast = useToast()
const dialogo = useDialogo()

const id = computed(() => (route.params.id ? Number(route.params.id) : null))
const proforma = ref(null)
const cliente = ref(null) // se debe elegir un cliente identificado (no consumidor final)
const lineas = ref([]) // { producto, cantidad, pvp (con IVA, texto), lista, minimo }
const dias = ref(15)
const observaciones = ref('')
const vendSel = ref('mi') // 'mi' = el usuario (o su empleado) | id del empleado vendedor
const modoEmpleado = computed(() => catalogo.value.vendedor_modo === 'EMPLEADO')
const miEmpleado = computed(() => catalogo.value.mi_vendedor?.empleado_id)
const vendedorPayload = computed(() => (vendSel.value === 'mi' ? { vendedor_empleado_id: null } : { vendedor_empleado_id: Number(vendSel.value) }))
const modalCliente = ref(false)
const guardando = ref(false)
const cargando = ref(true)
const error = ref('')

// El precio se ajusta producto por producto desde una pantalla flotante (botón discreto junto al nombre); la lista, el mínimo y el descuento solo se ven ahí.
const lineaAjuste = ref(null)

// Bodega de despacho (según la configuración de la empresa): AGENCIA (sin opción), ELEGIR (el vendedor elige) o CENTRAL (una sola)
const catalogo = ref({ establecimientos: [] })
const modoBodega = computed(() => catalogo.value.bodega_modo ?? 'AGENCIA')
const bodegaId = ref('')
const sinStockOk = computed(() => catalogo.value.establecimientos.find((e) => e.id == (bodegaId.value || catalogo.value.establecimiento_id))?.permite_venta_sin_stock == 1) // la bodega admite vender sin existencias
const nombreBodega = (bid) => catalogo.value.establecimientos.find((e) => e.id == bid)?.nombre ?? ''
async function refrescarStock() {
  // Al cambiar de bodega, el stock mostrado en las líneas debe ser el de la nueva
  const ids = lineas.value.map((l) => l.producto.id)
  if (!ids.length) return
  const { data } = await api.get('/productos', { params: { ids: ids.join(','), limit: 200, activos: 0, establecimiento_id: bodegaId.value || undefined } })
  for (const l of lineas.value) {
    const p = data.items.find((x) => x.id === l.producto.id)
    if (p) l.producto.stock = p.stock
  }
}

const soloLectura = computed(() => !!proforma.value && proforma.value.estado !== 'ABIERTA')

// ---------- carga
async function cargar() {
  cargando.value = true
  try {
    const cat = (await api.get('/catalogos')).data
    catalogo.value = cat
    dias.value = cat.proforma_dias || 15
    bodegaId.value = cat.establecimiento_id ?? ''
    vendSel.value = modoEmpleado.value && !miEmpleado.value ? '' : 'mi'
    if (id.value) {
      const p = (await api.get(`/proformas/${id.value}`)).data
      proforma.value = p
      cliente.value = { id: p.cliente_id, tipo_identificacion: p.tipo_identificacion, identificacion: p.identificacion, razon_social: p.cliente }
      observaciones.value = p.observaciones ?? ''
      bodegaId.value = p.bodega_id ?? p.establecimiento_id ?? bodegaId.value
      vendSel.value = p.vendedor_seleccionado_id ? String(p.vendedor_seleccionado_id) : modoEmpleado.value && !miEmpleado.value ? '' : 'mi'
      lineas.value = p.detalles.map((d) => ({
        producto: d.producto, cantidad: Number(d.cantidad), pvp: Number(d.precio_con_iva).toFixed(2),
        lista: Number(d.precio_lista_con_iva), minimo: d.precio_minimo_con_iva != null ? Number(d.precio_minimo_con_iva) : Number(d.precio_lista_con_iva),
      }))
    }
  } catch (e) { error.value = errorMessage(e) } finally { cargando.value = false }
}
onMounted(cargar)

// ---------- productos
const q = ref('')
const resultados = ref([])
const abierto = ref(false)
const raiz = ref(null)
let timer
watch(q, () => {
  clearTimeout(timer)
  if (q.value.trim().length < 2) { resultados.value = []; return }
  timer = setTimeout(async () => {
    resultados.value = (await api.get('/productos', { params: { q: q.value.trim(), limit: 8, establecimiento_id: modoBodega.value === 'ELEGIR' ? bodegaId.value || undefined : undefined } })).data.items
    abierto.value = true
  }, 250)
})
const fuera = (e) => { if (raiz.value && !raiz.value.contains(e.target)) abierto.value = false }
onMounted(() => document.addEventListener('mousedown', fuera))
onBeforeUnmount(() => document.removeEventListener('mousedown', fuera))

const conIva = (sinIva, t) => r2(Number(sinIva) * (1 + Number(t) / 100))
function agregar(p) {
  const l = lineas.value.find((x) => x.producto.id === p.id)
  if (l) l.cantidad += 1
  else {
    const lista = conIva(p.precio, p.tarifa)
    lineas.value.push({
      producto: { id: p.id, codigo: p.codigo, nombre: p.nombre, imagen_url: p.imagen_url, tarifa: Number(p.tarifa), precio: p.precio, marca: p.marca, stock: p.stock, controla_stock: p.controla_stock, tipo: p.tipo },
      cantidad: 1, pvp: lista.toFixed(2), lista, minimo: conIva(p.precio_minimo_efectivo ?? p.precio, p.tarifa),
    })
  }
  q.value = ''
  resultados.value = []
  abierto.value = false
}
async function enter() {
  const t = q.value.trim()
  const exacto = resultados.value.find((p) => p.codigo_barras === t || p.codigo.toLowerCase() === t.toLowerCase())
  if (exacto) return agregar(exacto)
  if (resultados.value.length === 1) agregar(resultados.value[0])
}
const quitar = (l) => (lineas.value = lineas.value.filter((x) => x !== l))
const descuentoPct = (l) => (l.lista > 0 ? Math.max(0, (1 - Number(l.pvp) / l.lista) * 100) : 0) // mismo cálculo que la pantalla de ajuste
// Descuento global: se indica en cuánto debe quedar el total y se reparte como un mismo % entre las líneas (respetando el mínimo de cada una)
const ajusteTotal = ref(false)
const totalLista = computed(() => r2(lineas.value.reduce((s, l) => s + r2((Number(l.cantidad) || 0) * l.lista), 0)))
const totalMinimo = computed(() => (controlaMinimo.value ? r2(lineas.value.reduce((s, l) => s + r2((Number(l.cantidad) || 0) * l.minimo), 0)) : 0))
function aplicarTotal(deseado) {
  const r = repartirTotal(lineas.value.map((l) => ({ cantidad: Number(l.cantidad) || 0, lista: l.lista, minimo: l.minimo })), Number(deseado), controlaMinimo.value)
  lineas.value.forEach((l, i) => { l.pvp = Number(r.pvps[i]).toFixed(2) })
  ajusteTotal.value = false
  toast.ok(r.pct > 0 ? `Descuento de ${r.pct.toFixed(2)}% aplicado a ${lineas.value.length} ítem(s). Total: ${fmtMoney(r.total)}.` : 'Descuentos quitados.')
}
const controlaMinimo = computed(() => catalogo.value.controlar_descuento_maximo !== false) // parámetro de la empresa
const bajoMinimo = (l) => controlaMinimo.value && Number(l.pvp) < l.minimo - 0.004

// ---------- totales (mismo cálculo del servidor: precio sin IVA a 6 decimales, redondeo por línea)
const totales = computed(() => calcularTotales(lineas.value.map((l) => ({
  producto: l.producto, cantidad: Number(l.cantidad) || 0, descuento: 0,
  precio: Math.round((Number(l.pvp) / (1 + Number(l.producto.tarifa) / 100)) * 1e6) / 1e6, pvp: Number(l.pvp),
}))))
const hayBajoMinimo = computed(() => lineas.value.some(bajoMinimo))
const clienteValido = computed(() => !!cliente.value && cliente.value.tipo_identificacion !== '07')
const valida = computed(() => vendSel.value !== '' && clienteValido.value && lineas.value.length > 0 && lineas.value.every((l) => Number(l.cantidad) > 0 && Number(l.pvp) > 0) && !hayBajoMinimo.value)

// ---------- guardar
async function guardar(verPdf = false) {
  error.value = ''
  guardando.value = true
  try {
    const body = {
      cliente_id: cliente.value.id, dias: dias.value, observaciones: observaciones.value, bodega_id: bodegaId.value || undefined, ...vendedorPayload.value,
      items: lineas.value.map((l) => ({ producto_id: l.producto.id, cantidad: Number(l.cantidad), pvp: Number(l.pvp) })),
    }
    const { data } = id.value ? await api.put(`/proformas/${id.value}`, body) : await api.post('/proformas', body)
    toast.ok(`Proforma ${data.numero} guardada.`)
    if (verPdf) abrirProformaPdf(data.id)
    if (!id.value) router.replace(`/proformas/${data.id}`)
    else proforma.value = data
  } catch (e) { error.value = errorMessage(e) } finally { guardando.value = false }
}
async function cerrarConOrden() {
  if (!(await dialogo.confirmar('Se guardarán los cambios y se generará la orden de venta. Después la proforma ya no se podrá modificar. ¿Continuar?'))) return
  error.value = ''
  guardando.value = true
  try {
    await api.put(`/proformas/${id.value}`, {
      cliente_id: cliente.value.id, dias: dias.value, observaciones: observaciones.value, bodega_id: bodegaId.value || undefined, ...vendedorPayload.value,
      items: lineas.value.map((l) => ({ producto_id: l.producto.id, cantidad: Number(l.cantidad), pvp: Number(l.pvp) })),
    })
    const { data } = await api.post(`/proformas/${id.value}/orden`)
    proforma.value = data
    toast.ok(`Orden ${data.orden_numero} generada.`)
  } catch (e) { error.value = errorMessage(e) } finally { guardando.value = false }
}
watch(id, (nuevo, viejo) => { if (nuevo && nuevo !== viejo && !proforma.value) cargar() })
</script>

<template>
  <p v-if="cargando" class="text-muted">Cargando…</p>
  <div v-else class="grid gap-6 pb-24 xl:pb-0 xl:grid-cols-[minmax(0,1fr)_var(--ancho-der)]" :style="{ '--ancho-der': `${panelResumen.ancho.value}px` }">
    <div class="flex min-w-0 flex-col gap-5">
      <div v-if="proforma" class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex items-center gap-3"><span class="num text-xl font-medium">{{ proforma.numero }}</span>
          <span class="badge" :class="proforma.estado === 'CON_ORDEN' ? 'bg-accent-tint text-accent-ink' : proforma.estado === 'CONVERTIDA' ? 'bg-ok-tint text-ok-ink' : proforma.estado === 'ANULADA' ? 'bg-bad-tint text-bad-ink' : proforma.vencida ? 'bg-warn-tint text-warn-ink' : 'bg-brand-tint text-brand-deep'">
            {{ proforma.estado === 'CON_ORDEN' ? `Orden ${proforma.orden_numero}` : proforma.estado === 'CONVERTIDA' ? `Facturada (${proforma.venta_numero})` : proforma.estado === 'ANULADA' ? 'Anulada' : proforma.vencida ? 'Vencida' : 'Abierta' }}
          </span></div>
        <button type="button" class="btn-outline" @click="abrirProformaPdf(proforma.id)"><Icon name="download" :size="16" /> PDF</button>
      </div>
      <p v-if="proforma?.estado === 'CON_ORDEN'" class="rounded-ctl bg-accent-tint px-4 py-3 text-sm font-medium text-accent-ink" role="status">Se generó la orden de venta {{ proforma.orden_numero }}: la proforma quedó cerrada y ya no se puede modificar. Se factura en el punto de venta con ese número.</p>
      <p v-else-if="soloLectura" class="rounded-ctl bg-warn-tint px-4 py-3 text-sm font-medium text-warn-ink" role="status">Esta proforma ya no se puede modificar.</p>
      <p v-else-if="proforma?.vencida" class="rounded-ctl bg-warn-tint px-4 py-3 text-sm font-medium text-warn-ink" role="status">La proforma venció. Al guardar se renueva su vigencia desde hoy con los {{ dias }} días indicados.</p>

      <fieldset :disabled="soloLectura" class="contents">
        <!-- Cliente -->
        <section class="card p-4 sm:p-5">
          <h2 class="text-base font-bold">Cliente</h2>
          <button type="button" class="mt-3 flex w-full cursor-pointer items-center gap-3 rounded-ctl border border-line p-3 text-left hover:bg-canvas disabled:cursor-default" @click="modalCliente = true">
            <span class="grid size-10 place-items-center rounded-full bg-brand-tint text-brand-deep"><Icon name="user" :size="20" /></span>
            <span v-if="cliente" class="min-w-0 flex-1"><span class="block break-words text-sm font-semibold">{{ cliente.razon_social }}</span><span class="num text-xs text-muted">{{ cliente.identificacion }}</span></span>
            <span v-else class="min-w-0 flex-1 text-sm text-muted">Seleccione el cliente…</span>
            <span v-if="!soloLectura" class="text-[13px] font-semibold text-brand-deep">{{ cliente ? 'Cambiar' : 'Elegir' }}</span>
          </button>
          <p v-if="cliente && !clienteValido" class="mt-2 text-[13px] font-medium text-bad-ink" role="alert">No se emiten proformas a consumidor final: elija un cliente identificado.</p>
        </section>

        <!-- Productos -->
        <section class="card p-4 sm:p-5">
          <h2 class="text-base font-bold">Productos</h2>
          <div v-if="!soloLectura" ref="raiz" class="relative mt-3">
            <label for="pe-q" class="sr-only">Buscar producto</label>
            <Icon name="search" :size="18" class="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-muted" />
            <input id="pe-q" v-model="q" class="input h-12 pl-10" enterkeyhint="search" placeholder="Buscar por nombre, marca, código o código de barras" autocomplete="off" @keyup.enter="enter" @focus="abierto = resultados.length > 0" />
            <ul v-if="abierto && resultados.length" class="card absolute left-0 right-0 top-full z-20 mt-1 max-h-80 overflow-y-auto p-1.5 shadow-xl" role="listbox">
              <li v-for="p in resultados" :key="p.id">
                <button type="button" class="flex w-full cursor-pointer items-start justify-between gap-3 rounded-lg px-3 py-2.5 text-left hover:bg-brand-tint" @click="agregar(p)">
                  <ProductoImagen :url="p.imagen_url" :nombre="p.nombre" class="size-10 shrink-0 text-base" /><span class="min-w-0 flex-1"><span class="block break-words text-sm font-medium">{{ p.nombre }}</span><span class="num text-xs text-muted">{{ p.codigo }}<template v-if="p.marca"> · {{ p.marca }}</template><template v-if="p.tipo === 'BIEN'"> · </template><span v-if="p.tipo === 'BIEN'" :class="Number(p.stock) <= 0 ? 'font-semibold text-bad-ink' : ''">{{ Number(p.stock) <= 0 ? 'sin stock' : `stock ${Number(p.stock)}` }}</span></span></span>
                  <span class="shrink-0 text-right"><span class="num block text-sm font-medium">{{ fmtMoney(conIva(p.precio, p.tarifa)) }}</span></span>
                </button>
              </li>
            </ul>
          </div>

          <p v-if="!lineas.length" class="py-10 text-center text-sm text-muted">Busque y agregue los productos de la proforma.</p>
          <div v-else class="mt-4 hidden overflow-x-auto md:block">
            <table class="w-full min-w-[560px] border-collapse text-sm">
              <thead class="bg-canvas"><tr><th class="th">Producto</th><th class="th w-24 text-right">Cant.</th><th class="th text-right">Precio</th><th class="th text-right">Total</th><th class="th"><span class="sr-only">Quitar</span></th></tr></thead>
              <tbody>
                <tr v-for="l in lineas" :key="l.producto.id">
                  <td class="td">
                    <div class="flex items-start gap-1.5">
                      <div class="min-w-0"><div class="break-words font-medium">{{ l.producto.nombre }}</div><div class="num text-xs text-muted">{{ l.producto.codigo }} · IVA {{ Number(l.producto.tarifa) }}%</div></div>
                      <button v-if="!soloLectura" type="button" class="mt-0.5 grid size-7 shrink-0 cursor-pointer place-items-center rounded-md text-muted opacity-25 transition-opacity hover:bg-canvas hover:opacity-100 focus-visible:opacity-100" aria-label="Ajustar precio" title="Ajustar precio" @click="lineaAjuste = l"><Icon name="tag" :size="15" /></button>
                    </div>
                    <p v-if="bajoMinimo(l)" class="mt-1 text-xs font-medium text-bad-ink">Precio por debajo del mínimo: ajústelo</p>
                    <p v-if="!sinStockOk && l.producto.controla_stock == 1 && Number(l.cantidad) > Number(l.producto.stock)" class="mt-1 text-xs font-medium text-warn-ink">Stock disponible: {{ Number(l.producto.stock) }}. La orden de venta requiere existencias.</p>
                  </td>
                  <td class="td text-right"><label :for="`c-${l.producto.id}`" class="sr-only">Cantidad</label><input :id="`c-${l.producto.id}`" v-model.number="l.cantidad" type="number" min="1" step="1" class="input num h-10 w-20 px-2 text-right" /></td>
                  <td class="td num text-right">{{ fmtMoney(Number(l.pvp)) }}<div v-if="descuentoPct(l) >= 0.005" class="mt-0.5 text-xs font-medium text-brand-deep" :title="`Descuento sobre el precio de lista (${fmtMoney(l.lista)})`">−{{ descuentoPct(l).toFixed(2) }}%</div></td>
                  <td class="td num text-right">{{ fmtMoney(r2(Number(l.cantidad) * Number(l.pvp))) }}</td>
                  <td class="td text-right"><button v-if="!soloLectura" type="button" class="btn-ghost h-9 px-2 text-bad-ink" aria-label="Quitar" @click="quitar(l)"><Icon name="trash" :size="16" /></button></td>
                </tr>
              </tbody>
            </table>
          </div>

          <!-- Celular: una tarjeta por línea -->
          <ul v-if="lineas.length" class="mt-4 flex flex-col gap-3 md:hidden">
            <li v-for="l in lineas" :key="l.producto.id" class="rounded-ctl border border-line p-3">
              <div class="flex items-start gap-2">
                <div class="min-w-0 flex-1"><p class="break-words text-sm font-semibold">{{ l.producto.nombre }}</p><p class="num text-xs text-muted">{{ l.producto.codigo }} · IVA {{ Number(l.producto.tarifa) }}%</p></div>
                <button v-if="!soloLectura" type="button" class="grid size-11 shrink-0 cursor-pointer place-items-center rounded-lg border border-line text-brand-deep" aria-label="Ajustar precio" @click="lineaAjuste = l"><Icon name="tag" :size="18" /></button>
                <button v-if="!soloLectura" type="button" class="grid size-11 shrink-0 cursor-pointer place-items-center rounded-lg text-bad-ink" aria-label="Quitar" @click="quitar(l)"><Icon name="trash" :size="18" /></button>
              </div>
              <p v-if="bajoMinimo(l)" class="mt-1 text-xs font-medium text-bad-ink">Precio por debajo del mínimo: ajústelo</p>
              <p v-if="!sinStockOk && l.producto.controla_stock == 1 && Number(l.cantidad) > Number(l.producto.stock)" class="mt-1 text-xs font-medium text-warn-ink">Stock disponible: {{ Number(l.producto.stock) }}. La orden de venta requiere existencias.</p>
              <div class="mt-3 flex items-end justify-between gap-3">
                <div><label :for="`cm-${l.producto.id}`" class="label">Cantidad</label><input :id="`cm-${l.producto.id}`" v-model.number="l.cantidad" type="number" min="1" step="1" inputmode="numeric" class="input num h-11 w-24 px-2 text-right" /></div>
                <div class="text-right"><p class="num text-sm">{{ fmtMoney(Number(l.pvp)) }} <span v-if="descuentoPct(l) >= 0.005" class="text-xs font-medium text-brand-deep">−{{ descuentoPct(l).toFixed(2) }}%</span></p>
                  <p class="num text-lg font-medium">{{ fmtMoney(r2(Number(l.cantidad) * Number(l.pvp))) }}</p></div>
              </div>
            </li>
          </ul>
        </section>
      </fieldset>
    </div>

    <!-- Resumen -->
    <aside class="relative flex flex-col gap-4 xl:sticky xl:top-32 xl:self-start">
      <DivisorAncho :panel="panelResumen" etiqueta="Ajustar el ancho del resumen de la proforma" />
      <section class="flex flex-col gap-2 rounded-card bg-navy p-5 text-white">
        <div v-for="g in totales.porTarifa" :key="g.tarifa" class="flex justify-between text-sm text-[#c9d0de]"><span>Subtotal {{ g.tarifa }}%</span><span class="num">{{ fmtMoney(g.base) }}</span></div>
        <div class="flex justify-between text-sm text-[#c9d0de]"><span>IVA</span><span class="num">{{ fmtMoney(totales.iva) }}</span></div>
        <div class="my-1 h-px bg-white/15" />
        <div class="flex items-baseline justify-between"><span class="flex items-center gap-1.5 text-base font-semibold">Total<button v-if="lineas.length && !soloLectura" type="button" class="grid size-7 cursor-pointer place-items-center rounded-md text-white/50 hover:bg-white/10 hover:text-white focus-visible:text-white" aria-label="Descuento sobre el total" title="Descuento sobre el total" @click="ajusteTotal = true"><Icon name="tag" :size="15" /></button></span><span class="num text-3xl">{{ fmtMoney(totales.total) }}</span></div>
      </section>

      <section class="card flex flex-col gap-4 p-5">
        <fieldset :disabled="soloLectura" class="contents">
          <div v-if="modoBodega === 'ELEGIR'"><label for="pe-bod" class="label">Bodega de despacho</label>
            <select id="pe-bod" v-model="bodegaId" class="input" @change="refrescarStock"><option v-for="e in catalogo.establecimientos" :key="e.id" :value="e.id">{{ e.codigo }} · {{ e.nombre }}</option></select>
            <p class="mt-1 text-xs text-muted">El stock se valida y descuenta de esta bodega.</p></div>
          <p v-else-if="modoBodega === 'CENTRAL'" class="rounded-ctl bg-brand-tint px-3 py-2 text-[13px] font-medium text-brand-deep">Despacha desde la bodega central: {{ nombreBodega(bodegaId) }}.</p>
          <div><label for="pe-vend" class="label">Vendedor</label>
            <select id="pe-vend" v-model="vendSel" class="input">
              <option v-if="modoEmpleado && !miEmpleado" value="">Seleccione el vendedor…</option>
              <option v-else value="mi">{{ catalogo.mi_vendedor?.nombre }} (yo)</option>
              <option v-for="v in (catalogo.vendedores ?? []).filter((x) => x.id !== miEmpleado)" :key="v.id" :value="String(v.id)">{{ v.nombre }}</option>
            </select>
            <p class="mt-1 text-xs text-muted">Su celular y correo se imprimen en la proforma (se toman de su ficha de empleado).</p></div>
          <div><label for="pe-dias" class="label">Validez (días)</label><input id="pe-dias" v-model.number="dias" type="number" min="1" max="365" class="input num max-w-[140px]" /></div>
          <div><label for="pe-obs" class="label">Observaciones</label><textarea id="pe-obs" v-model="observaciones" rows="3" maxlength="500" class="input h-auto py-2" placeholder="Entrega, instalación, garantía…" /></div>
        </fieldset>
        <p v-if="!clienteValido && !soloLectura" class="rounded-ctl bg-warn-tint px-3 py-2 text-[13px] font-medium text-warn-ink" role="status">Elija un cliente identificado para guardar la proforma.</p>
        <p v-if="hayBajoMinimo" class="rounded-ctl bg-bad-tint px-3 py-2 text-[13px] font-medium text-bad-ink" role="alert">Hay productos con precio menor al mínimo permitido. Ajústelos para poder guardar.</p>
        <p v-if="error" class="rounded-ctl bg-bad-tint px-3 py-2 text-[13px] font-medium text-bad-ink" role="alert">{{ error }}</p>
        <div v-if="!soloLectura" class="flex flex-col gap-2">
          <button type="button" class="btn-primary h-12" :disabled="!valida || guardando" @click="guardar(false)">{{ guardando ? 'Guardando…' : id ? 'Guardar cambios' : 'Guardar proforma' }}</button>
          <button type="button" class="btn-outline" :disabled="!valida || guardando" @click="guardar(true)"><Icon name="download" :size="16" /> Guardar y ver PDF</button>
          <button type="button" class="btn-accent" :disabled="!valida || guardando || !id" title="Guarda los cambios y cierra la proforma con una orden de venta" @click="cerrarConOrden"><Icon name="check" :size="16" /> Cerrar con orden de venta</button>
          <p v-if="!id" class="text-center text-xs text-muted">Guarde la proforma para poder generar su orden.</p>
        </div>
        <RouterLink to="/proformas" class="text-center text-sm font-semibold text-brand-deep">← Volver a proformas</RouterLink>
      </section>
    </aside>
  </div>

  <!-- Celular/tableta: total y guardado siempre a la mano -->
  <div v-if="!cargando && !soloLectura" class="fixed inset-x-0 bottom-[calc(4rem+env(safe-area-inset-bottom))] z-40 flex items-center gap-3 border-t border-line bg-surface px-4 py-3 md:bottom-0 shadow-[0_-4px_16px_rgba(14,23,38,.08)] xl:hidden">
    <div class="min-w-0 flex-1"><p class="text-xs text-muted">Total</p><p class="num text-xl font-medium">{{ fmtMoney(totales.total) }}</p></div>
    <button type="button" class="btn-primary h-12 px-6" :disabled="!valida || guardando" @click="guardar(false)">{{ guardando ? 'Guardando…' : 'Guardar' }}</button>
  </div>

  <AjustePrecioModal
    v-if="ajusteTotal" titulo="Descuento sobre el total" :nombre="`Total de ${lineas.length} ítem(s): se aplica el mismo % a todos`" :lista="totalLista" :minimo="totalMinimo" :pvp="totales.total"
    etiqueta="Total con IVA" etiquetaLista="Total a precios de lista" etiquetaMinimo="Total mínimo" boton="Aplicar descuento"
    @close="ajusteTotal = false" @aplicar="aplicarTotal"
  />
  <AjustePrecioModal
    v-if="lineaAjuste" :nombre="lineaAjuste.producto.nombre" :lista="lineaAjuste.lista" :minimo="controlaMinimo ? lineaAjuste.minimo : 0" :pvp="lineaAjuste.pvp"
    @close="lineaAjuste = null" @aplicar="(v) => { lineaAjuste.pvp = Number(v).toFixed(2); lineaAjuste = null }"
  />

  <ClienteSelector v-if="modalCliente" :permitir-consumidor-final="false" @close="modalCliente = false" @elegir="(c) => { cliente = c; modalCliente = false }" />
</template>
