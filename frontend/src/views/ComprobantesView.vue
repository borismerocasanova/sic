<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { fmtMoney } from '../lib/format'
import { useToast } from '../stores/toast'
import { useDialogo } from '../stores/dialogo'

const toast = useToast()
const dialogo = useDialogo()
const items = ref([])
const total = ref(0)
const page = ref(1)
const limit = 20
const q = ref('')
const estado = ref('pendientes')
const resumen = ref({})
const firma = ref(true)
const enviando = ref(new Set()) // ids en proceso
const lote = ref(false)
const avance = ref('')

async function cargar() {
  const { data } = await api.get('/comprobantes', { params: { page: page.value, limit, q: q.value || undefined, estado: estado.value } })
  items.value = data.items
  total.value = data.total
  resumen.value = data.resumen
  firma.value = data.firma
}
onMounted(cargar)
let t
watch([q, estado], () => { page.value = 1; clearTimeout(t); t = setTimeout(cargar, 300) })
watch(page, cargar)

const pendientes = computed(() => ['PENDIENTE', 'FIRMADO', 'RECIBIDO', 'ERROR', 'DEVUELTO', 'NO_AUTORIZADO'].reduce((n, k) => n + (resumen.value[k] || 0), 0))
const porEnviar = computed(() => ['PENDIENTE', 'FIRMADO', 'RECIBIDO', 'ERROR', 'DEVUELTO'].reduce((n, k) => n + (resumen.value[k] || 0), 0))

