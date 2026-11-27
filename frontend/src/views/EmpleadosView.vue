<script setup>
import { onMounted, ref, watch } from 'vue'
import DrawerDialog from '../components/DrawerDialog.vue'
import Icon from '../components/Icon.vue'
import IdentificacionPersona from '../components/IdentificacionPersona.vue'
import { api, errorMessage } from '../lib/api'
import { useToast } from '../stores/toast'

const toast = useToast()
const tab = ref('empleados')

// ---------- Empleados
const items = ref([])
const total = ref(0)
const page = ref(1)
const limit = 20
const q = ref('')
const cargoFiltro = ref('')
const verInactivos = ref(false)
const cargos = ref([])
const form = ref(null)
const error = ref('')

async function cargarCargos() { cargos.value = (await api.get('/cargos')).data }
async function cargar() {
  const { data } = await api.get('/empleados', { params: { page: page.value, limit, q: q.value || undefined, cargo_id: cargoFiltro.value || undefined, activos: verInactivos.value ? 0 : undefined } })
  items.value = data.items
  total.value = data.total
}
onMounted(async () => { await cargarCargos(); cargar() })
let t
watch([q, cargoFiltro, verInactivos], () => { page.value = 1; clearTimeout(t); t = setTimeout(cargar, 300) })
watch(page, cargar)

const vacio = () => ({ tipo_identificacion: '05', identificacion: '', nombre: '', email: '', telefono: '', direccion: '', fecha_ingreso: '', cargo_ids: [], activo: true })
function nuevo() { error.value = ''; form.value = vacio() }
function editar(e) {
  error.value = ''
  form.value = { ...e, email: e.email ?? '', telefono: e.telefono ?? '', direccion: e.direccion ?? '', fecha_ingreso: e.fecha_ingreso ?? '', cargo_ids: e.cargos.map((c) => c.id), activo: e.activo == 1 }
}
async function guardar() {
  error.value = ''
  try {
    if (form.value.id) await api.put(`/empleados/${form.value.id}`, form.value)
    else await api.post('/empleados', form.value)
    toast.ok('Empleado guardado.')
    form.value = null
    cargar()
    cargarCargos()
  } catch (e) { error.value = errorMessage(e) }
}

// ---------- Cargos
const cargo = ref(null)
const errorCargo = ref('')
const nuevoCargo = () => { errorCargo.value = ''; cargo.value = { nombre: '', es_vendedor: false, activo: true } }
const editarCargo = (c) => { errorCargo.value = ''; cargo.value = { ...c, es_vendedor: c.es_vendedor == 1, activo: c.activo == 1 } }
async function guardarCargo() {
  errorCargo.value = ''
  try {
    if (cargo.value.id) await api.put(`/cargos/${cargo.value.id}`, cargo.value)
    else await api.post('/cargos', cargo.value)
    toast.ok('Cargo guardado.')
    cargo.value = null
    cargarCargos()
  } catch (e) { errorCargo.value = errorMessage(e) }
}
</script>

