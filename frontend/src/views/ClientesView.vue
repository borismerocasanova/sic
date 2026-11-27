<script setup>
import { onMounted, ref, watch } from 'vue'
import Icon from '../components/Icon.vue'
import DrawerDialog from '../components/DrawerDialog.vue'
import { api, errorMessage } from '../lib/api'
import { consultarIdentificacion } from '../lib/consulta'
import { useAuth } from '../stores/auth'
import { useToast } from '../stores/toast'

const toast = useToast()
const auth = useAuth()
const gestionaCredito = () => auth.can('admin', 'supervisor')
const items = ref([])
const total = ref(0)
const page = ref(1)
const limit = 20
const q = ref('')
const form = ref(null)
const error = ref('')
const consulta = ref(null)
const consultando = ref(false)
const tipos = [['05', 'Cédula'], ['04', 'RUC'], ['06', 'Pasaporte'], ['08', 'Identificación del exterior']]
const nombreTipo = (c) => ({ '07': 'Consumidor final', ...Object.fromEntries(tipos) })[c]

async function cargar() {
  const { data } = await api.get('/clientes', { params: { page: page.value, limit, q: q.value || undefined } })
  items.value = data.items
  total.value = data.total
}
onMounted(cargar)
let t
watch(q, () => { page.value = 1; clearTimeout(t); t = setTimeout(cargar, 300) })
watch(page, cargar)

async function buscar() {
  consultando.value = true
  consulta.value = await consultarIdentificacion(form.value)
  consultando.value = false
}
function nuevo() { error.value = ''; consulta.value = null; form.value = { tipo_identificacion: '05', identificacion: '', razon_social: '', email: '', telefono: '', direccion: '', contribuyente_especial: false, credito_activo: false, limite_credito: '0', plazo_credito_dias: 30, credito_bloqueado: false } }
function editar(c) { error.value = ''; consulta.value = null; form.value = { ...c, contribuyente_especial: c.contribuyente_especial == 1, credito_activo: c.credito_activo == 1, credito_bloqueado: c.credito_bloqueado == 1, limite_credito: String(c.limite_credito ?? 0), plazo_credito_dias: Number(c.plazo_credito_dias ?? 30), email: c.email ?? '', telefono: c.telefono ?? '', direccion: c.direccion ?? '' } }
async function guardar() {
  error.value = ''
  try {
    if (form.value.id) await api.put(`/clientes/${form.value.id}`, form.value)
    else await api.post('/clientes', form.value)
    toast.ok('Cliente guardado.')
    form.value = null
    cargar()
  } catch (e) { error.value = errorMessage(e) }
}
</script>

