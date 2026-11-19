<script setup>
import { useToast } from '../stores/toast'
import Icon from './Icon.vue'

const toast = useToast()
</script>

<template>
  <div class="pointer-events-none fixed bottom-4 right-4 z-[100] flex w-[min(92vw,380px)] flex-col gap-2" role="status" aria-live="polite">
    <div
      v-for="t in toast.items" :key="t.id"
      class="pointer-events-auto flex items-start gap-3 rounded-xl border px-4 py-3 text-sm font-medium shadow-lg"
      :class="t.kind === 'bad' ? 'border-bad/30 bg-bad-tint text-bad-ink' : t.kind === 'warn' ? 'border-warn/30 bg-warn-tint text-warn-ink' : 'border-ok/30 bg-ok-tint text-ok-ink'"
    >
      <Icon :name="t.kind === 'bad' || t.kind === 'warn' ? 'alert' : 'check'" :size="18" class="mt-0.5 shrink-0" />
      <span>{{ t.text }}</span>
    </div>
  </div>
</template>
