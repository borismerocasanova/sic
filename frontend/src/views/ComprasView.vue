<script setup>
import { onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import ChequeCampos from '../components/ChequeCampos.vue'
import Icon from '../components/Icon.vue'
import ModalDialog from '../components/ModalDialog.vue'
import RetencionModal from '../components/RetencionModal.vue'
import { abrirPdf } from '../lib/documentos'
import { api, errorMessage } from '../lib/api'
import { imprimirCheques } from '../lib/cheques'
import { fmtDateTime, fmtMoney } from '../lib/format'
import { useToast } from '../stores/toast'
import { useDialogo } from '../stores/dialogo'

const toast = useToast()
const dialogo = useDialogo()
const router = useRouter()
const items = ref([])
const total = ref(0)
const page = ref(1)
const limit = 20
const q = ref('')
const tipo = ref('')
const estado = ref('REGISTRADA')
const conSaldo = ref(false)
const liberadas = ref([])
const detalle = ref(null)
const formasPago = ref([])
const pago = ref(null) // { monto, forma_pago_codigo, fecha, referencia }
const accion = ref(null) // { tipo: 'liberar' | 'anular', motivo }
const error = ref('')
const sugerencia = ref(null) // datos de retención de la transacción abierta (es_agente, permitida…)
const retModal = ref(false)
const estadoSri = {
  PENDIENTE: ['Por enviar', 'bg-warn-tint text-warn-ink'], FIRMADO: ['Firmada', 'bg-warn-tint text-warn-ink'], RECIBIDO: ['En el SRI', 'bg-accent-tint text-accent-ink'],
  AUTORIZADO: ['Autorizada', 'bg-ok-tint text-ok-ink'], NO_AUTORIZADO: ['No autorizada', 'bg-bad-tint text-bad-ink'], DEVUELTO: ['Devuelta', 'bg-bad-tint text-bad-ink'], ERROR: ['Error', 'bg-bad-tint text-bad-ink'],
}
async function cargarSugerencia() {
  sugerencia.value = null
  if (detalle.value?.estado !== 'REGISTRADA') return
  try { sugerencia.value = (await api.get(`/compras/${detalle.value.id}/retencion`)).data } catch { /* sin datos de retención */ }
}
function retencionEmitida(r) {
  retModal.value = false
  toast.ok(`Retención ${r.numero} emitida por ${fmtMoney(r.total_retenido)}. Envíela al SRI desde Comprobantes electrónicos.`)
  refrescar(detalle.value.id)
}
async function anularRetencion(r) {
  const motivo = await dialogo.pedirTexto(`Motivo para anular la retención ${r.numero}:`, { titulo: 'Anulación', etiqueta: 'Motivo', peligro: true })
  if (!motivo?.trim()) return
  try {
    const { data } = await api.post(`/retenciones/${r.id}/anular`, { motivo })
    toast.ok(data.anular_en_sri ? 'Retención anulada. Como ya estaba autorizada, anúlela también en el portal del SRI.' : 'Retención anulada.')
    refrescar(detalle.value.id)
  } catch (e) { toast.error(errorMessage(e)) }
}

async function cargar() {
  const { data } = await api.get('/compras', { params: { page: page.value, limit, q: q.value || undefined, tipo: tipo.value || undefined, estado: estado.value || undefined, con_saldo: conSaldo.value ? 1 : undefined } })
  items.value = data.items
  total.value = data.total
  liberadas.value = (await api.get('/compras/facturas-disponibles')).data
}
onMounted(async () => { cargar(); formasPago.value = (await api.get('/catalogos')).data.formas_pago ?? [] })
let t
watch([q, tipo, estado, conSaldo], () => { page.value = 1; clearTimeout(t); t = setTimeout(cargar, 300) })
watch(page, cargar)

async function ver(id) {
  try { detalle.value = (await api.get(`/compras/${id}`)).data; cargarSugerencia() } catch (e) { toast.error(errorMessage(e)) }
}
async function refrescar(id) { detalle.value = (await api.get(`/compras/${id}`)).data; cargar(); cargarSugerencia() }

function abrirPago() { error.value = ''; pago.value = { monto: detalle.value.saldo.toFixed(2), forma_pago_codigo: formasPago.value[0]?.codigo ?? '01', fecha: new Date().toISOString().slice(0, 10), referencia: '' } }
async function ofrecerImpresion(chequeId) {
  if (chequeId && (await dialogo.confirmar('El pago quedó registrado con cheque. ¿Desea imprimirlo ahora? También puede hacerlo después desde Cheques.', { titulo: 'Imprimir cheque', aceptar: 'Imprimir cheque' }))) await imprimirCheques([chequeId], toast)
}
async function guardarPago() {
  error.value = ''
  try {
    const { data: r } = await api.post(`/compras/${detalle.value.id}/pagos`, pago.value)
    pago.value = null
    toast.ok('Pago registrado.')
    refrescar(detalle.value.id)
    await ofrecerImpresion(r.cheque_id)
  } catch (e) { error.value = errorMessage(e) }
}
async function anularPago(p) {
  if (!(await dialogo.confirmar(`¿Anular el pago de ${fmtMoney(p.monto)}?${p.cheque_id ? ' Se anulará el cheque completo, con todos los pagos que cubre.' : ''}`))) return
  try { await api.post(`/compras/pagos/${p.id}/anular`); toast.ok('Pago anulado.'); refrescar(detalle.value.id) } catch (e) { toast.error(errorMessage(e)) }
}
function abrirAccion(tipoAccion) { error.value = ''; accion.value = { tipo: tipoAccion, motivo: '' } }
async function confirmarAccion() {
  error.value = ''
  const ruta = accion.value.tipo === 'liberar' ? 'liberar-factura' : 'anular'
  try {
    await api.post(`/compras/${detalle.value.id}/${ruta}`, { motivo: accion.value.motivo })
    toast.ok(accion.value.tipo === 'liberar' ? 'Factura liberada: ya puede aplicarla a otro destino.' : 'Transacción anulada.')
    accion.value = null
    refrescar(detalle.value.id)
  } catch (e) { error.value = errorMessage(e) }
}

const etiquetaTipo = (x) => (x === 'COMPRA' ? 'Ingreso de mercadería' : 'Gasto')
const estadoFactura = { DISPONIBLE: 'Disponible', APLICADO: 'Vigente', REEMPLAZADO: 'Reemplazada', ANULADO: 'Anulada' }
const hoy = new Date().toISOString().slice(0, 10)
const vencida = (c) => c.estado === 'REGISTRADA' && Number(c.saldo) > 0.004 && c.vencimiento && c.vencimiento < hoy
</script>

<template>
  <section class="card flex flex-col gap-4 p-4 sm:p-5">
    <div class="flex flex-wrap items-end gap-3">
      <div class="w-full flex-1 sm:min-w-[220px]"><label for="cg-q" class="label">Buscar</label><input id="cg-q" v-model="q" class="input" placeholder="Proveedor, N° de factura o concepto" /></div>
      <div class="w-full sm:w-44"><label for="cg-t" class="label">Tipo</label><select id="cg-t" v-model="tipo" class="input"><option value="">Todos</option><option value="COMPRA">Ingreso de mercadería</option><option value="GASTO">Gastos</option></select></div>
      <div class="w-full sm:w-40"><label for="cg-e" class="label">Estado</label><select id="cg-e" v-model="estado" class="input"><option value="REGISTRADA">Vigentes</option><option value="ANULADA">Anuladas</option><option value="">Todas</option></select></div>
      <label class="flex h-11 items-center gap-2 text-sm"><input v-model="conSaldo" type="checkbox" class="size-[18px] accent-brand" /> Solo con saldo por pagar</label>
      <button data-atajo="nuevo" type="button" class="btn-primary h-11 w-full sm:w-auto" @click="router.push('/compras/nueva')"><Icon name="plus" :size="18" /> Registrar factura</button>
    </div>

    <div v-if="liberadas.length" class="rounded-ctl bg-accent-tint px-4 py-3 text-sm">
      <p class="font-semibold text-accent-ink">Facturas liberadas, pendientes de aplicar ({{ liberadas.length }})</p>
      <ul class="mt-2 flex flex-col gap-1">
        <li v-for="f in liberadas" :key="f.id" class="flex flex-wrap items-center justify-between gap-2">
          <span><span class="num font-medium">{{ f.numero }}</span> · {{ f.proveedor }} · {{ fmtMoney(f.importe_total) }}</span>
          <button type="button" class="btn-outline h-9 px-3" @click="router.push({ path: '/compras/nueva', query: { documento: f.id } })">Aplicar a un destino</button>
        </li>
      </ul>
    </div>

    <div class="hidden overflow-x-auto md:block">
      <table class="w-full min-w-[860px] border-collapse text-sm">
        <thead class="bg-canvas"><tr><th class="th">N°</th><th class="th">Fecha</th><th class="th">Proveedor / factura</th><th class="th">Tipo</th><th class="th text-right">Total</th><th class="th text-right">Saldo</th><th class="th">Estado</th><th class="th"><span class="sr-only">Acciones</span></th></tr></thead>
        <tbody>
          <tr v-if="!items.length"><td colspan="8" class="td py-10 text-center text-muted">Aún no hay facturas registradas.</td></tr>
          <tr v-for="c in items" :key="c.id">
            <td class="td num font-medium">{{ c.numero }}</td>
            <td class="td">{{ c.fecha }}<div v-if="c.estado === 'REGISTRADA' && Number(c.saldo) > 0.004" class="text-xs" :class="vencida(c) ? 'font-semibold text-bad-ink' : 'text-muted'">Vence {{ c.vencimiento }}</div></td>
            <td class="td"><div class="font-medium">{{ c.proveedor }}</div><div class="num text-xs text-muted">{{ c.factura }}</div></td>
            <td class="td"><span class="badge" :class="c.tipo === 'COMPRA' ? 'bg-brand-tint text-brand-deep' : 'bg-accent-tint text-accent-ink'">{{ etiquetaTipo(c.tipo) }}</span><div v-if="c.categoria_gasto" class="mt-0.5 text-xs text-muted">{{ c.categoria_gasto }}</div></td>
            <td class="td num text-right">{{ fmtMoney(c.importe_total) }}</td>
            <td class="td num text-right" :class="Number(c.saldo) > 0.004 && c.estado === 'REGISTRADA' ? 'font-medium' : 'text-muted'">{{ c.estado === 'REGISTRADA' ? fmtMoney(c.saldo) : '—' }}</td>
            <td class="td"><span class="badge" :class="c.estado === 'REGISTRADA' ? (Number(c.saldo) > 0.004 ? 'bg-warn-tint text-warn-ink' : 'bg-ok-tint text-ok-ink') : 'bg-bad-tint text-bad-ink'">{{ c.estado === 'ANULADA' ? 'Anulada' : Number(c.saldo) > 0.004 ? 'Por pagar' : 'Pagada' }}</span></td>
            <td class="td text-right"><button type="button" class="btn-outline h-9 px-3" @click="ver(c.id)">Ver</button></td>
          </tr>
        </tbody>
      </table>
    </div>
    <ul class="flex flex-col gap-3 md:hidden">
      <li v-if="!items.length" class="py-8 text-center text-sm text-muted">Aún no hay facturas registradas.</li>
      <li v-for="c in items" :key="c.id" class="rounded-ctl border border-line p-4">
        <div class="flex items-start justify-between gap-3"><p class="num font-medium">{{ c.numero }} <span class="font-normal text-muted">· {{ c.factura }}</span></p><span class="badge shrink-0" :class="c.tipo === 'COMPRA' ? 'bg-brand-tint text-brand-deep' : 'bg-accent-tint text-accent-ink'">{{ c.tipo === 'COMPRA' ? 'Ingreso' : 'Gasto' }}</span></div>
        <p class="break-words text-sm font-semibold">{{ c.proveedor }}</p>
        <div class="mt-1 flex justify-between text-sm"><span class="text-muted">{{ c.fecha }}</span><span class="num font-medium">{{ fmtMoney(c.importe_total) }}</span></div>
        <div class="mt-1 flex justify-between text-sm"><span class="text-muted">Saldo</span><span class="num" :class="vencida(c) ? 'font-semibold text-bad-ink' : ''">{{ c.estado === 'REGISTRADA' ? fmtMoney(c.saldo) : 'Anulada' }}</span></div>
        <button type="button" class="btn-outline mt-3 h-11 w-full" @click="ver(c.id)">Ver</button>
      </li>
    </ul>

    <div class="flex items-center justify-between text-sm text-muted">
      <span>{{ total }} registros</span>
      <div class="flex gap-2">
        <button type="button" class="btn-outline h-9 px-3" :disabled="page <= 1" @click="page--">Anterior</button>
        <button type="button" class="btn-outline h-9 px-3" :disabled="page * limit >= total" @click="page++">Siguiente</button>
      </div>
    </div>
  </section>

  <ModalDialog v-if="detalle" :title="`${detalle.numero} · ${etiquetaTipo(detalle.tipo)}`" width="820px" @close="detalle = null">
    <dl class="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-3">
      <div><dt class="text-muted">Proveedor</dt><dd class="font-medium">{{ detalle.proveedor }}</dd></div>
      <div><dt class="text-muted">Factura vigente</dt><dd class="num font-medium">{{ detalle.factura || '— liberada —' }}</dd></div>
      <div><dt class="text-muted">Agencia</dt><dd>{{ detalle.agencia }}</dd></div>
      <div><dt class="text-muted">Fecha / vencimiento</dt><dd>{{ detalle.fecha }} · {{ detalle.vencimiento }}</dd></div>
      <div v-if="detalle.categoria_gasto"><dt class="text-muted">Categoría</dt><dd>{{ detalle.categoria_gasto }}</dd></div>
      <div class="sm:col-span-3"><dt class="text-muted">Concepto</dt><dd class="break-words">{{ detalle.concepto }}</dd></div>
    </dl>
    <p v-if="detalle.estado === 'ANULADA'" class="mt-3 rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink">Anulada: {{ detalle.motivo_anulacion }}</p>

    <div class="mt-4 overflow-x-auto">
      <table class="w-full min-w-[560px] border-collapse text-sm">
        <thead class="bg-canvas"><tr><th class="th">Descripción</th><th class="th text-right">Cant.</th><th class="th text-right">Costo unit.</th><th class="th text-right">Subtotal</th><th class="th text-right">IVA</th></tr></thead>
        <tbody><tr v-for="l in detalle.lineas" :key="l.id"><td class="td"><div class="break-words">{{ l.descripcion }}</div><div v-if="l.producto" class="text-xs text-muted">→ {{ l.producto_codigo }} {{ l.producto }}</div></td><td class="td num text-right">{{ Number(l.cantidad) }}</td><td class="td num text-right">{{ fmtMoney(l.costo_unitario) }}</td><td class="td num text-right">{{ fmtMoney(l.base_imponible) }}</td><td class="td num text-right">{{ fmtMoney(l.valor_iva) }}</td></tr></tbody>
      </table>
    </div>
    <dl class="mt-3 ml-auto grid max-w-xs grid-cols-2 gap-1.5 text-sm">
      <dt class="text-muted">Total</dt><dd class="num text-right font-medium">{{ fmtMoney(detalle.importe_total) }}</dd>
      <dt class="text-muted">Pagado</dt><dd class="num text-right">{{ fmtMoney(detalle.pagado) }}</dd>
      <dt v-if="Number(detalle.retenido) > 0" class="text-muted">Retenido</dt><dd v-if="Number(detalle.retenido) > 0" class="num text-right">{{ fmtMoney(detalle.retenido) }}</dd>
      <dt class="font-semibold">Saldo por pagar</dt><dd class="num text-right text-lg font-medium">{{ fmtMoney(detalle.saldo) }}</dd>
    </dl>

    <h3 class="mt-5 text-sm font-semibold">Pagos</h3>
    <ul class="mt-2 divide-y divide-line rounded-ctl border border-line text-sm">
      <li v-if="!detalle.pagos.length" class="px-4 py-3 text-muted">Sin pagos registrados.</li>
      <li v-for="p in detalle.pagos" :key="p.id" class="flex flex-wrap items-center justify-between gap-2 px-4 py-2" :class="p.estado === 'ANULADO' ? 'text-muted line-through' : ''">
        <span>{{ p.fecha }} · {{ p.forma_pago }}<span v-if="p.referencia"> · {{ p.referencia }}</span></span>
        <span class="flex items-center gap-2"><span class="num font-medium">{{ fmtMoney(p.monto) }}</span><button v-if="p.cheque_id && p.estado === 'REGISTRADO'" type="button" class="btn-ghost h-8 px-2" @click="imprimirCheques([p.cheque_id], toast)">Imprimir cheque</button><RouterLink v-if="p.comprobante_id" :to="`/contabilidad/comprobantes/${p.comprobante_id}`" class="text-xs text-brand underline">Ver egreso</RouterLink><button v-else-if="p.estado === 'REGISTRADO' && detalle.estado === 'REGISTRADA'" type="button" class="btn-ghost h-8 px-2 text-bad-ink no-underline" @click="anularPago(p)">Anular</button></span>
      </li>
    </ul>

    <div v-if="sugerencia?.es_agente || detalle.retenciones?.length" class="mt-5">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <h3 class="text-sm font-semibold">Retenciones</h3>
        <button v-if="sugerencia?.permitida" type="button" class="btn-outline h-9 px-3" @click="retModal = true">Emitir retención</button>
      </div>
      <p v-if="sugerencia?.es_agente && !sugerencia.permitida && sugerencia.motivo_no_permitida && !detalle.retenciones?.some((r) => r.estado === 'EMITIDA')" class="mt-1 text-xs text-muted">{{ sugerencia.motivo_no_permitida }}</p>
      <ul v-if="detalle.retenciones?.length" class="mt-2 divide-y divide-line rounded-ctl border border-line text-sm">
        <li v-for="r in detalle.retenciones" :key="r.id" class="flex flex-wrap items-center justify-between gap-2 px-4 py-2" :class="r.estado === 'ANULADA' ? 'text-muted' : ''">
          <span><span class="num font-medium" :class="r.estado === 'ANULADA' ? 'line-through' : ''">{{ r.numero }}</span> · {{ fmtMoney(r.total_retenido) }}
            <span v-if="r.estado === 'ANULADA'" class="badge ml-1 bg-bad-tint text-bad-ink">Anulada</span>
            <span v-else-if="r.estado_sri" class="badge ml-1" :class="estadoSri[r.estado_sri]?.[1]">{{ estadoSri[r.estado_sri]?.[0] ?? r.estado_sri }}</span>
            <span v-if="r.estado === 'ANULADA' && r.estado_sri === 'AUTORIZADO'" class="block text-xs font-medium text-warn-ink">Autorizada en el SRI: anúlela también en el portal del SRI.</span></span>
          <span class="flex items-center gap-1">
            <button type="button" class="btn-ghost h-8 px-2" @click="abrirPdf(`/retenciones/${r.id}/ride`)">RIDE</button>
            <button v-if="r.estado === 'EMITIDA' && detalle.estado === 'REGISTRADA'" type="button" class="btn-ghost h-8 px-2 text-bad-ink" @click="anularRetencion(r)">Anular</button>
          </span>
        </li>
      </ul>
    </div>

    <h3 class="mt-5 text-sm font-semibold">Facturas de esta transacción</h3>
    <ul class="mt-2 divide-y divide-line rounded-ctl border border-line text-sm">
      <li v-for="f in detalle.facturas" :key="f.id" class="flex flex-wrap items-center justify-between gap-2 px-4 py-2">
        <span><span class="num font-medium">{{ f.numero }}</span> · {{ f.fecha_emision }}<span v-if="f.motivo" class="text-muted"> · {{ f.motivo }}</span></span>
        <span class="flex items-center gap-3"><span class="num">{{ fmtMoney(f.importe_total) }}</span><span class="badge" :class="f.estado === 'APLICADO' ? 'bg-ok-tint text-ok-ink' : 'bg-canvas text-muted'">{{ estadoFactura[f.estado] }}</span></span>
      </li>
    </ul>

    <h3 class="mt-5 text-sm font-semibold">Historial</h3>
    <ul class="mt-2 flex flex-col gap-1 text-sm">
      <li v-for="h in detalle.historial" :key="h.id" class="flex flex-wrap gap-x-3 text-ink-2"><span class="num text-xs text-muted">{{ fmtDateTime(h.created_at) }}</span><span>{{ h.detalle }}</span><span class="text-xs text-muted">{{ h.usuario }}</span></li>
    </ul>

    <template #footer>
      <template v-if="detalle.estado === 'REGISTRADA'">
        <button type="button" class="btn-ghost text-bad-ink" @click="abrirAccion('anular')">Anular</button>
        <button type="button" class="btn-outline" title="Libera la factura para usarla en otro destino (anula esta transacción)" @click="abrirAccion('liberar')">Liberar factura</button>
        <button type="button" class="btn-outline" @click="router.push(`/compras/${detalle.id}/reemplazar`)">Reemplazar factura</button>
        <button type="button" class="btn-primary" :disabled="detalle.saldo <= 0.004" @click="abrirPago">Registrar pago</button>
      </template>
      <button v-else type="button" class="btn-primary" @click="detalle = null">Cerrar</button>
    </template>
  </ModalDialog>

  <ModalDialog v-if="pago" title="Registrar pago" width="460px" @close="pago = null">
    <form id="form-pago" class="grid gap-3" @submit.prevent="guardarPago">
      <div role="alert" v-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink">{{ error }}</div>
      <div><label for="pg-m" class="label">Monto (saldo {{ fmtMoney(detalle.saldo) }})</label><input id="pg-m" v-model="pago.monto" class="input num h-12 text-right text-lg" inputmode="decimal" required autofocus /></div>
      <div><label for="pg-f" class="label">Forma de pago</label><select id="pg-f" v-model="pago.forma_pago_codigo" class="input"><option v-for="f in formasPago" :key="f.codigo" :value="f.codigo">{{ f.nombre }}</option></select></div>
      <div class="grid gap-3 sm:grid-cols-2">
        <div><label for="pg-d" class="label">Fecha</label><input id="pg-d" v-model="pago.fecha" type="date" class="input" required /></div>
        <div v-if="pago.forma_pago_codigo !== 'CH'"><label for="pg-r" class="label">Referencia</label><input id="pg-r" v-model="pago.referencia" class="input" placeholder="N° de transferencia, cheque…" maxlength="100" /></div>
      </div>
      <ChequeCampos v-if="pago.forma_pago_codigo === 'CH'" :datos="pago" prefijo="pg-chq" />
    </form>
    <template #footer><button type="button" class="btn-ghost" @click="pago = null">Cancelar</button><button type="submit" form="form-pago" class="btn-primary">Registrar pago</button></template>
  </ModalDialog>

  <ModalDialog v-if="accion" :title="accion.tipo === 'liberar' ? 'Liberar factura' : 'Anular transacción'" width="480px" @close="accion = null">
    <form id="form-acc" class="grid gap-3" @submit.prevent="confirmarAccion">
      <p class="text-sm text-muted">
        <template v-if="accion.tipo === 'liberar'">La transacción se anula y la factura queda disponible para aplicarla a otro destino (por ejemplo, de gasto a ingreso de mercadería). Si era un ingreso, se retira del inventario lo que ingresó.</template>
        <template v-else>La transacción y su factura quedan anuladas. Si era un ingreso, se retira del inventario lo que ingresó.</template>
        Requiere que no haya pagos vigentes.
      </p>
      <div role="alert" v-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink">{{ error }}</div>
      <div><label for="ac-m" class="label">Motivo</label><input id="ac-m" v-model="accion.motivo" class="input" maxlength="300" required autofocus /></div>
    </form>
    <template #footer><button type="button" class="btn-ghost" @click="accion = null">Cancelar</button><button type="submit" form="form-acc" class="btn-primary" :disabled="!accion.motivo.trim()">{{ accion.tipo === 'liberar' ? 'Liberar factura' : 'Anular' }}</button></template>
  </ModalDialog>

  <RetencionModal v-if="retModal && detalle" :transaccion-id="detalle.id" @close="retModal = false" @emitida="retencionEmitida" />
</template>
