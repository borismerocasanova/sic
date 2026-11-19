<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import DrawerDialog from '../components/DrawerDialog.vue'
import Icon from '../components/Icon.vue'
import ModalDialog from '../components/ModalDialog.vue'
import { api, errorMessage } from '../lib/api'
import { descargarCsv, subirComprobantePago } from '../lib/documentos'
import PagosEditor from '../components/PagosEditor.vue'
import { fmtMoney } from '../lib/format'
import { nuevoPago, pagoCompleto, pagoPayload } from '../lib/pagos'
import { useAuth } from '../stores/auth'
import { useDialogo } from '../stores/dialogo'
import { useToast } from '../stores/toast'

const toast = useToast()
const auth = useAuth()
const dialogo = useDialogo()
const puedeAnular = computed(() => auth.can('admin', 'supervisor'))

const data = ref(null)
const al = ref(new Date().toISOString().slice(0, 10))
const abierto = ref(null)
const formasPago = ref([])
const cat = ref({ formas_pago: [], entidades_financieras: [], cuentas_empresa: [], tipos_tarjeta: [] })
const error = ref('')

async function cargar() { data.value = (await api.get('/cuentas-por-cobrar/resumen', { params: { al: al.value } })).data }
onMounted(async () => { cargar(); cat.value = (await api.get('/catalogos')).data; formasPago.value = cat.value.formas_pago ?? [] })
watch(al, cargar)

// ---- Facturas canceladas (pagadas por completo): se consultan para revisar sus cobros
const vista = ref('pendientes')
// ---- Pagos recibidos (cobros, retenciones y notas de crédito) con descarga
const hoyPg = new Date().toISOString().slice(0, 10)
const pg = ref({ desde: hoyPg.slice(0, 8) + '01', hasta: hoyPg, tipo: '' })
const pagos = ref({ items: [], total: 0 })
const pgParams = () => ({ desde: pg.value.desde, hasta: pg.value.hasta, tipo: pg.value.tipo || undefined })
async function cargarPagos() {
  try { pagos.value = (await api.get('/cuentas-por-cobrar/cobros', { params: pgParams() })).data } catch (e) { toast.error(errorMessage(e)) }
}
watch(pg, () => vista.value === 'pagos' && cargarPagos(), { deep: true })
const tipoPago = { COBRO: 'Cobro', RETENCION: 'Retención', NOTA_CREDITO: 'Nota de crédito' }
const pag = ref({ items: [], total: 0, page: 1, limit: 25 })
const qPag = ref('')
const cargandoPag = ref(false)
async function cargarPagadas(page = 1) {
  cargandoPag.value = true
  try { pag.value = (await api.get('/cuentas-por-cobrar', { params: { estado: 'PAGADA', q: qPag.value.trim() || undefined, page, limit: 25 } })).data } catch (e) { toast.error(errorMessage(e)) } finally { cargandoPag.value = false }
}
watch(vista, (v) => { if (v === 'canceladas') cargarPagadas(); if (v === 'pagos') cargarPagos() })
let tq
watch(qPag, () => { clearTimeout(tq); tq = setTimeout(() => cargarPagadas(), 300) })
const paginas = computed(() => Math.max(1, Math.ceil(pag.value.total / pag.value.limit)))

const rangos = [['por_vencer', 'Por vencer', ''], ['d1_30', '1 a 30 días', 'text-warn-ink'], ['d31_60', '31 a 60 días', 'text-accent-ink'], ['d61_90', '61 a 90 días', 'text-bad-ink'], ['d91_mas', 'Más de 90 días', 'text-bad-ink']]
const itemsDe = (cid) => (data.value?.items ?? []).filter((i) => i.cliente_id == cid)
const etiquetaRango = { por_vencer: 'Al día', d1_30: '1-30', d31_60: '31-60', d61_90: '61-90', d91_mas: '+90' }
const hayDatos = computed(() => (data.value?.clientes?.length ?? 0) > 0)

