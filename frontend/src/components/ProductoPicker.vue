<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { api } from '../lib/api'

const props = defineProps({ modelValue: { type: Object, default: null }, id: { type: String, default: 'pp' } })
const emit = defineEmits(['update:modelValue'])

const q = ref('')
const items = ref([])
const abierto = ref(false)
const raiz = ref(null)
let t
watch(q, () => {
  clearTimeout(t)
  if (q.value.trim().length < 2) { items.value = []; return }
  t = setTimeout(async () => {
    items.value = (await api.get('/productos', { params: { q: q.value.trim(), limit: 8 } })).data.items.filter((p) => p.tipo === 'BIEN')
    abierto.value = true
  }, 250)
})
const elegir = (p) => { emit('update:modelValue', { id: p.id, codigo: p.codigo, nombre: p.nombre }); q.value = ''; items.value = []; abierto.value = false }
const fuera = (e) => { if (raiz.value && !raiz.value.contains(e.target)) abierto.value = false }
onMounted(() => document.addEventListener('mousedown', fuera))
onBeforeUnmount(() => document.removeEventListener('mousedown', fuera))
</script>

<template>
  <div ref="raiz" class="relative">
    <div v-if="modelValue" class="flex items-center gap-2 rounded-ctl border border-line px-3 py-2 text-sm">
      <span class="min-w-0 flex-1 break-words"><span class="num text-xs text-muted">{{ modelValue.codigo }}</span> {{ modelValue.nombre }}</span>
      <button type="button" class="cursor-pointer text-xs font-semibold text-brand-deep" @click="emit('update:modelValue', null)">Cambiar</button>
    </div>
    <template v-else>
      <label :for="id" class="sr-only">Producto del inventario</label>
      <input :id="id" v-model="q" class="input h-10" placeholder="Buscar producto del inventario…" autocomplete="off" @focus="abierto = items.length > 0" />
      <ul v-if="abierto && items.length" class="card absolute left-0 right-0 top-full z-20 mt-1 max-h-60 overflow-y-auto p-1 shadow-xl" role="listbox">
        <li v-for="p in items" :key="p.id"><button type="button" class="flex w-full cursor-pointer flex-col rounded-lg px-3 py-2 text-left hover:bg-brand-tint" @click="elegir(p)"><span class="break-words text-sm font-medium">{{ p.nombre }}</span><span class="num text-xs text-muted">{{ p.codigo }}</span></button></li>
      </ul>
    </template>
  </div>
</template>
