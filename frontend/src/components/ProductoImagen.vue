<script setup>
import { computed } from 'vue'
import { assetUrl } from '../lib/api'
import Icon from './Icon.vue'

/** Miniatura del producto: su imagen si la tiene, o un recuadro con su inicial. */
const props = defineProps({ url: { type: String, default: null }, nombre: { type: String, default: '' } })
const src = computed(() => (props.url ? (props.url.startsWith('blob:') ? props.url : assetUrl(props.url)) : null))
const inicial = computed(() => (props.nombre || '?').trim().charAt(0).toUpperCase())
</script>

<template>
  <img v-if="src" :src="src" :alt="nombre" loading="lazy" class="rounded-lg bg-canvas object-cover" />
  <span v-else class="grid place-items-center rounded-lg bg-brand-tint font-display text-lg font-bold text-brand-deep" aria-hidden="true">{{ inicial }}</span>
</template>
