<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import Icon from '../components/Icon.vue'
import DrawerDialog from '../components/DrawerDialog.vue'
import ModalDialog from '../components/ModalDialog.vue'
import { api, errorMessage } from '../lib/api'
import { fmtDateTime } from '../lib/format'
import { useAuth } from '../stores/auth'
import { useToast } from '../stores/toast'

const toast = useToast()
const auth = useAuth()
const items = ref([])
const puntos = ref([])
const q = ref('')
const sinPunto = ref(false)
const form = ref(null)
const clave = ref(null) // restablecer contraseña
const error = ref('')

async function cargar() {
  items.value = (await api.get('/usuarios', { params: { q: q.value || undefined, sin_punto: sinPunto.value ? 1 : undefined } })).data.items
}
onMounted(async () => {
  puntos.value = (await api.get('/catalogos')).data.puntos_emision
  cargar()
})
let t
watch([q, sinPunto], () => { clearTimeout(t); t = setTimeout(cargar, 250) })

const etiquetaPunto = (p) => `${p.establecimiento}-${p.punto_emision} · ${p.agencia}`
const roles = [['cajero', 'Cajero'], ['vendedor', 'Vendedor'], ['gerencia', 'Gerencia (solo reportes)'], ['supervisor', 'Supervisor'], ['admin', 'Administrador']]
const rolBadge = { admin: 'bg-navy text-white', supervisor: 'bg-brand-tint text-brand-deep', gerencia: 'bg-warn-tint text-warn-ink', vendedor: 'bg-accent-tint text-accent-ink', cajero: 'bg-canvas text-ink-2 border border-line' }
const esSupervisorPuro = (u) => (u.roles ?? [u.rol]).includes('supervisor') && !(u.roles ?? [u.rol]).includes('admin')
const esCajero = (u) => (u.roles ?? [u.rol]).includes('cajero')
const pendientes = computed(() => items.value.filter((u) => esCajero(u) && u.activo == 1 && !u.punto_emision_id).length)

const empleados = ref([])
onMounted(async () => { try { empleados.value = (await api.get('/empleados', { params: { limit: 200 } })).data.items } catch { /* sin empleados */ } })
const nuevo = () => { error.value = ''; form.value = { nombre: '', username: '', email: '', roles: ['cajero'], punto_emision_id: '', empleado_id: '', activo: true, password: '' } }
const editar = (u) => { error.value = ''; form.value = { ...u, roles: [...(u.roles ?? [u.rol])], punto_emision_id: u.punto_emision_id ?? '', empleado_id: u.empleado_id ?? '', activo: u.activo == 1 } }
async function guardar() {
  error.value = ''
  try {
    const f = form.value
    if (f.id) await api.put(`/usuarios/${f.id}`, f)
    else await api.post('/usuarios', f)
    toast.ok('Usuario guardado.')
    form.value = null
    cargar()
  } catch (e) { error.value = errorMessage(e) }
}

/** Asignación rápida del punto de emisión desde la lista. */
async function asignar(u, ev) {
  const anterior = u.punto_emision_id
  try {
    await api.put(`/usuarios/${u.id}`, { ...u, activo: u.activo == 1, punto_emision_id: ev.target.value || '' })
    toast.ok(`Punto de emisión de ${u.nombre} actualizado.`)
  } catch (e) {
    ev.target.value = anterior ?? ''
    toast.error(errorMessage(e))
  }
  cargar()
}

const abrirClave = (u) => { error.value = ''; clave.value = { id: u.id, nombre: u.nombre, password: '' } }
async function guardarClave() {
  error.value = ''
  try {
    await api.post(`/usuarios/${clave.value.id}/password`, { password: clave.value.password })
    toast.ok('Contraseña restablecida.')
    clave.value = null
  } catch (e) { error.value = errorMessage(e) }
}
</script>

