<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import DivisorAncho from '../components/DivisorAncho.vue'
import Icon from '../components/Icon.vue'
import ModalDialog from '../components/ModalDialog.vue'
import ProductoPicker from '../components/ProductoPicker.vue'
import { api, errorMessage } from '../lib/api'
import { consultarProveedor } from '../lib/consulta'
import { claveValida, inconsistencias, sugerirClave, tipoComprobante } from '../lib/claveAcceso'
import { useAnchoPanel } from '../lib/anchoPanel'
import { fmtMoney, r2 } from '../lib/format'
import { useAuth } from '../stores/auth'
import { useToast } from '../stores/toast'

const route = useRoute()
const router = useRouter()
const toast = useToast()
const auth = useAuth()
const panelResumen = useAnchoPanel(`sic_compra_ancho_resumen_${auth.user.id}`, 340)

const transId = computed(() => (route.params.id ? Number(route.params.id) : null)) // reemplazo de factura
const docLiberado = computed(() => (route.query.documento ? Number(route.query.documento) : null)) // factura liberada que se aplica a otro destino
const modo = computed(() => (transId.value ? 'reemplazo' : docLiberado.value ? 'liberada' : 'nueva'))

const cargando = ref(true)
const error = ref('')
const guardando = ref(false)
const cat = ref({ establecimientos: [], impuestos: [], establecimiento_id: null })
const categoriasGasto = ref([])
const tarifas = ref([15, 0])

const tipo = ref('COMPRA')
const estab = ref('')
const categoriaGasto = ref('')
const concepto = ref('')
const plazo = ref('')
const motivo = ref('')
const proveedor = ref(null) // existente: { id, razon_social, identificacion, plazo_dias }
const proveedorNuevo = ref(null) // datos del XML de un proveedor que aún no existe (se crea al guardar)
const hoy = new Date().toISOString().slice(0, 10)
const documento = ref({ tipo_documento: '01', numero: '', clave_acceso: '', numero_autorizacion: '', fecha_emision: hoy, origen: 'MANUAL', xml_origen: null, importe_total: null })
const lineas = ref([])
const aviso = ref('')
// Factura electrónica (clave de acceso de 49 dígitos) o física (autorización de la imprenta, hasta 10 dígitos)
const modalidad = ref('ELECTRONICA')
const codigoNumerico = ref('12345678') // propio del emisor; el más habitual es 12345678
const sugerencia = ref('')
const errorClave = ref('')
const rucProveedor = computed(() => proveedor.value?.identificacion ?? proveedorNuevo.value?.identificacion ?? '')
const puedeSugerir = computed(() => modalidad.value === 'ELECTRONICA' && !!tipoComprobante(documento.value.tipo_documento) && !soloLectura.value)
function generarClave() {
  const r = sugerirClave({ fecha: documento.value.fecha_emision, tipoDoc: documento.value.tipo_documento, ruc: rucProveedor.value, numero: documento.value.numero, codigo: codigoNumerico.value })
  errorClave.value = r.error ?? ''
  sugerencia.value = r.clave ?? ''
}
function usarSugerencia() {
  documento.value.clave_acceso = sugerencia.value
  documento.value.numero_autorizacion = sugerencia.value
  sugerencia.value = ''
}
const avisosClave = computed(() => (modalidad.value === 'ELECTRONICA' && documento.value.clave_acceso.length === 49
  ? inconsistencias(documento.value.clave_acceso, { fecha: documento.value.fecha_emision, ruc: rucProveedor.value, numero: documento.value.numero }) : []))
const claveIncompleta = computed(() => modalidad.value === 'ELECTRONICA' && documento.value.clave_acceso !== '' && !claveValida(documento.value.clave_acceso))
const autorizacionFisicaOk = computed(() => modalidad.value !== 'FISICA' || documento.value.numero_autorizacion === '' || /^\d{1,10}$/.test(documento.value.numero_autorizacion))

const lineaVacia = () => ({ codigo: '', descripcion: '', cantidad: 1, precio_unitario: '', descuento: 0, tarifa_iva: tarifas.value[0] ?? 15, producto: null })
const soloLectura = computed(() => modo.value === 'liberada') // la factura liberada ya existe: solo se asigna destino y productos

