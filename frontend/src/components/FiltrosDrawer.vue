<script setup>
import { computed, ref } from 'vue'
import DrawerDialog from './DrawerDialog.vue'
import Icon from './Icon.vue'

/**
 * Barra compacta de filtros para reportes: un botón «Filtros» abre un panel lateral (pantalla completa en el celular) donde se eligen
 * los criterios, y lo aplicado queda como etiquetas que se pueden quitar con un toque. Así la pantalla se dedica a los datos.
 * - modelValue: objeto de filtros (se reemplaza completo al aplicar).
 * - defaults: valores «sin filtro» (para limpiar y para saber qué está activo).
 * - describir(clave, valor): texto de la etiqueta, o null para no mostrarla.
 * - fijos: claves que siempre se muestran y no se quitan (p. ej. el período).
 * El contenido del panel va en el slot por defecto (recibe `f`, la copia en edición); `acciones` va a la derecha de la barra.
 */
const props = defineProps({
  modelValue: { type: Object, required: true },
  defaults: { type: Object, required: true },
  describir: { type: Function, required: true },
  fijos: { type: Array, default: () => [] },
  titulo: { type: String, default: 'Filtros' },
  sinTarjeta: { type: Boolean, default: false }, // dentro de otra tarjeta
})
const emit = defineEmits(['update:modelValue'])

const abierto = ref(false)
const borrador = ref({})
const abrir = () => { borrador.value = { ...props.modelValue }; abierto.value = true }
const aplicar = () => { emit('update:modelValue', { ...borrador.value }); abierto.value = false }
const limpiar = () => { borrador.value = { ...props.defaults, ...Object.fromEntries(props.fijos.map((k) => [k, borrador.value[k]])) } }
const quitar = (k) => emit('update:modelValue', { ...props.modelValue, [k]: props.defaults[k] })

const activo = (k) => props.modelValue[k] !== props.defaults[k] && props.modelValue[k] !== '' && props.modelValue[k] !== false
const chips = computed(() => Object.keys(props.modelValue)
  .map((k) => ({ k, fijo: props.fijos.includes(k), texto: props.fijos.includes(k) || activo(k) ? props.describir(k, props.modelValue[k]) : null }))
  .filter((c) => c.texto))
const nActivos = computed(() => Object.keys(props.modelValue).filter((k) => !props.fijos.includes(k) && activo(k) && props.describir(k, props.modelValue[k])).length)
</script>

<template>
  <div class="flex flex-wrap items-center gap-2" :class="sinTarjeta ? '' : 'card p-3'">
    <button type="button" class="btn-outline h-10 shrink-0 px-3" @click="abrir"><Icon name="filtro" :size="16" /> {{ titulo }}<span v-if="nActivos" class="num grid size-5 place-items-center rounded-full bg-brand text-[11px] text-white">{{ nActivos }}</span></button>
    <ul class="flex min-w-0 flex-1 flex-wrap items-center gap-1.5" aria-label="Filtros aplicados">
      <li v-for="c in chips" :key="c.k" class="inline-flex max-w-full items-center gap-1 rounded-full border px-2.5 py-1 text-xs font-medium" :class="c.fijo ? 'border-line bg-canvas text-ink-2' : 'border-brand/40 bg-brand-tint text-brand-deep'">
        <span class="truncate">{{ c.texto }}</span>
        <button v-if="!c.fijo" type="button" class="grid size-5 shrink-0 cursor-pointer place-items-center rounded-full hover:bg-white/60" :aria-label="`Quitar filtro: ${c.texto}`" @click="quitar(c.k)"><Icon name="x" :size="12" /></button>
      </li>
    </ul>
    <div class="ml-auto flex shrink-0 items-center gap-2"><slot name="acciones" /></div>
  </div>

  <DrawerDialog v-if="abierto" :title="titulo" width="440px" @close="abierto = false">
    <form class="flex flex-col gap-4" @submit.prevent="aplicar"><slot :f="borrador" /><button type="submit" class="hidden" tabindex="-1" aria-hidden="true"></button></form>
    <template #footer>
      <button type="button" class="btn-outline" @click="limpiar">Limpiar</button>
      <button type="button" class="btn-primary" @click="aplicar">Aplicar</button>
    </template>
  </DrawerDialog>
</template>
