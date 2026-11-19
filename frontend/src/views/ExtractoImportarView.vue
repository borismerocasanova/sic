<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { api, errorMessage } from '../lib/api'
import { normalizarFecha, normalizarNumero, parseCsv } from '../lib/csv'
import { fmtMoney } from '../lib/format'
import { useToast } from '../stores/toast'

const router = useRouter()
const toast = useToast()
const cuentas = ref([])
const cuenta = ref('')
const nombre = ref('')
const filas = ref([])
const encabezado = ref(true)
const map = ref({ fecha: -1, descripcion: -1, referencia: -1, monto: -1, debito: -1, credito: -1, saldo: -1 })
const modoMonto = ref('unico') // unico | separado
const invertir = ref(false)
const error = ref('')
const enviando = ref(false)
const resultado = ref(null)

onMounted(async () => { cuentas.value = (await api.get('/catalogos')).data.cuentas_empresa ?? []; if (cuentas.value.length === 1) cuenta.value = cuentas.value[0].id })

const cabecera = computed(() => (encabezado.value ? filas.value[0] ?? [] : (filas.value[0] ?? []).map((_, i) => `Columna ${i + 1}`)))
const datos = computed(() => (encabezado.value ? filas.value.slice(1) : filas.value))

const pistas = { fecha: /fecha|date/i, descripcion: /descrip|detalle|concepto|glosa|transacc/i, referencia: /refer|document|comprob|n[úu]mero|nro|secuencia/i, debito: /d[ée]bit|retiro|cargo|egreso/i, credito: /cr[ée]dit|dep[óo]sito|abono|ingreso/i, monto: /monto|valor|importe/i, saldo: /saldo|balance/i }
function autoMapear() {
  const nuevo = { fecha: -1, descripcion: -1, referencia: -1, monto: -1, debito: -1, credito: -1, saldo: -1 }
  cabecera.value.forEach((h, i) => {
    for (const k of ['fecha', 'saldo', 'debito', 'credito', 'monto', 'referencia', 'descripcion']) {
      if (nuevo[k] === -1 && pistas[k].test(h) && !Object.values(nuevo).includes(i)) { nuevo[k] = i; break }
    }
  })
  map.value = nuevo
  modoMonto.value = nuevo.monto === -1 && (nuevo.debito > -1 || nuevo.credito > -1) ? 'separado' : 'unico'
}
async function leer(ev) {
  const a = ev.target.files?.[0]
  if (!a) return
  error.value = ''
  resultado.value = null
  nombre.value = a.name
  try {
    filas.value = parseCsv(await a.text())
    if (filas.value.length < 2) throw new Error('El archivo no tiene movimientos.')
    autoMapear()
  } catch (e) { error.value = e.message; filas.value = [] }
}

const movimientos = computed(() => {
  const m = map.value
  const cel = (f, i) => (i > -1 ? f[i] : '')
  return datos.value.map((f, n) => {
    let monto = null
    if (modoMonto.value === 'unico') monto = normalizarNumero(cel(f, m.monto))
    else {
      const cr = normalizarNumero(cel(f, m.credito)) || 0
      const db = normalizarNumero(cel(f, m.debito)) || 0
      monto = cr || db ? Math.abs(cr) - Math.abs(db) : null
    }
    if (monto !== null && invertir.value) monto = -monto
    return { n: n + 1, fecha: normalizarFecha(cel(f, m.fecha)), descripcion: cel(f, m.descripcion), referencia: cel(f, m.referencia), monto: monto === null ? null : Math.round(monto * 100) / 100, saldo: normalizarNumero(cel(f, m.saldo)) }
  })
})
const validos = computed(() => movimientos.value.filter((x) => x.fecha && x.monto)) // se omiten filas sin fecha o con monto 0 (totales, saldos iniciales…)
const omitidos = computed(() => movimientos.value.length - validos.value.length)
const listo = computed(() => !!cuenta.value && validos.value.length > 0 && map.value.fecha > -1 && (modoMonto.value === 'unico' ? map.value.monto > -1 : map.value.credito > -1 || map.value.debito > -1))
const creditos = computed(() => validos.value.filter((x) => x.monto > 0).reduce((s, x) => s + x.monto, 0))
const debitos = computed(() => -validos.value.filter((x) => x.monto < 0).reduce((s, x) => s + x.monto, 0))

async function importar(simular) {
  error.value = ''
  enviando.value = true
  try {
    const { data } = await api.post('/conciliacion-bancaria/extractos', { cuenta_empresa_id: cuenta.value, nombre: nombre.value, simular, movimientos: validos.value.map(({ fecha, descripcion, referencia, monto, saldo }) => ({ fecha, descripcion, referencia, monto, saldo })) })
    resultado.value = data
    if (!simular) { toast.ok(`Extracto importado: ${data.nuevos} movimiento(s) nuevo(s), ${data.duplicados} ya existían.`); router.push('/contabilidad/conciliacion') }
  } catch (e) { error.value = errorMessage(e) } finally { enviando.value = false }
}
const campos = [['fecha', 'Fecha'], ['descripcion', 'Descripción'], ['referencia', 'Referencia / N° documento'], ['saldo', 'Saldo (opcional)']]
</script>

