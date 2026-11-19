<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import ProductoBuscador from '../components/ProductoBuscador.vue'
import { api, errorMessage } from '../lib/api'
import { fmtDateTime, fmtMoney, r2 } from '../lib/format'
import { useDialogo } from '../stores/dialogo'
import { useToast } from '../stores/toast'

const route = useRoute()
const router = useRouter()
const toast = useToast()
const dialogo = useDialogo()
const r = ref(null)
const clase = { RESERVADA: 'bg-brand-tint text-brand-deep', EN_CASA: 'bg-ok-tint text-ok-ink', FINALIZADA: 'bg-canvas text-ink-2', CANCELADA: 'bg-bad-tint text-bad-ink' }
const txt = { RESERVADA: 'Reservada', EN_CASA: 'En casa', FINALIZADA: 'Finalizada', CANCELADA: 'Cancelada' }
async function cargar() { try { r.value = (await api.get(`/hotel/reservas/${route.params.id}`)).data } catch (e) { toast.error(errorMessage(e)); router.push('/hotel/reservas') } }
onMounted(cargar)

async function accion(fn, ok) { try { r.value = (await fn()).data; if (ok) toast.ok(ok) } catch (e) { toast.error(errorMessage(e)) } }
const ingreso = () => accion(() => api.post(`/hotel/reservas/${r.value.id}/ingreso`), 'Ingreso registrado: el huésped está en casa.')

const cancelando = ref(false)
const motivo = ref('')
async function cancelar() { await accion(() => api.post(`/hotel/reservas/${r.value.id}/cancelar`, { motivo: motivo.value }), 'Reserva cancelada.'); cancelando.value = false }

// Cargos a la cuenta
const producto = ref(null)
const cantidad = ref(1)
const precio = ref('')
const agregando = ref(false)
const alElegir = (p) => { producto.value = p; precio.value = p ? (Math.round(Number(p.precio) * (1 + Number(p.tarifa) / 100) * 100) / 100).toFixed(2) : '' }
async function cargo() {
  agregando.value = true
  try {
    r.value = (await api.post(`/hotel/reservas/${r.value.id}/cargos`, { producto_id: producto.value.id, cantidad: cantidad.value, precio_unitario: Number(precio.value) })).data
    producto.value = null; cantidad.value = 1; precio.value = ''
    toast.ok('Cargo agregado a la cuenta.')
  } catch (e) { toast.error(errorMessage(e)) } finally { agregando.value = false }
}
async function anularCargo(g) {
  if (!(await dialogo.confirmar(`¿Anular el cargo «${g.descripcion}»?`, { titulo: 'Anular cargo', aceptar: 'Anular', peligro: true }))) return
  await accion(() => api.post(`/hotel/cargos/${g.id}/anular`), 'Cargo anulado.')
}
const totalLinea = (g) => r2(Number(g.cantidad) * Number(g.precio_unitario))
</script>

