<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, errorMessage } from '../lib/api'
import { imprimirReciboAbono, verComprobanteAbono } from '../lib/documentos'
import { fmtDateTime, fmtMoney } from '../lib/format'
import { useAuth } from '../stores/auth'
import { useDialogo } from '../stores/dialogo'
import { useToast } from '../stores/toast'

const route = useRoute()
const router = useRouter()
const toast = useToast()
const dialogo = useDialogo()
const auth = useAuth()
const supervisa = computed(() => auth.can('admin', 'supervisor'))
const estados = { ACTIVO: ['Activo', 'bg-brand-tint text-brand-deep'], COMPLETADO: ['Completado', 'bg-ok-tint text-ok-ink'], CANCELADO: ['Cancelado', 'bg-bad-tint text-bad-ink'] }

const detalle = ref(null)
async function recargar() {
  try { detalle.value = (await api.get(`/planes/${route.params.id}`)).data } catch (e) { toast.error(errorMessage(e)); router.push('/planes') }
}
onMounted(recargar)
async function anularAbono(m) {
  if (!(await dialogo.confirmar(`¿Anular el abono de ${fmtMoney(m.monto)}? Dejará de contar en el acumulado y en la caja.`, { titulo: 'Anular abono', aceptar: 'Anular abono', peligro: true }))) return
  try { await api.post(`/planes/${detalle.value.id}/abonos/${m.id}/anular`); toast.ok('Abono anulado.'); await recargar() } catch (e) { toast.error(errorMessage(e)) }
}
const listaD = (d) => Math.round(Number(d.precio_unitario) * (1 + Number(d.tarifa) / 100) * 100) / 100 // precio de lista con IVA
const pvpD = (d) => Math.round(listaD(d) * (1 - Number(d.descuento_pct || 0) / 100) * 100) / 100
</script>

