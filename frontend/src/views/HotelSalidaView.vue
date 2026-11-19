<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import PagosEditor from '../components/PagosEditor.vue'
import { api, errorMessage } from '../lib/api'
import { fmtMoney, r2 } from '../lib/format'
import { hoy, nuevoPago, pagoCompleto, pagoPayload, sumaPagos } from '../lib/pagos'
import { useToast } from '../stores/toast'

const route = useRoute()
const router = useRouter()
const toast = useToast()
const volver = () => router.push(`/hotel/reservas/${route.params.id}`)
const r = ref(null)
const cat = ref({ formas_pago: [], entidades_financieras: [], cuentas_empresa: [], tipos_tarjeta: [] })
const salida = ref('')
const pagos = ref([])
const vendedor = ref('')
const observaciones = ref('')
const error = ref('')
const enviando = ref(false)
const facturar_ = ref(true) // opcional: se puede cerrar la estancia sin factura y facturar después
const soloFactura = computed(() => !!r.value && !r.value.venta_id && (r.value.estado === 'FINALIZADA' || route.query.solo === '1')) // facturar sin registrar ingreso ni salida
const yaFacturada = computed(() => !!r.value?.venta_id)
const conFactura = computed(() => soloFactura.value || (facturar_.value && !yaFacturada.value))

const noches = computed(() => !r.value ? 1 : Math.max(1, Math.round((new Date(`${salida.value}T12:00:00`) - new Date(`${r.value.fecha_entrada}T12:00:00`)) / 86400000)))
const cargos = computed(() => (r.value?.cargos ?? []).filter((g) => g.estado === 'ACTIVO'))
const hospedaje = computed(() => r2(noches.value * Number(r.value?.tarifa_noche ?? 0)))
const total = computed(() => r2(hospedaje.value + cargos.value.reduce((s, g) => s + Number(g.cantidad) * Number(g.precio_unitario), 0)))
const faltante = computed(() => r2(total.value - sumaPagos(pagos.value)))
const modoEmpleado = computed(() => cat.value.vendedor_modo === 'EMPLEADO')
const listo = computed(() => !!r.value && salida.value > r.value.fecha_entrada && (!conFactura.value || (total.value > 0 && faltante.value <= 0.004 && pagos.value.every((p) => !(Number(p.monto) > 0) || pagoCompleto(p, cat.value)) && (!modoEmpleado.value || !!vendedor.value))))

function armarPagos() {
  const a = Number(r.value.anticipo) || 0
  if (a > 0) {
    const p = nuevoPago(cat.value, r.value.anticipo_forma || '01', Math.min(a, total.value).toFixed(2))
    if (r.value.anticipo_referencia && p.doc) p.doc.numero = r.value.anticipo_referencia
    pagos.value = [p]
    if (total.value - a > 0.004) pagos.value.push(nuevoPago(cat.value, '01', r2(total.value - a).toFixed(2)))
  } else pagos.value = [nuevoPago(cat.value, '01', total.value.toFixed(2))]
}
// Si cambia la fecha de salida, el total cambia: se vuelve a proponer el cobro
watch(total, () => { if (r.value && pagos.value.length <= 2) armarPagos() })

onMounted(async () => {
  try {
    ;[cat.value, r.value] = (await Promise.all([api.get('/catalogos'), api.get(`/hotel/reservas/${route.params.id}`)])).map((x) => x.data)
  } catch (e) { toast.error(errorMessage(e)); return router.push('/hotel/reservas') }
  if (soloFactura.value && ['RESERVADA', 'EN_CASA', 'FINALIZADA'].includes(r.value.estado)) salida.value = r.value.fecha_salida
  else if (r.value.estado === 'EN_CASA') salida.value = hoy() > r.value.fecha_entrada ? hoy() : r.value.fecha_salida
  else { toast.error('Solo se registra la salida de un huésped que está en casa.'); return volver() }
  const mi = cat.value.mi_vendedor?.empleado_id
  if (modoEmpleado.value && mi && cat.value.vendedores?.some((v) => v.id === mi)) vendedor.value = mi
  armarPagos()
})

async function enviar() {
  error.value = ''
  enviando.value = true
  try {
    const { data } = await api.post(`/hotel/reservas/${r.value.id}/${soloFactura.value ? 'facturar' : 'salida'}`, {
      facturar: conFactura.value, fecha_salida: salida.value, observaciones: observaciones.value.trim() || undefined, vendedor_empleado_id: vendedor.value || undefined,
      pagos: pagos.value.filter((p) => Number(p.monto) > 0).map((p) => ({ ...pagoPayload(p, cat.value), total: Number(p.monto) })),
    })
    toast.ok(!conFactura.value && yaFacturada.value ? 'Salida registrada.' : data.facturada ? `${soloFactura.value ? 'Reserva facturada' : 'Salida registrada'}. Factura ${data.numero} emitida.${data.vuelto > 0 ? ` Vuelto: ${fmtMoney(data.vuelto)}.` : ''}` : 'Salida registrada sin factura. Puede facturarla después desde la reserva.')
    router.push(`/hotel/reservas/${r.value.id}`)
  } catch (e) { error.value = errorMessage(e) } finally { enviando.value = false }
}
</script>

