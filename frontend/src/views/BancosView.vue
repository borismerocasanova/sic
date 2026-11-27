<script setup>
import { onMounted, ref } from 'vue'
import Icon from '../components/Icon.vue'
import DrawerDialog from '../components/DrawerDialog.vue'
import { api, errorMessage } from '../lib/api'
import { useToast } from '../stores/toast'

const toast = useToast()
const cuentas = ref([])
const entidades = ref([])
const formC = ref(null)
const formE = ref(null)
const tarjetas = ref([])
const formT = ref(null)
const error = ref('')

async function cargar() {
  const [c, e, t] = await Promise.all([api.get('/cuentas-bancarias'), api.get('/entidades-financieras'), api.get('/tipos-tarjeta')])
  tarjetas.value = t.data.items
  cuentas.value = c.data.items
  entidades.value = e.data.items
}
onMounted(cargar)

const nuevaC = () => { error.value = ''; formC.value = { entidad_id: '', tipo_cuenta: 'CORRIENTE', numero: '', titular: '', alias: '', activo: true } }
const editarC = (c) => { error.value = ''; formC.value = { ...c, titular: c.titular ?? '', alias: c.alias ?? '', activo: c.activo == 1 } }
async function guardarC() {
  error.value = ''
  try {
    const f = formC.value
    if (f.id) await api.put(`/cuentas-bancarias/${f.id}`, f)
    else await api.post('/cuentas-bancarias', f)
    toast.ok('Cuenta guardada.')
    formC.value = null
    cargar()
  } catch (e) { error.value = errorMessage(e) }
}

const nuevaT = () => { error.value = ''; formT.value = { nombre: '', activo: true } }
const editarT = (t) => { error.value = ''; formT.value = { ...t, activo: t.activo == 1 } }
async function guardarT() {
  error.value = ''
  try {
    const f = formT.value
    if (f.id) await api.put(`/tipos-tarjeta/${f.id}`, f)
    else await api.post('/tipos-tarjeta', f)
    toast.ok('Tipo de tarjeta guardado.')
    formT.value = null
    cargar()
  } catch (e) { error.value = errorMessage(e) }
}

