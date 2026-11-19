<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import ClienteSelector from '../components/ClienteSelector.vue'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { fmtMoney, r2 } from '../lib/format'
import { hoy } from '../lib/pagos'
import { useToast } from '../stores/toast'

const route = useRoute()
const router = useRouter()
const toast = useToast()
const id = computed(() => (route.params.id ? Number(route.params.id) : null))
const volver = () => router.push(id.value ? `/hotel/reservas/${id.value}` : '/hotel')
const sumar = (f, n) => { const d = new Date(`${f}T12:00:00`); d.setDate(d.getDate() + n); return d.toLocaleDateString('en-CA') }

const cat = ref({ formas_pago: [] })
const reserva = ref(null)
const cliente = ref(null)
const modalCliente = ref(false)
const entrada = ref(typeof route.query.entrada === 'string' ? route.query.entrada : hoy())
const salida = ref(sumar(entrada.value, 1))
const habitacionId = ref(route.query.habitacion ? String(route.query.habitacion) : '')
const tipoId = ref('')
const libres = ref([])
const tipos = ref([])
const adultos = ref(1)
const ninos = ref(0)
const tarifa = ref('')
const tarifaTocada = ref(false)
const anticipo = ref('')
const anticipoForma = ref('01')
const anticipoRef = ref('')
const observaciones = ref('')
const error = ref('')
const guardando = ref(false)
const enCasa = computed(() => reserva.value?.estado === 'EN_CASA')

const noches = computed(() => Math.max(1, Math.round((new Date(`${salida.value}T12:00:00`) - new Date(`${entrada.value}T12:00:00`)) / 86400000)))
const total = computed(() => r2(noches.value * (Number(tarifa.value) || 0)))
const habitacion = computed(() => libres.value.find((h) => String(h.id) === String(habitacionId.value)))

async function buscar() {
  if (!entrada.value || !salida.value || salida.value <= entrada.value) { libres.value = []; return }
  try {
    libres.value = (await api.get('/hotel/disponibilidad', { params: { entrada: entrada.value, salida: salida.value, tipo_id: tipoId.value || undefined, excluir: id.value || undefined } })).data
    if (habitacionId.value && !libres.value.some((h) => String(h.id) === String(habitacionId.value))) habitacionId.value = ''
  } catch (e) { error.value = errorMessage(e) }
}
watch([entrada, salida, tipoId], buscar)
watch(entrada, (n, o) => { if (salida.value <= n) salida.value = sumar(n, 1) })
watch(habitacion, (h) => { if (h && !tarifaTocada.value) tarifa.value = Number(h.tarifa_noche).toFixed(2) })

onMounted(async () => {
  try {
    const [c, t] = await Promise.all([api.get('/catalogos'), api.get('/hotel/tipos', { params: { activos: 1 } })])
    cat.value = c.data
    tipos.value = t.data
    if (id.value) {
      const r = (await api.get(`/hotel/reservas/${id.value}`)).data
      if (!['RESERVADA', 'EN_CASA'].includes(r.estado)) { toast.error('Solo se modifican reservas vigentes.'); return volver() }
      reserva.value = r
      cliente.value = { id: r.cliente_id, razon_social: r.huesped, identificacion: r.identificacion, tipo_identificacion: r.tipo_identificacion }
      entrada.value = r.fecha_entrada; salida.value = r.fecha_salida; habitacionId.value = String(r.habitacion_id)
      adultos.value = Number(r.adultos); ninos.value = Number(r.ninos); tarifa.value = Number(r.tarifa_noche).toFixed(2); tarifaTocada.value = true
      anticipo.value = Number(r.anticipo) > 0 ? Number(r.anticipo).toFixed(2) : ''; anticipoForma.value = r.anticipo_forma || '01'; anticipoRef.value = r.anticipo_referencia ?? ''; observaciones.value = r.observaciones ?? ''
    }
    await buscar()
    if (id.value && reserva.value && !libres.value.some((h) => h.id == reserva.value.habitacion_id)) libres.value.unshift({ id: reserva.value.habitacion_id, numero: reserva.value.habitacion, tipo: reserva.value.tipo, tarifa_noche: reserva.value.tarifa_noche })
  } catch (e) { toast.error(errorMessage(e)); volver() }
})

const listo = computed(() => cliente.value && habitacionId.value && Number(tarifa.value) > 0 && salida.value > entrada.value && (!(Number(anticipo.value) > 0) || anticipoForma.value))
async function guardar() {
  error.value = ''
  guardando.value = true
  try {
    const body = {
      cliente_id: cliente.value.id, habitacion_id: Number(habitacionId.value), fecha_entrada: entrada.value, fecha_salida: salida.value, adultos: adultos.value, ninos: ninos.value,
      tarifa_noche: Number(tarifa.value), anticipo: Number(anticipo.value) || 0, anticipo_forma: Number(anticipo.value) > 0 ? anticipoForma.value : null, anticipo_referencia: anticipoRef.value, observaciones: observaciones.value,
    }
    const { data } = id.value ? await api.put(`/hotel/reservas/${id.value}`, body) : await api.post('/hotel/reservas', body)
    toast.ok(`Reserva ${data.numero} guardada.`)
    router.push(`/hotel/reservas/${data.id}`)
  } catch (e) { error.value = errorMessage(e) } finally { guardando.value = false }
}
</script>