<template>
  <p v-if="!r" class="text-muted">Cargando…</p>
  <div v-else class="mx-auto flex max-w-3xl flex-col gap-5 pb-6">
    <div class="flex items-center gap-3">
      <button type="button" class="btn-ghost h-10 px-3" @click="volver">← Reserva</button>
      <h1 class="text-xl font-bold">{{ soloFactura ? 'Facturar reserva' : yaFacturada ? 'Salida' : 'Salida y facturación' }} · <span class="num">{{ r.numero }}</span></h1>
    </div>

    <section class="card p-4 sm:p-5">
      <p class="text-sm text-ink-2">Huésped <b>{{ r.huesped }}</b> · hab. <b>{{ r.habitacion }}</b> · entró el {{ r.fecha_entrada }}</p>
      <div class="mt-3 max-w-[200px]"><label for="hs-f" class="label">Fecha de salida</label><input id="hs-f" v-model="salida" type="date" :min="r.fecha_entrada" :disabled="soloFactura" class="input" /></div>
      <ul class="mt-4 divide-y divide-line rounded-ctl border border-line text-sm">
        <li class="flex items-center justify-between gap-3 px-4 py-2.5"><span>Hospedaje · {{ noches }} noche(s) × {{ fmtMoney(r.tarifa_noche) }}</span><span class="num font-medium">{{ fmtMoney(hospedaje) }}</span></li>
        <li v-for="g in cargos" :key="g.id" class="flex items-center justify-between gap-3 px-4 py-2.5"><span>{{ g.descripcion }} <span class="text-xs text-muted">× {{ Number(g.cantidad) }}</span></span><span class="num font-medium">{{ fmtMoney(Number(g.cantidad) * Number(g.precio_unitario)) }}</span></li>
      </ul>
      <dl class="ml-auto mt-3 grid max-w-xs grid-cols-2 gap-1.5 text-sm">
        <dt class="font-semibold">Total a facturar</dt><dd class="num text-right text-xl font-medium">{{ fmtMoney(total) }}</dd>
        <template v-if="Number(r.anticipo) > 0"><dt class="text-muted">Anticipo recibido</dt><dd class="num text-right">{{ fmtMoney(r.anticipo) }}</dd></template>
      </dl>
    </section>

    <section v-if="!soloFactura && yaFacturada" class="card p-4 sm:p-5"><p class="text-sm">Esta reserva ya está facturada (<b class="num">{{ r.factura }}</b>): solo se registra la salida.</p></section>
    <section v-else-if="!soloFactura" class="card p-4 sm:p-5">
      <label class="flex cursor-pointer items-start gap-3"><input v-model="facturar_" type="checkbox" class="mt-1 size-5" />
        <span><b>Emitir factura ahora</b><span class="block text-sm text-muted">Si lo desactiva, solo se registra la salida (la habitación pasa a limpieza) y la reserva queda pendiente de facturar.</span></span></label>
    </section>

    <section v-if="conFactura" class="card p-4 sm:p-5">
      <h2 class="text-base font-bold">Cobro</h2>
      <p v-if="Number(r.anticipo) > 0" class="mt-1 text-xs text-muted">Se propone el anticipo como primer pago; complete sus datos si la forma lo requiere (transferencia, tarjeta…).</p>
      <div class="mt-3"><PagosEditor :pagos="pagos" :cat="cat" prefijo="hs" /></div>
      <p class="mt-2 text-sm" :class="faltante > 0.004 ? 'font-medium text-bad-ink' : 'text-muted'">{{ faltante > 0.004 ? `Falta cobrar ${fmtMoney(faltante)}` : faltante < -0.004 ? `Vuelto ${fmtMoney(-faltante)}` : 'Cobro completo' }}</p>
      <div v-if="modoEmpleado" class="mt-4 max-w-sm"><label for="hs-v" class="label">Vendedor <span class="text-bad-ink" aria-hidden="true">*</span></label>
        <select id="hs-v" v-model="vendedor" class="input"><option value="">Seleccione el vendedor…</option><option v-for="v in cat.vendedores" :key="v.id" :value="v.id">{{ v.nombre }}</option></select></div>
      <div class="mt-4"><label for="hs-o" class="label">Observación <span class="font-normal text-muted">(opcional)</span></label><input id="hs-o" v-model="observaciones" class="input" maxlength="200" /></div>
      <p v-if="error" class="mt-3 rounded-ctl bg-bad-tint px-3 py-2 text-sm font-medium text-bad-ink" role="alert">{{ error }}</p>
    </section>
    <div class="flex flex-wrap justify-end gap-2">
      <button type="button" class="btn-outline" @click="volver">Cancelar</button>
      <button type="button" class="btn-primary" :disabled="!listo || enviando" @click="enviar">{{ enviando ? 'Procesando…' : soloFactura ? 'Emitir factura' : yaFacturada ? 'Registrar salida' : conFactura ? 'Registrar salida y emitir factura' : 'Registrar salida sin factura' }}</button>
    </div>
  </div>
</template>
