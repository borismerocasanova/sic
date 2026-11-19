<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import CuentaSelect from '../components/CuentaSelect.vue'
import DrawerDialog from '../components/DrawerDialog.vue'
import { api, errorMessage } from '../lib/api'
import { verComprobantePago } from '../lib/documentos'
import { fmtDateTime, fmtMoney } from '../lib/format'
import { useDialogo } from '../stores/dialogo'
import { useToast } from '../stores/toast'

const props = defineProps({ abrirId: { type: Number, default: null } })
const router = useRouter()
const toast = useToast()
const dialogo = useDialogo()
const hoy = new Date().toISOString().slice(0, 10)
const f = ref({ cuenta_empresa_id: '', estado: 'PENDIENTE', tipo: '', desde: '', hasta: '', q: '', extracto_id: '' })
const cuentas = ref([])
const extractos = ref([])
const data = ref(null)
const page = ref(1)
const verExtractos = ref(false)

const params = () => Object.fromEntries(Object.entries({ ...f.value, page: page.value, limit: 50 }).filter(([, v]) => v !== ''))
async function cargar() {
  try { data.value = (await api.get('/conciliacion-bancaria/movimientos', { params: params() })).data } catch (e) { toast.error(errorMessage(e)) }
}
async function cargarExtractos() {
  extractos.value = (await api.get('/conciliacion-bancaria/extractos', { params: { cuenta_empresa_id: f.value.cuenta_empresa_id || undefined } })).data.items.filter((x) => x.estado === 'ACTIVO')
}
let t
watch(f, () => { page.value = 1; clearTimeout(t); t = setTimeout(cargar, 250) }, { deep: true })
watch(() => f.value.cuenta_empresa_id, () => { f.value.extracto_id = ''; cargarExtractos() })
onMounted(async () => { cuentas.value = (await api.get('/catalogos')).data.cuentas_empresa ?? []; cargar(); cargarExtractos() })
const paginas = computed(() => Math.max(1, Math.ceil((data.value?.total ?? 0) / 50)))
const estadoClase = { PENDIENTE: 'bg-warn-tint text-warn-ink', CONCILIADO: 'bg-ok-tint text-ok-ink', IGNORADO: 'bg-canvas text-muted' }