onMounted(async () => {
  try {
    cat.value = (await api.get('/catalogos')).data
    if (cat.value.alcance_establecimiento_id) cat.value.establecimientos = cat.value.establecimientos.filter((e) => e.id == cat.value.alcance_establecimiento_id) // supervisor local: solo su agencia
    estab.value = cat.value.establecimiento_id || cat.value.establecimientos[0]?.id || ''
    const t = [...new Set(cat.value.impuestos.filter((i) => String(i.codigo_impuesto) === '2').map((i) => Number(i.tarifa)))].sort((a, b) => b - a)
    if (t.length) tarifas.value = t
    categoriasGasto.value = (await api.get('/categorias-gasto')).data
    if (modo.value === 'reemplazo') {
      const x = (await api.get(`/compras/${transId.value}`)).data
      tipo.value = x.tipo
      estab.value = x.establecimiento_id
      proveedor.value = { id: x.proveedor_id, razon_social: x.proveedor, identificacion: x.proveedor_identificacion }
      lineas.value = x.lineas.map((l) => ({
        codigo: '', descripcion: l.descripcion, cantidad: Number(l.cantidad), precio_unitario: Number(l.costo_unitario), descuento: 0, tarifa_iva: Number(l.tarifa),
        producto: l.producto_id ? { id: l.producto_id, codigo: l.producto_codigo, nombre: l.producto } : null,
      }))
    } else if (modo.value === 'liberada') {
      const d = (await api.get(`/compras/facturas/${docLiberado.value}`)).data
      proveedor.value = { id: d.proveedor_id, razon_social: d.proveedor, identificacion: d.proveedor_identificacion }
      documento.value = { ...documento.value, tipo_documento: d.tipo_documento, numero: d.numero, clave_acceso: d.clave_acceso ?? '', numero_autorizacion: d.numero_autorizacion ?? '', fecha_emision: d.fecha_emision }
      modalidad.value = d.clave_acceso ? 'ELECTRONICA' : (d.numero_autorizacion ? 'FISICA' : 'ELECTRONICA')
      lineas.value = d.lineas.map((l) => ({ documento_linea_id: l.id, codigo: l.codigo ?? '', descripcion: l.descripcion, cantidad: Number(l.cantidad), precio_unitario: Number(l.precio_unitario), descuento: Number(l.descuento), tarifa_iva: Number(l.tarifa), producto: null }))
    } else {
      lineas.value = [lineaVacia()]
    }
  } catch (e) { error.value = errorMessage(e) } finally { cargando.value = false }
})

// ---------- XML del proveedor
async function cargarXml(ev) {
  const f = ev.target.files[0]
  ev.target.value = ''
  if (!f) return
  error.value = ''
  aviso.value = ''
  try {
    const fd = new FormData()
    fd.append('xml', f)
    const { data } = await api.post('/compras/xml', fd)
    documento.value = { ...documento.value, ...data.documento, clave_acceso: data.documento.clave_acceso ?? '', numero_autorizacion: data.documento.numero_autorizacion ?? '' }
    modalidad.value = 'ELECTRONICA'
    if (data.proveedor_existente) { proveedor.value = { ...data.proveedor_existente, identificacion: data.proveedor.identificacion }; proveedorNuevo.value = null } else { proveedor.value = null; proveedorNuevo.value = data.proveedor }
    lineas.value = data.lineas.map((l) => ({ codigo: l.codigo ?? '', descripcion: l.descripcion, cantidad: l.cantidad, precio_unitario: l.precio_unitario, descuento: l.descuento, tarifa_iva: l.tarifa_iva, producto: l.producto ?? null }))
    plazo.value = data.proveedor_existente?.plazo_dias ?? ''
    const sin = data.lineas.filter((l) => !l.producto).length
    aviso.value = (data.duplicado ? `Atención: esta factura ya está registrada (${data.duplicado.numero}, ${data.duplicado.estado.toLowerCase()}). ` : '')
      + (tipo.value === 'COMPRA' && sin ? `${sin} línea(s) sin producto del inventario: asígnelas antes de guardar.` : '')
    if (!tarifas.value.length) tarifas.value = [15, 0]
  } catch (e) { error.value = errorMessage(e) }
}