<template>
  <div class="mx-auto flex max-w-3xl flex-col gap-5 pb-6">
    <div class="flex items-center gap-3">
      <button type="button" class="btn-ghost h-10 px-3" @click="volver">← Volver</button>
      <h1 class="text-xl font-bold">{{ id ? `Modificar reserva ${reserva?.numero ?? ''}` : 'Nueva reserva' }}</h1>
    </div>

    <section class="card p-4 sm:p-5">
      <h2 class="text-base font-bold">Huésped</h2>
      <button type="button" class="mt-3 flex w-full cursor-pointer items-center gap-3 rounded-ctl border border-line p-3 text-left hover:bg-canvas disabled:cursor-default" :disabled="enCasa" @click="modalCliente = true">
        <span class="grid size-10 place-items-center rounded-full bg-brand-tint text-brand-deep"><Icon name="user" :size="20" /></span>
        <span v-if="cliente" class="min-w-0 flex-1"><span class="block break-words text-sm font-semibold">{{ cliente.razon_social }}</span><span class="num text-xs text-muted">{{ cliente.identificacion }}</span></span>
        <span v-else class="min-w-0 flex-1 text-sm text-muted">Seleccione o registre al huésped…</span>
        <span v-if="!enCasa" class="text-[13px] font-semibold text-brand-deep">{{ cliente ? 'Cambiar' : 'Elegir' }}</span>
      </button>
      <p class="mt-2 text-xs text-muted">La factura de la estancia sale a nombre del huésped: debe estar identificado (cédula, RUC o pasaporte).</p>
    </section>

    <section class="card grid gap-4 p-4 sm:grid-cols-2 sm:p-5">
      <h2 class="text-base font-bold sm:col-span-2">Estancia</h2>
      <div><label for="hr-e" class="label">Entrada</label><input id="hr-e" v-model="entrada" type="date" :min="enCasa ? undefined : hoy()" :disabled="enCasa" class="input" /></div>
      <div><label for="hr-s" class="label">Salida</label><input id="hr-s" v-model="salida" type="date" :min="sumar(entrada, 1)" class="input" /></div>
      <div v-if="!enCasa"><label for="hr-t" class="label">Tipo de habitación</label><select id="hr-t" v-model="tipoId" class="input"><option value="">Todos</option><option v-for="t in tipos" :key="t.id" :value="t.id">{{ t.nombre }}</option></select></div>
      <div :class="enCasa ? 'sm:col-span-2' : ''"><label for="hr-h" class="label">Habitación disponible</label>
        <select id="hr-h" v-model="habitacionId" class="input" :disabled="enCasa"><option value="">{{ libres.length ? 'Seleccione…' : 'No hay habitaciones libres en esas fechas' }}</option><option v-for="h in libres" :key="h.id" :value="String(h.id)">{{ h.numero }} · {{ h.tipo }}<template v-if="h.agencia"> · {{ h.agencia }}</template></option></select></div>
      <div><label for="hr-a" class="label">Adultos</label><input id="hr-a" v-model.number="adultos" type="number" min="1" max="50" class="input num" /></div>
      <div><label for="hr-n" class="label">Niños</label><input id="hr-n" v-model.number="ninos" type="number" min="0" max="50" class="input num" /></div>
      <div><label for="hr-tf" class="label">Tarifa por noche (con IVA)</label><input id="hr-tf" v-model="tarifa" type="number" min="0" step="0.01" class="input num text-right" @input="tarifaTocada = true" /></div>
      <div class="flex items-end"><p class="text-sm">{{ noches }} noche(s) · alojamiento <b class="num text-lg">{{ fmtMoney(total) }}</b></p></div>
    </section>

    <section class="card grid gap-4 p-4 sm:grid-cols-3 sm:p-5">
      <h2 class="text-base font-bold sm:col-span-3">Anticipo <span class="text-sm font-normal text-muted">(opcional)</span></h2>
      <div><label for="hr-an" class="label">Monto recibido</label><input id="hr-an" v-model="anticipo" type="number" min="0" step="0.01" class="input num text-right" /></div>
      <div><label for="hr-af" class="label">Forma de pago</label><select id="hr-af" v-model="anticipoForma" class="input"><option v-for="f in cat.formas_pago" :key="f.codigo" :value="f.codigo">{{ f.nombre }}</option></select></div>
      <div><label for="hr-ar" class="label">Referencia</label><input id="hr-ar" v-model="anticipoRef" class="input" maxlength="100" placeholder="N° de transferencia…" /></div>
      <p class="text-xs text-muted sm:col-span-3">El anticipo se descuenta al cobrar la salida; ahí se registra como parte del pago de la factura.</p>
      <div class="sm:col-span-3"><label for="hr-o" class="label">Observaciones</label><textarea id="hr-o" v-model="observaciones" rows="2" maxlength="500" class="input h-auto py-2" placeholder="Hora de llegada, solicitudes especiales…" /></div>
    </section>

    <p v-if="error" class="rounded-ctl bg-bad-tint px-3 py-2 text-sm font-medium text-bad-ink" role="alert">{{ error }}</p>
    <div class="flex flex-wrap justify-end gap-2">
      <button type="button" class="btn-outline" @click="volver">Cancelar</button>
      <button type="button" class="btn-primary" :disabled="!listo || guardando" @click="guardar">{{ guardando ? 'Guardando…' : id ? 'Guardar cambios' : 'Crear reserva' }}</button>
    </div>
  </div>
  <ClienteSelector v-if="modalCliente" :permitir-consumidor-final="false" @close="modalCliente = false" @elegir="(c) => { cliente = c; modalCliente = false }" />
</template>