<template>
  <section class="card flex flex-col gap-4 p-5">
    <div class="flex flex-wrap items-end gap-3">
      <div class="min-w-[240px] flex-1"><label for="u-q" class="label">Buscar</label><input id="u-q" v-model="q" class="input" placeholder="Nombre, usuario o correo" /></div>
      <label class="flex h-11 items-center gap-2 text-sm"><input v-model="sinPunto" type="checkbox" class="size-[18px] accent-brand" /> Solo sin punto de emisión</label>
      <button data-atajo="nuevo" type="button" class="btn-primary" @click="nuevo"><Icon name="plus" :size="18" /> Nuevo usuario</button>
    </div>

    <p v-if="pendientes" class="rounded-ctl bg-warn-tint px-4 py-3 text-sm font-medium text-warn-ink" role="status">
      {{ pendientes }} cajero(s) activo(s) no tienen punto de emisión y no podrán abrir caja hasta que se les asigne.
    </p>

    <div class="overflow-x-auto">
      <table class="w-full min-w-[820px] border-collapse text-sm">
        <thead class="bg-canvas"><tr><th class="th">Usuario</th><th class="th">Rol</th><th class="th">Punto de emisión</th><th class="th">Último ingreso</th><th class="th">Estado</th><th class="th"><span class="sr-only">Acciones</span></th></tr></thead>
        <tbody>
          <tr v-if="!items.length"><td colspan="6" class="td py-10 text-center text-muted">Sin usuarios.</td></tr>
          <tr v-for="u in items" :key="u.id" :class="u.activo == 1 ? '' : 'opacity-60'">
            <td class="td"><div class="font-medium">{{ u.nombre }}</div><div class="num text-xs text-muted">{{ u.username }} · {{ u.email }}</div></td>
            <td class="td"><div class="flex flex-wrap gap-1"><span v-for="r in u.roles ?? [u.rol]" :key="r" class="badge capitalize" :class="rolBadge[r]">{{ r }}</span></div><div v-if="esSupervisorPuro(u)" class="mt-1 text-xs" :class="u.punto_emision_id ? 'text-brand-deep' : 'text-muted'">{{ u.punto_emision_id ? `Supervisor de ${u.agencia ?? 'su agencia'}` : 'Supervisor global' }}</div></td>
            <td class="td">
              <label :for="`up-${u.id}`" class="sr-only">Punto de emisión de {{ u.nombre }}</label>
              <select :id="`up-${u.id}`" class="input h-10 min-w-[220px] text-sm" :class="esCajero(u) && !u.punto_emision_id ? 'border-warn' : ''" :value="u.punto_emision_id ?? ''" @change="asignar(u, $event)">
                <option value="">{{ esCajero(u) ? '— Sin asignar —' : esSupervisorPuro(u) ? 'Todas las agencias (global)' : 'Cualquiera (elige al abrir caja)' }}</option>
                <option v-for="p in puntos" :key="p.id" :value="p.id">{{ etiquetaPunto(p) }}</option>
              </select>
            </td>
            <td class="td text-muted">{{ u.ultimo_login ? fmtDateTime(u.ultimo_login) : 'Nunca' }}<span v-if="u.debe_cambiar_password == 1" class="badge ml-2 bg-warn-tint text-warn-ink">Clave pendiente</span></td>
            <td class="td"><span class="badge" :class="u.activo == 1 ? 'bg-ok-tint text-ok-ink' : 'bg-bad-tint text-bad-ink'">{{ u.activo == 1 ? 'Activo' : 'Inactivo' }}</span></td>
            <td class="td whitespace-nowrap text-right">
              <button type="button" class="btn-outline h-9 px-3" aria-label="Editar" @click="editar(u)"><Icon name="edit" :size="16" /></button>
              <button type="button" class="btn-ghost h-9 px-3" aria-label="Restablecer contraseña" title="Restablecer contraseña" @click="abrirClave(u)"><Icon name="lock" :size="16" /></button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>

  <DrawerDialog v-if="form" :title="form.id ? 'Editar usuario' : 'Nuevo usuario'" width="600px" @close="form = null">
    <form id="form-usr" class="grid gap-4 sm:grid-cols-2" @submit.prevent="guardar">
      <div role="alert" v-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink sm:col-span-2">{{ error }}</div>
      <div class="sm:col-span-2"><label for="f-nom" class="label">Nombre completo</label><input id="f-nom" v-model="form.nombre" class="input" required /></div>
      <div><label for="f-usr" class="label">Usuario</label><input id="f-usr" v-model="form.username" class="input num" required autocomplete="off" placeholder="nombre.apellido" /></div>
      <div><label for="f-em" class="label">Correo</label><input id="f-em" v-model="form.email" type="email" class="input" required /></div>
      <fieldset class="sm:col-span-2">
        <legend class="label">Roles <span class="font-normal text-muted">(puede tener más de uno)</span></legend>
        <div class="flex flex-wrap gap-2">
          <label v-for="[v, n] in roles" :key="v" class="flex h-10 cursor-pointer items-center gap-2 rounded-ctl border border-line px-3 text-sm font-medium has-[:checked]:border-brand has-[:checked]:bg-brand-tint has-[:checked]:text-brand-deep has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-brand">
            <input v-model="form.roles" type="checkbox" :value="v" class="size-4" />{{ n }}
          </label>
        </div>
        <p v-if="!form.roles.length" class="mt-1 text-xs font-medium text-bad-ink">Seleccione al menos un rol.</p>
        <p v-else class="mt-1 text-xs text-muted">Los permisos se suman. Con supervisor o administrador ve todas las ventas aunque también sea cajero o vendedor.</p>
      </fieldset>
      <div><label for="f-pto" class="label">{{ form.roles.includes('supervisor') && !form.roles.includes('admin') ? 'Agencia / punto de emisión' : 'Punto de emisión' }} {{ form.roles.includes('cajero') ? '(obligatorio)' : '' }}</label>
        <select id="f-pto" v-model="form.punto_emision_id" class="input" :required="form.roles.includes('cajero')">
          <option value="">{{ form.roles.includes('cajero') ? 'Seleccione…' : form.roles.includes('supervisor') && !form.roles.includes('admin') ? 'Todas las agencias (supervisor global)' : 'Cualquiera' }}</option>
          <option v-for="p in puntos" :key="p.id" :value="p.id">{{ etiquetaPunto(p) }}</option>
        </select></div>
      <div class="sm:col-span-2"><label for="f-emp" class="label">Empleado vinculado <span class="font-normal text-muted">(opcional)</span></label>
        <select id="f-emp" v-model="form.empleado_id" class="input"><option value="">Sin empleado</option><option v-for="e in empleados" :key="e.id" :value="e.id" :disabled="e.usuario_id && e.usuario_id !== form.id">{{ e.nombre }}{{ e.usuario_id && e.usuario_id !== form.id ? ` (ya vinculado a ${e.usuario})` : '' }}</option></select>
        <p class="mt-1 text-xs text-muted">Un usuario no necesita ser empleado. Si lo es, sus ventas muestran el nombre del empleado como vendedor.</p></div>
      <p class="text-xs text-muted sm:col-span-2">El cajero solo puede vender en su punto de emisión. El vendedor crea proformas (su agencia aparece en el PDF). El administrador elige la agencia al abrir caja. <b>Supervisor:</b> con agencia asignada solo ve y opera lo de esa agencia (supervisor local); sin agencia ve y opera todas (supervisor global).</p>
      <div v-if="!form.id" class="sm:col-span-2"><label for="f-pw" class="label">Contraseña inicial (mínimo 8)</label><input id="f-pw" v-model="form.password" type="text" class="input" minlength="8" required autocomplete="off" /><p class="mt-1 text-xs text-muted">El usuario deberá cambiarla al ingresar.</p></div>
      <label v-if="form.id" class="flex items-center gap-2 text-sm sm:col-span-2"><input v-model="form.activo" type="checkbox" class="size-[18px] accent-brand" :disabled="form.id === auth.user.id" /> Usuario activo</label>
    </form>
    <template #footer><button type="button" class="btn-ghost" @click="form = null">Cancelar</button><button type="submit" form="form-usr" class="btn-primary">Guardar</button></template>
  </DrawerDialog>

  <ModalDialog v-if="clave" title="Restablecer contraseña" width="440px" @close="clave = null">
    <form id="form-clave" class="flex flex-col gap-3" @submit.prevent="guardarClave">
      <p class="text-sm text-muted">Nueva contraseña temporal para <b>{{ clave.nombre }}</b>. Deberá cambiarla al ingresar.</p>
      <div role="alert" v-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink">{{ error }}</div>
      <div><label for="rc-pw" class="label">Contraseña temporal (mínimo 8)</label><input id="rc-pw" v-model="clave.password" class="input" minlength="8" required autocomplete="off" /></div>
    </form>
    <template #footer><button type="button" class="btn-ghost" @click="clave = null">Cancelar</button><button type="submit" form="form-clave" class="btn-primary">Restablecer</button></template>
  </ModalDialog>
</template>
