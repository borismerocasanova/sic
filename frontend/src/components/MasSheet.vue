<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { filasDeModulo, modulosVisibles, opcionPorRuta, opcionesRapidas } from '../lib/menu'
import { useAuth } from '../stores/auth'
import { useMenu } from '../stores/menu'
import { usePreferencias } from '../stores/preferencias'
import { usePwa } from '../stores/pwa'
import Icon from './Icon.vue'

const emit = defineEmits(['close'])
const auth = useAuth()
const menu = useMenu()
const pwa = usePwa()
const prefs = usePreferencias()
const router = useRouter()

const q = ref('')
const norm = (t) => t.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase()
const modulos = computed(() => modulosVisibles(auth))
const rapidos = computed(() => opcionesRapidas(auth))
const favoritos = computed(() => menu.favoritos.map((to) => opcionPorRuta(to, auth)).filter(Boolean))
const resultados = computed(() => {
  const t = norm(q.value.trim())
  if (!t) return null
  const todas = [...modulos.value.flatMap((m) => m.items.map((i) => ({ ...i, modulo: m.label }))), ...rapidos.value]
  return todas.filter((o) => norm(`${o.label} ${o.modulo ?? ''} ${o.keywords ?? ''}`).includes(t))
})

const esFav = (to) => menu.favoritos.includes(to)
const alternar = (to) => menu.alternarFavorito(to, auth.user.id)
function ir(to) { router.push(to); emit('close') }
function salir() { auth.logout(); router.push('/login'); emit('close') }

const onKey = (e) => { if (e.key === 'Escape') emit('close') }
onMounted(() => { document.addEventListener('keydown', onKey); document.body.style.overflow = 'hidden' })
onBeforeUnmount(() => { document.removeEventListener('keydown', onKey); document.body.style.overflow = '' })
</script>

