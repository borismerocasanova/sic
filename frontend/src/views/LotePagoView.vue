<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, errorMessage } from '../lib/api'
import { imprimirCheques } from '../lib/cheques'
import { ESTADOS } from '../lib/comprobantesBanco'
import { fmtDateTime, fmtMoney } from '../lib/format'
import { useDialogo } from '../stores/dialogo'
import { useToast } from '../stores/toast'

const route = useRoute()
const router = useRouter()
const toast = useToast()
const dialogo = useDialogo()
const l = ref(null)
const id = computed(() => Number(route.params.id))
const estados = { BORRADOR: ['En preparación', 'bg-warn-tint text-warn-ink'], PAGADO: ['Pagado', 'bg-ok-tint text-ok-ink'], ANULADO: ['Descartado', 'bg-bad-tint text-bad-ink'] }
const hoy = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10)
const borrador = computed(() => l.value?.estado === 'BORRADOR')
const idsCheques = computed(() => (l.value?.egresos ?? []).filter((e) => e.cheque_id && e.estado !== 'ANULADO').map((e) => e.cheque_id))
const hayTransferencias = computed(() => (l.value?.egresos ?? []).some((e) => e.forma_pago_codigo !== 'CH' && e.estado !== 'ANULADO'))
async function cargar() { try { l.value = (await api.get(`/contabilidad/lotes/${id.value}`)).data } catch (e) { toast.error(errorMessage(e)) } }
onMounted(cargar)

async function accion(fn, ok) { try { l.value = (await fn()).data; if (ok) toast.ok(ok) } catch (e) { toast.error(errorMessage(e)) } }
const quitar = (e) => accion(() => api.post(`/contabilidad/lotes/${id.value}/quitar/${e.id}`), `${e.numero} salió del pago grupal y queda pendiente.`)

// Agregar egresos pendientes de la misma cuenta
const disponibles = ref(null)
async function verDisponibles() {
  const { data } = await api.get('/contabilidad/comprobantes', { params: { tipo: 'EGRESO', estado: 'PENDIENTE', sin_lote: 1, cuenta_bancaria_id: l.value.cuenta_bancaria_id, limit: 100 } })
  disponibles.value = data.items.map((x) => ({ ...x, sel: false }))
}
async function agregar() {
  const ids = disponibles.value.filter((x) => x.sel).map((x) => x.id)
  if (!ids.length) return
  await accion(() => api.post(`/contabilidad/lotes/${id.value}/agregar`, { comprobante_ids: ids }), 'Egresos agregados.')
  disponibles.value = null
}

async function descargar() {
  try {
    const { data } = await api.get(`/contabilidad/lotes/${id.value}/csv`, { responseType: 'blob' })
    const a = document.createElement('a'); a.href = URL.createObjectURL(data); a.download = `${l.value.numero}.csv`; a.click(); URL.revokeObjectURL(a.href)
  } catch (e) { toast.error(errorMessage(e)) }
}

const pago = ref(null)
async function pagar() {
  if (!(await dialogo.confirmar(`Se confirmará el pago de ${l.value.egresos.length} egreso(s) por ${fmtMoney(l.value.total)}: se rebajarán las cuentas por pagar y se generará el asiento. Después el pago grupal ya no se puede modificar.`, { titulo: 'Confirmar pago grupal', aceptar: 'Confirmar pago' }))) return
  await accion(() => api.post(`/contabilidad/lotes/${id.value}/pagar`, pago.value), 'Pago grupal confirmado.')
  pago.value = null
}
async function descartar() {
  const motivo = await dialogo.pedirTexto('Los egresos volverán a quedar pendientes y libres para otro pago.', { titulo: `Descartar ${l.value.numero}`, etiqueta: 'Motivo', aceptar: 'Descartar pago grupal', peligro: true })
  if (!motivo) return
  await accion(() => api.post(`/contabilidad/lotes/${id.value}/descartar`, { motivo }), 'Pago grupal descartado.')
}
</script>

