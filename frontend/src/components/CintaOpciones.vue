<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { accionesDeModulo, entradasDeModulo, rutaActiva } from '../lib/menu'
import { useAuth } from '../stores/auth'
import Icon from './Icon.vue'

/**
 * Cinta de opciones del módulo abierto: pestañas a la izquierda y acciones de creación a la derecha.
 * Si el ancho no alcanza, las opciones que no caben pasan a un menú «Más» (la opción activa siempre queda visible).
 */
const props = defineProps({ modulo: { type: Object, required: true }, estilo: { type: String, default: 'cinta' } }) // 'cinta' (chips) | 'pestanas' (subrayado)
const auth = useAuth()
const route = useRoute()

const caja = ref(null)
const medidor = ref(null)
const derecha = ref(null)
const entradas = computed(() => entradasDeModulo(props.modulo)) // opciones sueltas y grupos desplegables (p. ej. «Reportes»)
const cuantas = ref(entradas.value.length)
const masAbierto = ref(false)
const grupoAbierto = ref(null) // id del grupo cuyo desplegable está abierto
const raiz = ref(null)

const enRuta = (to) => rutaActiva(route.path, to)
const acciones = computed(() => accionesDeModulo(props.modulo.id, auth))
const activa = (e) => (e.tipo === 'grupo' ? e.items.some((i) => enRuta(i.to)) : enRuta(e.to))
const idxActivo = computed(() => entradas.value.findIndex(activa))
const clave = (e) => (e.tipo === 'grupo' ? e.id : e.to)

/** Opciones visibles y ocultas: la activa siempre se muestra, reemplazando a la última visible si quedara oculta. */
const partes = computed(() => {
  const items = entradas.value
  const n = Math.min(cuantas.value, items.length)
  if (n >= items.length) return { visibles: items, ocultas: [] }
  let vis = items.slice(0, n)
  if (idxActivo.value >= n && n > 0) vis = [...items.slice(0, n - 1), items[idxActivo.value]]
  return { visibles: vis, ocultas: items.filter((i) => !vis.includes(i)) }
})

function medir() {
  if (!caja.value || !medidor.value) return
  const anchos = [...medidor.value.children].map((c) => c.offsetWidth + 4)
  const reservaAcciones = (derecha.value?.offsetWidth ?? 0) + 16
  const disponible = caja.value.clientWidth - reservaAcciones
  const total = anchos.reduce((a, b) => a + b, 0)
  if (total <= disponible) { cuantas.value = anchos.length; return }
  const reservaMas = 96 // botón «Más»
  let suma = 0
  let n = 0
  for (const a of anchos) {
    if (suma + a > disponible - reservaMas) break
    suma += a
    n++
  }
  cuantas.value = Math.max(1, n)
}

let ro
onMounted(() => {
  ro = new ResizeObserver(medir)
  ro.observe(caja.value)
  nextTick(medir)
  document.addEventListener('mousedown', fuera)
  document.addEventListener('keydown', escape)
})
onBeforeUnmount(() => { ro?.disconnect(); document.removeEventListener('mousedown', fuera); document.removeEventListener('keydown', escape) })
watch(() => [props.modulo.id, acciones.value.length], () => nextTick(medir))
const fuera = (e) => { if (raiz.value && !raiz.value.contains(e.target)) { masAbierto.value = false; grupoAbierto.value = null } }
const escape = (e) => { if (e.key === 'Escape') { masAbierto.value = false; grupoAbierto.value = null } }
const cerrar = () => { masAbierto.value = false; grupoAbierto.value = null }
const linkCls = (a) => (props.estilo === 'pestanas'
  ? (a ? 'border-b-[2.5px] border-brand font-semibold text-brand-deep' : 'border-b-[2.5px] border-transparent text-ink-2 hover:text-ink')
  : (a ? 'bg-brand font-semibold text-white' : 'text-ink-2 hover:bg-canvas'))
</script>

