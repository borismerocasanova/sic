<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { useDialogo } from '../stores/dialogo'
import { useToast } from '../stores/toast'

/** Importar productos desde un CSV: plantilla → revisión (sin guardar nada) → importación. */
const router = useRouter()
const toast = useToast()
const dialogo = useDialogo()
const guia = ref([])
const maxFilas = ref(5000)
const ests = ref([])
const estab = ref('')
const archivo = ref(null)
const entrada = ref(null)
const revision = ref(null) // respuesta de la revisión
const resultado = ref(null) // respuesta de la importación
const trabajando = ref(false)
const filtro = ref('todos')

onMounted(async () => {
  guia.value = (await api.get('/productos/importar/guia')).data.columnas
  ests.value = (await api.get('/catalogos')).data.establecimientos ?? []
  if (ests.value.length === 1) estab.value = ests.value[0].codigo
})

async function plantilla() {
  try {
    const { data } = await api.get('/productos/importar/plantilla', { responseType: 'blob' })
    const a = document.createElement('a'); a.href = URL.createObjectURL(data); a.download = 'plantilla-productos.csv'; a.click(); URL.revokeObjectURL(a.href)
  } catch (e) { toast.error(errorMessage(e)) }
}

function elegir(e) {
  archivo.value = e.target.files?.[0] ?? null
  revision.value = null
  resultado.value = null
  filtro.value = 'todos'
}
async function enviar(simular) {
  const fd = new FormData()
  fd.append('archivo', archivo.value)
  fd.append('simular', simular ? '1' : '0')
  if (estab.value) fd.append('establecimiento', estab.value)
  return (await api.post('/productos/importar', fd)).data
}
async function revisar() {
  trabajando.value = true
  try { revision.value = await enviar(true); filtro.value = revision.value.resumen.error ? 'error' : 'todos' } catch (e) { revision.value = null; toast.error(errorMessage(e)) } finally { trabajando.value = false }
}
const aplicables = computed(() => (revision.value ? revision.value.resumen.creado + revision.value.resumen.actualizado : 0))
async function importar() {
  const r = revision.value.resumen
  const msg = `Se crearán ${r.creado} producto(s) y se actualizarán ${r.actualizado}.` + (r.error ? ` Las ${r.error} fila(s) con error no se importarán.` : '') + ' Los cambios de precio y de stock quedan en el historial del producto.'
  if (!(await dialogo.confirmar(msg, { titulo: 'Importar productos', aceptar: 'Importar' }))) return
  trabajando.value = true
  try { resultado.value = await enviar(false); revision.value = null; toast.ok('Importación terminada.') } catch (e) { toast.error(errorMessage(e)) } finally { trabajando.value = false }
}
function otro() { archivo.value = null; revision.value = null; resultado.value = null; if (entrada.value) entrada.value.value = '' }

const vista = computed(() => revision.value ?? resultado.value)
const filas = computed(() => (vista.value ? vista.value.filas.filter((f) => filtro.value === 'todos' || f.resultado === filtro.value) : []))
const etiqueta = {
  creado: ['Nuevo', 'bg-ok-tint text-ok-ink'], actualizado: ['Se actualiza', 'bg-brand-tint text-brand-deep'], sin_cambios: ['Sin cambios', 'bg-canvas text-ink-2'], error: ['Error', 'bg-bad-tint text-bad-ink'],
}
const etiquetaFinal = { creado: 'Creado', actualizado: 'Actualizado' }
const nombreCampo = { nombre: 'nombre', precio: 'precio', costo: 'costo', stock: 'stock', stock_minimo: 'stock mínimo', categoria_id: 'categoría', marca_id: 'marca', impuesto_id: 'IVA', codigo_barras: 'código de barras', precio_minimo: 'precio mínimo', activo: 'estado', tipo: 'tipo', modelo: 'modelo' }
const campos = (f) => f.campos.map((c) => nombreCampo[c] ?? c).join(', ')
</script>

