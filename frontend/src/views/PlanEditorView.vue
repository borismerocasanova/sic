<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import AjustePrecioModal from '../components/AjustePrecioModal.vue'
import ClienteSelector from '../components/ClienteSelector.vue'
import Icon from '../components/Icon.vue'
import ProductoImagen from '../components/ProductoImagen.vue'
import { api, errorMessage } from '../lib/api'
import { fmtMoney, r2 } from '../lib/format'
import { repartirTotal } from '../lib/totales'
import { useToast } from '../stores/toast'

/** Alta de un plan acumulativo: cliente, productos del acuerdo (con descuento si corresponde) y condiciones. */
const router = useRouter()
const toast = useToast()
const cliente = ref(null)
const modalCliente = ref(false)
const items = ref([]) // { id, codigo, nombre, imagen_url, lista (PVP de lista con IVA), cantidad, pvp (con IVA, texto) }
const observaciones = ref('')
// Vendedor que concreta el plan: 'mi' = el usuario (o su empleado) | id del empleado vendedor
const catalogo = ref({ vendedores: [] })
const vendSel = ref('mi')
const modoEmpleado = computed(() => catalogo.value.vendedor_modo === 'EMPLEADO')
const vendedorPayload = computed(() => (vendSel.value === 'mi' ? {} : { vendedor_empleado_id: Number(vendSel.value) }))
const precioCongelado = ref(true)
const error = ref('')
const guardando = ref(false)
const controlaDescuento = ref(false)

const q = ref('')
const resultados = ref([])
const abierto = ref(false)
const raiz = ref(null)
let t
watch(q, () => {
  clearTimeout(t)
  t = setTimeout(async () => {
    resultados.value = q.value.trim().length < 2 ? [] : (await api.get('/productos', { params: { q: q.value.trim(), limit: 8 } })).data.items
    abierto.value = true
  }, 250)
})
const fuera = (e) => { if (raiz.value && !raiz.value.contains(e.target)) abierto.value = false }
onMounted(async () => {
  document.addEventListener('mousedown', fuera)
  try {
    const cat = (await api.get('/catalogos')).data
    controlaDescuento.value = !!cat.controlar_descuento_maximo
    catalogo.value = cat
    // modo empleado: se propone al empleado vinculado al usuario si es vendedor; el resto debe elegirlo
    const mi = cat.mi_vendedor?.empleado_id
    vendSel.value = cat.vendedor_modo === 'EMPLEADO' ? (mi && cat.vendedores?.some((v) => v.id === mi) ? String(mi) : '') : 'mi'
  } catch { /* sin catálogo */ }
})
onBeforeUnmount(() => document.removeEventListener('mousedown', fuera))

