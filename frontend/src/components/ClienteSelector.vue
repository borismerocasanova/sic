<script setup>
import { ref, watch } from 'vue'
import { api, errorMessage } from '../lib/api'
import { consultarIdentificacion } from '../lib/consulta'
import ModalDialog from './ModalDialog.vue'

const props = defineProps({ permitirConsumidorFinal: { type: Boolean, default: true } })
const emit = defineEmits(['elegir', 'close'])
const aviso = ref('')

function elegir(c) {
  aviso.value = ''
  emit('elegir', c)
}
const CF = { id: 1, tipo_identificacion: '07', identificacion: '9999999999999', razon_social: 'CONSUMIDOR FINAL' }

const q = ref('')
const resultados = ref([])
const nuevo = ref(null)
const error = ref('')
const consulta = ref(null)
const consultando = ref(false)
const tipos = [['05', 'Cédula'], ['04', 'RUC'], ['06', 'Pasaporte'], ['08', 'Identificación del exterior']]

let t
watch(q, () => {
  clearTimeout(t)
  t = setTimeout(async () => {
    resultados.value = q.value.trim().length < 2 ? [] : (await api.get('/clientes', { params: { q: q.value, limit: 8 } })).data.items
  }, 250)
})

const formNuevo = () => { const id = q.value.trim(); nuevo.value = { tipo_identificacion: /^\d{13}$/.test(id) ? '04' : /^\d+$/.test(id) ? '05' : id ? '06' : '05', identificacion: id, razon_social: '', email: '', telefono: '', direccion: '', contribuyente_especial: false }; error.value = ''; consulta.value = null }
async function buscar() {
  consultando.value = true
  consulta.value = await consultarIdentificacion(nuevo.value)
  consultando.value = false
  if (consulta.value.existente) elegir(consulta.value.existente)
}
async function guardar() {
  error.value = ''
  try { elegir((await api.post('/clientes', nuevo.value)).data) } catch (e) { error.value = errorMessage(e) }
}
</script>

<template>
  <ModalDialog title="Cliente" width="560px" @close="emit('close')">
    <template v-if="!nuevo">
      <label for="cs-q" class="label">Buscar por nombre, cédula o RUC</label>
      <p v-if="!permitirConsumidorFinal" class="mb-2 text-xs text-muted">Debe ser un cliente identificado; no se admite consumidor final.</p>
      <input id="cs-q" v-model="q" class="input" autofocus autocomplete="off" />
      <p v-if="aviso" class="mt-3 rounded-ctl bg-bad-tint px-3 py-2 text-sm font-medium text-bad-ink" role="alert">{{ aviso }}</p>
      <ul class="mt-3 divide-y divide-line rounded-ctl border border-line">
        <li v-if="permitirConsumidorFinal"><button type="button" class="flex w-full cursor-pointer items-center justify-between px-4 py-3 text-left hover:bg-canvas" @click="elegir(CF)"><span class="font-medium">CONSUMIDOR FINAL</span><span class="num text-xs text-muted">9999999999999</span></button></li>
        <li v-for="c in resultados" :key="c.id">
          <button type="button" class="flex w-full cursor-pointer items-center justify-between gap-3 px-4 py-3 text-left hover:bg-canvas" @click="elegir(c)">
            <span class="break-words font-medium">{{ c.razon_social }}<span v-if="c.contribuyente_especial == 1" class="badge ml-2 bg-accent-tint text-accent-ink">Contrib. especial</span></span><span class="num text-xs text-muted">{{ c.identificacion }}</span>
          </button>
        </li>
      </ul>
    </template>
    <form v-else id="form-cs" class="grid gap-4 sm:grid-cols-2" @submit.prevent="guardar">
      <div role="alert" v-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink sm:col-span-2">{{ error }}</div>
      <div><label for="cs-tipo" class="label">Tipo</label><select id="cs-tipo" v-model="nuevo.tipo_identificacion" class="input"><option v-for="[c, n] in tipos" :key="c" :value="c">{{ n }}</option></select></div>
      <div>
        <label for="cs-id" class="label">Identificación</label>
        <div class="flex gap-2">
          <input id="cs-id" v-model="nuevo.identificacion" class="input num" required inputmode="numeric" @blur="['04', '05'].includes(nuevo.tipo_identificacion) && !nuevo.razon_social && buscar()" />
          <button v-if="['04', '05'].includes(nuevo.tipo_identificacion)" type="button" class="btn-outline shrink-0 px-3" :disabled="consultando" @click="buscar">{{ consultando ? '…' : 'Consultar' }}</button>
        </div>
      </div>
      <p v-if="consulta" class="rounded-ctl px-3 py-2 text-[13px] font-medium sm:col-span-2" :class="consulta.ok ? 'bg-ok-tint text-ok-ink' : 'bg-warn-tint text-warn-ink'" role="status">{{ consulta.mensaje }}</p>
      <div class="sm:col-span-2"><label for="cs-rs" class="label">Nombres / razón social</label><input id="cs-rs" v-model="nuevo.razon_social" class="input" required /></div>
      <div><label for="cs-em" class="label">Correo</label><input id="cs-em" v-model="nuevo.email" type="email" class="input" /></div>
      <div><label for="cs-tel" class="label">Teléfono</label><input id="cs-tel" v-model="nuevo.telefono" class="input" /></div>
      <label class="flex items-center gap-2 text-sm sm:col-span-2"><input v-model="nuevo.contribuyente_especial" type="checkbox" class="size-[18px] accent-brand" /> Contribuyente especial</label>
    </form>
    <template #footer>
      <button v-if="!nuevo" type="button" class="btn-outline" @click="formNuevo">Nuevo cliente</button>
      <template v-else>
        <button type="button" class="btn-ghost" @click="nuevo = null">Volver</button>
        <button type="submit" form="form-cs" class="btn-primary">Guardar y usar</button>
      </template>
    </template>
  </ModalDialog>
</template>
