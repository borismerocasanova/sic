<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import IdentificacionPersona from '../components/IdentificacionPersona.vue'
import { api, errorMessage } from '../lib/api'
import { useDialogo } from '../stores/dialogo'
import { useToast } from '../stores/toast'

const route = useRoute()
const router = useRouter()
const toast = useToast()
const dialogo = useDialogo()
const id = Number(route.params.id)
const volver = () => router.push(`/transferencias/${id}`)
const hoy = new Date().toLocaleDateString('en-CA')
const t = ref(null)
const transportistas = ref([])
const f = ref({ transportista_id: null, transportista: { tipo_identificacion: '05', identificacion: '', razon_social: '' }, placa: '', fecha_ini_transporte: hoy, fecha_fin_transporte: hoy, ruta: '' })
const guardarTransp = ref(false)
const error = ref('')
const enviando = ref(false)
onMounted(async () => {
  try {
    ;[t.value, transportistas.value] = (await Promise.all([api.get(`/transferencias/${id}`), api.get('/transportistas')])).map((x) => x.data)
    if (t.value.estado !== 'BORRADOR') { toast.error('Solo se envía una transferencia en borrador.'); volver() }
  } catch (e) { toast.error(errorMessage(e)); router.push('/transferencias') }
})
function elegir(v) {
  const x = transportistas.value.find((p) => p.id == v)
  f.value.transportista_id = x ? x.id : null
  if (x) { f.value.transportista = { tipo_identificacion: x.tipo_identificacion, identificacion: x.identificacion, razon_social: x.razon_social }; if (x.placa) f.value.placa = x.placa }
}
watch(() => f.value.transportista.identificacion, (v) => {
  const x = transportistas.value.find((p) => p.id === f.value.transportista_id)
  if (x && x.identificacion !== v) f.value.transportista_id = null
})
function alEncontrar(x) {
  const g = transportistas.value.find((p) => p.identificacion === x.identificacion && p.id === x.id)
  if (!g) return
  if (g.placa && !f.value.placa) f.value.placa = g.placa
  f.value.transportista_id = g.id
}
const valido = computed(() => f.value.transportista.identificacion.trim() && f.value.transportista.razon_social.trim() && f.value.placa.trim() && f.value.fecha_ini_transporte >= hoy && f.value.fecha_fin_transporte >= f.value.fecha_ini_transporte)
async function enviar() {
  if (!(await dialogo.confirmar(`Se descontará el stock de ${t.value.origen}, quedará en tránsito hacia ${t.value.destino} y se emitirá la guía de remisión para el SRI. ¿Enviar?`, { titulo: 'Enviar transferencia', aceptar: 'Enviar', peligro: false }))) return
  error.value = ''
  enviando.value = true
  try {
    const body = { ...f.value }
    if (guardarTransp.value && !body.transportista_id) {
      try { body.transportista_id = (await api.post('/transportistas', { ...body.transportista, placa: body.placa })).data.id } catch { /* si ya existe se usa solo en la guía */ }
    }
    const { data } = await api.post(`/transferencias/${id}/enviar`, body)
    toast.ok(`Transferencia enviada. Guía ${data.guia_numero} emitida.`)
    router.push(`/transferencias/${id}`)
  } catch (e) { error.value = errorMessage(e) } finally { enviando.value = false }
}
</script>

<template>
  <p v-if="!t" class="text-muted">Cargando…</p>
  <div v-else class="mx-auto flex min-w-0 max-w-3xl flex-col gap-5 pb-6">
    <div class="flex items-center gap-3"><button type="button" class="btn-ghost h-10 px-3" @click="volver">← Transferencia</button><h1 class="text-xl font-bold">Enviar · <span class="num">{{ t.numero }}</span></h1></div>
    <section class="card p-4 text-sm sm:p-5">
      <p><b>{{ t.origen }}</b> → <b>{{ t.destino }}</b> · {{ t.detalles.length }} producto(s)</p>
      <p class="mt-1 text-muted">Al enviar se emite la guía de remisión electrónica (motivo: traslado entre establecimientos). Complete los datos del transporte.</p>
    </section>
    <section class="card grid gap-3 p-4 sm:grid-cols-2 sm:p-5">
      <h2 class="text-base font-bold sm:col-span-2">Transportista</h2>
      <div v-if="transportistas.length" class="sm:col-span-2"><label for="te-tr" class="label">Transportistas guardados</label>
        <select id="te-tr" class="input" @change="elegir($event.target.value)"><option value="">Seleccione o ingrese uno nuevo…</option><option v-for="x in transportistas" :key="x.id" :value="x.id">{{ x.razon_social }} · {{ x.identificacion }}</option></select></div>
      <div class="sm:col-span-2"><IdentificacionPersona id="te-ti" v-model:identificacion="f.transportista.identificacion" v-model:tipo="f.transportista.tipo_identificacion" v-model:nombre="f.transportista.razon_social" etiqueta="Cédula del transportista" :locales="transportistas" @encontrado="alEncontrar" /></div>
      <div><label for="te-pl" class="label">Placa del vehículo</label><input id="te-pl" v-model="f.placa" class="input num uppercase" maxlength="20" /></div>
      <label v-if="!f.transportista_id" class="flex items-end gap-2 pb-2 text-sm"><input v-model="guardarTransp" type="checkbox" class="size-[18px] accent-brand" /> Guardar transportista</label>
      <div><label for="te-fi" class="label">Inicio del traslado</label><input id="te-fi" v-model="f.fecha_ini_transporte" type="date" :min="hoy" class="input" /></div>
      <div><label for="te-ff" class="label">Fin del traslado</label><input id="te-ff" v-model="f.fecha_fin_transporte" type="date" :min="f.fecha_ini_transporte" class="input" /></div>
      <div class="sm:col-span-2"><label for="te-ru" class="label">Ruta <span class="font-normal text-muted">(opcional)</span></label><input id="te-ru" v-model="f.ruta" class="input" maxlength="300" /></div>
    </section>
    <p v-if="error" class="rounded-ctl bg-bad-tint px-3 py-2 text-sm font-medium text-bad-ink" role="alert">{{ error }}</p>
    <div class="flex flex-wrap justify-end gap-2"><button type="button" class="btn-outline" @click="volver">Cancelar</button><button type="button" class="btn-primary" :disabled="!valido || enviando" @click="enviar">{{ enviando ? 'Enviando…' : 'Enviar y emitir guía' }}</button></div>
  </div>
</template>
