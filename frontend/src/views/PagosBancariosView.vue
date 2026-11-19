<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { descargarCsv, subirComprobantePago, verComprobantePago } from '../lib/documentos'
import { fmtDateTime, fmtMoney } from '../lib/format'
import { useDialogo } from '../stores/dialogo'
import { useToast } from '../stores/toast'

const toast = useToast()
const dialogo = useDialogo()
const hoy = new Date().toISOString().slice(0, 10)
const f = ref({ desde: hoy.slice(0, 8) + '01', hasta: hoy, origen: '', clase: '', revision: 'PENDIENTE', conciliado: '', q: '', cuenta_empresa_id: '' })
const data = ref(null)
const cuentas = ref([])
const sel = ref([])
const page = ref(1)
const params = () => ({ desde: f.value.desde, hasta: f.value.hasta, origen: f.value.origen || undefined, clase: f.value.clase || undefined, conciliado: f.value.conciliado || undefined, revision: f.value.revision || undefined, q: f.value.q.trim() || undefined, cuenta_empresa_id: f.value.cuenta_empresa_id || undefined })
async function cargar() {
  try { data.value = (await api.get('/pagos-bancarios', { params: { ...params(), page: page.value, limit: 50 } })).data; sel.value = [] } catch (e) { toast.error(errorMessage(e)) }
}
let t
watch(f, () => { page.value = 1; clearTimeout(t); t = setTimeout(cargar, 250) }, { deep: true })
onMounted(async () => { cargar(); cuentas.value = (await api.get('/catalogos')).data.cuentas_empresa ?? [] })

const paginas = computed(() => Math.max(1, Math.ceil((data.value?.total ?? 0) / 50)))
const todos = computed({ get: () => !!data.value?.items.length && sel.value.length === data.value.items.length, set: (v) => { sel.value = v ? data.value.items.map((i) => i.clave) : [] } })
const origenTxt = { VENTA: 'Factura', PLAN: 'Plan acumulativo', COBRO: 'Cobro de crédito' }
const revClase = { PENDIENTE: 'bg-warn-tint text-warn-ink', REVISADO: 'bg-ok-tint text-ok-ink', OBSERVADO: 'bg-bad-tint text-bad-ink' }

async function marcar(estado, claves = sel.value) {
  if (!claves.length) return
  let nota
  if (estado === 'OBSERVADO') {
    nota = await dialogo.pedirTexto('Observación del comprobante', { etiqueta: 'Observación' })
    if (!nota?.trim()) return
  }
  try {
    const { data: r } = await api.post('/pagos-bancarios/revisar', { claves, estado, nota })
    toast.ok(`${r.actualizados} comprobante(s) marcado(s) como ${estado === 'PENDIENTE' ? 'pendientes' : estado.toLowerCase()}.`)
    cargar()
  } catch (e) { toast.error(errorMessage(e)) }
}
async function subir(i, ev) {
  const a = ev.target.files?.[0]
  if (!a) return
  try { await subirComprobantePago(i.origen, i.origen_id, a); toast.ok('Comprobante guardado.'); cargar() } catch (e) { toast.error(errorMessage(e)) }
  ev.target.value = ''
}
</script>