// ---------- proveedor
const qp = ref('')
const resultadosP = ref([])
const modalProv = ref(false)
let tp
async function buscarProv() {
  clearTimeout(tp)
  tp = setTimeout(async () => { resultadosP.value = (await api.get('/proveedores', { params: { q: qp.value.trim() || undefined, limit: 8 } })).data.items }, 250)
}
const elegirProv = (p) => { proveedor.value = p; proveedorNuevo.value = null; modalProv.value = false; plazo.value = p.plazo_dias || '' }
function abrirProv() { qp.value = ''; modalProv.value = true; buscarProv() }
const nuevoProv = ref({ tipo_identificacion: '04', identificacion: '', razon_social: '' })
const consultaProv = ref(null)
const consultandoProv = ref(false)
async function buscarProv2() {
  consultandoProv.value = true
  consultaProv.value = await consultarProveedor(nuevoProv.value)
  consultandoProv.value = false
  if (consultaProv.value.existente) elegirProv(consultaProv.value.existente)
}
function alEscribirId() {
  const largo = nuevoProv.value.tipo_identificacion === '04' ? 13 : nuevoProv.value.tipo_identificacion === '05' ? 10 : 0
  if (largo && nuevoProv.value.identificacion.trim().length === largo && !nuevoProv.value.razon_social && !consultandoProv.value) buscarProv2()
}
async function crearProv() {
  try {
    const { data } = await api.post('/proveedores', nuevoProv.value)
    elegirProv(data)
  } catch (e) { toast.error(errorMessage(e)) }
}
const proveedorVisible = computed(() => proveedor.value ?? (proveedorNuevo.value ? { razon_social: proveedorNuevo.value.razon_social, identificacion: proveedorNuevo.value.identificacion, nuevo: true } : null))

// ---------- totales (mismo redondeo del servidor)
const calc = (l) => {
  const bruto = r2((Number(l.cantidad) || 0) * (Number(l.precio_unitario) || 0))
  const base = r2(bruto - (Number(l.descuento) || 0))
  return { base, iva: r2(base * Number(l.tarifa_iva) / 100) }
}
const totales = computed(() => {
  const sin = r2(lineas.value.reduce((s, l) => s + calc(l).base, 0))
  const iva = r2(lineas.value.reduce((s, l) => s + calc(l).iva, 0))
  return { sin, iva, total: r2(sin + iva) }
})

const numeroOk = computed(() => /^\d{3}-\d{3}-\d{9}$/.test(documento.value.numero))
const valido = computed(() => !!proveedorVisible.value && numeroOk.value && !claveIncompleta.value && autorizacionFisicaOk.value && !!documento.value.fecha_emision && lineas.value.length > 0
  && lineas.value.every((l) => l.descripcion.trim() && Number(l.cantidad) > 0 && l.precio_unitario !== '' && Number(l.precio_unitario) >= 0 && (tipo.value !== 'COMPRA' || l.producto))
  && (tipo.value !== 'GASTO' || !!categoriaGasto.value) && !!estab.value && (modo.value !== 'reemplazo' || motivo.value.trim().length > 0))

function maskNumero() { // 001001000000123 -> 001-001-000000123
  const d = documento.value.numero.replace(/\D/g, '').slice(0, 15)
  documento.value.numero = d.length > 6 ? `${d.slice(0, 3)}-${d.slice(3, 6)}-${d.slice(6)}` : d.length > 3 ? `${d.slice(0, 3)}-${d.slice(3)}` : d
}

async function guardar() {
  error.value = ''
  guardando.value = true
  try {
    const fisica = modalidad.value === 'FISICA'
    const docPayload = {
      ...documento.value, importe_total: documento.value.origen === 'XML' ? documento.value.importe_total : undefined,
      clave_acceso: fisica ? '' : documento.value.clave_acceso, numero_autorizacion: fisica ? documento.value.numero_autorizacion : (documento.value.clave_acceso || documento.value.numero_autorizacion),
    }
    const lineasPayload = lineas.value.map((l) => ({
      documento_linea_id: l.documento_linea_id, codigo: l.codigo || undefined, descripcion: l.descripcion.trim(), cantidad: Number(l.cantidad), precio_unitario: Number(l.precio_unitario),
      descuento: Number(l.descuento) || 0, tarifa_iva: Number(l.tarifa_iva), producto_id: l.producto?.id,
    }))
    let data
    if (modo.value === 'reemplazo') {
      data = (await api.post(`/compras/${transId.value}/reemplazar-factura`, { documento: docPayload, lineas: lineasPayload, motivo: motivo.value.trim(), plazo_dias: plazo.value === '' ? undefined : plazo.value })).data
      toast.ok(`Factura reemplazada en ${data.numero}.`)
    } else {
      const body = {
        tipo: tipo.value, establecimiento_id: estab.value, categoria_gasto_id: tipo.value === 'GASTO' ? categoriaGasto.value : undefined,
        concepto: concepto.value.trim() || undefined, plazo_dias: plazo.value === '' ? undefined : plazo.value,
      }
      if (modo.value === 'liberada') Object.assign(body, { documento_id: docLiberado.value, lineas: lineas.value.map((l) => ({ documento_linea_id: l.documento_linea_id, producto_id: l.producto?.id })) })
      else Object.assign(body, { documento: docPayload, lineas: lineasPayload }, proveedor.value ? { proveedor_id: proveedor.value.id } : { proveedor: proveedorNuevo.value })
      data = (await api.post('/compras', body)).data
      toast.ok(`${tipo.value === 'COMPRA' ? 'Ingreso' : 'Gasto'} ${data.numero} registrado.`)
    }
    router.push('/compras')
  } catch (e) { error.value = errorMessage(e) } finally { guardando.value = false }
}
const titulo = computed(() => (modo.value === 'reemplazo' ? 'Reemplazar factura del proveedor' : modo.value === 'liberada' ? 'Aplicar factura liberada' : 'Registrar factura de proveedor'))
</script>

