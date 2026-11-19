<script setup>
import { computed, onMounted, ref } from 'vue'
import ModalDialog from './ModalDialog.vue'
import { api, errorMessage } from '../lib/api'
import { fmtMoney, r2 } from '../lib/format'

const props = defineProps({ ventaId: { type: Number, required: true } })
const emit = defineEmits(['close', 'emitida'])

const info = ref(null)
const cargando = ref(true)
const error = ref('')
const enviando = ref(false)
const tipo = ref('PRODUCTOS')
const motivo = ref('')
const reingresa = ref(true)
const efectivo = ref('')
const cantidades = ref({}) // venta_detalle_id -> cantidad a devolver
const conceptos = ref([{ concepto: '', valor: '', tarifa_iva: 15 }])
const tarifas = ref([15, 0])

onMounted(async () => {
  try {
    info.value = (await api.get(`/ventas/${props.ventaId}/devolucion`)).data
    const cat = (await api.get('/catalogos')).data
    const t = [...new Set(cat.impuestos.filter((i) => String(i.codigo_impuesto) === '2').map((i) => Number(i.tarifa)))].sort((a, b) => b - a)
    if (t.length) tarifas.value = t
    if (!info.value.lineas.some((l) => l.disponible > 0)) tipo.value = 'VALOR'
  } catch (e) { error.value = errorMessage(e) } finally { cargando.value = false }
})

// Mismo cálculo del servidor (base a 2 decimales, IVA sobre la base)
const lineaValor = (c) => {
  const v = r2(Number(c.valor) || 0)
  const t = Number(c.tarifa_iva)
  const base = r2(v / (1 + t / 100))
  const iva = r2(base * t / 100)
  return { base, iva, total: r2(base + iva) }
}
const lineaProducto = (l) => {
  const cant = Math.min(Number(cantidades.value[l.id]) || 0, l.disponible)
  if (cant <= 0) return { base: 0, iva: 0, total: 0 }
  const desc = Math.abs(cant - l.disponible) < 0.00005 && l.devuelta === 0 ? l.descuento : r2(l.descuento * cant / l.cantidad)
  const base = r2(r2(cant * l.precio_unitario) - desc)
  const iva = r2(base * l.tarifa / 100)
  return { base, iva, total: r2(base + iva) }
}
const total = computed(() => tipo.value === 'PRODUCTOS'
  ? r2((info.value?.lineas ?? []).reduce((s, l) => s + lineaProducto(l).total, 0))
  : r2(conceptos.value.reduce((s, c) => s + lineaValor(c).total, 0)))
const excede = computed(() => info.value && total.value > info.value.saldo + 0.001)
const valido = computed(() => info.value?.permitida && motivo.value.trim().length > 0 && total.value > 0 && !excede.value
  && (Number(efectivo.value) || 0) <= total.value + 0.001
  && (tipo.value === 'PRODUCTOS' || conceptos.value.every((c) => !c.valor || c.concepto.trim())))

async function emitir() {
  error.value = ''
  enviando.value = true
  try {
    const items = tipo.value === 'PRODUCTOS'
      ? info.value.lineas.filter((l) => Number(cantidades.value[l.id]) > 0).map((l) => ({ venta_detalle_id: l.id, cantidad: Number(cantidades.value[l.id]) }))
      : conceptos.value.filter((c) => Number(c.valor) > 0).map((c) => ({ concepto: c.concepto.trim(), valor: Number(c.valor), tarifa_iva: c.tarifa_iva }))
    const { data } = await api.post('/notas-credito', {
      venta_id: props.ventaId, tipo: tipo.value, motivo: motivo.value.trim(), items,
      reingresa_stock: tipo.value === 'PRODUCTOS' && reingresa.value, efectivo_devuelto: Number(efectivo.value) || 0,
    })
    emit('emitida', data)
  } catch (e) { error.value = errorMessage(e) } finally { enviando.value = false }
}
</script>

