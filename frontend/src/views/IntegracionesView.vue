<script setup>
import { onMounted, ref } from 'vue'
import Icon from '../components/Icon.vue'
import DrawerDialog from '../components/DrawerDialog.vue'
import ModalDialog from '../components/ModalDialog.vue'
import { API_URL, api, errorMessage } from '../lib/api'
import { fmtDateTime } from '../lib/format'
import { useToast } from '../stores/toast'
import { useDialogo } from '../stores/dialogo'

const toast = useToast()
const dialogo = useDialogo()
const items = ref([])
const form = ref(null)
const error = ref('')
const llave = ref(null) // { nombre, llave } mostrada una sola vez
const copiado = ref(false)

const base = (/^https?:\/\//.test(API_URL) ? API_URL : `${location.origin}${API_URL}`) + '/sync'

async function cargar() { items.value = (await api.get('/integraciones')).data.items }
onMounted(cargar)

const nueva = () => { error.value = ''; form.value = { nombre: '', permiso: 'ESCRITURA', activo: true } }
const editar = (i) => { error.value = ''; form.value = { ...i, activo: i.activo == 1 } }
async function guardar() {
  error.value = ''
  try {
    const f = form.value
    if (f.id) {
      await api.put(`/integraciones/${f.id}`, f)
      toast.ok('Integración actualizada.')
    } else {
      const { data } = await api.post('/integraciones', f)
      llave.value = { nombre: f.nombre, llave: data.llave }
    }
    form.value = null
    cargar()
  } catch (e) { error.value = errorMessage(e) }
}
async function regenerar(i) {
  if (!(await dialogo.confirmar(`¿Generar una llave nueva para «${i.nombre}»? La actual dejará de funcionar de inmediato.`))) return
  try { llave.value = { nombre: i.nombre, llave: (await api.post(`/integraciones/${i.id}/llave`)).data.llave }; cargar() } catch (e) { toast.error(errorMessage(e)) }
}
async function copiar() {
  try { await navigator.clipboard.writeText(llave.value.llave); copiado.value = true; setTimeout(() => (copiado.value = false), 2500) } catch { toast.error('No se pudo copiar: selecciónela y use Ctrl+C.') }
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <section class="card flex flex-col gap-4 p-5">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="max-w-2xl">
          <h2 class="text-lg font-bold">Aplicaciones externas</h2>
          <p class="text-sm text-muted">Cada aplicación que sincronice productos (crear, precios, costos, mínimos, stock) usa su propia llave. La llave se muestra una sola vez al crearla.</p>
        </div>
        <button data-atajo="nuevo" type="button" class="btn-primary" @click="nueva"><Icon name="plus" :size="18" /> Nueva integración</button>
      </div>

      <div class="overflow-x-auto">
        <table class="w-full min-w-[760px] border-collapse text-sm">
          <thead class="bg-canvas"><tr><th class="th">Nombre</th><th class="th">Llave</th><th class="th">Permiso</th><th class="th">Último uso</th><th class="th">Última sincronización</th><th class="th">Estado</th><th class="th"><span class="sr-only">Acciones</span></th></tr></thead>
          <tbody>
            <tr v-if="!items.length"><td colspan="7" class="td py-10 text-center text-muted">Aún no hay integraciones.</td></tr>
            <tr v-for="i in items" :key="i.id" :class="i.activo == 1 ? '' : 'opacity-60'">
              <td class="td font-medium">{{ i.nombre }}</td>
              <td class="td num text-muted">sic_{{ i.prefijo }}…</td>
              <td class="td"><span class="badge" :class="i.permiso === 'ESCRITURA' ? 'bg-accent-tint text-accent-ink' : 'bg-brand-tint text-brand-deep'">{{ i.permiso === 'ESCRITURA' ? 'Lectura y escritura' : 'Solo lectura' }}</span></td>
              <td class="td text-muted">{{ i.ultimo_uso ? fmtDateTime(i.ultimo_uso) : 'Nunca' }}</td>
              <td class="td text-muted">{{ i.ultima_sync ? fmtDateTime(i.ultima_sync) : '—' }}<span v-if="Number(i.errores_7d) > 0" class="badge ml-2 bg-warn-tint text-warn-ink">{{ i.errores_7d }} errores (7 d)</span></td>
              <td class="td"><span class="badge" :class="i.activo == 1 ? 'bg-ok-tint text-ok-ink' : 'bg-bad-tint text-bad-ink'">{{ i.activo == 1 ? 'Activa' : 'Desactivada' }}</span></td>
              <td class="td whitespace-nowrap text-right">
                <button type="button" class="btn-outline h-9 px-3" aria-label="Editar" @click="editar(i)"><Icon name="edit" :size="16" /></button>
                <button type="button" class="btn-ghost h-9 px-3" title="Generar llave nueva" @click="regenerar(i)"><Icon name="lock" :size="16" /> Llave</button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>

    <section class="card p-5">
      <h2 class="text-lg font-bold">Cómo conectar la aplicación</h2>
      <dl class="mt-3 grid gap-x-6 gap-y-3 text-sm sm:grid-cols-[180px_1fr]">
        <dt class="text-muted">URL base</dt><dd class="num break-all">{{ base }}</dd>
        <dt class="text-muted">Autenticación</dt><dd>Cabecera <span class="num">X-API-Key: sic_…</span></dd>
        <dt class="text-muted">Consultar productos</dt><dd class="num">GET /productos?desde=AAAA-MM-DD</dd>
        <dt class="text-muted">Crear / actualizar</dt><dd class="num">POST /productos &nbsp;<span class="font-sans text-muted">(lote de hasta 500; <span class="num">"simular": true</span> para probar sin guardar)</span></dd>
      </dl>
      <p class="mt-3 text-sm text-muted">Documentación completa con ejemplos: <span class="num">docs/API-SINCRONIZACION.md</span> en el proyecto.</p>
    </section>
  </div>

  <DrawerDialog v-if="form" :title="form.id ? 'Editar integración' : 'Nueva integración'" width="480px" @close="form = null">
    <form id="form-int" class="flex flex-col gap-4" @submit.prevent="guardar">
      <div role="alert" v-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink">{{ error }}</div>
      <div><label for="i-nom" class="label">Nombre de la aplicación</label><input id="i-nom" v-model="form.nombre" class="input" required minlength="3" maxlength="100" placeholder="Sistema contable, tienda en línea…" /></div>
      <div><label for="i-per" class="label">Permiso</label>
        <select id="i-per" v-model="form.permiso" class="input"><option value="ESCRITURA">Lectura y escritura (crea y modifica productos)</option><option value="LECTURA">Solo lectura</option></select></div>
      <label v-if="form.id" class="flex items-center gap-2 text-sm"><input v-model="form.activo" type="checkbox" class="size-[18px] accent-brand" /> Integración activa</label>
    </form>
    <template #footer><button type="button" class="btn-ghost" @click="form = null">Cancelar</button><button type="submit" form="form-int" class="btn-primary">{{ form.id ? 'Guardar' : 'Crear y generar llave' }}</button></template>
  </DrawerDialog>

  <ModalDialog v-if="llave" title="Llave de API" width="560px" :closable="false">
    <p class="text-sm">Llave de <b>{{ llave.nombre }}</b>. <b class="text-bad-ink">Cópiela ahora:</b> por seguridad no se volverá a mostrar.</p>
    <div class="mt-3 rounded-ctl border border-line bg-canvas p-3"><code class="num block break-all text-[13px]" data-testid="llave">{{ llave.llave }}</code></div>
    <button type="button" class="btn-outline mt-3" @click="copiar"><Icon :name="copiado ? 'check' : 'download'" :size="16" /> {{ copiado ? 'Copiada' : 'Copiar llave' }}</button>
    <template #footer><button type="button" class="btn-primary" @click="llave = null">Ya la guardé</button></template>
  </ModalDialog>
</template>
