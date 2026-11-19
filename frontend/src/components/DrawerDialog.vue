<script setup>
import { onBeforeUnmount, onMounted } from 'vue'
import Icon from './Icon.vue'

/**
 * Panel lateral (drawer) para crear o editar registros. Misma interfaz que ModalDialog (title, width, closable, slot, slot footer),
 * pero se desliza desde la derecha, ocupa toda la altura, tiene botón «Volver» y en el celular usa la pantalla completa.
 */
const props = defineProps({
  title: { type: String, required: true },
  width: { type: String, default: '560px' },
  closable: { type: Boolean, default: true },
})
const emit = defineEmits(['close'])

const onKey = (e) => { if (e.key === 'Escape' && props.closable) emit('close') }
onMounted(() => { document.addEventListener('keydown', onKey); document.body.style.overflow = 'hidden' })
onBeforeUnmount(() => { document.removeEventListener('keydown', onKey); document.body.style.overflow = '' })
</script>

<template>
  <div class="fixed inset-0 z-50 flex justify-end bg-navy/40" @mousedown.self="closable && emit('close')">
    <div class="drawer flex h-full w-full flex-col bg-surface shadow-2xl sm:rounded-l-card" :style="{ maxWidth: width }" role="dialog" aria-modal="true" :aria-label="title">
      <header class="flex shrink-0 items-center gap-2 border-b border-line px-3 py-3 sm:px-5">
        <button v-if="closable" type="button" class="flex h-10 cursor-pointer items-center gap-1.5 rounded-lg px-2 text-sm font-semibold text-brand-deep hover:bg-canvas" aria-label="Volver" @click="emit('close')">
          <Icon name="arrow" :size="18" class="rotate-180" />Volver
        </button>
        <h2 class="min-w-0 flex-1 truncate text-lg font-bold sm:text-xl">{{ title }}</h2>
      </header>
      <div class="min-h-0 flex-1 overflow-y-auto px-4 py-4 sm:px-6 sm:py-5"><slot /></div>
      <footer v-if="$slots.footer" class="flex shrink-0 flex-wrap justify-end gap-2 border-t border-line bg-surface px-4 py-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] sm:px-6 sm:py-4 [&>*]:flex-1 sm:[&>*]:flex-none"><slot name="footer" /></footer>
    </div>
  </div>
</template>

<style scoped>
.drawer { animation: drawer-in 0.18s ease-out; }
@keyframes drawer-in { from { transform: translateX(32px); opacity: 0; } to { transform: none; opacity: 1; } }
@media (prefers-reduced-motion: reduce) { .drawer { animation: none; } }
</style>
