<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import ChequeCampos from '../components/ChequeCampos.vue'
import CuentaSelect from '../components/CuentaSelect.vue'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { TIPOS } from '../lib/comprobantesBanco'
import { fmtMoney, r2 } from '../lib/format'
import { useToast } from '../stores/toast'

/** Nuevo comprobante de egreso, de ingreso o nota bancaria (según meta.tipo de la ruta). */
const route = useRoute()
const router = useRouter()
const toast = useToast()
const esNota = route.meta.tipo === 'NOTA'
const tipo = ref(esNota ? 'NOTA_DEBITO' : route.meta.tipo)
const volver = () => router.push(route.meta.lista)

const hoy = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10)
const f = ref({ fecha: hoy, cuenta_bancaria_id: '', forma_pago_codigo: '', referencia: '', beneficiario: '', concepto: '', cheque_numero: '', cheque_fecha: '' })
const cat = ref({ cuentas_bancarias: [], formas_pago: [], cuenta_caja_id: null })
const proveedores = ref([])
const proveedorId = ref('')
const pendientes = ref([]) // cuentas por pagar del proveedor: { ...fila, sel, pagar }
const lineas = ref([nueva()])
const error = ref('')
const guardando = ref(false)

function nueva() { return { origen: '', cuenta_contable_id: '', detalle: '', monto: '' } }
onMounted(async () => {
  cat.value = (await api.get('/contabilidad/comprobantes/catalogo')).data
  if (tipo.value === 'INGRESO') lineas.value[0].origen = 'CAJA' // lo habitual: depositar el efectivo de la caja
  if (tipo.value === 'EGRESO') proveedores.value = (await api.get('/proveedores', { params: { limit: 200 } })).data.items
  if (cat.value.cuentas_bancarias.length === 1) f.value.cuenta_bancaria_id = cat.value.cuentas_bancarias[0].id
})
watch(proveedorId, async (id) => {
  pendientes.value = []
  if (!id) return
  const prov = proveedores.value.find((p) => p.id == id)
  if (prov && !f.value.beneficiario) f.value.beneficiario = prov.razon_social
  pendientes.value = (await api.get(`/contabilidad/comprobantes/pendientes/${id}`)).data.items.map((x) => ({ ...x, sel: false, pagar: Number(x.saldo) }))
})

const esEfectivo = computed(() => cat.value.formas_pago.find((x) => x.codigo === f.value.forma_pago_codigo)?.es_efectivo == 1)
const conCheque = computed(() => tipo.value === 'EGRESO' && f.value.forma_pago_codigo === 'CH')
const pideBanco = computed(() => tipo.value !== 'EGRESO' || (!!f.value.forma_pago_codigo && !esEfectivo.value))
watch(esEfectivo, (v) => { if (v) f.value.cuenta_bancaria_id = '' })
const totalCxp = computed(() => r2(pendientes.value.filter((x) => x.sel).reduce((s, x) => s + (Number(x.pagar) || 0), 0)))
const totalLineas = computed(() => r2(lineas.value.reduce((s, l) => s + (Number(l.monto) || 0), 0)))
const total = computed(() => r2(totalCxp.value + totalLineas.value))
const lineaOk = (l) => !(Number(l.monto) > 0) || l.origen === 'CAJA' || !!l.cuenta_contable_id
const cxpOk = computed(() => pendientes.value.every((x) => !x.sel || (Number(x.pagar) > 0 && Number(x.pagar) <= Number(x.saldo) + 0.001)))
const listo = computed(() => total.value > 0 && f.value.concepto.trim() !== '' && (!pideBanco.value || !!f.value.cuenta_bancaria_id) && (tipo.value !== 'EGRESO' || !!f.value.forma_pago_codigo) && (!conCheque.value || /^\d{1,20}$/.test(String(f.value.cheque_numero).trim())) && lineas.value.every(lineaOk) && cxpOk.value)

const textos = computed(() => ({
  EGRESO: { titulo: 'Nuevo comprobante de egreso', lineas: 'Otros conceptos (no son cuentas por pagar)', quien: 'Pagado a', ref: 'N.º de cheque o transferencia', cuenta: 'Pagar desde la cuenta' },
  INGRESO: { titulo: 'Nuevo comprobante de ingreso', lineas: 'Origen del dinero depositado', quien: 'Recibido de', ref: 'N.º de papeleta o referencia del depósito', cuenta: 'Depositar en la cuenta' },
  NOTA_CREDITO: { titulo: 'Nueva nota de crédito bancaria', lineas: 'Contrapartida contable (de dónde viene el abono)', quien: '', ref: 'N.º de la nota del banco', cuenta: 'Cuenta bancaria abonada' },
  NOTA_DEBITO: { titulo: 'Nueva nota de débito bancaria', lineas: 'Contrapartida contable (a qué corresponde el cargo)', quien: '', ref: 'N.º de la nota del banco', cuenta: 'Cuenta bancaria debitada' },
}[tipo.value]))
const sugerencias = ['Comisión por mantenimiento de cuenta', 'Intereses ganados', 'Cheque devuelto', 'Impuesto a la salida de divisas', 'Comisión por transferencias', 'Costo de chequera']