<template>
  <p v-if="!r" class="text-muted">Cargando…</p>
  <div v-else class="mx-auto flex max-w-4xl flex-col gap-5 pb-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div class="flex items-center gap-3">
        <button type="button" class="btn-ghost h-10 px-3" @click="router.push('/hotel')">← Hotel</button>
        <h1 class="text-xl font-bold">Reserva <span class="num">{{ r.numero }}</span></h1>
        <span class="badge" :class="clase[r.estado]">{{ txt[r.estado] }}</span>
      </div>
      <div class="flex flex-wrap gap-2">
        <button v-if="r.estado === 'RESERVADA'" type="button" class="btn-primary" @click="ingreso">Registrar ingreso</button>
        <button v-if="r.estado === 'EN_CASA'" type="button" class="btn-primary" @click="router.push(`/hotel/reservas/${r.id}/salida`)">{{ r.venta_id ? 'Registrar salida' : 'Registrar salida y facturar' }}</button>
        <button v-if="!r.venta_id && r.estado !== 'CANCELADA'" type="button" :class="r.estado === 'FINALIZADA' ? 'btn-primary' : 'btn-outline'" @click="router.push({ path: `/hotel/reservas/${r.id}/salida`, query: { solo: '1' } })">Facturar reserva</button>
        <button v-if="['RESERVADA', 'EN_CASA'].includes(r.estado) && !r.venta_id" type="button" class="btn-outline" @click="router.push(`/hotel/reservas/${r.id}/editar`)">Modificar</button>
        <button v-if="r.estado === 'RESERVADA' && !r.venta_id" type="button" class="btn-ghost text-bad-ink" @click="cancelando = !cancelando">Cancelar reserva</button>
      </div>
    </div>

    <section v-if="cancelando" class="card flex flex-wrap items-end gap-3 p-4">
      <div class="min-w-[240px] flex-1"><label for="hr-m" class="label">Motivo de la cancelación</label><input id="hr-m" v-model="motivo" class="input" maxlength="300" /></div>
      <button type="button" class="btn-primary" @click="cancelar">Confirmar cancelación</button>
    </section>

    <section class="card p-4 sm:p-5">
      <dl class="grid gap-3 text-sm sm:grid-cols-2">
        <div><dt class="text-muted">Huésped</dt><dd class="font-medium">{{ r.huesped }}</dd><dd class="num text-xs text-muted">{{ r.identificacion }}<template v-if="r.huesped_telefono"> · {{ r.huesped_telefono }}</template></dd></div>
        <div><dt class="text-muted">Habitación</dt><dd class="font-medium">{{ r.habitacion }} · {{ r.tipo }}</dd><dd class="text-xs text-muted">{{ r.agencia }}<template v-if="r.piso"> · piso {{ r.piso }}</template></dd></div>
        <div><dt class="text-muted">Estancia</dt><dd>{{ r.fecha_entrada }} → {{ r.fecha_salida }} · {{ r.cuenta.noches }} noche(s)</dd><dd class="text-xs text-muted">{{ r.adultos }} adulto(s)<template v-if="Number(r.ninos)"> · {{ r.ninos }} niño(s)</template></dd></div>
        <div><dt class="text-muted">Tarifa por noche</dt><dd class="num">{{ fmtMoney(r.tarifa_noche) }}</dd></div>
        <div v-if="r.checkin_at"><dt class="text-muted">Ingreso</dt><dd>{{ fmtDateTime(r.checkin_at) }}</dd></div>
        <div v-if="r.checkout_at"><dt class="text-muted">Salida</dt><dd>{{ fmtDateTime(r.checkout_at) }}<template v-if="r.factura"> · factura <span class="num">{{ r.factura }}</span></template><template v-else> · <span class="font-medium text-warn-ink">sin facturar</span></template></dd></div>
        <div v-if="Number(r.anticipo) > 0"><dt class="text-muted">Anticipo</dt><dd class="num">{{ fmtMoney(r.anticipo) }}<span class="text-xs text-muted"> · {{ r.anticipo_forma_nombre }}<template v-if="r.anticipo_referencia"> · {{ r.anticipo_referencia }}</template></span></dd></div>
        <div v-if="r.observaciones" class="sm:col-span-2"><dt class="text-muted">Observaciones</dt><dd class="break-words">{{ r.observaciones }}</dd></div>
        <div v-if="r.motivo_cancelacion" class="sm:col-span-2"><dt class="text-muted">Motivo de cancelación</dt><dd>{{ r.motivo_cancelacion }}</dd></div>
      </dl>
    </section>

    <section class="card p-4 sm:p-5">
      <h2 class="text-base font-bold">Cuenta del huésped</h2>
      <ul class="mt-3 divide-y divide-line rounded-ctl border border-line text-sm">
        <li class="flex items-center justify-between gap-3 px-4 py-2.5"><span>{{ r.cuenta.lineas[0].descripcion }}</span><span class="num font-medium">{{ fmtMoney(r.cuenta.lineas[0].total) }}</span></li>
        <li v-for="g in r.cargos" :key="g.id" class="flex flex-wrap items-center justify-between gap-3 px-4 py-2.5" :class="g.estado === 'ANULADO' ? 'text-muted line-through' : ''">
          <span>{{ g.descripcion }} <span class="text-xs text-muted">× {{ Number(g.cantidad) }} · {{ fmtMoney(g.precio_unitario) }} · {{ g.fecha }}</span></span>
          <span class="flex items-center gap-2"><span class="num font-medium">{{ fmtMoney(totalLinea(g)) }}</span><button v-if="r.estado === 'EN_CASA' && g.estado === 'ACTIVO'" type="button" class="btn-ghost h-8 px-2 text-bad-ink no-underline" @click="anularCargo(g)">Anular</button></span>
        </li>
      </ul>
      <dl class="ml-auto mt-3 grid max-w-xs grid-cols-2 gap-1.5 text-sm">
        <dt class="font-semibold">Total (con IVA)</dt><dd class="num text-right text-lg font-medium">{{ fmtMoney(r.cuenta.total) }}</dd>
        <template v-if="r.cuenta.anticipo > 0"><dt class="text-muted">Anticipo</dt><dd class="num text-right">−{{ fmtMoney(r.cuenta.anticipo) }}</dd><dt class="text-muted">Por cobrar</dt><dd class="num text-right">{{ fmtMoney(r.cuenta.por_cobrar) }}</dd></template>
      </dl>

      <div v-if="r.estado === 'EN_CASA' && !r.venta_id" class="mt-4 rounded-ctl border border-line p-3">
        <h3 class="text-sm font-semibold">Agregar consumo o servicio</h3>
        <div class="mt-2 grid gap-3 sm:grid-cols-[1fr_90px_120px_auto] sm:items-end">
          <div><span class="label">Producto o servicio</span><ProductoBuscador id="hr-prod" :model-value="producto" @update:model-value="alElegir" /></div>
          <div><label for="hr-c" class="label">Cantidad</label><input id="hr-c" v-model.number="cantidad" type="number" min="0.0001" step="any" class="input num" /></div>
          <div><label for="hr-p" class="label">Precio (con IVA)</label><input id="hr-p" v-model="precio" type="number" min="0" step="0.01" class="input num text-right" /></div>
          <button type="button" class="btn-outline h-11" :disabled="!producto || !(cantidad > 0) || !(Number(precio) > 0) || agregando" @click="cargo">Agregar</button>
        </div>
        <p class="mt-2 text-xs text-muted">Se factura junto con el hospedaje al registrar la salida. Si el producto controla stock, se descuenta de la agencia al facturar.</p>
      </div>
    </section>
  </div>
</template>
