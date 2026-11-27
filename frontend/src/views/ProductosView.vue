<script setup>
import { onMounted, ref, watch } from 'vue'
import Icon from '../components/Icon.vue'
import ProductoImagen from '../components/ProductoImagen.vue'
import DrawerDialog from '../components/DrawerDialog.vue'
import ModalDialog from '../components/ModalDialog.vue'
import { api, errorMessage } from '../lib/api'
import { fmtMoney } from '../lib/format'
import { pvp } from '../lib/totales'
import { useAuth } from '../stores/auth'
import { useToast } from '../stores/toast'
import { useDialogo } from '../stores/dialogo'

const toast = useToast()
const dialogo = useDialogo()
const auth = useAuth()
const estab = ref('') // agencia cuyo stock se muestra (admin/supervisor pueden cambiarla)
const items = ref([])
const total = ref(0)
const page = ref(1)
const limit = 20
const q = ref('')
const bajo = ref(false)
const categoria = ref('')
const marca = ref('')
const cat = ref({ impuestos: [], categorias: [], marcas: [], establecimientos: [], margen_minimo_pct: 10 })
const form = ref(null)
const error = ref('')

async function cargar() {
  const { data } = await api.get('/productos', { params: { page: page.value, limit, q: q.value || undefined, bajo_minimo: bajo.value ? 1 : undefined, categoria_id: categoria.value || undefined, marca_id: marca.value || undefined, establecimiento_id: estab.value || undefined } })
  items.value = data.items
  total.value = data.total
}
onMounted(async () => { cat.value = { establecimientos: [], ...(await api.get('/catalogos')).data }; if (cat.value.alcance_establecimiento_id) cat.value.establecimientos = cat.value.establecimientos.filter((e) => e.id == cat.value.alcance_establecimiento_id); estab.value = cat.value.establecimiento_id || ''; cargar() })
let t
watch([q, bajo, categoria, marca, estab], () => { page.value = 1; clearTimeout(t); t = setTimeout(cargar, 300) })
watch(page, cargar)

const vacio = () => ({
  codigo: '', codigo_barras: '', nombre: '', modelo: '', marca_id: '', categoria_id: '', tipo: 'BIEN', precio: '', costo: '0',
  impuesto_id: cat.value.impuestos.find((i) => Number(i.tarifa) === 15)?.id ?? cat.value.impuestos[0]?.id,
  controla_stock: 1, stock: '0', stock_minimo: '0', precio_minimo: '', margen_minimo_pct: '',
})
function nuevo() { error.value = ''; imagenNueva.value = null; imagenVista.value = null; form.value = vacio() }
function editar(p) { error.value = ''; imagenNueva.value = null; imagenVista.value = p.imagen_url ?? null; form.value = { ...p, precio_minimo: p.precio_minimo ?? '', margen_minimo_pct: p.margen_minimo_pct ?? '', codigo_barras: p.codigo_barras ?? '', modelo: p.modelo ?? '', marca_id: p.marca_id ?? '', categoria_id: p.categoria_id ?? '' } }
// El usuario captura el precio de venta CON IVA; se guarda sin IVA
const imp = () => cat.value.impuestos.find((i) => i.id == form.value.impuesto_id)
const precioConIva = (p) => (p.precio === '' ? '' : pvp({ precio: p.precio, tarifa: imp()?.tarifa ?? 0 }).toFixed(2))
function setPrecioConIva(ev) {
  const v = Number(ev.target.value)
  form.value.precio = Number.isFinite(v) ? (v / (1 + Number(imp()?.tarifa ?? 0) / 100)).toFixed(6) : ''
}

// ---- Precio mínimo negociable: el vendedor no puede bajar de este valor (precio mínimo del producto, o costo + margen)
const tarifa = () => Number(imp()?.tarifa ?? 0)
const minimoConIva = (p) => (p.precio_minimo === '' || p.precio_minimo == null ? '' : pvp({ precio: p.precio_minimo, tarifa: tarifa() }).toFixed(2))
function setMinimoConIva(ev) {
  const v = Number(ev.target.value)
  form.value.precio_minimo = ev.target.value === '' || !Number.isFinite(v) ? '' : (v / (1 + tarifa() / 100)).toFixed(6)
}
const margenAplicado = () => (form.value.margen_minimo_pct !== '' && form.value.margen_minimo_pct != null ? Number(form.value.margen_minimo_pct) : Number(cat.value.margen_minimo_pct))
const costoMinimoSinIva = () => (Number(form.value.costo) > 0 ? Number(form.value.costo) * (1 + margenAplicado() / 100) : null)
const costoMinimoConIva = () => (costoMinimoSinIva() == null ? null : pvp({ precio: costoMinimoSinIva(), tarifa: tarifa() }))
const usarMinimoPorCosto = () => { form.value.precio_minimo = costoMinimoSinIva().toFixed(6) }
const minimoInvalido = () => form.value.precio_minimo !== '' && Number(form.value.precio_minimo) > Number(form.value.precio) + 0.000001
const bajoCosto = () => form.value.precio_minimo !== '' && costoMinimoSinIva() != null && Number(form.value.precio_minimo) < costoMinimoSinIva() - 0.0001

