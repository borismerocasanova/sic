<script setup>
import { ref } from 'vue'
import ConciliacionBancariaView from './ConciliacionBancariaView.vue'
import ConciliacionCierreView from './ConciliacionCierreView.vue'

// Conciliación bancaria: el extracto del banco se cruza movimiento a movimiento con los comprobantes de venta y con el libro contable; el cierre del período verifica que ambos saldos cuadren.
const tab = ref('extracto')
const foco = ref(null)
function resolver(id) { foco.value = null; tab.value = 'extracto'; setTimeout(() => { foco.value = id }, 0) }
</script>

<template>
  <section class="flex flex-col gap-5">
    <div class="flex flex-wrap gap-2" role="tablist">
      <button type="button" role="tab" :aria-selected="tab === 'extracto'" :class="tab === 'extracto' ? 'btn-primary' : 'btn-outline'" @click="tab = 'extracto'">Extracto del banco</button>
      <button type="button" role="tab" :aria-selected="tab === 'cierre'" :class="tab === 'cierre' ? 'btn-primary' : 'btn-outline'" @click="tab = 'cierre'">Cierre del período</button>
    </div>
    <ConciliacionBancariaView v-if="tab === 'extracto'" :abrir-id="foco" />
    <ConciliacionCierreView v-else @ir="resolver" />
  </section>
</template>