const conIva = (precio, tarifa) => r2(Number(precio) * (1 + Number(tarifa) / 100))
function agregar(p) {
  const e = items.value.find((i) => i.id === p.id)
  if (e) e.cantidad = Number(e.cantidad) + 1
  else items.value.push({ id: p.id, codigo: p.codigo, nombre: p.nombre, imagen_url: p.imagen_url, lista: conIva(p.precio, p.tarifa), minimo: conIva(p.precio_minimo_efectivo ?? p.precio, p.tarifa), cantidad: 1, pvp: conIva(p.precio, p.tarifa).toFixed(2) })
  q.value = ''
  resultados.value = []
  abierto.value = false
}
const pvp = (i) => Number(i.pvp) || 0
const pct = (i) => (i.lista > 0 ? Math.max(0, (1 - pvp(i) / i.lista) * 100) : 0) // descuento sobre el precio de lista, igual que en proformas
const ahorro = (i) => r2((i.lista - pvp(i)) * (Number(i.cantidad) || 0))
const ahorroTotal = computed(() => r2(items.value.reduce((s, i) => s + ahorro(i), 0)))
const lineaAjuste = ref(null)
const ajusteTotal = ref(false)
const totalLista = computed(() => r2(items.value.reduce((s, i) => s + r2((Number(i.cantidad) || 0) * i.lista), 0)))
const totalMinimo = computed(() => (controlaDescuento.value ? r2(items.value.reduce((s, i) => s + r2((Number(i.cantidad) || 0) * i.minimo), 0)) : 0))
// Descuento global: se indica en cuánto debe quedar el total y se reparte como un mismo % entre los productos (respetando el mínimo de cada uno)
function aplicarTotal(deseado) {
  const r = repartirTotal(items.value.map((i) => ({ cantidad: Number(i.cantidad) || 0, lista: i.lista, minimo: i.minimo })), Number(deseado), controlaDescuento.value)
  items.value.forEach((i, k) => { i.pvp = Number(r.pvps[k]).toFixed(2) })
  ajusteTotal.value = false
  toast.ok(r.pct > 0 ? `Descuento de ${r.pct.toFixed(2)}% aplicado a ${items.value.length} producto(s). Total: ${fmtMoney(r.total)}.` : 'Descuentos quitados.')
}
const totalLinea = (i) => r2(pvp(i) * (Number(i.cantidad) || 0))
const referencial = computed(() => r2(items.value.reduce((s, i) => s + totalLinea(i), 0)))
const bajoMinimo = (i) => controlaDescuento.value && pct(i) > 0 && pvp(i) < i.minimo - 0.005
const clienteValido = computed(() => !cliente.value || cliente.value.tipo_identificacion !== '07')
const listo = computed(() => cliente.value && clienteValido.value && (!modoEmpleado.value || vendSel.value !== '') && items.value.length > 0 && items.value.every((i) => Number(i.cantidad) > 0 && pvp(i) > 0 && !bajoMinimo(i)))

async function guardar() {
  error.value = ''
  guardando.value = true
  try {
    const { data } = await api.post('/planes', {
      cliente_id: cliente.value.id, observaciones: observaciones.value.trim() || undefined, precio_congelado: precioCongelado.value, ...vendedorPayload.value,
      items: items.value.map((i) => ({ producto_id: i.id, cantidad: Number(i.cantidad), descuento_pct: pct(i) })),
    })
    toast.ok('Plan acumulativo creado. Ya puede registrar abonos.')
    router.push(`/planes/${data.id}`)
  } catch (e) { error.value = errorMessage(e) } finally { guardando.value = false }
}
</script>