<template>
  <div class="fixed inset-0 z-50 flex items-end bg-navy/50 md:hidden" @mousedown.self="emit('close')">
    <div class="flex max-h-[88dvh] w-full flex-col rounded-t-2xl bg-surface pb-[env(safe-area-inset-bottom)] shadow-2xl" role="dialog" aria-modal="true" aria-label="Menú">
      <div class="flex items-center gap-2 border-b border-line px-4 py-3">
        <div class="relative flex-1">
          <label for="mas-q" class="sr-only">Buscar opción</label>
          <Icon name="search" :size="18" class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted" />
          <input id="mas-q" v-model="q" type="search" class="input h-11 pl-10" placeholder="Buscar opción…" autocomplete="off" />
        </div>
        <button type="button" class="grid size-11 shrink-0 cursor-pointer place-items-center rounded-lg text-muted hover:bg-canvas" aria-label="Cerrar" @click="emit('close')"><Icon name="x" :size="20" /></button>
      </div>

      <div class="flex-1 overflow-y-auto px-2 py-2">
        <!-- Resultado de búsqueda -->
        <template v-if="resultados">
          <p v-if="!resultados.length" class="px-3 py-6 text-center text-sm text-muted">Sin resultados.</p>
          <ul v-else>
            <li v-for="o in resultados" :key="o.to" class="flex items-center">
              <button type="button" class="flex min-h-12 flex-1 cursor-pointer items-center gap-3 rounded-lg px-3 text-left hover:bg-canvas" @click="ir(o.to)">
                <Icon :name="o.icon" :size="20" class="text-brand" /><span class="text-[15px]">{{ o.label }}<span v-if="o.modulo" class="block text-xs text-muted">{{ o.modulo }}</span></span>
              </button>
              <button type="button" class="grid size-12 shrink-0 cursor-pointer place-items-center" :aria-label="esFav(o.to) ? 'Quitar de favoritos' : 'Agregar a favoritos'" :aria-pressed="esFav(o.to)" @click="alternar(o.to)">
                <Icon name="star" :size="20" :class="esFav(o.to) ? 'fill-amber stroke-amber text-amber' : 'text-muted'" />
              </button>
            </li>
          </ul>
        </template>

        <template v-else>
          <section v-if="favoritos.length" class="mb-2">
            <h2 class="px-3 pb-1 pt-2 text-xs font-semibold uppercase tracking-wider text-muted">Favoritos</h2>
            <ul>
              <li v-for="o in favoritos" :key="o.to" class="flex items-center">
                <button type="button" class="flex min-h-12 flex-1 cursor-pointer items-center gap-3 rounded-lg px-3 text-left hover:bg-canvas" @click="ir(o.to)"><Icon :name="o.icon" :size="20" class="text-brand" /><span class="text-[15px]">{{ o.label }}</span></button>
                <button type="button" class="grid size-12 shrink-0 cursor-pointer place-items-center" aria-label="Quitar de favoritos" aria-pressed="true" @click="alternar(o.to)"><Icon name="star" :size="20" class="fill-amber stroke-amber text-amber" /></button>
              </li>
            </ul>
          </section>

          <section v-if="rapidos.length" class="mb-2">
            <h2 class="px-3 pb-1 pt-2 text-xs font-semibold uppercase tracking-wider text-muted">Acciones rápidas</h2>
            <ul>
              <li v-for="o in rapidos" :key="o.to" class="flex items-center">
                <button type="button" class="flex min-h-12 flex-1 cursor-pointer items-center gap-3 rounded-lg px-3 text-left hover:bg-canvas" @click="ir(o.to)"><Icon :name="o.icon" :size="20" class="text-brand" /><span class="text-[15px]">{{ o.label }}</span></button>
                <button type="button" class="grid size-12 shrink-0 cursor-pointer place-items-center" :aria-label="esFav(o.to) ? 'Quitar de favoritos' : 'Agregar a favoritos'" :aria-pressed="esFav(o.to)" @click="alternar(o.to)"><Icon name="star" :size="20" :class="esFav(o.to) ? 'fill-amber stroke-amber text-amber' : 'text-muted'" /></button>
              </li>
            </ul>
          </section>

          <section v-for="m in modulos" :key="m.id" class="mb-2">
            <h2 class="flex items-center gap-2 px-3 pb-1 pt-2 text-xs font-semibold uppercase tracking-wider text-muted"><Icon :name="m.icon" :size="14" />{{ m.label }}</h2>
            <ul>
              <template v-for="i in filasDeModulo(m, menu.gruposAbiertos)" :key="i.tipo === 'grupo' ? i.id : i.to">
              <li v-if="i.tipo === 'grupo'">
                <button type="button" class="flex min-h-12 w-full cursor-pointer items-center gap-3 rounded-lg px-3 text-left hover:bg-canvas" :aria-expanded="i.abierto" @click="menu.alternarGrupo(i.id, auth.user.id)">
                  <Icon :name="i.icon" :size="20" class="text-brand" /><span class="flex-1 text-[15px] font-semibold">{{ i.label }}</span><span class="text-xs text-muted">{{ i.cantidad }}</span><Icon name="chevron" :size="16" class="text-muted transition-transform" :class="i.abierto ? 'rotate-180' : ''" />
                </button>
              </li>
              <li v-else class="flex items-center" :class="i.hijo ? 'ml-5 border-l border-line pl-1' : ''">
                <button type="button" class="flex min-h-12 flex-1 cursor-pointer items-center gap-3 rounded-lg px-3 text-left hover:bg-canvas" @click="ir(i.to)"><Icon :name="i.icon" :size="20" class="text-brand" /><span class="text-[15px]">{{ i.label }}</span></button>
                <button type="button" class="grid size-12 shrink-0 cursor-pointer place-items-center" :aria-label="esFav(i.to) ? 'Quitar de favoritos' : 'Agregar a favoritos'" :aria-pressed="esFav(i.to)" @click="alternar(i.to)"><Icon name="star" :size="20" :class="esFav(i.to) ? 'fill-amber stroke-amber text-amber' : 'text-muted'" /></button>
              </li>
              </template>
            </ul>
          </section>

          <section class="mb-2 border-t border-line pt-2">
            <button type="button" class="flex min-h-12 w-full cursor-pointer items-center gap-3 rounded-lg px-3 text-left hover:bg-canvas" @click="ir('/perfil')"><Icon name="user" :size="20" class="text-brand" /><span class="text-[15px]">Mi perfil</span></button>
            <button type="button" class="flex min-h-12 w-full cursor-pointer items-center gap-3 rounded-lg px-3 text-left hover:bg-canvas" @click="prefs.panel = true; emit('close')"><Icon name="paleta" :size="20" class="text-brand" /><span class="text-[15px]">Apariencia (modo, color)</span></button>
            <button v-if="pwa.puedeInstalar" type="button" class="flex min-h-12 w-full cursor-pointer items-center gap-3 rounded-lg px-3 text-left hover:bg-canvas" @click="pwa.instalar(); emit('close')"><Icon name="download" :size="20" class="text-brand" /><span class="text-[15px]">Instalar aplicación en este dispositivo</span></button>
            <p v-else-if="pwa.esIos && !pwa.instalada" class="px-3 py-2 text-xs text-muted">Para instalar en iPhone o iPad: toque <b>Compartir</b> y luego <b>Añadir a pantalla de inicio</b>.</p>
            <button type="button" class="flex min-h-12 w-full cursor-pointer items-center gap-3 rounded-lg px-3 text-left text-bad-ink hover:bg-bad-tint" @click="salir"><Icon name="logout" :size="20" /><span class="text-[15px]">Cerrar sesión</span></button>
          </section>
        </template>
      </div>
    </div>
  </div>
</template>
