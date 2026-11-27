<script setup>
import { onMounted, ref, watch } from 'vue'
import Icon from '../components/Icon.vue'
import DrawerDialog from '../components/DrawerDialog.vue'
import { api, errorMessage } from '../lib/api'
import { consultarProveedor } from '../lib/consulta'
import { useToast } from '../stores/toast'

const toast = useToast()
const items = ref([])
const total = ref(0)
const page = ref(1)
const limit = 20
const q = ref('')
const form = ref(null)
const error = ref('')
const consulta = ref(null) // { ok, mensaje }
const consultando = ref(false)
const puedeConsultar = () => ['04', '05'].includes(form.value?.tipo_identificacion)
async function buscar() {
  consultando.value = true
  consulta.value = await consultarProveedor(form.value)
  consultando.value = false
}
// Al completar los 13 dígitos del RUC (o 10 de la cédula) se consulta solo, si aún no se ingresó el nombre
function alEscribirIdentificacion() {
  const largo = form.value.tipo_identificacion === '04' ? 13 : form.value.tipo_identificacion === '05' ? 10 : 0
  if (largo && form.value.identificacion.trim().length === largo && !form.value.razon_social && !consultando.value) buscar()
}

async function cargar() {
  const { data } = await api.get('/proveedores', { params: { page: page.value, limit, q: q.value || undefined, activos: 0 } })
  items.value = data.items
  total.value = data.total
}
onMounted(cargar)
let t
watch(q, () => { page.value = 1; clearTimeout(t); t = setTimeout(cargar, 300) })
watch(page, cargar)

const vacio = () => ({ tipo_identificacion: '04', identificacion: '', razon_social: '', nombre_comercial: '', direccion: '', email: '', telefono: '', plazo_dias: 0, activo: true })
function nuevo() { error.value = ''; consulta.value = null; form.value = vacio() }
function editar(p) { error.value = ''; consulta.value = null; form.value = { ...p, activo: p.activo == 1 } }
async function guardar() {
  error.value = ''
  try {
    if (form.value.id) await api.put(`/proveedores/${form.value.id}`, form.value)
    else await api.post('/proveedores', form.value)
    toast.ok('Proveedor guardado.')
    form.value = null
    cargar()
  } catch (e) { error.value = errorMessage(e) }
}
const tipos = { '04': 'RUC', '05': 'Cédula', '06': 'Pasaporte', '08': 'Identificación del exterior' }
</script>

<template>
  <section class="card flex flex-col gap-4 p-4 sm:p-5">
    <div class="flex flex-wrap items-end gap-3">
      <div class="w-full flex-1 sm:min-w-[240px]"><label for="pv-q" class="label">Buscar</label><input id="pv-q" v-model="q" class="input" placeholder="Razón social, nombre comercial o RUC" /></div>
      <button data-atajo="nuevo" type="button" class="btn-primary h-11 w-full sm:w-auto" @click="nuevo"><Icon name="plus" :size="18" /> Nuevo proveedor</button>
    </div>
    <div class="overflow-x-auto">
      <table class="w-full min-w-[640px] border-collapse text-sm">
        <thead class="bg-canvas"><tr><th class="th">Identificación</th><th class="th">Proveedor</th><th class="th">Contacto</th><th class="th text-right">Plazo</th><th class="th">Estado</th><th class="th"><span class="sr-only">Acciones</span></th></tr></thead>
        <tbody>
          <tr v-if="!items.length"><td colspan="6" class="td py-10 text-center text-muted">Aún no hay proveedores. Se crean aquí o al cargar el XML de una factura.</td></tr>
          <tr v-for="p in items" :key="p.id">
            <td class="td num">{{ p.identificacion }}</td>
            <td class="td"><div class="font-medium">{{ p.razon_social }}</div><div v-if="p.nombre_comercial" class="text-xs text-muted">{{ p.nombre_comercial }}</div></td>
            <td class="td text-muted"><div>{{ p.email }}</div><div>{{ p.telefono }}</div></td>
            <td class="td num text-right">{{ p.plazo_dias }} días</td>
            <td class="td"><span class="badge" :class="p.activo == 1 ? 'bg-ok-tint text-ok-ink' : 'bg-canvas text-muted'">{{ p.activo == 1 ? 'Activo' : 'Inactivo' }}</span></td>
            <td class="td text-right"><button type="button" class="btn-ghost h-9 px-3" aria-label="Editar" @click="editar(p)"><Icon name="edit" :size="16" /></button></td>
          </tr>
        </tbody>
      </table>
    </div>
    <div class="flex items-center justify-between text-sm text-muted">
      <span>{{ total }} proveedores</span>
      <div class="flex gap-2">
        <button type="button" class="btn-outline h-9 px-3" :disabled="page <= 1" @click="page--">Anterior</button>
        <button type="button" class="btn-outline h-9 px-3" :disabled="page * limit >= total" @click="page++">Siguiente</button>
      </div>
    </div>
  </section>

  <DrawerDialog v-if="form" :title="form.id ? 'Editar proveedor' : 'Nuevo proveedor'" width="620px" @close="form = null">
    <form id="form-prov" class="grid gap-4 sm:grid-cols-2" @submit.prevent="guardar">
      <div role="alert" v-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink sm:col-span-2">{{ error }}</div>
      <div><label for="pv-t" class="label">Tipo</label><select id="pv-t" v-model="form.tipo_identificacion" class="input"><option v-for="(n, c) in tipos" :key="c" :value="c">{{ n }}</option></select></div>
      <div>
        <label for="pv-id" class="label">Identificación</label>
        <div class="flex gap-2">
          <input id="pv-id" v-model="form.identificacion" class="input num" required inputmode="numeric" @input="alEscribirIdentificacion" />
          <button v-if="puedeConsultar()" type="button" class="btn-outline shrink-0 px-3" :disabled="consultando" @click="buscar">{{ consultando ? '…' : 'Consultar' }}</button>
        </div>
      </div>
      <p v-if="consulta" class="rounded-ctl px-3 py-2 text-[13px] font-medium sm:col-span-2" :class="consulta.ok ? 'bg-ok-tint text-ok-ink' : 'bg-warn-tint text-warn-ink'" role="status">{{ consulta.mensaje }}</p>
      <div class="sm:col-span-2"><label for="pv-rs" class="label">Razón social</label><input id="pv-rs" v-model="form.razon_social" class="input" required /></div>
      <div class="sm:col-span-2"><label for="pv-nc" class="label">Nombre comercial</label><input id="pv-nc" v-model="form.nombre_comercial" class="input" /></div>
      <div class="sm:col-span-2"><label for="pv-dir" class="label">Dirección</label><input id="pv-dir" v-model="form.direccion" class="input" /></div>
      <div><label for="pv-em" class="label">Correo</label><input id="pv-em" v-model="form.email" type="email" class="input" /></div>
      <div><label for="pv-tel" class="label">Teléfono</label><input id="pv-tel" v-model="form.telefono" class="input" /></div>
      <div><label for="pv-pl" class="label">Plazo de pago habitual (días)</label><input id="pv-pl" v-model.number="form.plazo_dias" type="number" min="0" max="365" class="input num" /></div>
      <label v-if="form.id" class="flex items-center gap-2 self-end text-sm"><input v-model="form.activo" type="checkbox" class="size-[18px] accent-brand" /> Activo</label>
    </form>
    <template #footer><button type="button" class="btn-ghost" @click="form = null">Cancelar</button><button type="submit" form="form-prov" class="btn-primary">Guardar</button></template>
  </DrawerDialog>
</template>