<template>
  <div class="mx-auto flex max-w-4xl flex-col gap-5 pb-6">
    <div class="flex items-center gap-3">
      <button type="button" class="btn-ghost h-10 px-3" @click="router.push('/planes')">← Planes</button>
      <h1 class="text-xl font-bold">Nuevo plan acumulativo</h1>
    </div>

    <section class="card p-4 sm:p-5">
      <h2 class="text-base font-bold">Cliente</h2>
      <button type="button" class="mt-3 flex w-full cursor-pointer items-center gap-3 rounded-ctl border border-line p-3 text-left hover:bg-canvas" @click="modalCliente = true">
        <span class="grid size-10 place-items-center rounded-full bg-brand-tint text-brand-deep"><Icon name="user" :size="20" /></span>
        <span v-if="cliente" class="min-w-0 flex-1"><span class="block break-words text-sm font-semibold">{{ cliente.razon_social }}</span><span class="num text-xs text-muted">{{ cliente.identificacion }}</span></span>
        <span v-else class="min-w-0 flex-1 text-sm text-muted">Seleccione el cliente…</span>
        <span class="text-[13px] font-semibold text-brand-deep">{{ cliente ? 'Cambiar' : 'Elegir' }}</span>
      </button>
      <p v-if="!clienteValido" class="mt-2 text-[13px] font-medium text-bad-ink" role="alert">El plan se factura a nombre del cliente: elija uno identificado (no consumidor final).</p>
    </section>

    <section class="card p-4 sm:p-5">
      <h2 class="text-base font-bold">Productos del acuerdo</h2>
      <div ref="raiz" class="relative mt-3">
        <label for="pn-q" class="sr-only">Buscar producto</label>
        <Icon name="search" :size="18" class="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-muted" />
        <input id="pn-q" v-model="q" class="input h-12 pl-10" placeholder="Buscar por nombre, marca, código o código de barras" autocomplete="off" @focus="abierto = resultados.length > 0" />
        <ul v-if="abierto && resultados.length" class="card absolute left-0 right-0 top-full z-20 mt-1 max-h-80 overflow-y-auto p-1.5 shadow-xl" role="listbox">
          <li v-for="p in resultados" :key="p.id">
            <button type="button" class="flex w-full cursor-pointer items-start justify-between gap-3 rounded-lg px-3 py-2.5 text-left hover:bg-brand-tint" @click="agregar(p)">
              <ProductoImagen :url="p.imagen_url" :nombre="p.nombre" class="size-10 shrink-0 text-base" />
              <span class="min-w-0 flex-1"><span class="block break-words text-sm font-medium">{{ p.nombre }}</span><span class="num text-xs text-muted">{{ p.codigo }}<template v-if="p.marca"> · {{ p.marca }}</template></span></span>
              <span class="num shrink-0 text-sm font-medium">{{ fmtMoney(conIva(p.precio, p.tarifa)) }}</span>
            </button>
          </li>
        </ul>
      </div>

      <div class="mt-3 overflow-x-auto">
        <table class="w-full min-w-[720px] border-collapse text-sm">
          <thead class="bg-canvas"><tr><th class="th">Producto</th><th class="th text-right">Cantidad</th><th class="th text-right">Precio de lista</th><th class="th text-right">Descuento</th><th class="th text-right">PVP acordado</th><th class="th text-right">Total</th><th class="th"><span class="sr-only">Quitar</span></th></tr></thead>
          <tbody>
            <tr v-if="!items.length"><td colspan="7" class="td py-8 text-center text-muted">Busque y agregue los productos por los que se hace el acuerdo.</td></tr>
            <tr v-for="(i, k) in items" :key="i.id">
              <td class="td"><div class="flex items-start gap-1"><span class="min-w-0 flex-1"><span class="num text-xs text-muted">{{ i.codigo }}</span> {{ i.nombre }}</span><button type="button" class="mt-0.5 grid size-7 shrink-0 cursor-pointer place-items-center rounded-md text-muted opacity-40 transition-opacity hover:bg-canvas hover:opacity-100 focus-visible:opacity-100" aria-label="Ajustar precio" title="Ajustar precio" @click="lineaAjuste = i"><Icon name="tag" :size="15" /></button></div><p v-if="bajoMinimo(i)" class="text-xs font-medium text-bad-ink" role="alert">Precio por debajo del mínimo permitido ({{ fmtMoney(i.minimo) }}).</p></td>
              <td class="td text-right"><input v-model.number="i.cantidad" type="number" min="0.0001" step="any" class="input num h-9 w-24 text-right" :aria-label="`Cantidad de ${i.nombre}`" /></td>
              <td class="td num text-right">{{ fmtMoney(i.lista) }}</td>
              <td class="td num text-right"><template v-if="pct(i) >= 0.005"><span class="font-medium text-brand-deep">−{{ pct(i).toFixed(2) }}%</span><div class="text-xs text-muted">−{{ fmtMoney(ahorro(i)) }}</div></template><span v-else class="text-muted">—</span></td><td class="td num text-right">{{ fmtMoney(pvp(i)) }}</td>
              <td class="td num text-right font-medium">{{ fmtMoney(totalLinea(i)) }}</td>
              <td class="td text-right"><button type="button" class="btn-ghost h-8 px-2 text-xs text-bad-ink" @click="items.splice(k, 1)">Quitar</button></td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-if="ahorroTotal > 0" class="mt-3 text-right text-sm text-brand-deep">Descuento total aplicado: <b class="num">−{{ fmtMoney(ahorroTotal) }}</b> <span class="text-muted">(lista {{ fmtMoney(totalLista) }})</span></p>
      <p class="mt-3 text-right text-sm">Valor del acuerdo (con IVA): <b class="num text-lg">{{ fmtMoney(referencial) }}</b><button v-if="items.length" type="button" class="ml-2 inline-grid size-7 translate-y-1.5 cursor-pointer place-items-center rounded-md text-muted hover:bg-canvas hover:text-ink" aria-label="Descuento sobre el total" title="Descuento sobre el total" @click="ajusteTotal = true"><Icon name="tag" :size="15" /></button></p>
    </section>

    <section class="card p-4 sm:p-5">
      <h2 class="text-base font-bold">Condiciones</h2>
      <label class="mt-3 flex items-start gap-2 text-sm"><input v-model="precioCongelado" type="checkbox" class="mt-0.5 size-4" /><span>Respetar el precio acordado al facturar<span class="block text-xs text-muted">Si se desmarca, al facturar cada retiro se usa el precio vigente de ese momento.</span></span></label>
      <div class="mt-3 sm:max-w-sm"><label for="pn-vend" class="label">Vendedor <span v-if="modoEmpleado" class="text-bad-ink" aria-hidden="true">*</span></label>
        <select id="pn-vend" v-model="vendSel" class="input">
          <option v-if="modoEmpleado" value="">Seleccione el vendedor…</option>
          <option v-else value="mi">{{ catalogo.mi_vendedor?.nombre }} (yo)</option>
          <option v-for="v in (catalogo.vendedores ?? [])" :key="v.id" :value="String(v.id)">{{ v.nombre }}</option>
        </select>
        <p class="mt-1 text-xs text-muted">Quien concretó el acuerdo con el cliente; se usa para sus comisiones.</p></div>
      <div class="mt-3"><label for="pn-ob" class="label">Observaciones <span class="font-normal text-muted">(opcional)</span></label><input id="pn-ob" v-model="observaciones" class="input" maxlength="300" autocomplete="off" /></div>
      <p v-if="error" class="mt-3 rounded-ctl bg-bad-tint px-3 py-2 text-sm font-medium text-bad-ink" role="alert">{{ error }}</p>
    </section>

    <div class="flex flex-wrap justify-end gap-2">
      <button type="button" class="btn-outline" @click="router.push('/planes')">Cancelar</button>
      <button type="button" class="btn-primary" :disabled="!listo || guardando" @click="guardar">{{ guardando ? 'Creando…' : 'Crear plan' }}</button>
    </div>
  </div>
  <AjustePrecioModal
    v-if="ajusteTotal" titulo="Descuento sobre el total" :nombre="`Total de ${items.length} producto(s): se aplica el mismo % a todos`" :lista="totalLista" :minimo="totalMinimo" :pvp="referencial"
    etiqueta="Total con IVA" etiquetaLista="Total a precios de lista" etiquetaMinimo="Total mínimo" boton="Aplicar descuento"
    @close="ajusteTotal = false" @aplicar="aplicarTotal"
  />
  <AjustePrecioModal
    v-if="lineaAjuste" :nombre="lineaAjuste.nombre" :lista="lineaAjuste.lista" :minimo="controlaDescuento ? lineaAjuste.minimo : 0" :pvp="lineaAjuste.pvp"
    @close="lineaAjuste = null" @aplicar="(v) => { lineaAjuste.pvp = Number(v).toFixed(2); lineaAjuste = null }"
  />
  <ClienteSelector v-if="modalCliente" :permitir-consumidor-final="false" @close="modalCliente = false" @elegir="(c) => { cliente = c; modalCliente = false }" />
</template>
