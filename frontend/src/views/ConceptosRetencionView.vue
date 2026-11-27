<script setup>
import { onMounted, ref } from 'vue'
import Icon from '../components/Icon.vue'
import DrawerDialog from '../components/DrawerDialog.vue'
import { api, errorMessage } from '../lib/api'
import { useToast } from '../stores/toast'

const toast = useToast()
const items = ref([])
const form = ref(null)
const error = ref('')
const estadoSri = { BIEN: 'Bienes', SERVICIO: 'Servicios' }

async function cargar() { items.value = (await api.get('/retencion-conceptos')).data }
onMounted(cargar)
const nuevo = () => { error.value = ''; form.value = { impuesto: 'RENTA', codigo: '', nombre: '', porcentaje: '', sugerido_para: '', activo: true } }
const editar = (c) => { error.value = ''; form.value = { ...c, activo: c.activo == 1, sugerido_para: c.sugerido_para ?? '' } }
async function guardar() {
  error.value = ''
  try {
    if (form.value.id) await api.put(`/retencion-conceptos/${form.value.id}`, form.value)
    else await api.post('/retencion-conceptos', form.value)
    form.value = null
    toast.ok('Concepto guardado.')
    cargar()
  } catch (e) { error.value = errorMessage(e) }
}
</script>

<template>
  <section class="card flex flex-col gap-4 p-4 sm:p-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <p class="max-w-2xl text-sm text-muted">Catálogo de retenciones usado al emitir comprobantes de retención. Los porcentajes son un punto de partida: contrástelos con la tabla vigente del SRI y ajústelos aquí.</p>
      <button data-atajo="nuevo" type="button" class="btn-primary" @click="nuevo"><Icon name="plus" :size="18" /> Nuevo concepto</button>
    </div>
    <div class="overflow-x-auto">
      <table class="w-full min-w-[640px] border-collapse text-sm">
        <thead class="bg-canvas"><tr><th class="th">Impuesto</th><th class="th">Código</th><th class="th">Concepto</th><th class="th text-right">%</th><th class="th">Sugerido para</th><th class="th">Estado</th><th class="th"><span class="sr-only">Acciones</span></th></tr></thead>
        <tbody>
          <tr v-for="c in items" :key="c.id" :class="c.activo != 1 ? 'text-muted' : ''">
            <td class="td"><span class="badge" :class="c.impuesto === 'RENTA' ? 'bg-brand-tint text-brand-deep' : 'bg-accent-tint text-accent-ink'">{{ c.impuesto === 'RENTA' ? 'Renta' : 'IVA' }}</span></td>
            <td class="td num">{{ c.codigo }}</td>
            <td class="td break-words">{{ c.nombre }}</td>
            <td class="td num text-right">{{ Number(c.porcentaje) }}</td>
            <td class="td">{{ estadoSri[c.sugerido_para] ?? '—' }}</td>
            <td class="td">{{ c.activo == 1 ? 'Activo' : 'Inactivo' }}</td>
            <td class="td text-right"><button type="button" class="btn-ghost h-9 px-3" aria-label="Editar" @click="editar(c)"><Icon name="edit" :size="16" /></button></td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
  <DrawerDialog v-if="form" :title="form.id ? 'Editar concepto' : 'Nuevo concepto'" width="560px" @close="form = null">
    <form id="form-cr" class="grid gap-3 sm:grid-cols-2" @submit.prevent="guardar">
      <div role="alert" v-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink sm:col-span-2">{{ error }}</div>
      <div><label for="cr-i" class="label">Impuesto</label><select id="cr-i" v-model="form.impuesto" class="input" :disabled="!!form.id"><option value="RENTA">Renta</option><option value="IVA">IVA</option></select></div>
      <div><label for="cr-c" class="label">Código SRI</label><input id="cr-c" v-model="form.codigo" class="input num" :disabled="!!form.id" required maxlength="10" /></div>
      <div class="sm:col-span-2"><label for="cr-n" class="label">Concepto</label><input id="cr-n" v-model="form.nombre" class="input" required maxlength="300" /></div>
      <div><label for="cr-p" class="label">Porcentaje</label><input id="cr-p" v-model="form.porcentaje" class="input num text-right" inputmode="decimal" required /></div>
      <div><label for="cr-s" class="label">Sugerido para</label><select id="cr-s" v-model="form.sugerido_para" class="input"><option value="">Ninguno</option><option value="BIEN">Compras de bienes</option><option value="SERVICIO">Servicios / gastos</option></select></div>
      <label v-if="form.id" class="flex items-center gap-2 text-sm"><input v-model="form.activo" type="checkbox" class="size-[18px] accent-brand" /> Activo</label>
    </form>
    <template #footer><button type="button" class="btn-ghost" @click="form = null">Cancelar</button><button type="submit" form="form-cr" class="btn-primary">Guardar</button></template>
  </DrawerDialog>
</template>