<template>
  <p v-if="!l" class="text-muted">Cargando…</p>
  <div v-else class="mx-auto flex max-w-4xl flex-col gap-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div class="flex flex-wrap items-center gap-3">
        <button type="button" class="btn-ghost h-10 px-3" @click="router.push('/contabilidad/pagos-grupales')">← Pagos grupales</button>
        <h1 class="text-xl font-bold">Pago grupal <span class="num">{{ l.numero }}</span></h1>
        <span class="badge" :class="estados[l.estado][1]">{{ estados[l.estado][0] }}</span>
      </div>
      <div class="flex flex-wrap gap-2">
        <button v-if="idsCheques.length" data-atajo="imprimir" type="button" class="btn-outline" @click="imprimirCheques(idsCheques, toast)">Imprimir cheques ({{ idsCheques.length }})</button>
        <button v-if="hayTransferencias" type="button" class="btn-outline" @click="descargar" :title="idsCheques.length ? 'No incluye los egresos con cheque' : undefined">Descargar CSV</button>
        <button v-if="borrador && l.egresos.length" type="button" class="btn-primary" @click="pago = pago ? null : { fecha: hoy, referencia: '' }">Confirmar pago…</button>
        <button v-if="borrador" type="button" class="btn-outline text-bad-ink" @click="descartar">Descartar</button>
      </div>
    </div>

    <form v-if="pago" class="card flex flex-wrap items-end gap-3 p-4" @submit.prevent="pagar">
      <div><label for="lp-f" class="label">Fecha del pago</label><input id="lp-f" v-model="pago.fecha" type="date" :max="hoy" class="input" /></div>
      <div class="min-w-[220px] flex-1"><label for="lp-r" class="label">N.º de la transferencia o del débito <span class="font-normal text-muted">(opcional)</span></label><input id="lp-r" v-model="pago.referencia" class="input num" maxlength="100" /></div>
      <button type="submit" class="btn-primary">Confirmar</button><button type="button" class="btn-ghost" @click="pago = null">Cancelar</button>
    </form>

    <p v-if="l.estado === 'ANULADO'" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm text-bad-ink" role="status"><b>Descartado</b> · {{ l.motivo_anulacion }}</p>

    <section class="card p-4 sm:p-5">
      <dl class="grid gap-3 text-sm sm:grid-cols-2">
        <div><dt class="text-muted">Cuenta bancaria</dt><dd class="font-medium">{{ l.cuenta_bancaria }}</dd></div>
        <div><dt class="text-muted">Total vigente</dt><dd class="num text-lg font-bold">{{ fmtMoney(l.total) }}</dd></div>
        <div v-if="l.fecha"><dt class="text-muted">Fecha de pago</dt><dd class="num">{{ l.fecha }} · {{ l.pagado_por_nombre }} · {{ fmtDateTime(l.pagado_at) }}</dd></div>
        <div v-if="l.referencia"><dt class="text-muted">Referencia</dt><dd class="num">{{ l.referencia }}</dd></div>
        <div><dt class="text-muted">Creado por</dt><dd>{{ l.usuario }} · {{ fmtDateTime(l.created_at) }}</dd></div>
        <div v-if="l.asiento"><dt class="text-muted">Asiento contable</dt><dd><RouterLink :to="`/contabilidad/asientos/${l.asiento.id}`" class="num text-brand underline">{{ l.asiento.numero }}</RouterLink></dd></div>
      </dl>
      <div class="mt-4 overflow-x-auto">
        <table class="w-full min-w-[560px] border-collapse text-sm">
          <thead class="bg-canvas"><tr><th class="th">Egreso</th><th class="th">Beneficiario</th><th class="th">Concepto</th><th class="th text-right">Valor</th><th class="th">Estado</th><th v-if="borrador" class="th"><span class="sr-only">Quitar</span></th></tr></thead>
          <tbody>
            <tr v-if="!l.egresos.length"><td colspan="6" class="td py-6 text-center text-muted">Sin egresos.</td></tr>
            <tr v-for="e in l.egresos" :key="e.id">
              <td class="td num font-medium"><RouterLink :to="`/contabilidad/comprobantes/${e.id}`" class="text-brand underline">{{ e.numero }}</RouterLink></td><td class="td">{{ e.beneficiario || '—' }}</td><td class="td">{{ e.concepto }}<div v-if="e.cheque_id" class="text-xs"><button type="button" class="cursor-pointer text-brand underline" @click="imprimirCheques([e.cheque_id], toast)">Cheque <span class="num">{{ e.cheque_numero }}</span> · imprimir</button></div></td>
              <td class="td num text-right" :class="e.estado === 'ANULADO' ? 'text-muted line-through' : ''">{{ fmtMoney(e.total) }}</td>
              <td class="td"><span class="badge" :class="ESTADOS[e.estado][1]">{{ ESTADOS[e.estado][0] }}</span></td>
              <td v-if="borrador" class="td text-right"><button type="button" class="btn-ghost h-8 px-2 text-bad-ink" @click="quitar(e)">Quitar</button></td>
            </tr>
          </tbody>
        </table>
      </div>
      <div v-if="borrador" class="mt-3">
        <button v-if="!disponibles" type="button" class="btn-outline" @click="verDisponibles">Agregar egresos pendientes…</button>
        <div v-else class="rounded-ctl border border-line p-3">
          <p v-if="!disponibles.length" class="text-sm text-muted">No hay más egresos pendientes de esta cuenta.</p>
          <ul v-else class="divide-y divide-line text-sm">
            <li v-for="x in disponibles" :key="x.id" class="flex items-center gap-3 py-2"><input v-model="x.sel" type="checkbox" class="size-[18px] accent-brand" :aria-label="`Agregar ${x.numero}`" /><span class="num font-medium">{{ x.numero }}</span><span class="min-w-0 flex-1 truncate">{{ x.beneficiario || x.concepto }}</span><span class="num">{{ fmtMoney(x.total) }}</span></li>
          </ul>
          <div class="mt-2 flex gap-2"><button v-if="disponibles.length" type="button" class="btn-primary h-9" @click="agregar">Agregar seleccionados</button><button type="button" class="btn-ghost h-9" @click="disponibles = null">Cerrar</button></div>
        </div>
      </div>
    </section>
  </div>
</template>