// ---- Imagen opcional: en un producto existente se sube al elegirla; en uno nuevo, al guardarlo
const imagenNueva = ref(null) // File pendiente (producto nuevo)
const imagenVista = ref(null) // URL de la imagen mostrada en el formulario
const subiendoImagen = ref(false)
const imagenOk = (f) => ['image/jpeg', 'image/png', 'image/webp'].includes(f.type) && f.size <= 6 * 1024 * 1024
async function elegirImagen(ev) {
  const f = ev.target.files[0]
  ev.target.value = ''
  if (!f) return
  if (!imagenOk(f)) { toast.error('La imagen debe ser JPG, PNG o WebP de máximo 6 MB.'); return }
  if (form.value.id) {
    subiendoImagen.value = true
    try {
      const fd = new FormData()
      fd.append('imagen', f)
      imagenVista.value = (await api.post(`/productos/${form.value.id}/imagen`, fd)).data.imagen_url
      form.value.imagen_url = imagenVista.value
      toast.ok('Imagen guardada.')
      cargar()
    } catch (e) { toast.error(errorMessage(e)) } finally { subiendoImagen.value = false }
  } else {
    imagenNueva.value = f
    imagenVista.value = URL.createObjectURL(f)
  }
}
async function quitarImagen() {
  if (form.value.id && form.value.imagen_url) {
    try { await api.delete(`/productos/${form.value.id}/imagen`); toast.ok('Imagen eliminada.'); cargar() } catch (e) { toast.error(errorMessage(e)); return }
  }
  imagenNueva.value = null
  imagenVista.value = null
  form.value.imagen_url = null
}

async function guardar() {
  error.value = ''
  try {
    if (form.value.id) await api.put(`/productos/${form.value.id}`, form.value)
    else {
      const { data } = await api.post('/productos', { ...form.value, establecimiento_id: estab.value || undefined })
      if (imagenNueva.value) {
        const fd = new FormData()
        fd.append('imagen', imagenNueva.value)
        try { await api.post(`/productos/${data.id}/imagen`, fd) } catch (e) { toast.error('El producto se guardó, pero la imagen no se pudo subir: ' + errorMessage(e)) }
      }
    }
    toast.ok('Producto guardado.')
    form.value = null
    cargar()
  } catch (e) { error.value = errorMessage(e) }
}
// ---- Ajuste de stock (conteo físico / ingreso inicial); queda en el kardex
const stockForm = ref(null)
const agenciaActual = () => cat.value.establecimientos?.find((e) => e.id == estab.value)?.nombre ?? ''
const abrirStock = async (p) => {
  error.value = ''
  const d = (await api.get(`/productos/${p.id}`)).data
  stockForm.value = {
    id: p.id, nombre: p.nombre, motivo: 'conteo',
    agencias: (d.stock_establecimientos ?? []).map((a) => ({ ...a, nuevo: String(a.stock) })),
  }
}
async function guardarStock() {
  error.value = ''
  try {
    const stocks = stockForm.value.agencias.map((a) => ({ establecimiento_id: a.establecimiento_id, stock: a.nuevo }))
    await api.post(`/productos/${stockForm.value.id}/stock`, { stocks, motivo: stockForm.value.motivo })
    toast.ok('Stock actualizado.')
    stockForm.value = null
    cargar()
  } catch (e) { error.value = errorMessage(e) }
}
async function desactivar(p) {
  if (!(await dialogo.confirmar(`¿Desactivar "${p.nombre}"? No se mostrará en el punto de venta.`))) return
  await api.delete(`/productos/${p.id}`)
  cargar()
}
</script>

