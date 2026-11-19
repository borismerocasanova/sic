<script setup>
/** Divisor vertical para ajustar el ancho del panel lateral (ver lib/anchoPanel.js). Va dentro de un contenedor `relative`; solo en pantallas xl. */
defineProps({ panel: { type: Object, required: true }, etiqueta: { type: String, default: 'Ajustar el ancho del panel' } })
</script>

<template>
  <div class="absolute -left-4 bottom-0 top-0 z-10 hidden w-3 cursor-col-resize touch-none items-center justify-center xl:flex" role="separator" aria-orientation="vertical" tabindex="0"
    :aria-label="`${etiqueta} (flechas izquierda y derecha)`" title="Arrastre para ajustar el ancho · doble clic para restablecer"
    @pointerdown="panel.iniciar" @dblclick="panel.restablecer()" @keydown.left.prevent="panel.ajustar(24)" @keydown.right.prevent="panel.ajustar(-24)" @keydown.enter.prevent="panel.restablecer()">
    <span class="h-16 w-1 rounded-full bg-line-3 transition-colors hover:bg-brand" :class="panel.ajustando.value ? '!bg-brand' : ''"></span>
  </div>
</template>