<template>
  <section class="card flex flex-col gap-4 p-4 sm:p-5">
    <div class="inline-flex self-start rounded-ctl border border-line p-1 text-sm font-semibold" role="tablist">
      <button type="button" role="tab" :aria-selected="tab === 'empleados'" class="rounded-lg px-4 py-2" :class="tab === 'empleados' ? 'bg-brand text-white' : 'text-ink-2'" @click="tab = 'empleados'">Empleados</button>
      <button type="button" role="tab" :aria-selected="tab === 'cargos'" class="rounded-lg px-4 py-2" :class="tab === 'cargos' ? 'bg-brand text-white' : 'text-ink-2'" @click="tab = 'cargos'">Cargos</button>
    </div>

    <template v-if="tab === 'empleados'">
      <div class="flex flex-wrap items-end gap-3">
        <div class="w-full flex-1 sm:min-w-[220px]"><label for="em-q" class="label">Buscar</label><input id="em-q" v-model="q" class="input" placeholder="Nombre, cédula o correo" /></div>
        <div class="w-full sm:w-48"><label for="em-c" class="label">Cargo</label><select id="em-c" v-model="cargoFiltro" class="input"><option value="">Todos</option><option v-for="c in cargos" :key="c.id" :value="c.id">{{ c.nombre }}</option></select></div>
        <label class="flex h-11 items-center gap-2 text-sm"><input v-model="verInactivos" type="checkbox" class="size-[18px] accent-brand" /> Incluir inactivos</label>
        <button data-atajo="nuevo" type="button" class="btn-primary h-11 w-full sm:w-auto" @click="nuevo"><Icon name="plus" :size="18" /> Nuevo empleado</button>
      </div>
      <div class="overflow-x-auto">
        <table class="w-full min-w-[720px] border-collapse text-sm">
          <thead class="bg-canvas"><tr><th class="th">Identificación</th><th class="th">Empleado</th><th class="th">Cargos</th><th class="th">Contacto</th><th class="th">Usuario</th><th class="th">Estado</th><th class="th"><span class="sr-only">Acciones</span></th></tr></thead>
          <tbody>
            <tr v-if="!items.length"><td colspan="7" class="td py-10 text-center text-muted">Aún no hay empleados registrados.</td></tr>
            <tr v-for="e in items" :key="e.id" :class="e.activo != 1 ? 'text-muted' : ''">
              <td class="td num text-[13px]">{{ e.identificacion }}</td>
              <td class="td font-medium">{{ e.nombre }}</td>
              <td class="td"><span v-for="c in e.cargos" :key="c.id" class="badge mr-1" :class="c.es_vendedor ? 'bg-accent-tint text-accent-ink' : 'bg-brand-tint text-brand-deep'">{{ c.nombre }}</span><span v-if="!e.cargos.length" class="text-muted">Sin cargo</span></td>
              <td class="td"><div>{{ e.email }}</div><div class="text-muted">{{ e.telefono }}</div></td>
              <td class="td num text-[13px]">{{ e.usuario ?? '—' }}</td>
              <td class="td"><span class="badge" :class="e.activo == 1 ? 'bg-ok-tint text-ok-ink' : 'bg-canvas text-muted'">{{ e.activo == 1 ? 'Activo' : 'Inactivo' }}</span></td>
              <td class="td text-right"><button type="button" class="btn-ghost h-9 px-3" aria-label="Editar" @click="editar(e)"><Icon name="edit" :size="16" /></button></td>
            </tr>
          </tbody>
        </table>
      </div>
      <div class="flex items-center justify-between text-sm text-muted">
        <span>{{ total }} empleados</span>
        <div class="flex gap-2">
          <button type="button" class="btn-outline h-9 px-3" :disabled="page <= 1" @click="page--">Anterior</button>
          <button type="button" class="btn-outline h-9 px-3" :disabled="page * limit >= total" @click="page++">Siguiente</button>
        </div>
      </div>
    </template>

    <template v-else>
      <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="max-w-2xl text-sm text-muted">Los cargos definen la función del empleado en la empresa. Un empleado puede tener varios. Los cargos marcados como <b>vendedor</b> permiten que el empleado sea el vendedor de una venta (comisiones).</p>
        <button type="button" class="btn-primary" @click="nuevoCargo"><Icon name="plus" :size="18" /> Nuevo cargo</button>
      </div>
      <div class="overflow-x-auto">
        <table class="w-full min-w-[480px] border-collapse text-sm">
          <thead class="bg-canvas"><tr><th class="th">Cargo</th><th class="th">Vendedor</th><th class="th text-right">Empleados</th><th class="th">Estado</th><th class="th"><span class="sr-only">Acciones</span></th></tr></thead>
          <tbody>
            <tr v-for="c in cargos" :key="c.id" :class="c.activo != 1 ? 'text-muted' : ''">
              <td class="td font-medium">{{ c.nombre }}</td>
              <td class="td">{{ c.es_vendedor == 1 ? 'Sí' : '—' }}</td>
              <td class="td num text-right">{{ c.empleados }}</td>
              <td class="td">{{ c.activo == 1 ? 'Activo' : 'Inactivo' }}</td>
              <td class="td text-right"><button type="button" class="btn-ghost h-9 px-3" aria-label="Editar" @click="editarCargo(c)"><Icon name="edit" :size="16" /></button></td>
            </tr>
          </tbody>
        </table>
      </div>
    </template>
  </section>

  <DrawerDialog v-if="form" :title="form.id ? 'Editar empleado' : 'Nuevo empleado'" width="620px" @close="form = null">
    <form id="form-emp" class="flex flex-col gap-4" @submit.prevent="guardar">
      <div role="alert" v-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink">{{ error }}</div>
      <IdentificacionPersona id="em-id" v-model:identificacion="form.identificacion" v-model:tipo="form.tipo_identificacion" v-model:nombre="form.nombre" v-model:direccion="form.direccion" :con-direccion="true" etiqueta="Cédula del empleado" />
      <div class="grid gap-3 sm:grid-cols-2">
        <div><label for="em-mail" class="label">Correo</label><input id="em-mail" v-model="form.email" type="email" class="input" /></div>
        <div><label for="em-tel" class="label">Teléfono</label><input id="em-tel" v-model="form.telefono" class="input" inputmode="tel" /></div>
        <div><label for="em-fi" class="label">Fecha de ingreso</label><input id="em-fi" v-model="form.fecha_ingreso" type="date" class="input" /></div>
      </div>
      <fieldset>
        <legend class="label">Cargos</legend>
        <div class="grid gap-2 sm:grid-cols-2">
          <label v-for="c in cargos.filter((x) => x.activo == 1 || form.cargo_ids.includes(x.id))" :key="c.id" class="flex cursor-pointer items-center gap-2 rounded-ctl border border-line px-3 py-2.5 text-sm has-[:checked]:border-brand has-[:checked]:bg-brand-tint">
            <input v-model="form.cargo_ids" type="checkbox" :value="c.id" class="size-[18px] accent-brand" />{{ c.nombre }}<span v-if="c.es_vendedor == 1" class="badge ml-auto bg-accent-tint text-accent-ink">Vendedor</span>
          </label>
        </div>
        <p v-if="!cargos.length" class="text-sm text-muted">Primero cree cargos en la pestaña Cargos.</p>
      </fieldset>
      <label v-if="form.id" class="flex items-center gap-2 text-sm"><input v-model="form.activo" type="checkbox" class="size-[18px] accent-brand" /> Empleado activo</label>
    </form>
    <template #footer><button type="button" class="btn-ghost" @click="form = null">Cancelar</button><button type="submit" form="form-emp" class="btn-primary">Guardar</button></template>
  </DrawerDialog>

  <DrawerDialog v-if="cargo" :title="cargo.id ? 'Editar cargo' : 'Nuevo cargo'" width="440px" @close="cargo = null">
    <form id="form-cargo" class="flex flex-col gap-4" @submit.prevent="guardarCargo">
      <div role="alert" v-if="errorCargo" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink">{{ errorCargo }}</div>
      <div><label for="cg-n" class="label">Nombre del cargo</label><input id="cg-n" v-model="cargo.nombre" class="input" maxlength="100" required autofocus /></div>
      <label class="flex items-start gap-2 text-sm"><input v-model="cargo.es_vendedor" type="checkbox" class="mt-0.5 size-[18px] accent-brand" /><span>Es cargo de vendedor<span class="block text-xs text-muted">Los empleados con este cargo pueden registrarse como vendedor en las ventas.</span></span></label>
      <label v-if="cargo.id" class="flex items-center gap-2 text-sm"><input v-model="cargo.activo" type="checkbox" class="size-[18px] accent-brand" /> Activo</label>
    </form>
    <template #footer><button type="button" class="btn-ghost" @click="cargo = null">Cancelar</button><button type="submit" form="form-cargo" class="btn-primary">Guardar</button></template>
  </DrawerDialog>
</template>