<template>
  <div class="mx-auto flex max-w-5xl flex-col gap-5 pb-6">
    <div class="flex items-center gap-3">
      <button type="button" class="btn-ghost h-10 px-3" @click="router.push('/contabilidad/conciliacion')">← Conciliación bancaria</button>
      <h1 class="text-xl font-bold">Importar extracto bancario</h1>
    </div>

    <section class="card p-4 sm:p-5">
      <div class="grid gap-3 sm:grid-cols-2">
        <div><label for="ei-c" class="label">Cuenta de la empresa</label>
          <select id="ei-c" v-model="cuenta" class="input"><option value="">Seleccione…</option><option v-for="c in cuentas" :key="c.id" :value="c.id">{{ c.entidad }} · {{ c.numero }} {{ c.alias || '' }}</option></select></div>
        <div><label for="ei-a" class="label">Archivo CSV del banco</label><input id="ei-a" type="file" accept=".csv,.txt,text/csv" class="input pt-2" @change="leer" /></div>
      </div>
      <p class="mt-2 text-xs text-muted">Descargue el estado de cuenta desde la banca en línea en formato CSV (o guarde el Excel como CSV). Los movimientos ya importados antes se omiten, así que puede reimportar períodos que se solapan.</p>
    </section>

    <section v-if="filas.length" class="card p-4 sm:p-5">
      <h2 class="text-base font-bold">Columnas del archivo</h2>
      <label class="mt-2 flex items-center gap-2 text-sm"><input v-model="encabezado" type="checkbox" class="size-[18px] accent-brand" @change="autoMapear" /> La primera fila es el encabezado</label>
      <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        <div v-for="[k, n] in campos" :key="k"><label :for="`ei-${k}`" class="label">{{ n }}</label>
          <select :id="`ei-${k}`" v-model="map[k]" class="input"><option :value="-1">— no usar —</option><option v-for="(h, i) in cabecera" :key="i" :value="i">{{ h }}</option></select></div>
      </div>
      <fieldset class="mt-4 rounded-ctl border border-line p-3">
        <legend class="px-1 text-xs font-semibold text-muted">Monto</legend>
        <div class="flex flex-wrap gap-4 text-sm">
          <label class="flex items-center gap-2"><input v-model="modoMonto" type="radio" value="unico" /> Una columna con signo (+ crédito / − débito)</label>
          <label class="flex items-center gap-2"><input v-model="modoMonto" type="radio" value="separado" /> Columnas separadas de débito y crédito</label>
        </div>
        <div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
          <div v-if="modoMonto === 'unico'"><label for="ei-mo" class="label">Columna del monto</label><select id="ei-mo" v-model="map.monto" class="input"><option :value="-1">— seleccione —</option><option v-for="(h, i) in cabecera" :key="i" :value="i">{{ h }}</option></select></div>
          <template v-else>
            <div><label for="ei-cr" class="label">Crédito (ingresos)</label><select id="ei-cr" v-model="map.credito" class="input"><option :value="-1">— seleccione —</option><option v-for="(h, i) in cabecera" :key="i" :value="i">{{ h }}</option></select></div>
            <div><label for="ei-db" class="label">Débito (egresos)</label><select id="ei-db" v-model="map.debito" class="input"><option :value="-1">— seleccione —</option><option v-for="(h, i) in cabecera" :key="i" :value="i">{{ h }}</option></select></div>
          </template>
        </div>
        <label v-if="modoMonto === 'unico'" class="mt-3 flex items-center gap-2 text-sm"><input v-model="invertir" type="checkbox" class="size-[18px] accent-brand" /> Mi banco muestra los ingresos como negativos (invertir el signo)</label>
      </fieldset>
    </section>

    <section v-if="filas.length" class="card p-4 sm:p-5">
      <h2 class="text-base font-bold">Vista previa</h2>
      <p class="mt-1 text-sm text-muted">{{ validos.length }} movimiento(s) válidos · créditos <b class="num">{{ fmtMoney(creditos) }}</b> · débitos <b class="num">{{ fmtMoney(debitos) }}</b><template v-if="omitidos"> · {{ omitidos }} fila(s) omitidas (sin fecha o sin monto)</template></p>
      <div class="mt-2 max-h-80 overflow-auto">
        <table class="w-full text-sm">
          <thead class="sticky top-0 bg-surface"><tr class="text-left text-xs text-muted"><th class="py-1 pr-3">Fecha</th><th class="pr-3">Descripción</th><th class="pr-3">Referencia</th><th class="pr-3 text-right">Monto</th></tr></thead>
          <tbody class="divide-y divide-line">
            <tr v-for="x in movimientos.slice(0, 30)" :key="x.n" :class="x.fecha && x.monto ? '' : 'text-muted line-through'">
              <td class="py-1 pr-3">{{ x.fecha || 'inválida' }}</td><td class="pr-3">{{ x.descripcion }}</td><td class="num pr-3">{{ x.referencia }}</td>
              <td class="num pr-3 text-right" :class="x.monto > 0 ? 'text-ok-ink' : 'text-bad-ink'">{{ x.monto === null ? '—' : fmtMoney(x.monto) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-if="movimientos.length > 30" class="mt-1 text-xs text-muted">Se muestran los primeros 30.</p>
      <p v-if="resultado?.simulacion" class="mt-3 rounded-ctl bg-brand-tint px-3 py-2 text-sm">Validación: {{ resultado.nuevos }} nuevo(s), {{ resultado.duplicados }} ya importado(s) antes.</p>
      <p v-if="error" class="mt-3 rounded-ctl bg-bad-tint px-3 py-2 text-sm font-medium text-bad-ink" role="alert">{{ error }}</p>
      <div class="mt-4 flex flex-wrap justify-end gap-2">
        <button type="button" class="btn-outline" :disabled="!listo || enviando" @click="importar(true)">Validar</button>
        <button type="button" class="btn-primary" :disabled="!listo || enviando" @click="importar(false)">{{ enviando ? 'Importando…' : 'Importar extracto' }}</button>
      </div>
    </section>
  </div>
</template>
