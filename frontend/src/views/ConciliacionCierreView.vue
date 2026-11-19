<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { api, errorMessage } from '../lib/api'
import { fmtMoney } from '../lib/format'
import { useDialogo } from '../stores/dialogo'
import { useToast } from '../stores/toast'

const emit = defineEmits(['ir'])
const toast = useToast()
const dialogo = useDialogo()
const cuentas = ref([])
const cuenta = ref('')
const corte = ref(new Date().toLocaleDateString('en-CA'))
const saldo = ref('') // vacío = el del extracto
const obs = ref('')
const r = ref(null)
const historial = ref([])
const error = ref('')

onMounted(async () => {
  cuentas.value = (await api.get('/catalogos')).data.cuentas_empresa ?? []
  if (cuentas.value.length === 1) cuenta.value = cuentas.value[0].id
})
async function cargar() {
  error.value = ''
  if (!cuenta.value) { r.value = null; historial.value = []; return }
  try {
    r.value = (await api.get('/conciliacion-bancaria/cierre', { params: { cuenta_empresa_id: cuenta.value, corte: corte.value, saldo_extracto: saldo.value === '' ? undefined : saldo.value } })).data
    historial.value = (await api.get('/conciliacion-bancaria/cierres', { params: { cuenta_empresa_id: cuenta.value } })).data.items
  } catch (e) { r.value = null; error.value = errorMessage(e) }
}
let t
watch([cuenta, corte, saldo], () => { clearTimeout(t); t = setTimeout(cargar, 300) })
watch(cuenta, () => { saldo.value = '' })

const dif = computed(() => r.value?.diferencia)
async function inicial(l) {
  if (!(await dialogo.confirmar(`Marcar ${l.numero} como saldo inicial: se considera ya conciliado con el banco (no tiene movimiento en el extracto).`))) return
  try { await api.post(`/conciliacion-bancaria/libro/${l.id}/inicial`, { marcar: true }); cargar() } catch (e) { toast.error(errorMessage(e)) }
}
async function cerrar() {
  error.value = ''
  try {
    const { data } = await api.post('/conciliacion-bancaria/cierre', { cuenta_empresa_id: cuenta.value, fecha_corte: corte.value, saldo_extracto: r.value.saldo_extracto, observaciones: obs.value || undefined })
    toast.ok(`Conciliación cerrada al ${corte.value}: ${data.lineas} línea(s) del libro.`)
    obs.value = ''
    cargar()
  } catch (e) { error.value = errorMessage(e) }
}
async function anular(k) {
  if (!(await dialogo.confirmar(`¿Anular la conciliación al ${k.fecha_corte}? Las líneas vuelven a quedar sin cerrar.`))) return
  try { await api.post(`/contabilidad/conciliaciones/${k.id}/anular`); toast.ok('Conciliación anulada.'); cargar() } catch (e) { toast.error(errorMessage(e)) }
}
const ultimoId = computed(() => historial.value.find((k) => k.estado === 'CERRADA')?.id)
</script>

