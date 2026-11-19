<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { api } from '../lib/api'
import { fmtMoney } from '../lib/format'

/** Busca un producto o servicio y emite el elegido ({ id, codigo, nombre, precio, tarifa, tipo }). */
const props = defineProps({ modelValue: { type: Object, default: null }, id: { type: String, default: 'pb' }, soloServicios: { type: Boolean, default: false } })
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
    const r = (await api.get('/productos', { params: { q: q.value.trim(), limit: 10 } })).data.items
    items.value = props.soloServicios ? r.filter((p) => p.tipo === 'SERVICIO') : r
    abierto.value = true
  }, 250)
})
const elegir = (p) => { emit('update:modelValue', p); q.value = ''; items.value = []; abierto.value = false }
const fuera = (e) => { if (raiz.value && !raiz.value.contains(e.target)) abierto.value = false }
onMounted(() => document.addEventListener('mousedown', fuera))
onBeforeUnmount(() => document.removeEventListener('mousedown', fuera))
</script>

<template>
  <div ref="raiz" class="relative">
    <div v-if="modelValue" class="flex items-center gap-2 rounded-ctl border border-line px-3 py-2 text-sm">
      <span class="min-w-0 flex-1 break-words"><span class="num text-xs text-muted">{{ modelValue.codigo }}</span> {{ modelValue.nombre }}</span>
      <button type="button" class="btn-ghost h-8 px-2" @click="emit('update:modelValue', null)">Cambiar</button>
    </div>
    <template v-else>
      <input :id="id" v-model="q" class="input" autocomplete="off" :placeholder="soloServicios ? 'Buscar un servicio por nombre o código…' : 'Buscar producto o servicio…'" @focus="abierto = items.length > 0" />
      <ul v-if="abierto" class="absolute z-20 mt-1 max-h-64 w-full overflow-auto rounded-ctl border border-line bg-surface shadow-lg">
        <li v-for="p in items" :key="p.id"><button type="button" class="flex w-full cursor-pointer items-center justify-between gap-3 px-3 py-2 text-left text-sm hover:bg-canvas" @click="elegir(p)"><span class="min-w-0 break-words"><span class="num text-xs text-muted">{{ p.codigo }}</span> {{ p.nombre }}</span><span class="num text-xs text-muted">{{ fmtMoney(p.precio) }}</span></button></li>
        <li v-if="!items.length" class="px-3 py-2 text-sm text-muted">{{ soloServicios ? 'No hay servicios con ese nombre. Cree el servicio de hospedaje en Productos (tipo servicio).' : 'Sin resultados.' }}</li>
      </ul>
    </template>
  </div>
</template>