// ---- Cobro
const cobro = ref(null)
function abrirCobro(c) {
  error.value = ''
  cobro.value = { cliente: c, pagos: [nuevoPago(cat.value, formasPago.value.find((f) => f.es_efectivo == 1)?.codigo ?? '01', c.saldo.toFixed(2))], fecha: new Date().toISOString().slice(0, 10), observaciones: '', cuentaIds: [] }
}
const cobroListo = computed(() => !!cobro.value && Number(cobro.value.pagos[0].monto) > 0 && pagoCompleto(cobro.value.pagos[0], cat.value))
async function guardarCobro() {
  error.value = ''
  const c = cobro.value
  const p = c.pagos[0]
  try {
    const { data: r } = await api.post(`/clientes/${c.cliente.cliente_id}/cobros`, { ...pagoPayload(p, cat.value), monto: Number(p.monto), fecha: c.fecha, observaciones: c.observaciones.trim() || undefined, cuenta_ids: c.cuentaIds.length ? c.cuentaIds : undefined })
    if (p.doc?.archivo) {
      try { await subirComprobantePago('COBRO', r.id, p.doc.archivo) } catch (e2) { toast.error(`El cobro se registró, pero no se pudo subir el comprobante: ${errorMessage(e2)}`) }
    }
    toast.ok(`Cobro de ${fmtMoney(r.monto)} aplicado a ${r.aplicados.length} factura(s).`)
    cobro.value = null
    cargar()
  } catch (e) { error.value = errorMessage(e) }
}

// ---- Retención recibida
const ret = ref(null)
function abrirRetencion(i) { error.value = ''; ret.value = { cuenta: i, numero: '', autorizacion: '', fecha: new Date().toISOString().slice(0, 10), valor_renta: '', valor_iva: '' } }
const retTotal = computed(() => Math.round(((Number(ret.value?.valor_renta) || 0) + (Number(ret.value?.valor_iva) || 0)) * 100) / 100)
function maskNumero() {
  const d = ret.value.numero.replace(/\D/g, '').slice(0, 15)
  ret.value.numero = d.length > 6 ? `${d.slice(0, 3)}-${d.slice(3, 6)}-${d.slice(6)}` : d.length > 3 ? `${d.slice(0, 3)}-${d.slice(3)}` : d
}
async function guardarRetencion() {
  error.value = ''
  const r = ret.value
  try {
    await api.post(`/cuentas-por-cobrar/${r.cuenta.id}/retencion`, { numero: r.numero, autorizacion: r.autorizacion, fecha: r.fecha, valor_renta: r.valor_renta || 0, valor_iva: r.valor_iva || 0 })
    toast.ok('Retención registrada como pago de la factura.')
    ret.value = null
    cargar()
    if (detalle.value) verDetalle(detalle.value.id)
  } catch (e) { error.value = errorMessage(e) }
}

// ---- Detalle de una factura a crédito
const detalle = ref(null)
const comprobante = ref(null) // datos leídos del XML de la factura
const sinXml = ref(false)
async function verDetalle(id) {
  comprobante.value = null
  sinXml.value = false
  try {
    detalle.value = (await api.get(`/cuentas-por-cobrar/${id}`)).data
    if (detalle.value.tiene_xml == 1 || detalle.value.venta_id) {
      try { comprobante.value = (await api.get(`/cuentas-por-cobrar/${id}/comprobante`)).data } catch { sinXml.value = true }
    } else sinXml.value = true
  } catch (e) { toast.error(errorMessage(e)) }
}
async function descargarXml() {
  try {
    const { data } = await api.get(`/cuentas-por-cobrar/${detalle.value.id}/comprobante`, { params: { formato: 'xml' }, responseType: 'blob' })
    const a = document.createElement('a')
    a.href = URL.createObjectURL(data)
    a.download = `factura-${detalle.value.factura}.xml`
    a.click()
    URL.revokeObjectURL(a.href)
  } catch (e) { toast.error(errorMessage(e)) }
}
const nombrePago = (cod) => formasPago.value.find((f) => f.codigo === cod)?.nombre ?? `Forma ${cod}`
async function anularMovimiento(m) {
  if (!(await dialogo.confirmar(`¿Anular ${m.tipo === 'RETENCION' ? 'la retención ' + m.ret_numero : 'el cobro de ' + fmtMoney(m.monto)}? ${m.lote ? 'Si fue un cobro repartido, se anulan todas sus facturas.' : ''}`))) return
  try {
    await api.post(`/cobros/${m.id}/anular`)
    toast.ok('Anulado.')
    cargar()
    if (vista.value === 'canceladas') cargarPagadas(pag.value.page)
    verDetalle(detalle.value.id)
  } catch (e) { toast.error(errorMessage(e)) }
}