<template>
  <section class="flex flex-col gap-4">
    <div class="card grid gap-4 p-4 sm:grid-cols-[1fr_170px_200px] sm:p-5">
      <div><label for="ci-c" class="label">Cuenta bancaria de la empresa</label>
        <select id="ci-c" v-model="cuenta" class="input"><option value="">Seleccione…</option><option v-for="c in cuentas" :key="c.id" :value="c.id">{{ c.entidad }} · {{ c.numero }} {{ c.alias || '' }}</option></select></div>
      <div><label for="ci-f" class="label">Fecha de corte</label><input id="ci-f" v-model="corte" type="date" class="input" /></div>
      <div><label for="ci-s" class="label">Saldo del extracto</label><input id="ci-s" v-model="saldo" type="number" step="0.01" class="input num text-right" :placeholder="r?.saldo_extracto_automatico != null ? String(r.saldo_extracto_automatico) : 'Del extracto'" /></div>
    </div>
    <p v-if="error" class="rounded-ctl bg-bad-tint px-3 py-2 text-sm font-medium text-bad-ink" role="alert">{{ error }}</p>

    <template v-if="r">
      <div class="card p-4 sm:p-5">
        <p class="text-xs text-muted">Cuenta contable: <b>{{ r.cuenta_contable.codigo }} · {{ r.cuenta_contable.nombre }}</b><template v-if="r.ultimo_cierre"> · último cierre: {{ r.ultimo_cierre }}</template></p>
        <div class="mt-3 grid gap-3 text-sm sm:grid-cols-2">
          <div class="rounded-ctl border border-line p-3">
            <p class="font-semibold">Según el banco</p>
            <dl class="mt-2 grid grid-cols-[1fr_auto] gap-1">
              <dt>Saldo del extracto</dt><dd class="num text-right">{{ r.saldo_extracto === null ? '—' : fmtMoney(r.saldo_extracto) }}</dd>
              <dt class="text-muted">− Movimientos del banco sin registrar en el libro</dt><dd class="num text-right text-muted">{{ fmtMoney(r.total_en_banco_sin_libro) }}</dd>
              <dt class="font-semibold">Saldo conciliado</dt><dd class="num text-right font-semibold">{{ r.saldo_extracto_conciliado === null ? '—' : fmtMoney(r.saldo_extracto_conciliado) }}</dd>
            </dl>
          </div>
          <div class="rounded-ctl border border-line p-3">
            <p class="font-semibold">Según el libro contable</p>
            <dl class="mt-2 grid grid-cols-[1fr_auto] gap-1">
              <dt>Saldo del libro</dt><dd class="num text-right">{{ fmtMoney(r.saldo_libros) }}</dd>
              <dt class="text-muted">− Registrado en el libro y aún no en el banco (en tránsito)</dt><dd class="num text-right text-muted">{{ fmtMoney(r.total_en_libro_sin_banco) }}</dd>
              <dt class="font-semibold">Saldo conciliado</dt><dd class="num text-right font-semibold">{{ fmtMoney(r.saldo_libros_conciliado) }}</dd>
            </dl>
          </div>
        </div>
        <p class="mt-3 rounded-ctl px-4 py-3 text-sm font-medium" :class="r.cuadra ? 'bg-ok-tint text-ok-ink' : 'bg-warn-tint text-warn-ink'" role="status">
          {{ dif === null ? 'Falta el saldo del extracto: importe un extracto con saldos o escríbalo.' : r.cuadra ? 'La conciliación cuadra: puede cerrar el período.' : `No cuadra: diferencia de ${fmtMoney(dif)}. Cruce o registre las partidas pendientes de abajo.` }}
        </p>
        <p v-for="a in r.alertas" :key="a" class="mt-2 text-sm font-medium text-bad-ink">{{ a }}</p>
        <div class="mt-4 flex flex-wrap items-end gap-3">
          <div class="min-w-[220px] flex-1"><label for="ci-o" class="label">Observaciones <span class="font-normal text-muted">(opcional)</span></label><input id="ci-o" v-model="obs" class="input" maxlength="300" /></div>
          <button type="button" class="btn-primary" :disabled="!r.cuadra || r.alertas.length" @click="cerrar">Cerrar conciliación</button>
        </div>
      </div>

      <div class="card p-4 sm:p-5">
        <h2 class="text-base font-bold">En el banco, sin cruzar con el libro <span class="text-sm font-normal text-muted">({{ r.en_banco_sin_libro.length }})</span></h2>
        <p v-if="!r.en_banco_sin_libro.length" class="py-3 text-sm text-muted">Todos los movimientos del extracto están cruzados con el libro.</p>
        <ul v-else class="mt-2 divide-y divide-line text-sm">
          <li v-for="m in r.en_banco_sin_libro" :key="m.id" class="flex flex-wrap items-center justify-between gap-3 py-2">
            <span><span class="text-muted">{{ m.fecha }}</span> · {{ m.descripcion }}<span v-if="m.referencia" class="num text-muted"> · {{ m.referencia }}</span></span>
            <span class="flex items-center gap-2"><span class="num font-medium" :class="Number(m.monto) > 0 ? 'text-ok-ink' : 'text-bad-ink'">{{ fmtMoney(m.monto) }}</span><button type="button" class="btn-outline h-8 px-3" @click="emit('ir', m.id)">Resolver</button></span>
          </li>
        </ul>
      </div>

      <div class="card p-4 sm:p-5">
        <h2 class="text-base font-bold">En el libro, sin cruzar con el banco <span class="text-sm font-normal text-muted">({{ r.en_libro_sin_banco.length }})</span></h2>
        <p class="mt-1 text-xs text-muted">Son depósitos o pagos ya registrados que el banco todavía no refleja (en tránsito), o partidas anteriores al extracto: en ese caso márquelas como saldo inicial.</p>
        <p v-if="!r.en_libro_sin_banco.length" class="py-3 text-sm text-muted">No hay partidas en tránsito.</p>
        <ul v-else class="mt-2 divide-y divide-line text-sm">
          <li v-for="l in r.en_libro_sin_banco" :key="l.id" class="flex flex-wrap items-center justify-between gap-3 py-2">
            <span><span class="num font-medium">{{ l.numero }}</span> <span class="text-muted">{{ l.fecha }}</span><span class="block text-xs text-muted">{{ l.concepto }}<template v-if="l.detalle"> · {{ l.detalle }}</template></span></span>
            <span class="flex items-center gap-2"><span class="num font-medium" :class="Number(l.efecto) > 0 ? 'text-ok-ink' : 'text-bad-ink'">{{ fmtMoney(l.efecto) }}</span><button type="button" class="btn-ghost h-8 px-2" @click="inicial(l)">Saldo inicial</button></span>
          </li>
        </ul>
      </div>

      <div class="card p-4 sm:p-5">
        <h2 class="text-base font-bold">Conciliaciones cerradas</h2>
        <p v-if="!historial.length" class="py-3 text-sm text-muted">Aún no hay cierres. Los hechos con el método anterior por saldo aparecen aquí como historial.</p>
        <ul class="mt-2 divide-y divide-line text-sm">
          <li v-for="k in historial" :key="k.id" class="flex flex-wrap items-center justify-between gap-2 py-2" :class="k.estado === 'ANULADA' ? 'text-muted line-through' : ''">
            <span>Corte <b>{{ k.fecha_corte }}</b> · extracto {{ fmtMoney(k.saldo_extracto) }} · {{ k.lineas }} línea(s) · {{ k.usuario }}<span v-if="k.observaciones" class="block text-xs text-muted">{{ k.observaciones }}</span></span>
            <button v-if="k.id === ultimoId" type="button" class="btn-ghost h-8 px-2 text-bad-ink" @click="anular(k)">Anular</button>
          </li>
        </ul>
      </div>
    </template>
    <p v-else-if="!cuenta" class="card p-8 text-center text-sm text-muted">Seleccione la cuenta bancaria para ver su conciliación al corte.</p>
  </section>
</template>