async function guardar() {
  error.value = ''
  guardando.value = true
  try {
    const cxp = pendientes.value.filter((x) => x.sel).map((x) => ({ transaccion_id: x.id, monto: Number(x.pagar) }))
    const otras = lineas.value.filter((l) => Number(l.monto) > 0).map((l) => (l.origen === 'CAJA' ? { origen: 'CAJA', detalle: l.detalle, monto: Number(l.monto) } : { cuenta_contable_id: l.cuenta_contable_id, detalle: l.detalle, monto: Number(l.monto) }))
    const { data } = await api.post('/contabilidad/comprobantes', {
      tipo: tipo.value, ...f.value, cuenta_bancaria_id: f.value.cuenta_bancaria_id || undefined, forma_pago_codigo: f.value.forma_pago_codigo || undefined,
      proveedor_id: proveedorId.value || undefined, lineas: [...cxp, ...otras],
    })
    toast.ok(tipo.value === 'EGRESO' ? `${data.numero} registrado: queda pendiente de pago.` : `${data.numero} registrado.`)
    router.replace(`/contabilidad/comprobantes/${data.id}`)
  } catch (e) { error.value = errorMessage(e) } finally { guardando.value = false }
}
</script>

<template>
  <div class="mx-auto flex max-w-4xl flex-col gap-5 pb-6">
    <div class="flex items-center gap-3"><button type="button" class="btn-ghost h-10 px-3" @click="volver">← Volver</button><h1 class="text-xl font-bold">{{ textos.titulo }}</h1></div>

    <section class="card grid gap-4 p-4 sm:grid-cols-2 sm:p-5">
      <fieldset v-if="esNota" class="sm:col-span-2">
        <legend class="label">Tipo de nota</legend>
        <div class="flex flex-wrap gap-2">
          <label class="flex cursor-pointer items-center gap-2 rounded-ctl border border-line px-3 py-2 text-sm" :class="tipo === 'NOTA_DEBITO' ? 'border-brand bg-brand-tint' : ''"><input v-model="tipo" type="radio" value="NOTA_DEBITO" class="accent-brand" /> Nota de débito <span class="text-muted">(el banco cobra: comisiones, cheques devueltos…)</span></label>
          <label class="flex cursor-pointer items-center gap-2 rounded-ctl border border-line px-3 py-2 text-sm" :class="tipo === 'NOTA_CREDITO' ? 'border-brand bg-brand-tint' : ''"><input v-model="tipo" type="radio" value="NOTA_CREDITO" class="accent-brand" /> Nota de crédito <span class="text-muted">(el banco abona: intereses…)</span></label>
        </div>
      </fieldset>
      <div><label for="cb-fe" class="label">Fecha</label><input id="cb-fe" v-model="f.fecha" type="date" :max="hoy" class="input" /></div>
      <div v-if="tipo === 'EGRESO'"><label for="cb-fp" class="label">Forma de pago <span class="text-bad-ink" aria-hidden="true">*</span></label>
        <select id="cb-fp" v-model="f.forma_pago_codigo" class="input"><option value="">Seleccione…</option><option v-for="x in cat.formas_pago" :key="x.codigo" :value="x.codigo">{{ x.nombre }}</option></select></div>
      <div v-if="pideBanco"><label for="cb-cb" class="label">{{ textos.cuenta }} <span class="text-bad-ink" aria-hidden="true">*</span></label>
        <select id="cb-cb" v-model="f.cuenta_bancaria_id" class="input"><option value="">Seleccione…</option><option v-for="c in cat.cuentas_bancarias" :key="c.id" :value="c.id">{{ c.entidad }} · {{ c.tipo_cuenta }} {{ c.numero }}{{ c.alias ? ` (${c.alias})` : '' }}</option></select></div>
      <p v-else-if="tipo === 'EGRESO' && esEfectivo" class="self-end rounded-ctl bg-canvas px-3 py-2 text-sm text-muted">El pago en efectivo sale de la caja.</p>
      <ChequeCampos v-if="conCheque" :datos="f" :con-cuenta="false" prefijo="cb-chq" class="sm:col-span-2" />
      <div v-else><label for="cb-rf" class="label">{{ textos.ref }} <span class="font-normal text-muted">(opcional)</span></label><input id="cb-rf" v-model="f.referencia" class="input num" maxlength="100" /></div>

      <div v-if="tipo === 'EGRESO'" class="sm:col-span-2"><label for="cb-pv" class="label">Proveedor <span class="font-normal text-muted">(para cancelar sus cuentas por pagar)</span></label>
        <select id="cb-pv" v-model="proveedorId" class="input"><option value="">Sin proveedor (solo otros conceptos)</option><option v-for="p in proveedores" :key="p.id" :value="p.id">{{ p.razon_social }} · {{ p.identificacion }}</option></select></div>
      <div v-if="textos.quien" class="sm:col-span-2"><label for="cb-be" class="label">{{ textos.quien }} <span class="font-normal text-muted">(opcional)</span></label><input id="cb-be" v-model="f.beneficiario" class="input" maxlength="200" /></div>
      <div class="sm:col-span-2"><label for="cb-co" class="label">{{ esNota ? 'Motivo' : 'Concepto' }} <span class="text-bad-ink" aria-hidden="true">*</span></label>
        <input id="cb-co" v-model="f.concepto" class="input" maxlength="300" :list="esNota ? 'cb-sug' : undefined" />
        <datalist v-if="esNota" id="cb-sug"><option v-for="s in sugerencias" :key="s" :value="s" /></datalist></div>
    </section>

    <section v-if="tipo === 'EGRESO' && proveedorId" class="card p-4 sm:p-5">
      <h2 class="text-base font-bold">Cuentas por pagar del proveedor</h2>
      <p v-if="!pendientes.length" class="mt-2 text-sm text-muted">Este proveedor no tiene cuentas por pagar con saldo.</p>
      <div v-else class="mt-2 overflow-x-auto">
        <table class="w-full min-w-[620px] border-collapse text-sm">
          <thead class="bg-canvas"><tr><th class="th w-10"><span class="sr-only">Pagar</span></th><th class="th">Documento</th><th class="th">Vence</th><th class="th text-right">Saldo</th><th class="th text-right">Valor a pagar</th></tr></thead>
          <tbody><tr v-for="x in pendientes" :key="x.id">
            <td class="td"><input v-model="x.sel" type="checkbox" class="size-[18px] accent-brand" :aria-label="`Pagar ${x.numero}`" /></td>
            <td class="td"><span class="num font-medium">{{ x.numero }}</span><div class="num text-xs text-muted">Factura {{ x.factura ?? '—' }}</div></td>
            <td class="td num">{{ x.vencimiento || x.fecha }}</td><td class="td num text-right">{{ fmtMoney(x.saldo) }}</td>
            <td class="td text-right"><input v-model.number="x.pagar" type="number" min="0" step="0.01" class="input num h-9 w-28 text-right" :disabled="!x.sel" :aria-label="`Valor a pagar de ${x.numero}`" /></td>
          </tr></tbody>
        </table>
      </div>
    </section>

    <section class="card p-4 sm:p-5">
      <h2 class="text-base font-bold">{{ textos.lineas }}</h2>
      <ul class="mt-3 flex flex-col gap-3">
        <li v-for="(l, i) in lineas" :key="i" class="grid gap-2 rounded-ctl border border-line p-3 sm:grid-cols-[1fr_1fr_120px_auto] sm:items-end">
          <div>
            <label :for="`cl-c${i}`" class="label">{{ tipo === 'INGRESO' ? 'Origen' : 'Cuenta contable' }}</label>
            <select v-if="tipo === 'INGRESO'" :id="`cl-o${i}`" v-model="l.origen" class="mb-2 input" :aria-label="`Origen del renglón ${i + 1}`"><option value="CAJA">Efectivo de caja</option><option value="">Otra cuenta contable…</option></select>
            <CuentaSelect v-if="l.origen !== 'CAJA'" :id="`cl-c${i}`" v-model="l.cuenta_contable_id" vacio="Seleccione la cuenta…" />
          </div>
          <div><label :for="`cl-d${i}`" class="label">Detalle <span class="font-normal text-muted">(opcional)</span></label><input :id="`cl-d${i}`" v-model="l.detalle" class="input" maxlength="200" /></div>
          <div><label :for="`cl-m${i}`" class="label">Valor</label><input :id="`cl-m${i}`" v-model="l.monto" type="number" min="0" step="0.01" class="input num text-right" /></div>
          <button type="button" class="btn-ghost h-10 px-2 text-bad-ink" :disabled="lineas.length === 1" :aria-label="`Quitar el renglón ${i + 1}`" @click="lineas.splice(i, 1)"><Icon name="x" :size="16" /></button>
        </li>
      </ul>
      <button type="button" class="btn-outline mt-3" @click="lineas.push({ ...nueva(), origen: tipo === 'INGRESO' ? 'CAJA' : '' })"><Icon name="plus" :size="16" /> Agregar renglón</button>
      <p v-if="error" class="mt-3 rounded-ctl bg-bad-tint px-3 py-2 text-sm font-medium text-bad-ink" role="alert">{{ error }}</p>
    </section>

    <div class="flex flex-wrap items-center justify-between gap-3">
      <p class="text-sm">Total del comprobante: <b class="num text-lg">{{ fmtMoney(total) }}</b></p>
      <div class="flex gap-2"><button type="button" class="btn-outline" @click="volver">Cancelar</button><button type="button" class="btn-primary" :disabled="!listo || guardando" @click="guardar">{{ guardando ? 'Guardando…' : 'Registrar' }}</button></div>
    </div>
  </div>
</template>