// ---- Conciliar un movimiento
const mov = ref(null)
const via = ref('comprobantes') // comprobantes | libro | asiento
const lib = ref({ lineas: [], cuenta_contable: null })
const selLib = ref([])
const asiento = ref({ cuenta_id: '', concepto: '' })
const sug = ref([])
const sel = ref([])
const q = ref('')
const error = ref('')
const cargandoSug = ref(false)
async function abrir(m, v = null) {
  mov.value = m; sel.value = []; selLib.value = []; q.value = ''; error.value = ''
  asiento.value = { cuenta_id: '', concepto: m.descripcion ? `Banco: ${m.descripcion}` : '' }
  via.value = v ?? (Number(m.monto) > 0 && m.estado === 'PENDIENTE' ? 'comprobantes' : 'libro')
  await cargarSug()
}
async function cargarSug() {
  error.value = ''
  cargandoSug.value = true
  try {
    if (via.value === 'comprobantes') sug.value = (await api.get(`/conciliacion-bancaria/movimientos/${mov.value.id}/sugerencias`, { params: { q: q.value.trim() || undefined } })).data.comprobantes
    else if (via.value === 'libro') lib.value = (await api.get(`/conciliacion-bancaria/movimientos/${mov.value.id}/libro`, { params: { q: q.value.trim() || undefined } })).data
  } catch (e) { error.value = errorMessage(e) } finally { cargandoSug.value = false }
}
let tq
watch(q, () => { clearTimeout(tq); tq = setTimeout(() => mov.value && cargarSug(), 300) })
watch(via, () => { q.value = ''; mov.value && cargarSug() })
const sumaLib = computed(() => Math.round(lib.value.lineas.filter((l) => selLib.value.includes(l.id)).reduce((s, l) => s + Number(l.efecto), 0) * 100) / 100)
const difLib = computed(() => Math.round((Number(mov.value?.monto ?? 0) - sumaLib.value) * 100) / 100)
async function conciliarLibro() {
  error.value = ''
  try { await api.post(`/conciliacion-bancaria/movimientos/${mov.value.id}/libro`, { lineas: selLib.value }); toast.ok('Movimiento cruzado con el libro.'); mov.value = null; cargar(); cargarExtractos() } catch (e) { error.value = errorMessage(e) }
}
async function registrarAsiento() {
  error.value = ''
  try { await api.post(`/conciliacion-bancaria/movimientos/${mov.value.id}/asiento`, asiento.value); toast.ok('Asiento registrado y movimiento cruzado.'); mov.value = null; cargar(); cargarExtractos() } catch (e) { error.value = errorMessage(e) }
}
async function automaticaLibro() {
  try {
    const { data: r } = await api.post('/conciliacion-bancaria/automatica-libro', { cuenta_empresa_id: f.value.cuenta_empresa_id || undefined, extracto_id: f.value.extracto_id || undefined })
    toast.ok(`${r.cruzados} movimiento(s) cruzado(s) con el libro de ${r.revisados} revisados.`)
    cargar()
  } catch (e) { toast.error(errorMessage(e)) }
}
watch(() => props.abrirId, async (id) => { if (!id) return; const r = (await api.get('/conciliacion-bancaria/movimientos', { params: { limit: 200, estado: '' } })).data.items.find((x) => x.id === id); if (r) abrir(r, 'libro') }, { immediate: true })
const suma = computed(() => Math.round(sug.value.filter((c) => sel.value.includes(c.clave)).reduce((s, c) => s + Number(c.monto), 0) * 100) / 100)
const dif = computed(() => Math.round((Number(mov.value?.monto ?? 0) - suma.value) * 100) / 100)
async function conciliar() {
  error.value = ''
  try {
    await api.post(`/conciliacion-bancaria/movimientos/${mov.value.id}/conciliar`, { claves: sel.value })
    toast.ok('Movimiento conciliado.')
    mov.value = null
    cargar(); cargarExtractos()
  } catch (e) { error.value = errorMessage(e) }
}
async function deshacer(m) {
  if (!(await dialogo.confirmar('¿Deshacer la conciliación? Los comprobantes quedan otra vez sin conciliar.'))) return
  try { await api.post(`/conciliacion-bancaria/movimientos/${m.id}/deshacer`); toast.ok('Conciliación deshecha.'); cargar(); cargarExtractos() } catch (e) { toast.error(errorMessage(e)) }
}
async function ignorar(m) {
  const nota = await dialogo.pedirTexto('Motivo (comisión, interés, traspaso…)', { etiqueta: 'Motivo' })
  if (nota === null) return
  try { await api.post(`/conciliacion-bancaria/movimientos/${m.id}/ignorar`, { nota }); cargar() } catch (e) { toast.error(errorMessage(e)) }
}
async function reabrir(m) {
  try { await api.post(`/conciliacion-bancaria/movimientos/${m.id}/ignorar`, { ignorar: false }); cargar() } catch (e) { toast.error(errorMessage(e)) }
}
async function automatica() {
  try {
    const { data: r } = await api.post('/conciliacion-bancaria/automatica', { cuenta_empresa_id: f.value.cuenta_empresa_id || undefined, extracto_id: f.value.extracto_id || undefined })
    toast.ok(`${r.conciliados} conciliado(s) automáticamente de ${r.revisados} revisados${r.dudosos ? `; ${r.dudosos} con más de una opción quedan para revisión manual` : ''}.`)
    cargar(); cargarExtractos()
  } catch (e) { toast.error(errorMessage(e)) }
}
async function eliminarExtracto(x) {
  if (!(await dialogo.confirmar(`¿Eliminar el extracto «${x.nombre || '#' + x.id}» y sus ${x.movimientos} movimientos?`, { peligro: true }))) return
  try { await api.post(`/conciliacion-bancaria/extractos/${x.id}/anular`); toast.ok('Extracto eliminado.'); cargar(); cargarExtractos() } catch (e) { toast.error(errorMessage(e)) }
}
</script>