const nuevaE = () => { error.value = ''; formE.value = { nombre: '', activo: true } }
const editarE = (e) => { error.value = ''; formE.value = { ...e, activo: e.activo == 1 } }
async function guardarE() {
  error.value = ''
  try {
    const f = formE.value
    if (f.id) await api.put(`/entidades-financieras/${f.id}`, f)
    else await api.post('/entidades-financieras', f)
    toast.ok('Entidad guardada.')
    formE.value = null
    cargar()
  } catch (e) { error.value = errorMessage(e) }
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <section class="card flex flex-col gap-4 p-5">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 class="text-lg font-bold">Cuentas bancarias de la empresa</h2>
          <p class="text-sm text-muted">Cuentas que reciben los depósitos y transferencias de los clientes. Se eligen al cobrar con «Otros con utilización del sistema financiero».</p>
        </div>
        <button data-atajo="nuevo" type="button" class="btn-primary" @click="nuevaC"><Icon name="plus" :size="18" /> Nueva cuenta</button>
      </div>
      <div class="overflow-x-auto">
        <table class="w-full min-w-[720px] border-collapse text-sm">
          <thead class="bg-canvas"><tr><th class="th">Entidad</th><th class="th">Tipo</th><th class="th">Número</th><th class="th">Titular / alias</th><th class="th text-right">Pagos recibidos</th><th class="th">Estado</th><th class="th"><span class="sr-only">Acciones</span></th></tr></thead>
          <tbody>
            <tr v-if="!cuentas.length"><td colspan="7" class="td py-10 text-center text-muted">Aún no hay cuentas. Agregue al menos una para poder cobrar con transferencia o depósito.</td></tr>
            <tr v-for="c in cuentas" :key="c.id" :class="c.activo == 1 ? '' : 'opacity-60'">
              <td class="td font-medium">{{ c.entidad }}</td>
              <td class="td capitalize">{{ c.tipo_cuenta.toLowerCase() }}</td>
              <td class="td num">{{ c.numero }}</td>
              <td class="td text-ink-2">{{ [c.alias, c.titular].filter(Boolean).join(' · ') }}</td>
              <td class="td num text-right">{{ c.usos }}</td>
              <td class="td"><span class="badge" :class="c.activo == 1 ? 'bg-ok-tint text-ok-ink' : 'bg-bad-tint text-bad-ink'">{{ c.activo == 1 ? 'Activa' : 'Inactiva' }}</span></td>
              <td class="td text-right"><button type="button" class="btn-outline h-9 px-3" aria-label="Editar cuenta" @click="editarC(c)"><Icon name="edit" :size="16" /></button></td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <section class="card flex flex-col gap-4 p-5">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 class="text-lg font-bold">Entidades financieras</h2>
          <p class="text-sm text-muted">Bancos y cooperativas disponibles como origen del pago y para registrar cuentas.</p>
        </div>
        <button type="button" class="btn-outline" @click="nuevaE"><Icon name="plus" :size="18" /> Nueva entidad</button>
      </div>
      <ul class="grid gap-2 sm:grid-cols-2 xl:grid-cols-3">
        <li v-for="e in entidades" :key="e.id" class="flex items-center justify-between gap-3 rounded-ctl border border-line px-4 py-2.5" :class="e.activo == 1 ? '' : 'opacity-60'">
          <span class="min-w-0"><span class="block text-sm font-medium">{{ e.nombre }}</span><span class="text-xs text-muted">{{ e.cuentas }} cuenta(s) · {{ e.usos }} pago(s)</span></span>
          <button type="button" class="btn-ghost h-9 px-2.5" :aria-label="`Editar ${e.nombre}`" @click="editarE(e)"><Icon name="edit" :size="16" /></button>
        </li>
      </ul>
    </section>

    <section class="card flex flex-col gap-4 p-5">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 class="text-lg font-bold">Tipos de tarjeta</h2>
          <p class="text-sm text-muted">Se elige uno al cobrar con tarjeta de débito o crédito. Desactive los que ya no se usen.</p>
        </div>
        <button type="button" class="btn-outline" @click="nuevaT"><Icon name="plus" :size="18" /> Nuevo tipo</button>
      </div>
      <ul class="grid gap-2 sm:grid-cols-2 xl:grid-cols-3">
        <li v-for="t in tarjetas" :key="t.id" class="flex items-center justify-between gap-3 rounded-ctl border border-line px-4 py-2.5" :class="t.activo == 1 ? '' : 'opacity-60'">
          <span class="min-w-0"><span class="block text-sm font-medium">{{ t.nombre }}</span><span class="text-xs text-muted">{{ t.usos }} pago(s)<template v-if="t.activo != 1"> · inactivo</template></span></span>
          <button type="button" class="btn-ghost h-9 px-2.5" :aria-label="`Editar ${t.nombre}`" @click="editarT(t)"><Icon name="edit" :size="16" /></button>
        </li>
      </ul>
    </section>
  </div>

  <DrawerDialog v-if="formT" :title="formT.id ? 'Editar tipo de tarjeta' : 'Nuevo tipo de tarjeta'" width="440px" @close="formT = null">
    <form id="form-tt" class="flex flex-col gap-4" @submit.prevent="guardarT">
      <div role="alert" v-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink">{{ error }}</div>
      <div><label for="t-nom" class="label">Nombre</label><input id="t-nom" v-model="formT.nombre" class="input" required maxlength="30" placeholder="VISA" /></div>
      <label v-if="formT.id" class="flex items-center gap-2 text-sm"><input v-model="formT.activo" type="checkbox" class="size-[18px] accent-brand" /> Tipo activo (se ofrece al cobrar)</label>
      <p v-if="formT.id" class="text-xs text-muted">Al cambiar el nombre, los pagos ya registrados conservan el nombre anterior.</p>
    </form>
    <template #footer><button type="button" class="btn-ghost" @click="formT = null">Cancelar</button><button type="submit" form="form-tt" class="btn-primary">Guardar</button></template>
  </DrawerDialog>

  <DrawerDialog v-if="formC" :title="formC.id ? 'Editar cuenta bancaria' : 'Nueva cuenta bancaria'" width="560px" @close="formC = null">
    <form id="form-cta" class="grid gap-4 sm:grid-cols-2" @submit.prevent="guardarC">
      <div role="alert" v-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink sm:col-span-2">{{ error }}</div>
      <div class="sm:col-span-2"><label for="c-ent" class="label">Entidad financiera</label>
        <select id="c-ent" v-model="formC.entidad_id" class="input" required><option value="" disabled>Seleccione…</option><option v-for="e in entidades.filter((x) => x.activo == 1 || x.id == formC.entidad_id)" :key="e.id" :value="e.id">{{ e.nombre }}</option></select></div>
      <div><label for="c-tipo" class="label">Tipo de cuenta</label><select id="c-tipo" v-model="formC.tipo_cuenta" class="input"><option value="CORRIENTE">Corriente</option><option value="AHORROS">Ahorros</option></select></div>
      <div><label for="c-num" class="label">Número de cuenta</label><input id="c-num" v-model="formC.numero" class="input num" required maxlength="30" /></div>
      <div class="sm:col-span-2"><label for="c-tit" class="label">Titular</label><input id="c-tit" v-model="formC.titular" class="input" placeholder="EMPRESA  S.A." /></div>
      <div class="sm:col-span-2"><label for="c-ali" class="label">Alias (opcional)</label><input id="c-ali" v-model="formC.alias" class="input" placeholder="Cuenta principal" /></div>
      <label v-if="formC.id" class="flex items-center gap-2 text-sm sm:col-span-2"><input v-model="formC.activo" type="checkbox" class="size-[18px] accent-brand" /> Cuenta activa (se ofrece al cobrar)</label>
    </form>
    <template #footer><button type="button" class="btn-ghost" @click="formC = null">Cancelar</button><button type="submit" form="form-cta" class="btn-primary">Guardar</button></template>
  </DrawerDialog>

  <DrawerDialog v-if="formE" :title="formE.id ? 'Editar entidad' : 'Nueva entidad financiera'" width="440px" @close="formE = null">
    <form id="form-ent" class="flex flex-col gap-4" @submit.prevent="guardarE">
      <div role="alert" v-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink">{{ error }}</div>
      <div><label for="e-nom" class="label">Nombre</label><input id="e-nom" v-model="formE.nombre" class="input" required maxlength="120" /></div>
      <label v-if="formE.id" class="flex items-center gap-2 text-sm"><input v-model="formE.activo" type="checkbox" class="size-[18px] accent-brand" /> Entidad activa</label>
    </form>
    <template #footer><button type="button" class="btn-ghost" @click="formE = null">Cancelar</button><button type="submit" form="form-ent" class="btn-primary">Guardar</button></template>
  </DrawerDialog>
</template>