// ---- Estado de cuenta
const cuenta = ref(null)
const ecFiltro = ref({ desde: new Date().toISOString().slice(0, 8) + '01', hasta: new Date().toISOString().slice(0, 10) })
const ecCliente = ref(null)
async function abrirEstado(c) { ecCliente.value = c; await cargarEstado() }
async function cargarEstado() {
  cuenta.value = (await api.get(`/cuentas-por-cobrar/estado-cuenta/${ecCliente.value.cliente_id}`, { params: ecFiltro.value })).data
}
watch(ecFiltro, () => ecCliente.value && cargarEstado(), { deep: true })
const tipoMov = { COBRO: 'Cobro', RETENCION: 'Retención', NOTA_CREDITO: 'Nota de crédito' }
</script>

<template>
  <section class="flex flex-col gap-4">
    <div class="flex gap-2" role="tablist">
      <button type="button" role="tab" :aria-selected="vista === 'pendientes'" :class="vista === 'pendientes' ? 'btn-primary' : 'btn-outline'" @click="vista = 'pendientes'">Pendientes</button>
      <button type="button" role="tab" :aria-selected="vista === 'canceladas'" :class="vista === 'canceladas' ? 'btn-primary' : 'btn-outline'" @click="vista = 'canceladas'">Canceladas</button>
      <button type="button" role="tab" :aria-selected="vista === 'pagos'" :class="vista === 'pagos' ? 'btn-primary' : 'btn-outline'" @click="vista = 'pagos'">Pagos recibidos</button>
    </div>

    <div v-if="vista === 'pagos'" class="card p-4 sm:p-5">
      <div class="flex flex-wrap items-end gap-3">
        <div><label for="pg-d" class="label">Desde</label><input id="pg-d" v-model="pg.desde" type="date" class="input" /></div>
        <div><label for="pg-h" class="label">Hasta</label><input id="pg-h" v-model="pg.hasta" type="date" class="input" /></div>
        <div><label for="pg-t" class="label">Tipo</label><select id="pg-t" v-model="pg.tipo" class="input"><option value="">Todos</option><option value="COBRO">Cobros</option><option value="RETENCION">Retenciones</option><option value="NOTA_CREDITO">Notas de crédito</option></select></div>
        <button type="button" class="btn-outline ml-auto" :disabled="!pagos.items.length" @click="descargarCsv('/cuentas-por-cobrar/cobros', pgParams(), `pagos-credito-${pg.desde}-${pg.hasta}`)"><Icon name="download" :size="16" /> Descargar CSV</button>
      </div>
      <p v-if="!pagos.items.length" class="py-8 text-center text-sm text-muted">No hay pagos en el período.</p>
      <div v-else class="mt-3 overflow-x-auto">
        <table class="w-full text-sm">
          <thead><tr class="text-left text-xs text-muted"><th class="py-2 pr-3">Fecha</th><th class="pr-3">Cliente</th><th class="pr-3">Factura</th><th class="pr-3">Tipo / forma</th><th class="pr-3">Referencia</th><th class="pr-3 text-right">Monto</th><th class="pr-3">Caja</th><th></th></tr></thead>
          <tbody class="divide-y divide-line">
            <tr v-for="m in pagos.items" :key="m.id" :class="m.estado === 'ANULADO' ? 'text-muted line-through' : ''">
              <td class="py-2 pr-3">{{ m.fecha }}</td><td class="pr-3">{{ m.cliente }}</td><td class="num pr-3">{{ m.factura }}</td>
              <td class="pr-3">{{ tipoPago[m.tipo] }}<span v-if="m.forma_pago" class="text-xs text-muted"> · {{ m.forma_pago }}</span></td><td class="pr-3">{{ m.referencia || m.ret_numero || '' }}</td>
              <td class="num pr-3 text-right">{{ fmtMoney(m.monto) }}</td><td class="num pr-3 text-xs">{{ m.sesion_caja_id ? 'CC-' + String(m.sesion_caja_id).padStart(6, '0') : '' }}</td>
              <td class="text-right"><button type="button" class="btn-ghost h-8 px-2" @click="verDetalle(m.cuenta_id)">Factura</button></td>
            </tr>
          </tbody>
        </table>
        <p class="mt-3 text-right text-sm"><span class="text-muted">Total registrado:</span> <b class="num">{{ fmtMoney(pagos.total) }}</b></p>
      </div>
    </div>

    <div v-if="vista === 'canceladas'" class="card p-4 sm:p-5">
      <div class="max-w-sm"><label for="cc-q" class="label">Buscar</label><input id="cc-q" v-model="qPag" class="input" placeholder="Factura, cliente o identificación" /></div>
      <p v-if="!pag.items.length" class="py-8 text-center text-sm text-muted">{{ cargandoPag ? 'Cargando…' : 'No hay deudas canceladas.' }}</p>
      <div v-else class="mt-3 overflow-x-auto">
        <table class="w-full text-sm">
          <thead><tr class="text-left text-xs text-muted"><th class="py-2 pr-3">Cliente</th><th class="pr-3">Factura</th><th class="pr-3">Fecha</th><th class="pr-3">Vencimiento</th><th class="pr-3 text-right">Total</th><th class="pr-3 text-right">Cobrado</th><th></th></tr></thead>
          <tbody class="divide-y divide-line">
            <tr v-for="c in pag.items" :key="c.id">
              <td class="py-2 pr-3 font-medium">{{ c.cliente }}</td><td class="num pr-3">{{ c.factura }}</td><td class="pr-3">{{ c.fecha }}</td><td class="pr-3">{{ c.vencimiento }}</td>
              <td class="num pr-3 text-right">{{ fmtMoney(c.total) }}</td><td class="num pr-3 text-right">{{ fmtMoney(c.cobrado) }}</td>
              <td class="text-right"><button type="button" class="btn-ghost h-8 px-2" @click="verDetalle(c.id)">Ver pagos</button></td>
            </tr>
          </tbody>
        </table>
        <div class="mt-3 flex items-center justify-between text-sm text-muted">
          <span>{{ pag.total }} deuda(s) cancelada(s)</span>
          <span class="flex items-center gap-2"><button type="button" class="btn-outline h-8 px-3" :disabled="pag.page <= 1" @click="cargarPagadas(pag.page - 1)">Anterior</button>{{ pag.page }} / {{ paginas }}<button type="button" class="btn-outline h-8 px-3" :disabled="pag.page >= paginas" @click="cargarPagadas(pag.page + 1)">Siguiente</button></span>
        </div>
      </div>
    </div>

    <div v-if="vista === 'pendientes'" class="flex flex-wrap items-end justify-between gap-3">
      <div><label for="cc-al" class="label">Antigüedad al</label><input id="cc-al" v-model="al" type="date" class="input" /></div>
      <button type="button" class="btn-outline" :disabled="!hayDatos" @click="descargarCsv('/cuentas-por-cobrar/resumen', { al }, `cartera-${al}`)"><Icon name="download" :size="16" /> Exportar CSV</button>
    </div>

    <div v-if="data && vista === 'pendientes'" class="grid grid-cols-2 gap-3 lg:grid-cols-6">
      <div class="card col-span-2 p-4 lg:col-span-1"><p class="text-xs text-muted">Total por cobrar</p><p class="num text-2xl font-medium">{{ fmtMoney(data.total) }}</p></div>
      <div v-for="[k, n, c] in rangos" :key="k" class="card p-4"><p class="text-xs text-muted">{{ n }}</p><p class="num text-xl font-medium" :class="Number(data.rangos[k]) > 0 ? c : 'text-muted'">{{ fmtMoney(data.rangos[k]) }}</p></div>
    </div>

    <div v-if="vista === 'pendientes'" class="card p-4 sm:p-5">
      <p v-if="!hayDatos" class="py-8 text-center text-sm text-muted">No hay cuentas por cobrar pendientes. Las ventas a crédito del punto de venta aparecen aquí.</p>
      <ul v-else class="divide-y divide-line">
        <li v-for="c in data.clientes" :key="c.cliente_id" class="py-3">
          <div class="flex flex-wrap items-center justify-between gap-3">
            <button type="button" class="flex min-w-0 flex-1 cursor-pointer items-center gap-2 text-left" :aria-expanded="abierto === c.cliente_id" @click="abierto = abierto === c.cliente_id ? null : c.cliente_id">
              <span class="text-muted">{{ abierto === c.cliente_id ? '▾' : '▸' }}</span>
              <span class="min-w-0"><span class="block break-words font-semibold">{{ c.cliente }}</span><span class="num text-xs text-muted">{{ c.identificacion }}<template v-if="c.credito_activo == 1"> · Crédito asignado {{ fmtMoney(c.limite) }} · Disponible {{ fmtMoney(Math.max(0, c.limite - c.saldo)) }}</template></span></span>
            </button>
            <div class="flex flex-wrap items-center gap-3">
              <span class="text-right"><span class="num block font-medium">{{ fmtMoney(c.saldo) }}</span><span v-if="c.vencido > 0" class="num block text-xs font-medium text-bad-ink">Vencido {{ fmtMoney(c.vencido) }}</span></span>
              <button type="button" class="btn-ghost h-9 px-3" @click="abrirEstado(c)">Estado de cuenta</button>
              <button type="button" class="btn-primary h-9 px-3" @click="abrirCobro(c)">Cobrar</button>
            </div>
          </div>
          <div v-if="abierto === c.cliente_id" class="mt-2 overflow-x-auto pl-6">
            <table class="w-full min-w-[560px] border-collapse text-sm">
              <thead class="bg-canvas"><tr><th class="th">Factura</th><th class="th">Vence</th><th class="th">Rango</th><th class="th text-right">Saldo</th><th class="th"><span class="sr-only">Acciones</span></th></tr></thead>
              <tbody>
                <tr v-for="i in itemsDe(c.cliente_id)" :key="i.id">
                  <td class="td num">{{ i.factura }}<span v-if="i.origen === 'MIGRADA'" class="badge ml-2 bg-brand-tint text-brand-deep">Migrada</span></td>
                  <td class="td">{{ i.vencimiento }}<span v-if="i.dias_vencido > 0" class="block text-xs font-medium text-bad-ink">{{ i.dias_vencido }} días vencida</span></td>
                  <td class="td">{{ etiquetaRango[i.rango] }}</td><td class="td num text-right font-medium">{{ fmtMoney(i.saldo) }}</td>
                  <td class="td whitespace-nowrap text-right"><button type="button" class="btn-ghost h-9 px-3" @click="verDetalle(i.id)">Detalle</button><button type="button" class="btn-ghost h-9 px-3" @click="abrirRetencion(i)">Retención</button></td>
                </tr>
              </tbody>
            </table>
          </div>
        </li>
      </ul>
    </div>
  </section>

  <ModalDialog v-if="cobro" :title="`Cobrar a ${cobro.cliente.cliente}`" width="640px" @close="cobro = null">
    <form id="form-cobro" class="grid gap-3" @submit.prevent="guardarCobro">
      <p class="text-sm text-muted">El cobro se reparte entre sus facturas, empezando por las que vencen primero.</p>
      <div role="alert" v-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink">{{ error }}</div>
      <p class="text-sm">Adeuda <b class="num">{{ fmtMoney(cobro.cliente.saldo) }}</b>. El cobro entra al cuadre de su caja abierta.</p>
      <PagosEditor :pagos="cobro.pagos" :cat="cat" unico prefijo="cb" />
      <div class="grid gap-3 sm:grid-cols-2">
        <div><label for="cb-d" class="label">Fecha</label><input id="cb-d" v-model="cobro.fecha" type="date" :max="new Date().toISOString().slice(0, 10)" class="input" required /></div>
        <div><label for="cb-r" class="label">Observación <span class="font-normal text-muted">(opcional)</span></label><input id="cb-r" v-model="cobro.observaciones" class="input" maxlength="300" /></div>
      </div>
      <fieldset class="rounded-ctl border border-line p-3"><legend class="px-1 text-xs font-semibold text-muted">Aplicar solo a (opcional)</legend>
        <label v-for="i in itemsDe(cobro.cliente.cliente_id)" :key="i.id" class="flex items-center gap-2 py-1 text-sm"><input v-model="cobro.cuentaIds" type="checkbox" :value="i.id" class="size-[18px] accent-brand" /><span class="num">{{ i.factura }}</span><span class="text-muted">· {{ fmtMoney(i.saldo) }}</span></label>
      </fieldset>
    </form>
    <template #footer><button type="button" class="btn-ghost" @click="cobro = null">Cancelar</button><button type="submit" form="form-cobro" class="btn-primary" :disabled="!cobroListo">Registrar cobro</button></template>
  </ModalDialog>

  <ModalDialog v-if="ret" :title="`Retención recibida · factura ${ret.cuenta.factura}`" width="520px" @close="ret = null">
    <form id="form-ret" class="grid gap-3 sm:grid-cols-2" @submit.prevent="guardarRetencion">
      <p class="text-sm text-muted sm:col-span-2">La retención que emitió el cliente se registra como pago de esta factura (saldo {{ fmtMoney(ret.cuenta.saldo) }}).</p>
      <div role="alert" v-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink sm:col-span-2">{{ error }}</div>
      <div><label for="rt-n" class="label">N° de retención</label><input id="rt-n" v-model="ret.numero" class="input num" placeholder="001-001-000000123" inputmode="numeric" required @input="maskNumero" /></div>
      <div><label for="rt-f" class="label">Fecha</label><input id="rt-f" v-model="ret.fecha" type="date" :max="new Date().toISOString().slice(0, 10)" class="input" required /></div>
      <div class="sm:col-span-2"><label for="rt-a" class="label">N° de autorización (10, 37 o 49 dígitos)</label><input id="rt-a" v-model="ret.autorizacion" class="input num" maxlength="49" inputmode="numeric" /></div>
      <div><label for="rt-r" class="label">Retención de renta</label><input id="rt-r" v-model="ret.valor_renta" class="input num text-right" inputmode="decimal" /></div>
      <div><label for="rt-i" class="label">Retención de IVA</label><input id="rt-i" v-model="ret.valor_iva" class="input num text-right" inputmode="decimal" /></div>
      <p class="text-right text-sm sm:col-span-2">Total retenido <b class="num text-lg">{{ fmtMoney(retTotal) }}</b></p>
    </form>
    <template #footer><button type="button" class="btn-ghost" @click="ret = null">Cancelar</button><button type="submit" form="form-ret" class="btn-primary" :disabled="retTotal <= 0">Registrar retención</button></template>
  </ModalDialog>

  <DrawerDialog v-if="detalle" :title="`Factura ${detalle.factura}`" width="640px" @close="detalle = null">
    <dl class="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-2">
      <div><dt class="text-muted">Cliente</dt><dd class="font-medium">{{ detalle.cliente }}</dd></div>
      <div><dt class="text-muted">Vencimiento</dt><dd>{{ detalle.vencimiento }} · {{ detalle.plazo_dias }} días</dd></div>
      <div v-if="detalle.fecha_emision || detalle.fecha"><dt class="text-muted">Emisión</dt><dd>{{ detalle.fecha_emision || detalle.fecha }}</dd></div>
      <div><dt class="text-muted">Total de la factura</dt><dd class="num">{{ fmtMoney(detalle.total_factura) }}</dd></div>
      <div><dt class="text-muted">Monto a crédito</dt><dd class="num">{{ fmtMoney(detalle.total) }}</dd></div>
      <div><dt class="text-muted">Cobrado</dt><dd class="num">{{ fmtMoney(detalle.cobrado) }}<span v-if="Number(detalle.cobrado_inicial) > 0" class="block text-xs text-muted">{{ fmtMoney(detalle.cobrado_inicial) }} antes de la migración</span></dd></div>
      <div><dt class="text-muted">Saldo vigente</dt><dd class="num text-lg font-medium">{{ fmtMoney(detalle.saldo) }}</dd></div>
      <div v-if="detalle.origen === 'MIGRADA'"><dt class="text-muted">Origen</dt><dd>Migrada del sistema anterior</dd></div>
    </dl>

    <h3 class="mt-5 text-sm font-semibold">Comprobante que originó la deuda</h3>
    <p v-if="sinXml" class="mt-2 rounded-ctl bg-canvas px-4 py-3 text-sm text-muted">No hay XML del comprobante para esta cuenta{{ detalle.venta_id ? '' : ' (la factura no está en SIC y no se cargó su XML)' }}. Solo se dispone de los datos de la deuda.</p>
    <div v-else-if="comprobante" class="mt-2 rounded-ctl border border-line p-3 text-sm">
      <div class="flex flex-wrap items-start justify-between gap-2">
        <div><p class="font-medium">{{ comprobante.emisor.nombre_comercial || comprobante.emisor.razon_social }}</p><p class="num text-xs text-muted">RUC {{ comprobante.emisor.ruc }} · Factura {{ comprobante.numero }} · {{ comprobante.fecha_emision }}</p></div>
        <button type="button" class="btn-outline h-9 px-3" @click="descargarXml"><Icon name="download" :size="16" /> XML</button>
      </div>
      <p v-if="comprobante.autorizacion" class="mt-1 break-all text-xs text-muted">Autorización <span class="num">{{ comprobante.autorizacion.numero }}</span> · {{ comprobante.autorizacion.fecha }}</p>
      <p v-else class="mt-1 break-all text-xs text-muted">Clave de acceso <span class="num">{{ comprobante.clave_acceso }}</span></p>
      <p class="mt-2 text-xs text-muted">Comprador: {{ comprobante.comprador.razon_social }} · <span class="num">{{ comprobante.comprador.identificacion }}</span><template v-if="comprobante.comprador.direccion"> · {{ comprobante.comprador.direccion }}</template></p>
      <div class="mt-2 overflow-x-auto">
        <table class="w-full min-w-[460px] border-collapse text-sm">
          <thead class="bg-canvas"><tr><th class="th">Descripción</th><th class="th text-right">Cant.</th><th class="th text-right">P. unit.</th><th class="th text-right">Desc.</th><th class="th text-right">Subtotal</th></tr></thead>
          <tbody><tr v-for="(d, k) in comprobante.detalles" :key="k"><td class="td"><span class="num text-xs text-muted">{{ d.codigo }}</span> {{ d.descripcion }}</td><td class="td num text-right">{{ d.cantidad }}</td><td class="td num text-right">{{ fmtMoney(d.precio_unitario) }}</td><td class="td num text-right">{{ d.descuento ? fmtMoney(d.descuento) : '' }}</td><td class="td num text-right">{{ fmtMoney(d.total_sin_impuesto) }}</td></tr></tbody>
        </table>
      </div>
      <dl class="ml-auto mt-2 grid max-w-xs grid-cols-2 gap-1 text-sm">
        <dt class="text-muted">Subtotal</dt><dd class="num text-right">{{ fmtMoney(comprobante.totales.sin_impuestos) }}</dd>
        <template v-if="comprobante.totales.descuento > 0"><dt class="text-muted">Descuento</dt><dd class="num text-right">{{ fmtMoney(comprobante.totales.descuento) }}</dd></template>
        <template v-for="(x, k) in comprobante.impuestos.filter((t) => t.codigo === '2' && t.valor > 0)" :key="k"><dt class="text-muted">IVA<template v-if="x.tarifa != null"> {{ x.tarifa }}%</template></dt><dd class="num text-right">{{ fmtMoney(x.valor) }}</dd></template>
        <dt class="font-semibold">Total</dt><dd class="num text-right font-semibold">{{ fmtMoney(comprobante.totales.importe_total) }}</dd>
      </dl>
      <p v-if="comprobante.pagos.length" class="mt-2 text-xs text-muted">Formas de pago: {{ comprobante.pagos.map((p) => `${nombrePago(p.forma_codigo)} ${fmtMoney(p.total)}`).join(' · ') }}</p>
      <p v-if="comprobante.info_adicional.length" class="mt-1 text-xs text-muted">{{ comprobante.info_adicional.map((a) => `${a.nombre}: ${a.valor}`).join(' · ') }}</p>
    </div>
    <h3 class="mt-5 text-sm font-semibold">Cobros, retenciones y descuentos</h3>
    <ul class="mt-2 divide-y divide-line rounded-ctl border border-line text-sm">
      <li v-if="!detalle.movimientos.length" class="px-4 py-3 text-muted">Sin movimientos.</li>
      <li v-for="m in detalle.movimientos" :key="m.id" class="flex flex-wrap items-center justify-between gap-2 px-4 py-2" :class="m.estado === 'ANULADO' ? 'text-muted line-through' : ''">
        <span>{{ m.fecha }} · {{ tipoMov[m.tipo] }}<template v-if="m.tipo === 'COBRO'"> · {{ m.forma_pago }}<span v-if="m.referencia"> · {{ m.referencia }}</span></template><template v-if="m.tipo === 'RETENCION'"> · {{ m.ret_numero }}</template></span>
        <span class="flex items-center gap-2"><span class="num font-medium">{{ fmtMoney(m.monto) }}</span>
          <button v-if="puedeAnular && m.estado === 'REGISTRADO' && m.tipo !== 'NOTA_CREDITO'" type="button" class="btn-ghost h-8 px-2 text-bad-ink no-underline" @click="anularMovimiento(m)">Anular</button></span>
      </li>
    </ul>
    <template #footer><button type="button" class="btn-ghost" @click="abrirRetencion(detalle)">Registrar retención</button><button type="button" class="btn-primary" @click="detalle = null">Cerrar</button></template>
  </DrawerDialog>

  <DrawerDialog v-if="ecCliente && cuenta" :title="`Estado de cuenta · ${cuenta.cliente.razon_social}`" width="720px" @close="ecCliente = null; cuenta = null">
    <div class="flex flex-wrap items-end gap-3">
      <div><label for="ec-d" class="label">Desde</label><input id="ec-d" v-model="ecFiltro.desde" type="date" class="input" /></div>
      <div><label for="ec-h" class="label">Hasta</label><input id="ec-h" v-model="ecFiltro.hasta" type="date" class="input" /></div>
      <button type="button" class="btn-outline" @click="descargarCsv(`/cuentas-por-cobrar/estado-cuenta/${ecCliente.cliente_id}`, ecFiltro, `estado-cuenta-${cuenta.cliente.identificacion}`)"><Icon name="download" :size="16" /> CSV</button>
    </div>
    <div class="mt-4 overflow-x-auto">
      <table class="w-full min-w-[560px] border-collapse text-sm">
        <thead class="bg-canvas"><tr><th class="th">Fecha</th><th class="th">Tipo</th><th class="th">Detalle</th><th class="th text-right">Cargo</th><th class="th text-right">Abono</th><th class="th text-right">Saldo</th></tr></thead>
        <tbody>
          <tr class="bg-canvas/60"><td class="td" colspan="5">Saldo inicial</td><td class="td num text-right font-medium">{{ fmtMoney(cuenta.saldo_inicial) }}</td></tr>
          <tr v-for="(m, i) in cuenta.movimientos" :key="i"><td class="td">{{ m.fecha }}</td><td class="td">{{ m.tipo }}</td><td class="td break-words">{{ m.detalle }}</td><td class="td num text-right">{{ m.cargo ? fmtMoney(m.cargo) : '' }}</td><td class="td num text-right">{{ m.abono ? fmtMoney(m.abono) : '' }}</td><td class="td num text-right">{{ fmtMoney(m.saldo) }}</td></tr>
        </tbody>
        <tfoot><tr class="bg-canvas font-semibold"><td class="td" colspan="3">Totales del período</td><td class="td num text-right">{{ fmtMoney(cuenta.cargos) }}</td><td class="td num text-right">{{ fmtMoney(cuenta.abonos) }}</td><td class="td num text-right">{{ fmtMoney(cuenta.saldo_final) }}</td></tr></tfoot>
      </table>
    </div>
  </DrawerDialog>
</template>