<template>
  <section class="flex flex-col gap-4">
    <div class="card flex flex-wrap items-end gap-3 p-4">
      <div><label for="cb-c" class="label">Cuenta</label><select id="cb-c" v-model="f.cuenta_empresa_id" class="input"><option value="">Todas</option><option v-for="c in cuentas" :key="c.id" :value="c.id">{{ c.entidad }} · {{ c.numero }}</option></select></div>
      <div><label for="cb-e" class="label">Estado</label><select id="cb-e" v-model="f.estado" class="input"><option value="">Todos</option><option value="PENDIENTE">Pendientes</option><option value="CONCILIADO">Conciliados</option><option value="IGNORADO">Ignorados</option></select></div>
      <div><label for="cb-t" class="label">Tipo</label><select id="cb-t" v-model="f.tipo" class="input"><option value="">Todos</option><option value="CREDITO">Ingresos (créditos)</option><option value="DEBITO">Egresos (débitos)</option></select></div>
      <div><label for="cb-d" class="label">Desde</label><input id="cb-d" v-model="f.desde" type="date" class="input" /></div>
      <div><label for="cb-h" class="label">Hasta</label><input id="cb-h" v-model="f.hasta" type="date" :max="hoy" class="input" /></div>
      <div class="min-w-[160px] flex-1"><label for="cb-q" class="label">Buscar</label><input id="cb-q" v-model="f.q" class="input" placeholder="Descripción o referencia" /></div>
      <button type="button" class="btn-outline" @click="automatica">Conciliar comprobantes automáticamente</button>
      <button type="button" class="btn-outline" @click="automaticaLibro">Cruzar con el libro automáticamente</button>
      <button type="button" class="btn-primary" @click="router.push('/contabilidad/conciliacion/importar')">Importar extracto</button>
    </div>

    <div v-if="data" class="grid grid-cols-2 gap-3 lg:grid-cols-4">
      <div class="card p-4"><p class="text-xs text-muted">Ingresos por conciliar</p><p class="num text-xl font-medium text-warn-ink">{{ data.resumen.pendientes }}</p><p class="num text-xs text-muted">{{ fmtMoney(data.resumen.monto_pendiente) }}</p></div>
      <div class="card p-4"><p class="text-xs text-muted">Conciliados</p><p class="num text-xl font-medium text-ok-ink">{{ data.resumen.conciliados }}</p></div>
      <div class="card p-4"><p class="text-xs text-muted">Ignorados</p><p class="num text-xl font-medium text-muted">{{ data.resumen.ignorados }}</p></div>
      <div class="card p-4"><button type="button" class="text-left" @click="verExtractos = !verExtractos"><p class="text-xs text-muted">Extractos importados</p><p class="num text-xl font-medium">{{ extractos.length }} <span class="text-xs font-normal text-muted">{{ verExtractos ? '▾' : '▸' }}</span></p></button></div>
    </div>

    <div v-if="verExtractos" class="card p-4">
      <p v-if="!extractos.length" class="text-sm text-muted">Aún no se importó ningún extracto.</p>
      <ul v-else class="divide-y divide-line text-sm">
        <li v-for="x in extractos" :key="x.id" class="flex flex-wrap items-center justify-between gap-3 py-2">
          <span><b>{{ x.nombre || `Extracto #${x.id}` }}</b> · {{ x.entidad }} {{ x.cuenta_numero }}<span class="block text-xs text-muted">{{ x.fecha_desde }} → {{ x.fecha_hasta }} · {{ x.movimientos }} movimientos · {{ x.conciliados }} conciliados · {{ x.pendientes }} ingresos pendientes · {{ x.usuario }}</span></span>
          <span class="flex gap-2"><button type="button" class="btn-ghost h-8 px-2" @click="f.extracto_id = f.extracto_id === x.id ? '' : x.id">{{ f.extracto_id === x.id ? 'Quitar filtro' : 'Filtrar' }}</button><button type="button" class="btn-ghost h-8 px-2 text-bad-ink" @click="eliminarExtracto(x)">Eliminar</button></span>
        </li>
      </ul>
    </div>

    <div class="card p-4 sm:p-5">
      <p v-if="!data?.items.length" class="py-8 text-center text-sm text-muted">No hay movimientos con estos filtros. Importe un extracto para empezar.</p>
      <div v-else class="overflow-x-auto">
        <table class="w-full min-w-[720px] text-sm">
          <thead><tr class="text-left text-xs text-muted"><th class="py-2 pr-3">Fecha</th><th class="pr-3">Descripción</th><th class="pr-3">Referencia</th><th class="pr-3 text-right">Monto</th><th class="pr-3">Estado</th><th></th></tr></thead>
          <tbody class="divide-y divide-line">
            <tr v-for="m in data.items" :key="m.id">
              <td class="py-2 pr-3 whitespace-nowrap">{{ m.fecha }}</td>
              <td class="pr-3">{{ m.descripcion }}<span v-if="m.nota" class="block text-xs text-muted">{{ m.nota }}</span></td>
              <td class="num pr-3">{{ m.referencia }}</td>
              <td class="num pr-3 text-right font-medium" :class="Number(m.monto) > 0 ? 'text-ok-ink' : 'text-bad-ink'">{{ fmtMoney(m.monto) }}</td>
              <td class="pr-3"><span class="badge" :class="estadoClase[m.estado]">{{ m.estado }}</span><span v-if="m.estado === 'CONCILIADO'" class="block text-xs text-muted">{{ Number(m.comprobantes) ? m.comprobantes + ' comprobante(s) · ' : '' }}{{ m.conciliado_por_nombre }}</span><span v-if="m.estado !== 'IGNORADO'" class="badge mt-1" :class="Number(m.libro) ? 'bg-ok-tint text-ok-ink' : 'bg-warn-tint text-warn-ink'">{{ Number(m.libro) ? 'En el libro' : 'Sin libro' }}</span></td>
              <td class="whitespace-nowrap text-right">
                <template v-if="m.estado === 'PENDIENTE'"><button type="button" class="btn-primary h-8 px-3" @click="abrir(m)">Conciliar</button><button type="button" class="btn-ghost h-8 px-2" @click="ignorar(m)">Ignorar</button></template>
                <template v-else-if="m.estado === 'CONCILIADO'"><button v-if="!Number(m.libro)" type="button" class="btn-outline h-8 px-3" @click="abrir(m, 'libro')">Libro</button><button type="button" class="btn-ghost h-8 px-2" @click="deshacer(m)">Deshacer</button></template>
                <button v-else type="button" class="btn-ghost h-8 px-2" @click="reabrir(m)">Reabrir</button>
              </td>
            </tr>
          </tbody>
        </table>
        <div class="mt-3 flex items-center justify-between text-sm text-muted">
          <span>{{ data.total }} movimiento(s)</span>
          <span class="flex items-center gap-2"><button type="button" class="btn-outline h-8 px-3" :disabled="page <= 1" @click="page--; cargar()">Anterior</button>{{ page }} / {{ paginas }}<button type="button" class="btn-outline h-8 px-3" :disabled="page >= paginas" @click="page++; cargar()">Siguiente</button></span>
        </div>
      </div>
    </div>
  </section>

  <DrawerDialog v-if="mov" :title="`Conciliar ${fmtMoney(mov.monto)} · ${mov.fecha}`" width="720px" @close="mov = null">
    <p class="text-sm"><b>{{ mov.descripcion }}</b><span v-if="mov.referencia" class="num text-muted"> · ref. {{ mov.referencia }}</span></p>
    <div class="mt-3 flex flex-wrap gap-2" role="tablist">
      <button v-if="Number(mov.monto) > 0 && mov.estado === 'PENDIENTE'" type="button" role="tab" :class="via === 'comprobantes' ? 'btn-primary' : 'btn-outline'" class="h-9 px-3" @click="via = 'comprobantes'">Comprobantes de venta</button>
      <button v-if="!Number(mov.libro)" type="button" role="tab" :class="via === 'libro' ? 'btn-primary' : 'btn-outline'" class="h-9 px-3" @click="via = 'libro'">Cruzar con el libro</button>
      <button v-if="!Number(mov.libro)" type="button" role="tab" :class="via === 'asiento' ? 'btn-primary' : 'btn-outline'" class="h-9 px-3" @click="via = 'asiento'">Registrar en el libro</button>
    </div>
    <p v-if="error" class="mt-3 rounded-ctl bg-bad-tint px-3 py-2 text-sm font-medium text-bad-ink" role="alert">{{ error }}</p>

    <template v-if="via === 'comprobantes'">
      <p class="mt-3 text-xs text-muted">Seleccione el o los comprobantes que cubre este ingreso del banco (por ejemplo, un depósito de varios cheques). La suma debe coincidir con el monto. Si sus asientos contables coinciden, también se cruzan con el libro.</p>
      <div class="mt-3"><label for="cs-q" class="label">Buscar otros comprobantes pendientes</label><input id="cs-q" v-model="q" class="input" placeholder="N° de documento, cliente o factura" /></div>
      <p v-if="!sug.length" class="py-6 text-center text-sm text-muted">{{ cargandoSug ? 'Buscando…' : 'No hay comprobantes sugeridos. Use el buscador.' }}</p>
      <ul v-else class="mt-3 divide-y divide-line rounded-ctl border border-line text-sm">
        <li v-for="c in sug" :key="c.clave" class="flex items-start gap-3 px-3 py-2">
          <input v-model="sel" type="checkbox" :value="c.clave" class="mt-1 size-[18px] accent-brand" :aria-label="`Seleccionar ${c.numero_documento}`" />
          <span class="min-w-0 flex-1">
            <span class="num font-medium">{{ c.numero_documento }}</span> <span class="text-xs text-muted">{{ c.tipo_documento }}</span>
            <span v-if="c.coincide_numero" class="badge ml-1 bg-ok-tint text-ok-ink">N° coincide</span><span v-if="c.coincide_monto" class="badge ml-1 bg-ok-tint text-ok-ink">Monto igual</span>
            <span class="block text-xs text-muted">{{ c.cliente }} · {{ c.referencia }} · {{ fmtDateTime(c.fecha) }} · {{ c.dias }} día(s) de diferencia</span>
          </span>
          <span class="num font-medium">{{ fmtMoney(c.monto) }}</span>
          <button v-if="c.tiene_comprobante" type="button" class="btn-ghost h-8 px-2" @click="verComprobantePago(c.origen, c.origen_id)">Imagen</button>
        </li>
      </ul>
      <div class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-ctl bg-canvas px-4 py-3 text-sm">
        <span>Seleccionado <b class="num">{{ fmtMoney(suma) }}</b> de <b class="num">{{ fmtMoney(mov.monto) }}</b></span>
        <span :class="Math.abs(dif) < 0.005 && sel.length ? 'font-medium text-ok-ink' : 'text-muted'">{{ !sel.length ? 'Seleccione comprobantes' : Math.abs(dif) < 0.005 ? 'Cuadra' : dif > 0 ? `Faltan ${fmtMoney(dif)}` : `Sobran ${fmtMoney(-dif)}` }}</span>
      </div>
      <div class="mt-4 flex justify-end gap-2"><button type="button" class="btn-outline" @click="mov = null">Cancelar</button><button type="button" class="btn-primary" :disabled="!sel.length || Math.abs(dif) >= 0.005" @click="conciliar">Conciliar</button></div>
    </template>

    <template v-else-if="via === 'libro'">
      <p class="mt-3 text-xs text-muted">Líneas del libro de <b v-if="lib.cuenta_contable">{{ lib.cuenta_contable.codigo }} · {{ lib.cuenta_contable.nombre }}</b> que aún no se cruzaron con el banco. El efecto en el banco debe sumar el monto del movimiento.</p>
      <div class="mt-3"><label for="cs-ql" class="label">Buscar en el libro</label><input id="cs-ql" v-model="q" class="input" placeholder="Concepto, detalle o N° de asiento" /></div>
      <p v-if="!lib.lineas.length" class="py-6 text-center text-sm text-muted">{{ cargandoSug ? 'Buscando…' : 'No hay líneas sugeridas. Use el buscador o registre el movimiento en el libro.' }}</p>
      <ul v-else class="mt-3 divide-y divide-line rounded-ctl border border-line text-sm">
        <li v-for="l in lib.lineas" :key="l.id" class="flex items-start gap-3 px-3 py-2">
          <input v-model="selLib" type="checkbox" :value="l.id" class="mt-1 size-[18px] accent-brand" :aria-label="`Seleccionar ${l.numero}`" />
          <span class="min-w-0 flex-1">
            <span class="num font-medium">{{ l.numero }}</span> <span class="text-xs text-muted">{{ l.fecha }}</span>
            <span v-if="l.coincide_monto" class="badge ml-1 bg-ok-tint text-ok-ink">Monto igual</span><span v-if="l.coincide_texto" class="badge ml-1 bg-ok-tint text-ok-ink">Texto coincide</span>
            <span class="block text-xs text-muted">{{ l.concepto }}<template v-if="l.detalle"> · {{ l.detalle }}</template> · {{ l.dias }} día(s) de diferencia</span>
          </span>
          <span class="num font-medium" :class="Number(l.efecto) > 0 ? 'text-ok-ink' : 'text-bad-ink'">{{ fmtMoney(l.efecto) }}</span>
        </li>
      </ul>
      <div class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-ctl bg-canvas px-4 py-3 text-sm">
        <span>Seleccionado <b class="num">{{ fmtMoney(sumaLib) }}</b> de <b class="num">{{ fmtMoney(mov.monto) }}</b></span>
        <span :class="Math.abs(difLib) < 0.005 && selLib.length ? 'font-medium text-ok-ink' : 'text-muted'">{{ !selLib.length ? 'Seleccione líneas del libro' : Math.abs(difLib) < 0.005 ? 'Cuadra' : difLib > 0 ? `Faltan ${fmtMoney(difLib)}` : `Sobran ${fmtMoney(-difLib)}` }}</span>
      </div>
      <div class="mt-4 flex justify-end gap-2"><button type="button" class="btn-outline" @click="mov = null">Cancelar</button><button type="button" class="btn-primary" :disabled="!selLib.length || Math.abs(difLib) >= 0.005" @click="conciliarLibro">Cruzar con el libro</button></div>
    </template>

    <template v-else>
      <p class="mt-3 text-sm">Use esto para un movimiento del banco que no tiene asiento (comisión, interés, impuesto, nota de débito…). Se crea el asiento del {{ mov.fecha }} y queda cruzado.</p>
      <div class="mt-3 grid gap-3">
        <div><label for="as-c" class="label">Cuenta contra la que se registra</label><CuentaSelect id="as-c" v-model="asiento.cuenta_id" vacio="Seleccione la cuenta (gasto, ingreso, otra)…" /></div>
        <div><label for="as-t" class="label">Concepto</label><input id="as-t" v-model="asiento.concepto" class="input" maxlength="300" /></div>
        <p class="text-xs text-muted">{{ Number(mov.monto) > 0 ? 'Débito en el banco y crédito en la cuenta elegida.' : 'Débito en la cuenta elegida y crédito en el banco.' }} Monto: <b class="num">{{ fmtMoney(Math.abs(mov.monto)) }}</b></p>
      </div>
      <div class="mt-4 flex justify-end gap-2"><button type="button" class="btn-outline" @click="mov = null">Cancelar</button><button type="button" class="btn-primary" :disabled="!asiento.cuenta_id" @click="registrarAsiento">Registrar y cruzar</button></div>
    </template>
  </DrawerDialog>
</template>
