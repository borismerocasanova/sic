<script setup>
import { computed, onMounted, ref } from 'vue'
import ModalDialog from './ModalDialog.vue'
import { api, errorMessage } from '../lib/api'
import { fmtMoney, r2 } from '../lib/format'

const props = defineProps({ transaccionId: { type: Number, required: true } })
const emit = defineEmits(['close', 'emitida'])

const info = ref(null)
const cargando = ref(true)
const error = ref('')
const enviando = ref(false)
const sustento = ref('')
const lineas = ref([]) // { impuesto, concepto_id, base }

onMounted(async () => {
  try {
    info.value = (await api.get(`/compras/${props.transaccionId}/retencion`)).data
    sustento.value = info.value.cod_sustento
    if (info.value.sugerido_renta) lineas.value.push({ impuesto: 'RENTA', concepto_id: info.value.sugerido_renta.id, base: String(info.value.base_renta) })
    if (info.value.sugerido_iva) lineas.value.push({ impuesto: 'IVA', concepto_id: info.value.sugerido_iva.id, base: String(info.value.base_iva) })
    if (!lineas.value.length) lineas.value.push({ impuesto: 'RENTA', concepto_id: '', base: String(info.value.base_renta) })
  } catch (e) { error.value = errorMessage(e) } finally { cargando.value = false }
})

const conceptos = (imp) => (info.value?.conceptos ?? []).filter((c) => c.impuesto === imp)
const pct = (l) => Number(info.value?.conceptos.find((c) => c.id == l.concepto_id)?.porcentaje ?? 0)
const valor = (l) => r2((Number(l.base) || 0) * pct(l) / 100)
const total = computed(() => r2(lineas.value.reduce((s, l) => s + valor(l), 0)))
const baseUsada = (imp) => r2(lineas.value.filter((l) => l.impuesto === imp).reduce((s, l) => s + (Number(l.base) || 0), 0))
const excede = computed(() => baseUsada('RENTA') > info.value.base_renta + 0.001 || baseUsada('IVA') > info.value.base_iva + 0.001 || total.value > info.value.saldo + 0.001)
const valido = computed(() => info.value?.permitida && lineas.value.length > 0 && lineas.value.every((l) => l.concepto_id && Number(l.base) > 0) && !excede.value)

function agregar(imp) { lineas.value.push({ impuesto: imp, concepto_id: '', base: String(imp === 'RENTA' ? info.value.base_renta : info.value.base_iva) }) }

async function emitir() {
  error.value = ''
  enviando.value = true
  try {
    const { data } = await api.post(`/compras/${props.transaccionId}/retencion`, {
      cod_sustento: sustento.value, lineas: lineas.value.map((l) => ({ impuesto: l.impuesto, concepto_id: l.concepto_id, base_imponible: Number(l.base) })),
    })
    emit('emitida', data)
  } catch (e) { error.value = errorMessage(e) } finally { enviando.value = false }
}
</script>

<template>
  <ModalDialog title="Emitir retención" width="760px" @close="emit('close')">
    <p v-if="cargando" class="text-muted">Cargando…</p>
    <template v-else-if="info">
      <p v-if="!info.permitida" class="rounded-ctl bg-warn-tint px-4 py-3 text-sm font-medium text-warn-ink" role="alert">{{ info.motivo_no_permitida }}</p>
      <template v-else>
        <div role="alert" v-if="error" class="mb-3 rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink">{{ error }}</div>
        <dl class="grid gap-2 text-sm sm:grid-cols-3">
          <div><dt class="text-muted">Base renta (subtotal)</dt><dd class="num font-medium">{{ fmtMoney(info.base_renta) }}</dd></div>
          <div><dt class="text-muted">Base IVA</dt><dd class="num font-medium">{{ fmtMoney(info.base_iva) }}</dd></div>
          <div><dt class="text-muted">Saldo por pagar</dt><dd class="num font-medium">{{ fmtMoney(info.saldo) }}</dd></div>
        </dl>
        <div class="mt-3"><label for="rt-s" class="label">Sustento tributario</label>
          <select id="rt-s" v-model="sustento" class="input"><option v-for="(n, c) in info.sustentos" :key="c" :value="c">{{ c }} · {{ n }}</option></select></div>

        <ul class="mt-4 flex flex-col gap-3">
          <li v-for="(l, i) in lineas" :key="i" class="grid items-end gap-2 rounded-ctl border border-line p-3 sm:grid-cols-[80px_minmax(0,1fr)_120px_90px_auto]">
            <div><span class="label">Impuesto</span><span class="badge" :class="l.impuesto === 'RENTA' ? 'bg-brand-tint text-brand-deep' : 'bg-accent-tint text-accent-ink'">{{ l.impuesto === 'RENTA' ? 'Renta' : 'IVA' }}</span></div>
            <div><label :for="`rt-c${i}`" class="label">Concepto</label>
              <select :id="`rt-c${i}`" v-model="l.concepto_id" class="input"><option value="">Seleccione…</option><option v-for="c in conceptos(l.impuesto)" :key="c.id" :value="c.id">{{ c.codigo }} · {{ c.nombre }} ({{ Number(c.porcentaje) }}%)</option></select></div>
            <div><label :for="`rt-b${i}`" class="label">Base</label><input :id="`rt-b${i}`" v-model="l.base" class="input num text-right" inputmode="decimal" /></div>
            <div class="text-right"><span class="label">Retenido</span><span class="num block py-2 font-medium">{{ fmtMoney(valor(l)) }}</span></div>
            <button v-if="lineas.length > 1" type="button" class="btn-ghost h-11 text-bad-ink" @click="lineas.splice(i, 1)">Quitar</button>
          </li>
        </ul>
        <div class="mt-2 flex gap-2">
          <button type="button" class="btn-outline h-9 px-3" @click="agregar('RENTA')">+ Renta</button>
          <button v-if="info.base_iva > 0" type="button" class="btn-outline h-9 px-3" @click="agregar('IVA')">+ IVA</button>
        </div>
        <p v-if="excede" class="mt-3 text-sm font-medium text-bad-ink" role="alert">Las bases no pueden superar el subtotal/IVA de la factura, ni la retención el saldo por pagar.</p>
        <p class="mt-4 text-right"><span class="block text-xs text-muted">Total a retener</span><span class="num text-2xl font-medium">{{ fmtMoney(total) }}</span></p>
        <p class="mt-2 text-xs text-muted">Los porcentajes salen del catálogo de Configuración › Conceptos de retención; verifique que estén vigentes antes de emitir.</p>
      </template>
    </template>
    <p v-else-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink" role="alert">{{ error }}</p>
    <template #footer>
      <button type="button" class="btn-ghost" @click="emit('close')">Cerrar</button>
      <button v-if="info?.permitida" type="button" class="btn-primary" :disabled="!valido || enviando" @click="emitir">{{ enviando ? 'Emitiendo…' : 'Emitir retención' }}</button>
    </template>
  </ModalDialog>
</template>