<template>
  <div class="mx-auto flex max-w-5xl flex-col gap-5 pb-6">
    <div class="flex items-center gap-3"><button type="button" class="btn-ghost h-10 px-3" @click="router.push('/productos')">← Productos</button><h1 class="text-xl font-bold">Importar productos desde CSV</h1></div>

    <section class="card flex flex-col gap-4 p-4 sm:p-5">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="max-w-2xl text-sm text-ink-2"><b>1.</b> Descargue la plantilla, llénela en Excel (guardar como CSV) y súbala. <b>2.</b> Revise lo que se hará: nada se guarda hasta que lo confirme. Si el código ya existe, el producto se actualiza con las columnas que tengan valor; las celdas vacías no cambian nada.</p>
        <button type="button" class="btn-outline" @click="plantilla"><Icon name="download" :size="16" /> Descargar plantilla</button>
      </div>
      <details class="rounded-ctl border border-line px-3 py-2 text-sm">
        <summary class="cursor-pointer font-medium">Columnas de la plantilla (solo <span class="num">codigo</span>, <span class="num">nombre</span> y <span class="num">pvp</span> son obligatorias al crear)</summary>
        <div class="mt-2 overflow-x-auto">
          <table class="w-full min-w-[560px] border-collapse text-sm">
            <thead class="bg-canvas"><tr><th class="th">Columna</th><th class="th">Qué lleva</th><th class="th">Ejemplo</th></tr></thead>
            <tbody><tr v-for="c in guia" :key="c.columna"><td class="td num font-medium">{{ c.columna }}<span v-if="c.requerida" class="text-bad-ink"> *</span></td><td class="td">{{ c.descripcion }}</td><td class="td num text-xs">{{ c.ejemplo }}</td></tr></tbody>
          </table>
        </div>
        <p class="mt-2 text-xs text-muted">Hasta {{ maxFilas }} filas por archivo. Se aceptan separadores «;» o «,» y decimales con coma o punto. Un producto no se puede borrar ni vaciar por CSV.</p>
      </details>

      <div class="grid items-end gap-3 sm:grid-cols-[1fr_260px_auto]">
        <div><label for="im-a" class="label">Archivo CSV</label><input id="im-a" ref="entrada" type="file" accept=".csv,text/csv,text/plain" class="input h-auto py-2" @change="elegir" /></div>
        <div v-if="ests.length > 1"><label for="im-e" class="label">Establecimiento del stock <span class="font-normal text-muted">(si el archivo no lo indica)</span></label>
          <select id="im-e" v-model="estab" class="input"><option value="">— Indicarlo en el archivo —</option><option v-for="e in ests" :key="e.id" :value="e.codigo">{{ e.codigo }} · {{ e.nombre }}</option></select></div>
        <button type="button" class="btn-primary" :disabled="!archivo || trabajando" @click="revisar">{{ trabajando && !revision ? 'Revisando…' : 'Revisar archivo' }}</button>
      </div>
    </section>

    <section v-if="vista" class="card flex flex-col gap-4 p-4 sm:p-5">
      <p v-if="resultado" class="rounded-ctl bg-ok-tint px-4 py-3 text-sm font-medium text-ok-ink" role="status">Importación terminada: {{ resultado.resumen.creado }} creado(s), {{ resultado.resumen.actualizado }} actualizado(s), {{ resultado.resumen.sin_cambios }} sin cambios y {{ resultado.resumen.error }} con error.</p>
      <h2 v-else class="text-base font-bold">Revisión del archivo <span class="text-sm font-normal text-muted">(todavía no se guardó nada)</span></h2>

      <div class="flex flex-wrap gap-2" role="tablist">
        <button v-for="[k, n, v] in [['todos', 'Todas', vista.total], ['creado', resultado ? 'Creados' : 'Nuevos', vista.resumen.creado], ['actualizado', resultado ? 'Actualizados' : 'Se actualizan', vista.resumen.actualizado], ['sin_cambios', 'Sin cambios', vista.resumen.sin_cambios], ['error', 'Con error', vista.resumen.error]]" :key="k"
          type="button" role="tab" :aria-selected="filtro === k" class="rounded-full border px-3 py-1.5 text-sm" :class="filtro === k ? 'border-brand bg-brand-tint font-semibold text-brand-deep' : 'border-line text-ink-2'" @click="filtro = k">{{ n }} <b class="num">{{ v }}</b></button>
      </div>
      <p v-if="vista.columnas_ignoradas.length" class="rounded-ctl bg-warn-tint px-3 py-2 text-sm text-warn-ink" role="status">Columnas no reconocidas (se ignoraron): {{ vista.columnas_ignoradas.join(', ') }}.</p>

      <div class="overflow-x-auto">
        <table class="w-full min-w-[640px] border-collapse text-sm">
          <thead class="bg-canvas"><tr><th class="th w-16">Fila</th><th class="th">Código</th><th class="th">Producto</th><th class="th">Resultado</th><th class="th">Detalle</th></tr></thead>
          <tbody>
            <tr v-if="!filas.length"><td colspan="5" class="td py-6 text-center text-muted">Sin filas en esta vista.</td></tr>
            <tr v-for="f in filas" :key="f.fila">
              <td class="td num text-muted">{{ f.fila }}</td><td class="td num font-medium">{{ f.codigo || '—' }}</td><td class="td">{{ f.nombre || '' }}</td>
              <td class="td"><span class="badge" :class="etiqueta[f.resultado][1]">{{ resultado && etiquetaFinal[f.resultado] ? etiquetaFinal[f.resultado] : etiqueta[f.resultado][0] }}</span></td>
              <td class="td" :class="f.resultado === 'error' ? 'text-bad-ink' : 'text-ink-2'">{{ f.resultado === 'error' ? f.mensaje : campos(f) }}</td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-if="revision" class="flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm text-muted">{{ revision.resumen.error ? 'Corrija las filas con error en el archivo y vuelva a revisarlo, o importe solo las correctas.' : 'Todo correcto.' }}</p>
        <button type="button" class="btn-primary" :disabled="!aplicables || trabajando" @click="importar">{{ trabajando ? 'Importando…' : `Importar ${aplicables} producto(s)` }}</button>
      </div>
      <div v-else class="flex justify-end gap-2"><button type="button" class="btn-outline" @click="otro">Importar otro archivo</button><button type="button" class="btn-primary" @click="router.push('/productos')">Ver productos</button></div>
    </section>
  </div>
</template>