<template>
  <p v-if="!detalle" class="text-muted">Cargando…</p>
  <div v-else class="mx-auto flex max-w-4xl flex-col gap-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div class="flex items-center gap-3">
        <button type="button" class="btn-ghost h-10 px-3" @click="router.push('/planes')">← Planes</button>
        <h1 class="text-xl font-bold">Plan <span class="num">{{ detalle.numero }}</span></h1>
        <span class="badge" :class="estados[detalle.estado][1]">{{ estados[detalle.estado][0] }}</span>
      </div>
      <div v-if="detalle.estado === 'ACTIVO'" class="flex flex-wrap gap-2">
        <button type="button" class="btn-outline" @click="router.push(`/planes/${detalle.id}/abono`)">Registrar abono</button>
        <button type="button" class="btn-primary" :disabled="detalle.disponible <= 0.004" :title="detalle.disponible <= 0.004 ? 'No hay saldo disponible: registre un abono' : ''" @click="router.push(`/planes/${detalle.id}/facturar`)">Facturar productos…</button>
      </div>
    </div>
    <section class="card p-4 sm:p-5">
    <dl class="grid gap-3 text-sm sm:grid-cols-2">
      <div><dt class="text-muted">Cliente</dt><dd class="font-medium">{{ detalle.cliente }}</dd><dd class="num text-xs text-muted">{{ detalle.identificacion }}</dd></div>
      <div><dt class="text-muted">Creado</dt><dd>{{ fmtDateTime(detalle.fecha) }} · {{ detalle.usuario }}</dd></div>
      <div><dt class="text-muted">Vendedor</dt><dd class="font-medium">{{ detalle.vendedor || '—' }}</dd></div>
      <div v-if="detalle.observaciones" class="sm:col-span-2"><dt class="text-muted">Observaciones</dt><dd class="break-words">{{ detalle.observaciones }}</dd></div>
      <div v-if="detalle.motivo_cancelacion" class="sm:col-span-2"><dt class="text-muted">Motivo de cancelación</dt><dd>{{ detalle.motivo_cancelacion }}</dd></div>
    </dl>

    <h3 class="mt-5 text-sm font-semibold">Productos del plan</h3>
    <div class="mt-2 overflow-x-auto">
      <table class="w-full min-w-[760px] border-collapse text-sm">
        <thead class="bg-canvas"><tr><th class="th">Producto</th><th class="th text-right">Cantidad</th><th class="th text-right">Retirado</th><th class="th text-right">Precio de lista</th><th class="th text-right">Descuento</th><th class="th text-right">PVP acordado</th><th class="th text-right">PVP actual</th></tr></thead>
        <tbody><tr v-for="d in detalle.detalles" :key="d.id">
          <td class="td"><span class="num text-xs text-muted">{{ d.codigo }}</span> {{ d.descripcion }}</td><td class="td num text-right">{{ Number(d.cantidad) }}</td><td class="td num text-right" :class="Number(d.retirado) >= Number(d.cantidad) ? 'font-medium text-ok-ink' : ''">{{ Number(d.retirado) }}</td>
          <td class="td num text-right">{{ fmtMoney(listaD(d)) }}</td>
          <td class="td num text-right"><template v-if="Number(d.descuento_pct) > 0"><span class="font-medium text-brand-deep">−{{ Number(d.descuento_pct).toFixed(2) }}%</span><div class="text-xs text-muted">−{{ fmtMoney((listaD(d) - pvpD(d)) * Number(d.cantidad)) }}</div></template><span v-else class="text-muted">—</span></td>
          <td class="td num text-right">{{ fmtMoney(pvpD(d)) }}</td><td class="td num text-right">{{ fmtMoney(Number(d.precio_actual) * (1 + Number(d.tarifa_actual) / 100)) }}</td>
        </tr></tbody>
      </table>
    </div>
    <p class="mt-1 text-xs text-muted">{{ detalle.precio_congelado == 1 ? 'Al facturar se respeta el precio acordado.' : 'Al facturar se usa el precio vigente.' }} El cliente puede retirar productos en varias facturas, descontando de lo abonado.</p>

    <dl class="mt-4 ml-auto grid max-w-xs grid-cols-2 gap-1.5 text-sm">
      <dt class="text-muted">Valor de los productos</dt><dd class="num text-right">{{ fmtMoney(detalle.total_referencial) }}</dd>
      <dt class="text-muted">Total abonado</dt><dd class="num text-right">{{ fmtMoney(detalle.acumulado) }}</dd>
      <dt class="text-muted">Usado en facturas</dt><dd class="num text-right">{{ fmtMoney(detalle.aplicado) }}</dd>
      <dt class="font-semibold">Saldo disponible</dt><dd class="num text-right text-lg font-medium">{{ fmtMoney(detalle.disponible) }}</dd>
      <template v-if="detalle.estado === 'ACTIVO'"><dt class="text-muted">Falta por abonar (referencial)</dt><dd class="num text-right">{{ fmtMoney(detalle.pendiente_referencial) }}</dd></template>
    </dl>

    <h3 class="mt-5 text-sm font-semibold">Facturas del plan</h3>
    <ul class="mt-2 divide-y divide-line rounded-ctl border border-line text-sm">
      <li v-if="!detalle.facturas.length" class="px-4 py-4 text-center text-muted">Aún no se ha facturado nada contra este plan.</li>
      <li v-for="f in detalle.facturas" :key="f.id" class="flex flex-wrap items-center justify-between gap-3 px-4 py-3" :class="f.estado === 'ANULADA' ? 'opacity-50' : ''">
        <div><span class="num font-medium">{{ f.numero }}</span><span v-if="f.estado === 'ANULADA'" class="badge ml-2 bg-bad-tint text-bad-ink">Anulada</span><div class="text-[13px] text-ink-2">{{ fmtDateTime(f.fecha_emision) }} · {{ fmtMoney(f.pagado_con_plan) }} descontados del plan<template v-if="Number(f.importe_total) - Number(f.pagado_con_plan) > 0.004"> · {{ fmtMoney(Number(f.importe_total) - Number(f.pagado_con_plan)) }} cobrados al retirar</template></div></div>
        <span class="num font-medium">{{ fmtMoney(f.importe_total) }}</span>
      </li>
    </ul>

    <h3 class="mt-5 text-sm font-semibold">Abonos</h3>
    <ul class="mt-2 divide-y divide-line rounded-ctl border border-line text-sm">
      <li v-if="!detalle.movimientos.length" class="px-4 py-4 text-center text-muted">Aún no hay abonos.</li>
      <li v-for="m in detalle.movimientos" :key="m.id" class="flex flex-wrap items-center justify-between gap-3 px-4 py-3" :class="m.estado === 'ANULADO' ? 'opacity-50' : ''">
        <div class="min-w-0">
          <div class="font-medium"><span :class="m.estado === 'ANULADO' ? 'line-through' : ''">{{ m.tipo === 'ABONO' ? 'Abono' : 'Devolución' }} · {{ m.forma }}</span><span v-if="m.estado === 'ANULADO'" class="badge ml-2 bg-bad-tint text-bad-ink">Anulado</span></div>
          <div class="text-[13px] text-ink-2">{{ fmtDateTime(m.fecha) }} · {{ m.usuario }}<template v-if="m.numero_documento"> · {{ ({ DEPOSITO: 'Depósito', CHEQUE: 'Cheque' })[m.tipo_documento] ?? 'Transferencia' }} N° <span class="num">{{ m.numero_documento }}</span></template><template v-if="m.tarjeta_tipo"> · {{ m.tarjeta_tipo }}</template><template v-if="m.observaciones"> · {{ m.observaciones }}</template></div>
        </div>
        <div class="flex items-center gap-2">
          <span class="num font-medium" :class="m.tipo === 'DEVOLUCION' ? 'text-bad-ink' : ''">{{ m.tipo === 'DEVOLUCION' ? '−' : '' }}{{ fmtMoney(m.monto) }}</span>
          <button v-if="m.estado !== 'ANULADO'" type="button" class="btn-outline h-9 px-3" @click="imprimirReciboAbono(detalle.id, m.id)">Recibo</button>
          <button v-if="m.tiene_comprobante == 1" type="button" class="btn-outline h-9 px-3" @click="verComprobanteAbono(detalle.id, m.id)">Comprobante</button>
          <button v-if="supervisa && detalle.estado === 'ACTIVO' && m.tipo === 'ABONO' && m.estado === 'REGISTRADO'" type="button" class="btn-ghost h-9 px-3 text-bad-ink" @click="anularAbono(m)">Anular</button>
        </div>
      </li>
    </ul>

    </section>
  </div>
</template>
