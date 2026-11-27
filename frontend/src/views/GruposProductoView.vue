<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { useToast } from '../stores/toast'

const route = useRoute()
const router = useRouter()
const toast = useToast()
const tipo = computed(() => route.meta.tipo) // 'categorias' | 'marcas'
const etiqueta = computed(() => (tipo.value === 'marcas' ? { plural: 'marcas', uno: 'marca', nueva: 'Nueva marca' } : { plural: 'categorías', uno: 'categoría', nueva: 'Nueva categoría' }))
const items = ref([])
const q = ref('')
const verInactivos = ref(false)
const cargando = ref(false)
async function cargar() {
  cargando.value = true
  try { items.value = (await api.get(`/${tipo.value}`, { params: { q: q.value || undefined } })).data.items } catch (e) { toast.error(errorMessage(e)) } finally { cargando.value = false }
}
let t
watch(q, () => { clearTimeout(t); t = setTimeout(cargar, 300) })
watch(tipo, () => { q.value = ''; cargar() })
onMounted(cargar)
const visibles = computed(() => items.value.filter((x) => verInactivos.value || x.activo == 1))
const ir = (id) => router.push(`/${tipo.value}/${encodeURIComponent(id)}`)
</script>

<template>
  <section class="card flex flex-col gap-4 p-4 sm:p-5">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div class="flex flex-wrap items-end gap-3">
        <div class="w-64 max-w-full"><label for="gp-q" class="label">Buscar</label><input id="gp-q" v-model="q" type="search" class="input" :placeholder="`Código o nombre de la ${etiqueta.uno}`" /></div>
        <label class="flex h-11 items-center gap-2 text-sm"><input v-model="verInactivos" type="checkbox" class="size-[18px] accent-brand" /> Ver inactivas</label>
      </div>
      <button data-atajo="nuevo" type="button" class="btn-primary" @click="router.push(`/${tipo}/nuevo`)"><Icon name="plus" :size="18" /> {{ etiqueta.nueva }}</button>
    </div>
    <p class="text-sm text-muted">Se asignan a cada producto desde Productos. No se eliminan: al desactivar una {{ etiqueta.uno }} deja de ofrecerse, pero los productos que ya la tienen la conservan.</p>

    <p v-if="!visibles.length" class="py-8 text-center text-sm text-muted">{{ cargando ? 'Cargando…' : `No hay ${etiqueta.plural}.` }}</p>
    <ul v-else class="divide-y divide-line text-sm">
      <li v-for="g in visibles" :key="g.id" class="flex items-center justify-between gap-3 py-2.5" :class="g.activo == 1 ? '' : 'opacity-50'">
        <span class="min-w-0"><span class="num text-xs text-muted">{{ g.id }}</span> <b class="break-words">{{ g.nombre }}</b>
          <span class="block text-xs text-muted">{{ g.productos }} producto(s){{ g.activo == 1 ? '' : ' · Inactiva' }}</span></span>
        <button type="button" class="btn-ghost h-9 shrink-0 px-3" @click="ir(g.id)">Editar</button>
      </li>
    </ul>
  </section>
</template>
