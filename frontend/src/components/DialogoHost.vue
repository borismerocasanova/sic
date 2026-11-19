<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import Icon from './Icon.vue'
import { useDialogo } from '../stores/dialogo'

const dialogo = useDialogo()
const d = computed(() => dialogo.actual)
const texto = ref('')
const input = ref(null)
const boton = ref(null)

watch(d, async (v) => {
  texto.value = ''
  if (!v) return
  await nextTick()
  ;(v.tipo === 'texto' ? input.value : boton.value)?.focus()
})

const valido = computed(() => d.value?.tipo !== 'texto' || !d.value.obligatorio || texto.value.trim().length > 0)
const aceptar = () => { if (valido.value) d.value.resolver(d.value.tipo === 'texto' ? texto.value.trim() : true) }
const cancelar = () => d.value?.resolver(d.value.tipo === 'texto' ? null : false)
const onKey = (e) => {
  if (e.key === 'Escape') { e.stopPropagation(); cancelar() }
  else if (e.key === 'Enter' && (d.value.tipo === 'texto' || e.target === boton.value)) { e.preventDefault(); aceptar() }
}
</script>

<template>
  <Teleport to="body">
    <div v-if="d" class="fixed inset-0 z-[80] flex items-center justify-center bg-navy/55 p-4" @mousedown.self="cancelar" @keydown.capture="onKey">
      <div class="card w-full max-w-md p-6 shadow-2xl" role="alertdialog" aria-modal="true" :aria-label="d.titulo" aria-describedby="dialogo-msg">
        <div class="flex items-start gap-4">
          <span class="grid size-11 shrink-0 place-items-center rounded-full" :class="d.peligro ? 'bg-bad-tint text-bad-ink' : 'bg-brand-tint text-brand-deep'"><Icon :name="d.peligro ? 'alert' : 'check'" :size="22" /></span>
          <div class="min-w-0 flex-1">
            <h2 class="text-lg font-bold">{{ d.titulo }}</h2>
            <p id="dialogo-msg" class="mt-1 whitespace-pre-line break-words text-[15px] leading-relaxed text-ink-2">{{ d.mensaje }}</p>
            <div v-if="d.tipo === 'texto'" class="mt-4">
              <label for="dialogo-input" class="label">{{ d.etiqueta }}</label>
              <input id="dialogo-input" ref="input" v-model="texto" class="input" maxlength="300" autocomplete="off" />
            </div>
          </div>
        </div>
        <div class="mt-6 flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
          <button type="button" class="btn-ghost" @click="cancelar">{{ d.cancelar }}</button>
          <button ref="boton" type="button" class="h-11 cursor-pointer rounded-ctl px-5 font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50" :class="d.peligro ? 'bg-bad hover:bg-bad-ink' : 'bg-brand hover:bg-brand-deep'" :disabled="!valido" @click="aceptar">{{ d.aceptar }}</button>
        </div>
      </div>
    </div>
  </Teleport>
</template>