<template>
  <ModalDialog :title="`Nota de crédito${info ? ' · factura ' + info.venta.numero : ''}`" width="760px" @close="emit('close')">
    <p v-if="cargando" class="text-muted">Cargando…</p>
    <template v-else-if="info">
      <p v-if="!info.permitida" class="rounded-ctl bg-warn-tint px-4 py-3 text-sm font-medium text-warn-ink" role="alert">{{ info.motivo_no_permitida }}</p>
      <template v-else>
        <div role="alert" v-if="error" class="mb-3 rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink">{{ error }}</div>
        <dl class="grid gap-x-6 gap-y-1 text-sm sm:grid-cols-3">
          <div><dt class="text-muted">Cliente</dt><dd class="font-medium">{{ info.venta.cliente }}</dd></div>
          <div><dt class="text-muted">Total de la factura</dt><dd class="num">{{ fmtMoney(info.venta.importe_total) }}</dd></div>
          <div><dt class="text-muted">Saldo acreditable</dt><dd class="num font-semibold">{{ fmtMoney(info.saldo) }}</dd></div>
        </dl>

        <div class="mt-4 inline-flex rounded-ctl border border-line p-1 text-sm font-semibold" role="tablist">
          <button type="button" role="tab" :aria-selected="tipo === 'PRODUCTOS'" class="rounded-lg px-4 py-2" :class="tipo === 'PRODUCTOS' ? 'bg-brand text-white' : 'text-ink-2'" @click="tipo = 'PRODUCTOS'">Devolución de productos</button>
          <button type="button" role="tab" :aria-selected="tipo === 'VALOR'" class="rounded-lg px-4 py-2" :class="tipo === 'VALOR' ? 'bg-brand text-white' : 'text-ink-2'" @click="tipo = 'VALOR'">Por valor (descuento / otro concepto)</button>
        </div>

        <div v-if="tipo === 'PRODUCTOS'" class="mt-4 overflow-x-auto">
          <table class="w-full min-w-[560px] border-collapse text-sm">
            <thead class="bg-canvas"><tr><th class="th">Producto</th><th class="th text-right">Vendida</th><th class="th text-right">Ya devuelta</th><th class="th w-28 text-right">Devolver</th><th class="th text-right">Valor</th></tr></thead>
            <tbody>
              <tr v-for="l in info.lineas" :key="l.id">
                <td class="td"><div class="break-words font-medium">{{ l.descripcion }}</div><div class="num text-xs text-muted">{{ l.codigo }}</div></td>
                <td class="td num text-right">{{ l.cantidad }}</td>
                <td class="td num text-right">{{ l.devuelta }}</td>
                <td class="td text-right"><input v-model="cantidades[l.id]" type="number" min="0" :max="l.disponible" step="any" inputmode="decimal" :disabled="l.disponible <= 0" class="input num h-10 w-24 px-2 text-right" :aria-label="`Cantidad a devolver de ${l.descripcion}`" /></td>
                <td class="td num text-right">{{ fmtMoney(lineaProducto(l).total) }}</td>
              </tr>
            </tbody>
          </table>
          <label class="mt-3 flex items-center gap-2 text-sm"><input v-model="reingresa" type="checkbox" class="size-[18px] accent-brand" /> Reingresar los productos al inventario de la agencia donde se vendieron</label>
        </div>

        <div v-else class="mt-4 flex flex-col gap-3">
          <p class="text-sm text-muted">Use esta opción para descuentos no registrados u otros conceptos sin devolver productos. El valor se ingresa con IVA.</p>
          <div v-for="(c, i) in conceptos" :key="i" class="grid items-end gap-2 sm:grid-cols-[minmax(0,1fr)_120px_110px_auto]">
            <div><label :for="`nc-c${i}`" class="label">Concepto</label><input :id="`nc-c${i}`" v-model="c.concepto" class="input" maxlength="300" placeholder="Descuento por pronto pago…" /></div>
            <div><label :for="`nc-v${i}`" class="label">Valor con IVA</label><input :id="`nc-v${i}`" v-model="c.valor" class="input num text-right" inputmode="decimal" /></div>
            <div><label :for="`nc-t${i}`" class="label">IVA</label><select :id="`nc-t${i}`" v-model="c.tarifa_iva" class="input"><option v-for="t in tarifas" :key="t" :value="t">{{ t }}%</option></select></div>
            <button v-if="conceptos.length > 1" type="button" class="btn-ghost h-11 text-bad-ink" @click="conceptos.splice(i, 1)">Quitar</button>
          </div>
          <button type="button" class="btn-outline self-start" @click="conceptos.push({ concepto: '', valor: '', tarifa_iva: tarifas[0] })">Agregar concepto</button>
        </div>

        <div class="mt-4 grid gap-3 sm:grid-cols-2">
          <div class="sm:col-span-2"><label for="nc-motivo" class="label">Motivo (consta en la nota de crédito)</label><input id="nc-motivo" v-model="motivo" class="input" maxlength="300" placeholder="Devolución de mercadería, descuento no aplicado…" /></div>
          <div><label for="nc-ef" class="label">Efectivo devuelto desde caja (opcional)</label><input id="nc-ef" v-model="efectivo" class="input num text-right" inputmode="decimal" placeholder="0.00" /></div>
          <div class="flex items-end justify-end"><p class="text-right"><span class="block text-xs text-muted">Total de la nota</span><span class="num text-2xl font-medium" :class="excede ? 'text-bad-ink' : ''">{{ fmtMoney(total) }}</span></p></div>
          <p v-if="excede" class="text-sm font-medium text-bad-ink sm:col-span-2" role="alert">El total supera el saldo acreditable de la factura ({{ fmtMoney(info.saldo) }}).</p>
        </div>
      </template>

      <template v-if="info.notas.length">
        <h3 class="mt-5 text-sm font-semibold">Notas de crédito de esta factura</h3>
        <ul class="mt-2 divide-y divide-line rounded-ctl border border-line text-sm">
          <li v-for="n in info.notas" :key="n.id" class="flex flex-wrap items-center justify-between gap-2 px-4 py-2">
            <span><span class="num font-medium">{{ n.numero }}</span> · {{ n.motivo }}</span><span class="num">{{ fmtMoney(n.importe_total) }}</span>
          </li>
        </ul>
      </template>
    </template>
    <p v-else-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink" role="alert">{{ error }}</p>

    <template #footer>
      <button type="button" class="btn-ghost" @click="emit('close')">Cerrar</button>
      <button v-if="info?.permitida" type="button" class="btn-primary" :disabled="!valido || enviando" @click="emitir">{{ enviando ? 'Emitiendo…' : 'Emitir nota de crédito' }}</button>
    </template>
  </ModalDialog>
</template>
