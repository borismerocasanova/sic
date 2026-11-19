<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { lanzador, opcionPorRuta, opcionesPlanas, opcionesRapidas } from '../lib/menu'
import { useAuth } from '../stores/auth'
import { useMenu } from '../stores/menu'
import Icon from './Icon.vue'

const auth = useAuth()
const menu = useMenu()
const router = useRouter()

const q = ref('')
const activo = ref(0)
const input = ref(null)
const lista = ref(null)
const norm = (t) => t.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase()

const pantallas = computed(() => opcionesPlanas(auth).filter((o) => o.to !== '/'))
const panel = computed(() => opcionesPlanas(auth).filter((o) => o.to === '/'))
const acciones = computed(() => opcionesRapidas(auth))

/** Grupos de resultados. Sin texto: favoritos, recientes y acciones; con texto: coincidencias por nombre, módulo y palabras clave. */
const grupos = computed(() => {
  const t = norm(q.value.trim())
  const marca = (arr, tipo) => arr.map((o) => ({ ...o, tipo }))
  if (!t) {
    const aRuta = (rutas) => rutas.map((to) => opcionPorRuta(to, auth)).filter(Boolean)
    const fav = aRuta(menu.favoritos)
    const rec = aRuta(menu.recientes).filter((o) => !menu.favoritos.includes(o.to)).slice(0, 5)
    return [
      { titulo: 'Favoritos', items: marca(fav, 'Favorito') },
      { titulo: 'Recientes', items: marca(rec, 'Reciente') },
      { titulo: 'Acciones', items: marca(acciones.value, 'Acción') },
      { titulo: 'Ir a', items: marca([lanzador, ...panel.value], 'Pantalla') },
    ].filter((g) => g.items.length)
  }
  const coincide = (o) => norm(`${o.label} ${o.modulo ?? ''} ${o.keywords ?? ''}`).includes(t)
  return [
    { titulo: 'Acciones', items: marca(acciones.value.filter(coincide), 'Acción') },
    { titulo: 'Pantallas', items: marca([lanzador, ...panel.value, ...pantallas.value].filter(coincide), 'Pantalla') },
  ].filter((g) => g.items.length)
})
const plano = computed(() => grupos.value.flatMap((g) => g.items))
watch(q, () => { activo.value = 0 })

function ir(o) {
  menu.cerrarPaleta()
  router.push(o.to)
}
function onKey(e) {
  const n = plano.value.length
  if (e.key === 'ArrowDown') { e.preventDefault(); activo.value = (activo.value + 1) % Math.max(n, 1) }
  else if (e.key === 'ArrowUp') { e.preventDefault(); activo.value = (activo.value - 1 + n) % Math.max(n, 1) }
  else if (e.key === 'Enter' && plano.value[activo.value]) { e.preventDefault(); ir(plano.value[activo.value]) }
  else if (e.key === 'Escape') menu.cerrarPaleta()
  else return
  nextTick(() => lista.value?.querySelector('[aria-selected="true"]')?.scrollIntoView({ block: 'nearest' }))
}
const indice = (o) => plano.value.indexOf(o)

onMounted(() => { document.body.style.overflow = 'hidden'; nextTick(() => input.value?.focus()) })
onBeforeUnmount(() => { document.body.style.overflow = '' })
</script>

<template>
  <div class="fixed inset-0 z-[60] flex items-start justify-center bg-navy/50 px-3 pt-[8vh]" @mousedown.self="menu.cerrarPaleta()">
    <div class="card flex max-h-[76vh] w-full max-w-2xl flex-col overflow-hidden shadow-2xl" role="dialog" aria-modal="true" aria-label="Buscar o ir a">
      <div class="relative border-b border-line">
        <Icon name="search" :size="20" class="pointer-events-none absolute left-4 top-1/2 -translate-y-1/2 text-muted" />
        <label for="paleta-q" class="sr-only">Buscar pantalla o acción</label>
        <input
          id="paleta-q" ref="input" v-model="q" type="text" autocomplete="off" role="combobox" aria-expanded="true" aria-controls="paleta-lista"
          class="h-14 w-full bg-transparent pl-12 pr-16 text-base outline-none" placeholder="Buscar pantalla o acción…" @keydown="onKey"
        />
        <kbd class="absolute right-4 top-1/2 hidden -translate-y-1/2 rounded border border-line px-1.5 py-0.5 font-mono text-[11px] text-muted sm:block">Esc</kbd>
      </div>
      <div id="paleta-lista" ref="lista" role="listbox" class="flex-1 overflow-y-auto p-2">
        <p v-if="!plano.length" class="px-3 py-8 text-center text-sm text-muted">Sin resultados para «{{ q }}».</p>
        <section v-for="g in grupos" :key="g.titulo" class="mb-1">
          <h2 class="px-3 pb-1 pt-2 text-xs font-semibold uppercase tracking-wider text-muted">{{ g.titulo }}</h2>
          <button
            v-for="o in g.items" :key="g.titulo + o.to" type="button" role="option" :aria-selected="indice(o) === activo"
            class="flex min-h-11 w-full cursor-pointer items-center gap-3 rounded-lg px-3 text-left" :class="indice(o) === activo ? 'bg-brand-tint' : 'hover:bg-canvas'"
            @mousemove="activo = indice(o)" @click="ir(o)"
          >
            <Icon :name="o.icon" :size="18" class="shrink-0 text-brand" />
            <span class="min-w-0 flex-1 truncate text-[15px]">{{ o.label }}</span>
            <span v-if="o.modulo" class="shrink-0 text-xs text-muted">{{ o.modulo }}</span>
            <Icon v-if="indice(o) === activo" name="arrow" :size="14" class="shrink-0 text-brand" />
          </button>
        </section>
      </div>
      <p class="hidden border-t border-line px-4 py-2 text-xs text-muted sm:block">↑ ↓ para moverse · Enter para abrir · <kbd class="font-mono">Ctrl</kbd> + <kbd class="font-mono">K</kbd> para abrir en cualquier momento</p>
    </div>
  </div>
</template>
