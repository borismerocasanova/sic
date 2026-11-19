<script setup>
import { computed, onMounted, ref } from 'vue'
import { api } from '../lib/api'

/** Selector de cuenta contable (solo las que aceptan movimientos; `soloBanco` limita a las que se concilian). */
const props = defineProps({ modelValue: { type: [Number, String, null], default: '' }, id: { type: String, default: undefined }, soloBanco: { type: Boolean, default: false }, vacio: { type: String, default: 'Seleccione la cuenta…' } })
const emit = defineEmits(['update:modelValue'])
const cuentas = ref([])
onMounted(async () => { cuentas.value = (await api.get('/contabilidad/cuentas', { params: { activas: 1 } })).data })
const lista = computed(() => cuentas.value.filter((c) => c.acepta_movimiento == 1 && (!props.soloBanco || c.es_banco == 1)))
</script>

<template>
  <select :id="id" class="input" :value="modelValue ?? ''" @change="emit('update:modelValue', $event.target.value === '' ? '' : Number($event.target.value))">
    <option value="">{{ vacio }}</option>
    <option v-for="c in lista" :key="c.id" :value="c.id">{{ c.codigo }} · {{ c.nombre }}</option>
  </select>
</template>