<template>
  <section class="card flex flex-col gap-4 p-5">
    <div class="flex flex-wrap items-end gap-3">
      <div class="min-w-[240px] flex-1"><label for="cl-q" class="label">Buscar</label><input id="cl-q" v-model="q" class="input" placeholder="Nombre, cédula o RUC" /></div>
      <button data-atajo="nuevo" type="button" class="btn-primary" @click="nuevo"><Icon name="plus" :size="18" /> Nuevo cliente</button>
    </div>
    <div class="overflow-x-auto">
      <table class="w-full min-w-[640px] border-collapse text-sm">
        <thead class="bg-canvas"><tr><th class="th">Identificación</th><th class="th">Nombre / razón social</th><th class="th">Correo</th><th class="th">Teléfono</th><th class="th"><span class="sr-only">Acciones</span></th></tr></thead>
        <tbody>
          <tr v-if="!items.length"><td colspan="5" class="td py-10 text-center text-muted">Sin clientes.</td></tr>
          <tr v-for="c in items" :key="c.id">
            <td class="td"><div class="num">{{ c.identificacion }}</div><div class="text-xs text-muted">{{ nombreTipo(c.tipo_identificacion) }}</div></td>
            <td class="td font-medium">{{ c.razon_social }}<span v-if="c.contribuyente_especial == 1" class="badge ml-2 bg-accent-tint text-accent-ink">Contrib. especial</span></td>
            <td class="td text-muted">{{ c.email }}<span v-if="!c.email && c.id !== 1" class="badge bg-warn-tint text-warn-ink">Sin correo</span></td>
            <td class="td text-muted">{{ c.telefono }}</td>
            <td class="td text-right"><button v-if="c.id !== 1 && auth.can('admin', 'supervisor')" type="button" class="btn-outline h-9 px-3" aria-label="Editar" @click="editar(c)"><Icon name="edit" :size="16" /></button></td>
          </tr>
        </tbody>
      </table>
    </div>
    <div class="flex items-center justify-between text-sm text-muted">
      <span>{{ total }} clientes</span>
      <div class="flex gap-2">
        <button type="button" class="btn-outline h-9 px-3" :disabled="page <= 1" @click="page--">Anterior</button>
        <button type="button" class="btn-outline h-9 px-3" :disabled="page * limit >= total" @click="page++">Siguiente</button>
      </div>
    </div>
  </section>

  <DrawerDialog v-if="form" :title="form.id ? 'Editar cliente' : 'Nuevo cliente'" width="600px" @close="form = null">
    <form id="form-cli" class="grid gap-4 sm:grid-cols-2" @submit.prevent="guardar">
      <div role="alert" v-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink sm:col-span-2">{{ error }}</div>
      <div><label for="c-tipo" class="label">Tipo de identificación</label><select id="c-tipo" v-model="form.tipo_identificacion" class="input"><option v-for="[c, n] in tipos" :key="c" :value="c">{{ n }}</option></select></div>
      <div>
        <label for="c-id" class="label">Identificación</label>
        <div class="flex gap-2">
          <input id="c-id" v-model="form.identificacion" class="input num" required inputmode="numeric" @blur="['04', '05'].includes(form.tipo_identificacion) && !form.razon_social && buscar()" />
          <button v-if="['04', '05'].includes(form.tipo_identificacion)" type="button" class="btn-outline shrink-0 px-3" :disabled="consultando" title="Consultar datos" @click="buscar">{{ consultando ? '…' : 'Consultar' }}</button>
        </div>
      </div>
      <p v-if="consulta" class="rounded-ctl px-3 py-2 text-[13px] font-medium sm:col-span-2" :class="consulta.ok ? 'bg-ok-tint text-ok-ink' : 'bg-warn-tint text-warn-ink'" role="status">{{ consulta.mensaje }}</p>
      <div class="sm:col-span-2"><label for="c-rs" class="label">Nombres / razón social</label><input id="c-rs" v-model="form.razon_social" class="input" required /></div>
      <div><label for="c-em" class="label">Correo</label><input id="c-em" v-model="form.email" type="email" class="input" autocomplete="off" /></div>
      <div><label for="c-tel" class="label">Teléfono</label><input id="c-tel" v-model="form.telefono" class="input" /></div>
      <label class="flex items-center gap-2 text-sm sm:col-span-2"><input v-model="form.contribuyente_especial" type="checkbox" class="size-[18px] accent-brand" /> Contribuyente especial</label>
      <fieldset v-if="gestionaCredito() && form.tipo_identificacion !== '07'" class="rounded-ctl border border-line p-3 sm:col-span-2">
        <legend class="px-1 text-sm font-semibold">Crédito</legend>
        <label class="flex items-center gap-2 text-sm"><input v-model="form.credito_activo" type="checkbox" class="size-[18px] accent-brand" /> Permitir ventas a crédito</label>
        <div v-if="form.credito_activo" class="mt-3 grid gap-3 sm:grid-cols-2">
          <div><label for="cr-lim" class="label">Cupo (USD)</label><input id="cr-lim" v-model="form.limite_credito" class="input num text-right" inputmode="decimal" /></div>
          <div><label for="cr-pl" class="label">Plazo habitual (días)</label><input id="cr-pl" v-model.number="form.plazo_credito_dias" type="number" min="0" max="365" class="input num text-right" /></div>
          <label class="flex items-start gap-2 text-sm sm:col-span-2"><input v-model="form.credito_bloqueado" type="checkbox" class="mt-0.5 size-[18px] accent-brand" /><span>Bloquear el crédito<span class="block text-xs text-muted">Solo un supervisor podrá autorizar nuevas ventas a crédito a este cliente.</span></span></label>
        </div>
      </fieldset>
      <div class="sm:col-span-2"><label for="c-dir" class="label">Dirección</label><input id="c-dir" v-model="form.direccion" class="input" /></div>
    </form>
    <template #footer>
      <button type="button" class="btn-ghost" @click="form = null">Cancelar</button>
      <button type="submit" form="form-cli" class="btn-primary">Guardar</button>
    </template>
  </DrawerDialog>
</template>
