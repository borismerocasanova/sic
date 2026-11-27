<script setup>
import { onMounted, ref, watch } from 'vue'
import { api, errorMessage } from '../lib/api'

/** Datos del cheque dentro de un formulario de pago: completa en `datos` cuenta_bancaria_id, cheque_numero y cheque_fecha. */
const props = defineProps({
  datos: { type: Object, required: true },
  prefijo: { type: String, default: 'chq' },
  conCuenta: { type: Boolean, default: true }, // false: la cuenta ya se elige en el formulario
})
const cuentas = ref([])
const error = ref('')
const sugerido = ref('')
function sugerir() {
  const siguiente = cuentas.value.find((c) => c.id == props.datos.cuenta_bancaria_id)?.siguiente ?? ''
  // solo reemplaza lo que el usuario no ha escrito
  if (!props.datos.cheque_numero || props.datos.cheque_numero === sugerido.value) props.datos.cheque_numero = siguiente
  sugerido.value = siguiente
}
onMounted(async () => {
  try {
    cuentas.value = (await api.get('/cheques/cuentas')).data.items
    if (props.conCuenta && !props.datos.cuenta_bancaria_id && cuentas.value.length === 1) props.datos.cuenta_bancaria_id = cuentas.value[0].id
    sugerir()
  } catch (e) { error.value = errorMessage(e) }
})
watch(() => props.datos.cuenta_bancaria_id, sugerir)
</script>

<template>
  <div class="grid gap-3 sm:grid-cols-2">
    <p v-if="error" class="text-sm text-bad-ink sm:col-span-2" role="alert">{{ error }}</p>
    <div v-if="conCuenta" class="sm:col-span-2"><label :for="`${prefijo}-cta`" class="label">Cuenta bancaria del cheque</label>
      <select :id="`${prefijo}-cta`" v-model="datos.cuenta_bancaria_id" class="input" required><option :value="undefined" disabled>Seleccione…</option><option v-for="c in cuentas" :key="c.id" :value="c.id">{{ c.entidad }} · {{ c.tipo_cuenta }} {{ c.numero }}</option></select></div>
    <div><label :for="`${prefijo}-num`" class="label">N.º de cheque</label><input :id="`${prefijo}-num`" v-model="datos.cheque_numero" class="input num" inputmode="numeric" maxlength="20" pattern="\d{1,20}" required /></div>
    <div><label :for="`${prefijo}-fec`" class="label">Fecha del cheque <span class="font-normal text-muted">(opcional)</span></label><input :id="`${prefijo}-fec`" v-model="datos.cheque_fecha" type="date" class="input" /><p class="mt-1 text-xs text-muted">Vacía: la del pago. Puede ser posterior.</p></div>
  </div>
</template>