<template>
  <nav :aria-label="`Opciones de ${modulo.label}`" class="border-t border-line">
    <div ref="caja" class="relative flex items-center gap-2 px-3 py-1.5 md:px-7">
      <ul ref="raiz" class="flex min-w-0 flex-1 items-center gap-1">
        <li v-for="e in partes.visibles" :key="clave(e)" class="relative shrink-0">
          <RouterLink v-if="e.tipo === 'opcion'" :to="e.to" class="flex h-11 items-center gap-2 px-3 text-sm no-underline transition-colors" :class="[estilo === 'pestanas' ? 'rounded-none' : 'h-10 rounded-lg', linkCls(enRuta(e.to))]" :aria-current="enRuta(e.to) ? 'page' : undefined" @click="cerrar">
            <Icon :name="e.icon" :size="16" />{{ e.label }}
          </RouterLink>
          <template v-else>
            <button type="button" class="flex h-11 cursor-pointer items-center gap-2 px-3 text-sm transition-colors" :class="[estilo === 'pestanas' ? 'rounded-none' : 'h-10 rounded-lg', linkCls(activa(e))]" aria-haspopup="menu" :aria-expanded="grupoAbierto === e.id" @click="masAbierto = false; grupoAbierto = grupoAbierto === e.id ? null : e.id">
              <Icon :name="e.icon" :size="16" />{{ e.label }}<Icon name="chevron" :size="14" class="transition-transform" :class="grupoAbierto === e.id ? 'rotate-180' : ''" />
            </button>
            <ul v-if="grupoAbierto === e.id" role="menu" class="card absolute left-0 top-full z-40 mt-1 w-64 p-1.5 shadow-xl">
              <li v-for="i in e.items" :key="i.to" role="none">
                <RouterLink :to="i.to" role="menuitem" class="flex h-10 items-center gap-2.5 rounded-lg px-3 text-sm no-underline hover:bg-canvas" :class="enRuta(i.to) ? 'font-semibold text-brand-deep' : 'text-ink-2'" @click="cerrar">
                  <Icon :name="i.icon" :size="16" />{{ i.label }}
                </RouterLink>
              </li>
            </ul>
          </template>
        </li>
        <li v-if="partes.ocultas.length" class="relative shrink-0">
          <button type="button" class="flex h-10 cursor-pointer items-center gap-1.5 rounded-lg px-3 text-sm text-ink-2 hover:bg-canvas" aria-haspopup="menu" :aria-expanded="masAbierto" @click="masAbierto = !masAbierto">
            Más <span class="rounded-full bg-canvas px-1.5 text-xs">{{ partes.ocultas.length }}</span><Icon name="chevron" :size="14" />
          </button>
          <ul v-if="masAbierto" role="menu" class="card absolute left-0 top-full z-40 mt-1 w-64 p-1.5 shadow-xl">
            <template v-for="e in partes.ocultas" :key="clave(e)">
              <li v-if="e.tipo === 'opcion'" role="none">
                <RouterLink :to="e.to" role="menuitem" class="flex h-10 items-center gap-2.5 rounded-lg px-3 text-sm no-underline hover:bg-canvas" :class="enRuta(e.to) ? 'font-semibold text-brand-deep' : 'text-ink-2'" @click="cerrar">
                  <Icon :name="e.icon" :size="16" />{{ e.label }}
                </RouterLink>
              </li>
              <template v-else>
                <li role="presentation" class="px-3 pb-0.5 pt-2 text-[11px] font-semibold uppercase tracking-wider text-muted">{{ e.label }}</li>
                <li v-for="i in e.items" :key="i.to" role="none">
                  <RouterLink :to="i.to" role="menuitem" class="flex h-10 items-center gap-2.5 rounded-lg px-3 pl-5 text-sm no-underline hover:bg-canvas" :class="enRuta(i.to) ? 'font-semibold text-brand-deep' : 'text-ink-2'" @click="cerrar">
                    <Icon :name="i.icon" :size="16" />{{ i.label }}
                  </RouterLink>
                </li>
              </template>
            </template>
          </ul>
        </li>
      </ul>
      <div v-if="acciones.length" ref="derecha" class="ml-auto hidden shrink-0 items-center gap-2 border-l border-line pl-3 sm:flex">
        <RouterLink v-for="a in acciones" :key="a.to" :to="a.to" class="flex h-10 items-center gap-1.5 rounded-lg bg-brand-tint px-3 text-sm font-semibold text-brand-deep no-underline hover:bg-brand hover:text-white" :title="a.label">
          <Icon :name="a.icon" :size="16" /><span class="hidden lg:inline">{{ a.label }}</span>
        </RouterLink>
      </div>
      <!-- Medidor invisible: ancho real de cada opción para decidir cuántas caben -->
      <ul ref="medidor" class="pointer-events-none invisible absolute left-0 top-0 -z-10 flex h-0 gap-1 overflow-hidden whitespace-nowrap" aria-hidden="true">
        <li v-for="e in entradas" :key="clave(e)" class="flex h-10 shrink-0 items-center gap-2 px-3 text-sm font-semibold"><span class="size-4" />{{ e.label }}<span v-if="e.tipo === 'grupo'" class="size-3.5" /></li>
      </ul>
    </div>
  </nav>
</template>