<template>
  <section class="flex flex-col gap-4">
    <div class="card flex flex-wrap items-end gap-3 p-4">
      <div><label for="pb-d" class="label">Desde</label><input id="pb-d" v-model="f.desde" type="date" class="input" /></div>
      <div><label for="pb-h" class="label">Hasta</label><input id="pb-h" v-model="f.hasta" type="date" class="input" /></div>
      <div><label for="pb-r" class="label">Revisión</label><select id="pb-r" v-model="f.revision" class="input"><option value="">Todas</option><option value="PENDIENTE">Pendientes</option><option value="REVISADO">Revisados</option><option value="OBSERVADO">Observados</option></select></div>
      <div><label for="pb-o" class="label">Origen</label><select id="pb-o" v-model="f.origen" class="input"><option value="">Todos</option><option value="VENTA">Facturas</option><option value="PLAN">Planes acumulativos</option><option value="COBRO">Cobros de crédito</option></select></div>
      <div><label for="pb-c" class="label">Clase</label><select id="pb-c" v-model="f.clase" class="input"><option value="">Todas</option><option value="DOCUMENTO">Transferencia / depósito / cheque</option><option value="TARJETA">Tarjeta (voucher)</option></select></div>
      <div><label for="pb-cn" class="label">Banco</label><select id="pb-cn" v-model="f.conciliado" class="input"><option value="">Todos</option><option value="0">Sin conciliar</option><option value="1">Conciliados</option></select></div>
      <div v-if="cuentas.length > 1"><label for="pb-cu" class="label">Cuenta de la empresa</label><select id="pb-cu" v-model="f.cuenta_empresa_id" class="input"><option value="">Todas</option><option v-for="c in cuentas" :key="c.id" :value="c.id">{{ c.numero }} {{ c.alias || '' }}</option></select></div>
      <div class="min-w-[180px] flex-1"><label for="pb-q" class="label">Buscar</label><input id="pb-q" v-model="f.q" class="input" placeholder="N° documento, voucher, cliente, factura" /></div>
      <button type="button" class="btn-outline" :disabled="!data?.items.length" @click="descargarCsv('/pagos-bancarios', params(), 'comprobantes-bancarios')"><Icon name="download" :size="16" /> CSV</button>
    </div>

    <div v-if="data" class="grid grid-cols-2 gap-3 lg:grid-cols-4">
      <div class="card p-4"><p class="text-xs text-muted">Comprobantes</p><p class="num text-xl font-medium">{{ data.total }}</p><p class="num text-xs text-muted">{{ fmtMoney(data.resumen.monto) }}</p></div>
      <div class="card p-4"><p class="text-xs text-muted">Pendientes</p><p class="num text-xl font-medium text-warn-ink">{{ data.resumen.pendientes }}</p></div>
      <div class="card p-4"><p class="text-xs text-muted">Revisados</p><p class="num text-xl font-medium text-ok-ink">{{ data.resumen.revisados }}</p></div>
      <div class="card p-4"><p class="text-xs text-muted">Observados</p><p class="num text-xl font-medium" :class="data.resumen.observados ? 'text-bad-ink' : 'text-muted'">{{ data.resumen.observados }}</p></div>
    </div>

    <div class="card p-4 sm:p-5">
      <div v-if="sel.length" class="mb-3 flex flex-wrap items-center gap-2 rounded-ctl bg-canvas px-3 py-2 text-sm">
        <b>{{ sel.length }} seleccionado(s)</b>
        <button type="button" class="btn-primary h-9 px-3" @click="marcar('REVISADO')">Marcar revisados</button>
        <button type="button" class="btn-outline h-9 px-3" @click="marcar('OBSERVADO')">Observar</button>
        <button type="button" class="btn-ghost h-9 px-3" @click="marcar('PENDIENTE')">Volver a pendiente</button>
      </div>
      <p v-if="!data?.items.length" class="py-8 text-center text-sm text-muted">No hay comprobantes con estos filtros.</p>
      <div v-else class="overflow-x-auto">
        <table class="w-full min-w-[860px] text-sm">
          <thead><tr class="text-left text-xs text-muted"><th class="w-8 py-2"><input v-model="todos" type="checkbox" class="size-[18px] accent-brand" aria-label="Seleccionar todos" /></th><th class="pr-3">Fecha</th><th class="pr-3">Documento</th><th class="pr-3">Origen</th><th class="pr-3">Cliente</th><th class="pr-3">Cuenta</th><th class="pr-3 text-right">Monto</th><th class="pr-3">Revisión</th><th class="pr-3">Imagen</th></tr></thead>
          <tbody class="divide-y divide-line">
            <tr v-for="i in data.items" :key="i.clave + i.origen_id">
              <td class="py-2"><input v-model="sel" type="checkbox" :value="i.clave" class="size-[18px] accent-brand" /></td>
              <td class="pr-3 whitespace-nowrap">{{ fmtDateTime(i.fecha) }}</td>
              <td class="pr-3"><span class="num font-medium">{{ i.clase === 'DOCUMENTO' ? i.numero_documento : (i.numero_voucher || 'Tarjeta') }}</span><span class="block text-xs text-muted">{{ i.clase === 'DOCUMENTO' ? i.tipo_documento : `${i.tarjeta_tipo}${i.tarjeta_lote ? ' · lote ' + i.tarjeta_lote : ''}` }}</span></td>
              <td class="pr-3">{{ origenTxt[i.origen] }}<span class="num block text-xs text-muted">{{ i.referencia }}</span></td>
              <td class="pr-3">{{ i.cliente }}</td>
              <td class="num pr-3 text-xs">{{ i.cuenta_numero || '' }}<span v-if="i.cuenta_alias" class="block text-muted">{{ i.cuenta_alias }}</span></td>
              <td class="num pr-3 text-right">{{ fmtMoney(i.monto) }}</td>
              <td class="pr-3"><span class="badge" :class="revClase[i.revision]">{{ i.revision }}</span><span v-if="i.conciliado_at" class="badge ml-1 bg-ok-tint text-ok-ink">Conciliado</span><span v-if="i.nota" class="block max-w-[200px] text-xs text-muted">{{ i.nota }}</span></td>
              <td class="pr-3 whitespace-nowrap">
                <button v-if="i.tiene_comprobante" type="button" class="btn-ghost h-8 px-2" @click="verComprobantePago(i.origen, i.origen_id)">Ver</button>
                <label v-if="i.clase === 'DOCUMENTO'" class="btn-ghost h-8 cursor-pointer px-2">{{ i.tiene_comprobante ? 'Cambiar' : 'Subir' }}<input type="file" accept="image/jpeg,image/png,image/webp,application/pdf" class="sr-only" @change="subir(i, $event)" /></label>
              </td>
            </tr>
          </tbody>
        </table>
        <div class="mt-3 flex items-center justify-between text-sm text-muted">
          <span>{{ data.total }} comprobante(s)</span>
          <span class="flex items-center gap-2"><button type="button" class="btn-outline h-8 px-3" :disabled="page <= 1" @click="page--; cargar()">Anterior</button>{{ page }} / {{ paginas }}<button type="button" class="btn-outline h-8 px-3" :disabled="page >= paginas" @click="page++; cargar()">Siguiente</button></span>
        </div>
      </div>
    </div>
  </section>
</template>