<template>
  <p v-if="cargando" class="text-muted">Cargando…</p>
  <div v-else class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_var(--ancho-der)]" :style="{ '--ancho-der': `${panelResumen.ancho.value}px` }">
    <div class="flex min-w-0 flex-col gap-5">
      <h2 class="text-xl font-bold">{{ titulo }}</h2>
      <p v-if="modo === 'reemplazo'" class="rounded-ctl bg-accent-tint px-4 py-3 text-sm font-medium text-accent-ink">La factura anterior quedará como «reemplazada» con su historial. Los pagos se conservan en la transacción; el inventario se ajusta solo por la diferencia.</p>
      <p v-if="modo === 'liberada'" class="rounded-ctl bg-accent-tint px-4 py-3 text-sm font-medium text-accent-ink">Esta factura fue liberada de su transacción anterior. Elija su nuevo destino{{ tipo === 'COMPRA' ? ' y asigne cada línea a un producto del inventario' : '' }}.</p>
      <p v-if="aviso" class="rounded-ctl bg-warn-tint px-4 py-3 text-sm font-medium text-warn-ink" role="status">{{ aviso }}</p>
      <p v-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink" role="alert">{{ error }}</p>

      <section v-if="modo !== 'reemplazo'" class="card p-4 sm:p-5">
        <h3 class="text-base font-bold">Destino de la factura</h3>
        <div class="mt-3 grid gap-3 sm:grid-cols-2">
          <label class="flex cursor-pointer items-start gap-3 rounded-ctl border-2 p-3" :class="tipo === 'COMPRA' ? 'border-brand bg-brand-tint' : 'border-line'">
            <input v-model="tipo" type="radio" value="COMPRA" class="mt-1 accent-brand" /><span><span class="block font-semibold">Ingreso de mercadería</span><span class="text-xs text-muted">Compra de productos: entra al inventario y actualiza el costo.</span></span>
          </label>
          <label class="flex cursor-pointer items-start gap-3 rounded-ctl border-2 p-3" :class="tipo === 'GASTO' ? 'border-brand bg-brand-tint' : 'border-line'">
            <input v-model="tipo" type="radio" value="GASTO" class="mt-1 accent-brand" /><span><span class="block font-semibold">Gasto</span><span class="text-xs text-muted">Servicios y otros gastos: no afecta el inventario.</span></span>
          </label>
        </div>
        <div class="mt-3 grid gap-3 sm:grid-cols-2">
          <div><label for="ce-ag" class="label">Agencia</label><select id="ce-ag" v-model="estab" class="input"><option v-for="e in cat.establecimientos" :key="e.id" :value="e.id">{{ e.codigo }} · {{ e.nombre }}</option></select></div>
          <div v-if="tipo === 'GASTO'"><label for="ce-cg" class="label">Categoría del gasto</label><select id="ce-cg" v-model="categoriaGasto" class="input"><option value="">Seleccione…</option><option v-for="c in categoriasGasto" :key="c.id" :value="c.id">{{ c.nombre }}</option></select></div>
          <div v-if="tipo === 'GASTO'" class="sm:col-span-2"><label for="ce-co" class="label">Concepto (opcional)</label><input id="ce-co" v-model="concepto" class="input" maxlength="300" placeholder="Si se omite, se usa la descripción de la primera línea" /></div>
        </div>
      </section>

      <section class="card p-4 sm:p-5">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <h3 class="text-base font-bold">Factura del proveedor</h3>
          <label v-if="!soloLectura" class="btn-outline h-10 cursor-pointer px-3 text-sm"><Icon name="download" :size="16" /> Cargar XML<input type="file" accept=".xml,text/xml,application/xml" class="sr-only" @change="cargarXml" /></label>
        </div>
        <div class="mt-3">
          <span class="label">Proveedor</span>
          <button type="button" class="flex w-full cursor-pointer items-center gap-3 rounded-ctl border border-line p-3 text-left hover:bg-canvas disabled:cursor-default" :disabled="modo !== 'nueva'" @click="abrirProv">
            <span class="grid size-10 place-items-center rounded-full bg-brand-tint text-brand-deep"><Icon name="user" :size="20" /></span>
            <span v-if="proveedorVisible" class="min-w-0 flex-1"><span class="block break-words text-sm font-semibold">{{ proveedorVisible.razon_social }} <span v-if="proveedorVisible.nuevo" class="badge ml-1 bg-accent-tint text-accent-ink">Se creará</span></span><span class="num text-xs text-muted">{{ proveedorVisible.identificacion }}</span></span>
            <span v-else class="min-w-0 flex-1 text-sm text-muted">Seleccione el proveedor o cargue el XML…</span>
            <span v-if="modo === 'nueva'" class="text-[13px] font-semibold text-brand-deep">{{ proveedorVisible ? 'Cambiar' : 'Elegir' }}</span>
          </button>
        </div>
        <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <div><label for="ce-tipo" class="label">Tipo</label><select id="ce-tipo" v-model="documento.tipo_documento" class="input" :disabled="soloLectura"><option value="01">Factura</option><option value="02">Nota de venta</option><option value="03">Liquidación de compra</option><option value="99">Otro</option></select></div>
          <div class="lg:col-span-2"><label for="ce-num" class="label">Número</label><input id="ce-num" v-model="documento.numero" class="input num" placeholder="001-001-000000123" inputmode="numeric" :disabled="soloLectura" :aria-invalid="documento.numero && !numeroOk" @input="maskNumero" /></div>
          <div><label for="ce-fe" class="label">Fecha de emisión</label><input id="ce-fe" v-model="documento.fecha_emision" type="date" :max="hoy" class="input" :disabled="soloLectura" /></div>
          <div class="sm:col-span-2 lg:col-span-4">
            <span class="label">Autorización del documento</span>
            <div class="mb-2 inline-flex rounded-ctl border border-line p-1 text-sm font-semibold" role="tablist">
              <button type="button" role="tab" :aria-selected="modalidad === 'ELECTRONICA'" class="rounded-lg px-3 py-1.5" :class="modalidad === 'ELECTRONICA' ? 'bg-brand text-white' : 'text-ink-2'" :disabled="soloLectura" @click="modalidad = 'ELECTRONICA'">Electrónica (49 dígitos)</button>
              <button type="button" role="tab" :aria-selected="modalidad === 'FISICA'" class="rounded-lg px-3 py-1.5" :class="modalidad === 'FISICA' ? 'bg-brand text-white' : 'text-ink-2'" :disabled="soloLectura" @click="modalidad = 'FISICA'">Física (hasta 10 dígitos)</button>
            </div>
            <template v-if="modalidad === 'ELECTRONICA'">
              <label for="ce-cl" class="sr-only">Clave de acceso</label>
              <input id="ce-cl" v-model="documento.clave_acceso" class="input num" maxlength="49" inputmode="numeric" placeholder="Clave de acceso de 49 dígitos (opcional)" :disabled="soloLectura" :aria-invalid="claveIncompleta" @input="documento.clave_acceso = documento.clave_acceso.replace(/\D/g, '')" />
              <p v-if="documento.clave_acceso" class="mt-1 text-xs" :class="claveIncompleta ? 'text-bad-ink' : 'text-ok-ink'">{{ documento.clave_acceso.length }}/49 dígitos{{ documento.clave_acceso.length === 49 ? (claveValida(documento.clave_acceso) ? ' · dígito verificador correcto' : ' · dígito verificador incorrecto') : '' }}</p>
              <p v-for="a in avisosClave" :key="a" class="mt-1 text-xs font-medium text-warn-ink">Atención: {{ a }}.</p>
              <div v-if="puedeSugerir" class="mt-2 rounded-ctl bg-canvas p-3">
                <p class="text-xs text-muted">¿No tiene la clave completa? Se arma con la fecha, el RUC y la serie de la factura; el código numérico lo define quien emitió el comprobante (normalmente 12345678). Verifíquela contra el documento.</p>
                <div class="mt-2 flex flex-wrap items-end gap-2">
                  <div><label for="ce-cn" class="label">Código numérico</label><input id="ce-cn" v-model="codigoNumerico" class="input num w-32" maxlength="8" inputmode="numeric" /></div>
                  <button type="button" class="btn-outline h-11" @click="generarClave">Sugerir clave</button>
                </div>
                <p v-if="errorClave" class="mt-2 text-sm font-medium text-bad-ink" role="alert">{{ errorClave }}</p>
                <div v-if="sugerencia" class="mt-2 flex flex-wrap items-center gap-2"><span class="num break-all text-[13px]">{{ sugerencia }}</span><button type="button" class="btn-primary h-9 px-3" @click="usarSugerencia">Usar esta clave</button></div>
              </div>
            </template>
            <template v-else>
              <label for="ce-au" class="sr-only">Número de autorización</label>
              <input id="ce-au" v-model="documento.numero_autorizacion" class="input num max-w-xs" maxlength="10" inputmode="numeric" placeholder="N° de autorización (máx. 10 dígitos)" :disabled="soloLectura" :aria-invalid="!autorizacionFisicaOk" @input="documento.numero_autorizacion = documento.numero_autorizacion.replace(/\D/g, '')" />
              <p class="mt-1 text-xs text-muted">Factura física: el número de autorización impreso por la imprenta autorizada.</p>
            </template>
          </div>
          <div><label for="ce-pl" class="label">Plazo de pago (días)</label><input id="ce-pl" v-model="plazo" type="number" min="0" max="365" class="input num" placeholder="0" /></div>
        </div>
      </section>

      <section class="card p-4 sm:p-5">
        <h3 class="text-base font-bold">Detalle</h3>
        <ul class="mt-3 flex flex-col gap-3">
          <li v-for="(l, i) in lineas" :key="i" class="rounded-ctl border border-line p-3">
            <div class="grid gap-2 sm:grid-cols-[minmax(0,1fr)_90px_110px_100px_90px]">
              <div class="sm:col-span-1"><label :for="`l-d${i}`" class="label">Descripción</label><input :id="`l-d${i}`" v-model="l.descripcion" class="input" maxlength="300" :disabled="soloLectura" /></div>
              <div><label :for="`l-c${i}`" class="label">Cant.</label><input :id="`l-c${i}`" v-model="l.cantidad" type="number" min="0" step="any" inputmode="decimal" class="input num text-right" :disabled="soloLectura" /></div>
              <div><label :for="`l-p${i}`" class="label">P. unitario</label><input :id="`l-p${i}`" v-model="l.precio_unitario" type="number" min="0" step="any" inputmode="decimal" class="input num text-right" :disabled="soloLectura" /></div>
              <div><label :for="`l-x${i}`" class="label">Descuento</label><input :id="`l-x${i}`" v-model="l.descuento" type="number" min="0" step="any" inputmode="decimal" class="input num text-right" :disabled="soloLectura" /></div>
              <div><label :for="`l-t${i}`" class="label">IVA</label><select :id="`l-t${i}`" v-model="l.tarifa_iva" class="input" :disabled="soloLectura"><option v-for="t in tarifas" :key="t" :value="t">{{ t }}%</option></select></div>
            </div>
            <div class="mt-2 flex flex-wrap items-end gap-3">
              <div v-if="tipo === 'COMPRA'" class="min-w-[240px] flex-1"><span class="label">Producto del inventario</span><ProductoPicker v-model="l.producto" :id="`l-pr${i}`" /></div>
              <div class="num ml-auto text-right text-sm"><span class="text-muted">Subtotal</span> <b>{{ fmtMoney(calc(l).base) }}</b></div>
              <button v-if="!soloLectura && lineas.length > 1" type="button" class="btn-ghost h-10 px-3 text-bad-ink" aria-label="Quitar línea" @click="lineas.splice(i, 1)"><Icon name="trash" :size="16" /></button>
            </div>
          </li>
        </ul>
        <button v-if="!soloLectura" type="button" class="btn-outline mt-3" @click="lineas.push(lineaVacia())"><Icon name="plus" :size="16" /> Agregar línea</button>
      </section>
    </div>

    <aside class="relative flex flex-col gap-4 xl:sticky xl:top-32 xl:self-start">
      <DivisorAncho :panel="panelResumen" etiqueta="Ajustar el ancho del resumen" />
      <section class="flex flex-col gap-2 rounded-card bg-navy p-5 text-white">
        <div class="flex justify-between text-sm text-[#c9d0de]"><span>Subtotal</span><span class="num">{{ fmtMoney(totales.sin) }}</span></div>
        <div class="flex justify-between text-sm text-[#c9d0de]"><span>IVA</span><span class="num">{{ fmtMoney(totales.iva) }}</span></div>
        <div class="my-1 h-px bg-white/15" />
        <div class="flex items-baseline justify-between"><span class="text-base font-semibold">Total</span><span class="num text-3xl">{{ fmtMoney(totales.total) }}</span></div>
        <p v-if="documento.origen === 'XML' && documento.importe_total && Math.abs(documento.importe_total - totales.total) > 0.005" class="text-xs text-[#ffd9c4]">El proveedor declara {{ fmtMoney(documento.importe_total) }} (diferencia por redondeo).</p>
      </section>
      <section class="card flex flex-col gap-3 p-4 sm:p-5">
        <div v-if="modo === 'reemplazo'"><label for="ce-mot" class="label">Motivo del reemplazo</label><textarea id="ce-mot" v-model="motivo" rows="3" maxlength="300" class="input h-auto py-2" placeholder="Factura reemitida por error en el valor…" /></div>
        <button type="button" class="btn-primary h-12" :disabled="!valido || guardando" @click="guardar">{{ guardando ? 'Guardando…' : modo === 'reemplazo' ? 'Reemplazar factura' : tipo === 'COMPRA' ? 'Registrar ingreso' : 'Registrar gasto' }}</button>
        <RouterLink to="/compras" class="text-center text-sm font-semibold text-brand-deep">← Volver</RouterLink>
      </section>
    </aside>
  </div>

  <ModalDialog v-if="modalProv" title="Proveedor" width="560px" @close="modalProv = false">
    <label for="ce-qp" class="label">Buscar por nombre o RUC</label>
    <input id="ce-qp" v-model="qp" class="input" autofocus autocomplete="off" @input="buscarProv" />
    <ul class="mt-3 divide-y divide-line rounded-ctl border border-line">
      <li v-if="!resultadosP.length" class="px-4 py-3 text-sm text-muted">Sin resultados.</li>
      <li v-for="p in resultadosP" :key="p.id"><button type="button" class="flex w-full cursor-pointer items-center justify-between gap-3 px-4 py-3 text-left hover:bg-canvas" @click="elegirProv(p)"><span class="break-words font-medium">{{ p.razon_social }}</span><span class="num text-xs text-muted">{{ p.identificacion }}</span></button></li>
    </ul>
    <h4 class="mt-5 text-sm font-semibold">Nuevo proveedor</h4>
    <form class="mt-2 grid gap-2 sm:grid-cols-[110px_minmax(0,1fr)]" @submit.prevent="crearProv">
      <select v-model="nuevoProv.tipo_identificacion" class="input" aria-label="Tipo de identificación"><option value="04">RUC</option><option value="05">Cédula</option><option value="06">Pasaporte</option><option value="08">Exterior</option></select>
      <div class="flex gap-2">
        <input v-model="nuevoProv.identificacion" class="input num" placeholder="Identificación" inputmode="numeric" required @input="alEscribirId" />
        <button v-if="['04', '05'].includes(nuevoProv.tipo_identificacion)" type="button" class="btn-outline shrink-0 px-3" :disabled="consultandoProv" @click="buscarProv2">{{ consultandoProv ? '…' : 'Consultar' }}</button>
      </div>
      <p v-if="consultaProv" class="rounded-ctl px-3 py-2 text-[13px] font-medium sm:col-span-2" :class="consultaProv.ok ? 'bg-ok-tint text-ok-ink' : 'bg-warn-tint text-warn-ink'" role="status">{{ consultaProv.mensaje }}</p>
      <input v-model="nuevoProv.razon_social" class="input sm:col-span-2" placeholder="Razón social" required />
      <button type="submit" class="btn-outline sm:col-span-2">Crear y usar</button>
    </form>
  </ModalDialog>
</template>