const etiquetas = {
  PENDIENTE: ['Por enviar', 'bg-warn-tint text-warn-ink'], FIRMADO: ['Firmado', 'bg-warn-tint text-warn-ink'], RECIBIDO: ['En el SRI (sin respuesta)', 'bg-accent-tint text-accent-ink'],
  AUTORIZADO: ['Autorizado', 'bg-ok-tint text-ok-ink'], NO_AUTORIZADO: ['No autorizado', 'bg-bad-tint text-bad-ink'], DEVUELTO: ['Devuelto', 'bg-bad-tint text-bad-ink'], ERROR: ['Error', 'bg-bad-tint text-bad-ink'],
}
const fecha = (d) => new Date(d.replace(' ', 'T')).toLocaleString('es-EC', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' })
const ultimoMensaje = (c) => c.mensajes?.length ? c.mensajes.map((m) => [m.identificador, m.mensaje, m.informacion].filter(Boolean).join(' · ')).join(' | ') : ''

async function enviar(c) {
  enviando.value = new Set(enviando.value).add(c.id)
  try {
    const { data } = await api.post(`/comprobantes/${c.id}/enviar`)
    if (data.estado === 'AUTORIZADO') toast.ok(`Factura ${c.numero} autorizada por el SRI.`)
    else toast.error(data.error || `Factura ${c.numero}: ${etiquetas[data.estado]?.[0] ?? data.estado}.`)
  } catch (e) { toast.error(errorMessage(e)) } finally {
    const s = new Set(enviando.value); s.delete(c.id); enviando.value = s
    cargar()
  }
}
async function enviarTodos() {
  if (!(await dialogo.confirmar('Se firmarán y enviarán al SRI las facturas pendientes, de 10 en 10. ¿Continuar?'))) return
  lote.value = true
  let ok = 0, vuelta = 0
  try {
    for (;;) {
      avance.value = `Enviando… ${ok} autorizadas`
      const { data } = await api.post('/comprobantes/enviar-pendientes')
      ok += data.autorizados
      vuelta++
      // se detiene si ya no avanza (todo lo que queda falla o espera al SRI) para no repetir sin fin
      if (!data.procesados || data.autorizados === 0 || data.quedan === 0 || vuelta >= 30) break
    }
    toast.ok(`${ok} factura(s) autorizada(s) por el SRI.`)
  } catch (e) { toast.error(errorMessage(e)) } finally { lote.value = false; avance.value = ''; cargar() }
}
</script>

<template>
  <section class="card flex flex-col gap-4 p-4 sm:p-5">
    <p v-if="!firma" class="rounded-ctl bg-warn-tint px-4 py-3 text-sm font-medium text-warn-ink" role="alert">Falta registrar una firma electrónica vigente (Empresa y SRI) para poder enviar comprobantes.</p>

    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
      <div class="rounded-ctl bg-canvas p-3"><p class="text-xs text-muted">Pendientes de autorizar</p><p class="num text-2xl font-medium">{{ pendientes }}</p></div>
      <div class="rounded-ctl bg-canvas p-3"><p class="text-xs text-muted">Por enviar / reintentar</p><p class="num text-2xl font-medium">{{ porEnviar }}</p></div>
      <div class="rounded-ctl bg-canvas p-3"><p class="text-xs text-muted">No autorizadas</p><p class="num text-2xl font-medium text-bad-ink">{{ resumen.NO_AUTORIZADO || 0 }}</p></div>
      <div class="rounded-ctl bg-canvas p-3"><p class="text-xs text-muted">Autorizadas</p><p class="num text-2xl font-medium text-ok-ink">{{ resumen.AUTORIZADO || 0 }}</p></div>
    </div>

    <div class="flex flex-wrap items-end gap-3">
      <div class="w-full flex-1 sm:min-w-[240px]"><label for="cp-q" class="label">Buscar</label><input id="cp-q" v-model="q" class="input" placeholder="N° de factura, cliente o cédula/RUC" /></div>
      <div class="w-full sm:w-52"><label for="cp-e" class="label">Estado</label>
        <select id="cp-e" v-model="estado" class="input">
          <option value="pendientes">Pendientes</option><option value="PENDIENTE">Por enviar</option><option value="RECIBIDO">En el SRI sin respuesta</option>
          <option value="DEVUELTO">Devueltas</option><option value="NO_AUTORIZADO">No autorizadas</option><option value="ERROR">Con error</option><option value="AUTORIZADO">Autorizadas</option>
        </select></div>
      <button type="button" class="btn-primary h-11 w-full sm:w-auto" :disabled="lote || !firma || !porEnviar" @click="enviarTodos"><Icon name="download" :size="18" /> {{ lote ? avance : `Enviar pendientes (${porEnviar})` }}</button>
    </div>

    <div class="hidden overflow-x-auto md:block">
      <table class="w-full min-w-[820px] border-collapse text-sm">
        <thead class="bg-canvas"><tr><th class="th">Factura</th><th class="th">Emisión</th><th class="th">Cliente</th><th class="th text-right">Total</th><th class="th">Estado</th><th class="th"><span class="sr-only">Acciones</span></th></tr></thead>
        <tbody>
          <tr v-if="!items.length"><td colspan="6" class="td py-10 text-center text-muted">No hay comprobantes en este estado.</td></tr>
          <tr v-for="c in items" :key="c.id">
            <td class="td num font-medium">{{ c.numero }}<span v-if="c.tipo_comprobante === '04'" class="badge ml-2 bg-accent-tint text-accent-ink">Nota de crédito</span><span v-else-if="c.tipo_comprobante === '07'" class="badge ml-2 bg-brand-tint text-brand-deep">Retención</span><span v-else-if="c.tipo_comprobante === '06'" class="badge ml-2 bg-brand-tint text-brand-deep">Guía</span><div class="text-xs font-normal text-muted">Intentos: {{ c.intentos }}</div></td>
            <td class="td">{{ fecha(c.fecha_emision) }}</td>
            <td class="td font-medium">{{ c.cliente }}<div v-if="ultimoMensaje(c)" class="mt-0.5 max-w-md break-words text-xs font-normal text-bad-ink">{{ ultimoMensaje(c) }}</div></td>
            <td class="td num text-right">{{ fmtMoney(c.importe_total) }}</td>
            <td class="td"><span class="badge" :class="etiquetas[c.estado]?.[1]">{{ etiquetas[c.estado]?.[0] ?? c.estado }}</span></td>
            <td class="td whitespace-nowrap text-right">
              <button v-if="c.estado !== 'AUTORIZADO'" type="button" class="btn-outline h-9 px-3" :disabled="enviando.has(c.id) || !firma" @click="enviar(c)">{{ enviando.has(c.id) ? 'Enviando…' : c.estado === 'RECIBIDO' ? 'Consultar autorización' : 'Enviar al SRI' }}</button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <ul class="flex flex-col gap-3 md:hidden">
      <li v-if="!items.length" class="py-8 text-center text-sm text-muted">No hay comprobantes en este estado.</li>
      <li v-for="c in items" :key="c.id" class="rounded-ctl border border-line p-4">
        <div class="flex items-start justify-between gap-3"><p class="num font-medium">{{ c.numero }}<span v-if="c.tipo_comprobante === '04'" class="badge ml-2 bg-accent-tint text-accent-ink">NC</span><span v-else-if="c.tipo_comprobante === '07'" class="badge ml-2 bg-brand-tint text-brand-deep">RET</span><span v-else-if="c.tipo_comprobante === '06'" class="badge ml-2 bg-brand-tint text-brand-deep">GR</span></p><span class="badge shrink-0" :class="etiquetas[c.estado]?.[1]">{{ etiquetas[c.estado]?.[0] ?? c.estado }}</span></div>
        <p class="break-words text-sm font-semibold">{{ c.cliente }}</p>
        <div class="mt-1 flex justify-between text-sm text-muted"><span>{{ fecha(c.fecha_emision) }}</span><span class="num font-medium text-ink">{{ fmtMoney(c.importe_total) }}</span></div>
        <p v-if="ultimoMensaje(c)" class="mt-2 break-words text-xs text-bad-ink">{{ ultimoMensaje(c) }}</p>
        <button v-if="c.estado !== 'AUTORIZADO'" type="button" class="btn-outline mt-3 h-11 w-full" :disabled="enviando.has(c.id) || !firma" @click="enviar(c)">{{ enviando.has(c.id) ? 'Enviando…' : c.estado === 'RECIBIDO' ? 'Consultar autorización' : 'Enviar al SRI' }}</button>
      </li>
    </ul>

    <div class="flex items-center justify-between text-sm text-muted">
      <span>{{ total }} comprobantes</span>
      <div class="flex gap-2">
        <button type="button" class="btn-outline h-9 px-3" :disabled="page <= 1" @click="page--">Anterior</button>
        <button type="button" class="btn-outline h-9 px-3" :disabled="page * limit >= total" @click="page++">Siguiente</button>
      </div>
    </div>
  </section>
</template>
