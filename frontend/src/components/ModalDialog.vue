<script setup>
import { onBeforeUnmount, onMounted } from 'vue'
import Icon from './Icon.vue'

const props = defineProps({
  title: { type: String, required: true },
  width: { type: String, default: '520px' },
  closable: { type: Boolean, default: true },
})
const emit = defineEmits(['close'])

const onKey = (e) => { if (e.key === 'Escape' && props.closable) emit('close') }
onMounted(() => document.addEventListener('keydown', onKey))
onBeforeUnmount(() => document.removeEventListener('keydown', onKey))
</script>

<template>
  <div class="fixed inset-0 z-50 flex items-end justify-center bg-navy/50 sm:items-center sm:p-4" @mousedown.self="closable && emit('close')">
    <div class="card max-h-[92dvh] w-full overflow-y-auto rounded-b-none shadow-2xl sm:rounded-b-card" :style="{ maxWidth: width }" role="dialog" aria-modal="true" :aria-label="title">
      <header class="flex items-center justify-between sticky top-0 z-10 border-b border-line bg-surface px-4 py-3 sm:px-6 sm:py-4">
        <h2 class="text-xl font-bold">{{ title }}</h2>
        <button v-if="closable" type="button" class="grid size-9 place-items-center rounded-lg text-muted hover:bg-canvas" aria-label="Cerrar" @click="emit('close')">
          <Icon name="x" :size="20" />
        </button>
      </header>
      <div class="px-4 py-4 sm:px-6 sm:py-5"><slot /></div>
      <footer v-if="$slots.footer" class="sticky bottom-0 flex flex-wrap justify-end gap-2 border-t border-line bg-surface px-4 py-3 sm:px-6 sm:py-4 [&>*]:flex-1 sm:[&>*]:flex-none"><slot name="footer" /></footer>
    </div>
  </div>
</template>