<template>
  <section class="card flex flex-col gap-4 p-5">
    <div class="flex flex-wrap items-end gap-3">
      <div class="min-w-[240px] flex-1"><label for="pr-q" class="label">Buscar</label><input id="pr-q" v-model="q" class="input" placeholder="Código, código de barras o nombre" /></div>
      <div v-if="auth.can('admin', 'supervisor') && cat.establecimientos?.length > 1" class="w-full sm:w-52"><label for="pr-est" class="label">Stock de la agencia</label>
        <select id="pr-est" v-model="estab" class="input"><option v-for="e in cat.establecimientos ?? []" :key="e.id" :value="e.id">{{ e.codigo }} · {{ e.nombre }}</option></select></div>
      <div class="w-52"><label for="pr-cat" class="label">Categoría</label>
        <select id="pr-cat" v-model="categoria" class="input"><option value="">Todas</option><option v-for="c in cat.categorias" :key="c.id" :value="c.id">{{ c.id }} · {{ c.nombre }}</option></select></div>
      <div class="w-44"><label for="pr-mar" class="label">Marca</label>
        <select id="pr-mar" v-model="marca" class="input"><option value="">Todas</option><option v-for="m in cat.marcas" :key="m.id" :value="m.id">{{ m.id }} · {{ m.nombre }}</option></select></div>
      <label class="flex h-11 items-center gap-2 text-sm"><input v-model="bajo" type="checkbox" class="size-[18px] accent-brand" /> Solo bajo mínimo</label>
      <RouterLink v-if="auth.can('admin', 'supervisor') && !auth.user?.alcance_establecimiento_id" to="/productos/importar" class="btn-outline"><Icon name="download" :size="16" /> Importar CSV</RouterLink>
      <button data-atajo="nuevo" type="button" class="btn-primary" @click="nuevo"><Icon name="plus" :size="18" /> Nuevo producto</button>
    </div>

    <div class="overflow-x-auto">
      <table class="w-full min-w-[1100px] border-collapse text-sm">
        <thead class="bg-canvas"><tr><th class="th">Código</th><th class="th">Producto</th><th class="th">Marca</th><th class="th">Categoría</th><th class="th text-right">Stock</th><th class="th text-right">Costo</th><th class="th text-right">P. sin IVA</th><th class="th">IVA</th><th class="th text-right">PVP</th><th class="th text-right">Mínimo (c/IVA)</th><th class="th"><span class="sr-only">Acciones</span></th></tr></thead>
        <tbody>
          <tr v-if="!items.length"><td colspan="11" class="td py-10 text-center text-muted">Sin productos.</td></tr>
          <tr v-for="p in items" :key="p.id">
            <td class="td num text-[13px] text-ink-2">{{ p.codigo }}</td>
            <td class="td font-medium"><div class="flex items-center gap-3"><ProductoImagen :url="p.imagen_url" :nombre="p.nombre" class="size-10 shrink-0 text-base" /><span class="min-w-0 break-words">{{ p.nombre }}</span></div></td>
            <td class="td">{{ p.marca }}</td>
            <td class="td text-muted">{{ p.categoria }}</td>
            <td class="td num text-right">
              <span v-if="p.tipo === 'BIEN'" :class="Number(p.stock) <= 0 ? 'font-semibold text-bad-ink' : Number(p.stock) <= Number(p.stock_minimo) ? 'font-semibold text-accent-ink' : ''">{{ Number(p.stock) <= 0 ? 'Sin stock' : Number(p.stock) }}</span>
              <span v-else class="text-muted">—</span>
            </td>
            <td class="td num text-right text-muted">{{ Number(p.costo) > 0 ? fmtMoney(p.costo) : '—' }}</td>
            <td class="td num text-right">{{ fmtMoney(p.precio) }}</td>
            <td class="td"><span class="badge bg-brand-tint text-brand-deep">{{ p.impuesto_nombre }}</span></td>
            <td class="td num text-right">{{ fmtMoney(pvp(p)) }}</td>
            <td class="td num text-right" :class="p.precio_minimo != null ? 'font-medium' : 'text-muted'" :title="p.precio_minimo != null ? 'Definido en el producto' : 'Calculado por costo y margen'">{{ fmtMoney(pvp({ precio: p.precio_minimo_efectivo, tarifa: p.tarifa })) }}</td>
            <td class="td text-right whitespace-nowrap">
              <button v-if="p.tipo === 'BIEN'" type="button" class="btn-ghost h-9 px-3" title="Ajustar stock" @click="abrirStock(p)"><Icon name="inventario" :size="16" /></button>
              <button type="button" class="btn-outline h-9 px-3" aria-label="Editar" @click="editar(p)"><Icon name="edit" :size="16" /></button>
              <button type="button" class="btn-ghost h-9 px-3" aria-label="Desactivar" @click="desactivar(p)"><Icon name="trash" :size="16" /></button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <div class="flex items-center justify-between text-sm text-muted">
      <span>{{ total }} productos</span>
      <div class="flex gap-2">
        <button type="button" class="btn-outline h-9 px-3" :disabled="page <= 1" @click="page--">Anterior</button>
        <button type="button" class="btn-outline h-9 px-3" :disabled="page * limit >= total" @click="page++">Siguiente</button>
      </div>
    </div>
  </section>

  <ModalDialog v-if="stockForm" title="Ajustar stock por agencia" width="480px" @close="stockForm = null">
    <form id="form-stk" class="flex flex-col gap-4" @submit.prevent="guardarStock">
      <p class="break-words text-sm font-semibold">{{ stockForm.nombre }}</p>
      <div role="alert" v-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink">{{ error }}</div>
      <p class="text-sm text-muted">Indique la existencia real en cada agencia: el sistema registra la diferencia como ajuste en el kardex.</p>
      <div class="flex flex-col gap-2">
        <div v-for="(a, i) in stockForm.agencias" :key="a.establecimiento_id" class="flex items-center gap-3">
          <label :for="`stk-${i}`" class="min-w-0 flex-1 text-sm"><span class="num text-xs text-muted">{{ a.codigo }}</span> {{ a.agencia }}<span class="block text-xs text-muted">Actual: {{ a.stock }}</span></label>
          <input :id="`stk-${i}`" v-model="a.nuevo" class="input num h-11 w-28 text-right" inputmode="decimal" required />
        </div>
      </div>
      <div><label for="stk-m" class="label">Motivo</label>
        <select id="stk-m" v-model="stockForm.motivo" class="input"><option value="conteo">Conteo físico</option><option value="inicial">Ingreso inicial</option><option value="compra">Compra / ingreso</option><option value="merma">Merma / daño</option><option value="otro">Otro</option></select></div>
    </form>
    <template #footer><button type="button" class="btn-ghost" @click="stockForm = null">Cancelar</button><button type="submit" form="form-stk" class="btn-primary">Guardar stock</button></template>
  </ModalDialog>

  <DrawerDialog v-if="form" :title="form.id ? 'Editar producto' : 'Nuevo producto'" width="680px" @close="form = null">
    <form id="form-prod" class="grid gap-4 sm:grid-cols-2" @submit.prevent="!minimoInvalido() && guardar()">
      <div role="alert" v-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink sm:col-span-2">{{ error }}</div>
      <div class="sm:col-span-2">
        <span class="label">Imagen del producto <span class="font-normal text-muted">(opcional)</span></span>
        <div class="flex flex-wrap items-center gap-4 rounded-ctl border border-line p-3">
          <ProductoImagen :url="imagenVista" :nombre="form.nombre" class="size-24 shrink-0 text-3xl" />
          <div class="flex flex-col gap-2 text-sm">
            <div class="flex flex-wrap gap-2">
              <label class="btn-outline h-10 cursor-pointer px-3"><Icon name="plus" :size="16" />{{ imagenVista ? 'Cambiar imagen' : 'Agregar imagen' }}<input type="file" accept="image/jpeg,image/png,image/webp" class="sr-only" :disabled="subiendoImagen" @change="elegirImagen" /></label>
              <button v-if="imagenVista" type="button" class="btn-ghost h-10 px-3 text-bad-ink" @click="quitarImagen"><Icon name="trash" :size="16" /> Quitar</button>
            </div>
            <p class="text-xs text-muted">{{ subiendoImagen ? 'Subiendo…' : 'JPG, PNG o WebP de hasta 6 MB. Se muestra en el punto de venta y en las búsquedas.' }}</p>
          </div>
        </div>
      </div>
      <div><label for="f-cod" class="label">Código</label><input id="f-cod" v-model="form.codigo" class="input num" required maxlength="25" /></div>
      <div><label for="f-bar" class="label">Código de barras</label><input id="f-bar" v-model="form.codigo_barras" class="input num" maxlength="50" /></div>
      <div class="sm:col-span-2"><label for="f-nom" class="label">Nombre / descripción</label><input id="f-nom" v-model="form.nombre" class="input" required maxlength="300" /></div>
      <div><label for="f-mar" class="label">Marca</label>
        <select id="f-mar" v-model="form.marca_id" class="input"><option value="">Sin marca</option><option v-for="m in cat.marcas" :key="m.id" :value="m.id">{{ m.id }} · {{ m.nombre }}</option></select></div>
      <div><label for="f-mod" class="label">Modelo / referencia</label><input id="f-mod" v-model="form.modelo" class="input" maxlength="100" /></div>
      <div><label for="f-cat" class="label">Categoría</label>
        <select id="f-cat" v-model="form.categoria_id" class="input"><option value="">Sin categoría</option><option v-for="c in cat.categorias" :key="c.id" :value="c.id">{{ c.id }} · {{ c.nombre }}</option></select></div>
      <div><label for="f-tipo" class="label">Tipo</label>
        <select id="f-tipo" v-model="form.tipo" class="input"><option value="BIEN">Bien</option><option value="SERVICIO">Servicio</option></select></div>
      <div><label for="f-imp" class="label">Tarifa de IVA</label>
        <select id="f-imp" v-model="form.impuesto_id" class="input"><option v-for="i in cat.impuestos" :key="i.id" :value="i.id">{{ i.nombre }}</option></select></div>
      <div><label for="f-pvp" class="label">PVP (con IVA)</label><input id="f-pvp" class="input num" inputmode="decimal" :value="precioConIva(form)" required @change="setPrecioConIva" /></div>
      <div><label for="f-prc" class="label">Precio sin IVA</label><input id="f-prc" v-model="form.precio" class="input num" inputmode="decimal" /></div>
      <div><label for="f-cos" class="label">Costo de compra (sin IVA)</label><input id="f-cos" v-model="form.costo" class="input num" inputmode="decimal" /></div>
      <div>
        <label for="f-min" class="label">Precio mínimo negociable (con IVA)</label>
        <input id="f-min" class="input num" inputmode="decimal" :value="minimoConIva(form)" placeholder="Automático por costo" :aria-invalid="minimoInvalido()" @change="setMinimoConIva" />
      </div>
      <div>
        <label for="f-mar2" class="label">Margen mínimo propio (%)</label>
        <input id="f-mar2" v-model="form.margen_minimo_pct" class="input num" inputmode="decimal" :placeholder="`General: ${cat.margen_minimo_pct}%`" />
      </div>
      <div class="rounded-ctl bg-canvas px-3 py-2.5 text-[13px] sm:col-span-2" role="status">
        <p><span class="font-semibold">Mínimo por costo</span> ({{ form.margen_minimo_pct !== '' ? form.margen_minimo_pct : cat.margen_minimo_pct }}% sobre el costo):
          <template v-if="costoMinimoConIva() != null"><b class="num">{{ fmtMoney(costoMinimoConIva()) }}</b> con IVA
            <button type="button" class="ml-2 cursor-pointer font-semibold text-brand-deep hover:underline" @click="usarMinimoPorCosto">Usar este valor</button></template>
          <template v-else>ingrese el costo para calcularlo.</template></p>
        <p class="mt-1 text-muted">Si deja vacío el precio mínimo, el vendedor no podrá vender por debajo del mínimo por costo{{ costoMinimoConIva() == null ? ' (sin costo, solo al precio de lista)' : '' }}.</p>
        <p v-if="minimoInvalido()" class="mt-1 font-medium text-bad-ink">El precio mínimo no puede ser mayor al precio de venta.</p>
        <p v-else-if="bajoCosto()" class="mt-1 font-medium text-warn-ink">Atención: el mínimo indicado está por debajo del margen mínimo sobre el costo.</p>
      </div>
      <template v-if="form.tipo === 'BIEN'">
        <div v-if="!form.id"><label for="f-stk" class="label">Stock inicial{{ agenciaActual() ? ` (${agenciaActual()})` : "" }}</label><input id="f-stk" v-model="form.stock" class="input num" inputmode="decimal" /></div>
        <div><label for="f-min" class="label">Stock mínimo</label><input id="f-min" v-model="form.stock_minimo" class="input num" inputmode="decimal" /></div>
      </template>
    </form>
    <template #footer>
      <button type="button" class="btn-ghost" @click="form = null">Cancelar</button>
      <button type="submit" form="form-prod" class="btn-primary">Guardar</button>
    </template>
  </DrawerDialog>
</template>

