<script setup>
import { computed, ref } from 'vue'
import { fmtMoney, r2 } from '../lib/format'
import ModalDialog from './ModalDialog.vue'

const props = defineProps({
  nombre: { type: String, required: true },
  lista: { type: Number, required: true }, // precio de lista con IVA
  minimo: { type: Number, required: true }, // precio mínimo con IVA
  pvp: { type: [Number, String], required: true }, // precio actual con IVA
  titulo: { type: String, default: 'Ajustar precio' },
  etiqueta: { type: String, default: 'Precio con IVA' }, // campo editable
  etiquetaLista: { type: String, default: 'Precio de lista' },
  etiquetaMinimo: { type: String, default: 'Precio mínimo' },
  boton: { type: String, default: 'Aplicar precio' },
})
const emit = defineEmits(['aplicar', 'close'])

const precio = ref(Number(props.pvp).toFixed(2))
const porcentaje = ref(pct(Number(props.pvp)))

function pct(p) {
  return props.lista > 0 ? Math.max(0, (1 - p / props.lista) * 100).toFixed(2) : '0.00'
}
// Al escribir el precio se recalcula el %, y al escribir el % se recalcula el precio
function alCambiarPrecio() { porcentaje.value = pct(Number(precio.value) || 0) }
function alCambiarPorcentaje() {
  const d = Math.min(100, Math.max(0, Number(porcentaje.value) || 0))
  precio.value = r2(props.lista * (1 - d / 100)).toFixed(2)
}
const usar = (v) => { precio.value = Number(v).toFixed(2); alCambiarPrecio() }

const valor = computed(() => Number(precio.value))
const descuentoMaximo = computed(() => (props.lista > 0 ? Math.max(0, (1 - props.minimo / props.lista) * 100) : 0))
const bajoMinimo = computed(() => valor.value < props.minimo - 0.004)
const sobreLista = computed(() => valor.value > props.lista + 0.004)
const valido = computed(() => valor.value > 0 && !sobreLista.value && !bajoMinimo.value)
</script>

<template>
  <ModalDialog :title="titulo" width="440px" @close="emit('close')">
    <form id="form-ajuste" class="flex flex-col gap-4" @submit.prevent="valido && emit('aplicar', valor)">
      <p class="break-words text-sm font-semibold leading-snug">{{ nombre }}</p>

      <dl class="grid grid-cols-2 gap-2 rounded-ctl bg-canvas p-3 text-sm">
        <dt class="text-muted">{{ etiquetaLista }}</dt>
        <dd class="text-right"><button type="button" class="num cursor-pointer font-medium hover:underline" title="Usar precio de lista" @click="usar(lista)">{{ fmtMoney(lista) }}</button></dd>
        <dt v-if="minimo > 0" class="text-muted">{{ etiquetaMinimo }}</dt>
        <dd v-if="minimo > 0" class="text-right"><button type="button" class="num cursor-pointer font-medium hover:underline" title="Usar precio mínimo" @click="usar(minimo)">{{ fmtMoney(minimo) }}</button> <span class="text-xs text-muted">(máx. {{ descuentoMaximo.toFixed(2) }}%)</span></dd>
      </dl>

      <div class="grid grid-cols-2 gap-3">
        <div>
          <label for="aj-precio" class="label">{{ etiqueta }}</label>
          <input id="aj-precio" v-model="precio" class="input num h-12 text-right text-lg" inputmode="decimal" autofocus autocomplete="off" :aria-invalid="!valido" @input="alCambiarPrecio" @focus="$event.target.select()" />
        </div>
        <div>
          <label for="aj-pct" class="label">Descuento %</label>
          <input id="aj-pct" v-model="porcentaje" class="input num h-12 text-right text-lg" inputmode="decimal" autocomplete="off" @input="alCambiarPorcentaje" @focus="$event.target.select()" />
        </div>
      </div>

      <div class="rounded-ctl px-4 py-3 text-center" :class="!valido ? 'bg-bad-tint' : 'bg-brand-tint'" role="status">
        <p class="text-xs font-semibold uppercase tracking-wider" :class="!valido ? 'text-bad-ink' : 'text-brand-deep'">Descuento sobre la lista</p>
        <p class="num text-3xl font-medium" :class="!valido ? 'text-bad-ink' : 'text-brand-deep'">{{ Number(pct(valor)).toFixed(2) }}%</p>
        <p v-if="sobreLista" class="mt-1 text-xs font-medium text-bad-ink">No puede superar el valor de lista.</p>
        <p v-else-if="bajoMinimo" class="mt-1 text-xs font-medium text-bad-ink">No puede ser menor al mínimo ({{ fmtMoney(minimo) }}).</p>
      </div>
    </form>
    <template #footer>
      <button type="button" class="btn-ghost" @click="emit('close')">Cancelar</button>
      <button type="submit" form="form-ajuste" class="btn-primary" :disabled="!valido">{{ boton }}</button>
    </template>
  </ModalDialog>
</template>
