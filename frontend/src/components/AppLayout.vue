<script setup>
import { computed, onBeforeUnmount, onMounted, watch } from 'vue'
import { useRoute } from 'vue-router'
import { homePorRol, moduloDe } from '../lib/menu'
import { useAuth } from '../stores/auth'
import { useMenu } from '../stores/menu'
import { usePreferencias } from '../stores/preferencias'
import CambioPasswordModal from './CambioPasswordModal.vue'
import Icon from './Icon.vue'
import AparienciaPanel from './AparienciaPanel.vue'
import CintaOpciones from './CintaOpciones.vue'
import CommandPalette from './CommandPalette.vue'
import MenuLateral from './MenuLateral.vue'
import NotificacionesBell from './NotificacionesBell.vue'
import UserMenu from './UserMenu.vue'
import BottomNav from './BottomNav.vue'

const auth = useAuth()
const menu = useMenu()
const prefs = usePreferencias()
const route = useRoute()

const esV3 = computed(() => prefs.plantilla === 'sic3')
// SIC v3: menú lateral por módulos + pestañas de opciones; solo «sin tira ni menú» lo reemplaza
const diseno = computed(() => (esV3.value ? (prefs.diseno === 'minimo' ? 'minimo' : 'lateral') : prefs.diseno))
const moduloActivo = computed(() => moduloDe(route.path, auth))
const enRuta = (to) => (to === '/' ? route.path === '/' : route.path === to || route.path.startsWith(to + '/'))

prefs.cargar(auth.user.id) // preferencias de apariencia del usuario
menu.cargar(auth.user.id) // antes del watch, para no pisar los recientes guardados
watch(() => route.path, (path) => menu.visitar(path, auth.user.id), { immediate: true })

// Atajos de teclado: Ctrl/Cmd + K abre la paleta; F2 = nuevo registro; F3 = imprimir.
// F2/F3 accionan el primer botón visible marcado con data-atajo="nuevo" | "imprimir" (dentro del diálogo abierto, si lo hay).
const ACCION_F = { F2: 'nuevo', F3: 'imprimir' }
function accionar(nombre) {
  const dialogos = [...document.querySelectorAll('dialog[open], [role="dialog"], [aria-modal="true"]')]
  const alcance = dialogos.length ? dialogos[dialogos.length - 1] : document
  const el = [...alcance.querySelectorAll(`[data-atajo="${nombre}"]`)]
    .find((b) => !b.disabled && b.getAttribute('aria-disabled') !== 'true' && b.getClientRects().length > 0)
  if (!el) return false
  el.click()
  return true
}
const atajo = (e) => {
  if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
    e.preventDefault()
    menu.paleta ? menu.cerrarPaleta() : menu.abrirPaleta()
    return
  }
  const nombre = ACCION_F[e.key]
  if (!nombre || e.ctrlKey || e.metaKey || e.altKey || e.shiftKey || e.repeat || menu.paleta) return
  if (accionar(nombre)) e.preventDefault() // sin acción aplicable en la pantalla, la tecla conserva su función del navegador
}
onMounted(() => window.addEventListener('keydown', atajo))
onBeforeUnmount(() => window.removeEventListener('keydown', atajo))
</script>

<template>
  <div class="flex min-h-screen" :class="diseno === 'lateral' ? 'md:flex-row' : ''">
    <MenuLateral v-if="diseno === 'lateral'" :solo-modulos="esV3" />

    <div class="flex min-w-0 flex-1 flex-col">
      <header class="sticky top-0 z-30 border-b border-line bg-surface">
        <div class="flex items-center gap-3 px-4 py-2.5 md:gap-5 md:px-8">
          <RouterLink :to="homePorRol(auth.user?.rol)" class="flex shrink-0 items-center gap-3 no-underline" :class="diseno === 'lateral' ? 'md:hidden' : ''" aria-label="SIC ERP · Inicio">
            <span class="grid size-11 place-items-center rounded-xl bg-navy"><img :src="esV3 ? '/brand/sic3/isotipo-oscuro.svg' : '/brand/isotipo.svg'" alt="" class="h-7" /></span>
          </RouterLink>
          <div class="min-w-0 leading-tight">
            <p v-if="moduloActivo" class="truncate text-xs font-medium text-muted">{{ moduloActivo.label }}</p>
            <h1 class="truncate text-lg font-extrabold md:text-2xl" :class="esV3 ? 'md:text-[28px]' : ''">{{ route.meta.title }}</h1>
          </div>
          <button
            type="button" class="ml-auto flex h-11 min-w-0 cursor-pointer items-center gap-3 rounded-ctl border border-line bg-canvas px-3 text-left text-sm text-muted hover:border-brand md:ml-0 md:w-full md:max-w-md md:flex-1"
            aria-label="Buscar pantalla o acción" aria-haspopup="dialog" @click="menu.abrirPaleta()"
          >
            <Icon name="search" :size="18" class="shrink-0" />
            <span class="hidden flex-1 truncate md:block">Buscar pantalla o acción…</span>
            <kbd class="hidden shrink-0 rounded border border-line bg-surface px-1.5 py-0.5 font-mono text-[11px] md:block">Ctrl K</kbd>
          </button>
          <RouterLink v-if="!esV3 || diseno === 'minimo'" to="/inicio" class="hidden h-11 shrink-0 items-center gap-2 rounded-ctl px-3 text-sm font-semibold text-brand-deep no-underline hover:bg-brand-tint md:flex"><Icon name="panel" :size="18" />Módulos</RouterLink>
          <div class="flex shrink-0 items-center gap-1 md:ml-auto">
            <NotificacionesBell v-if="esV3" />
            <button type="button" class="grid size-11 cursor-pointer place-items-center rounded-ctl text-ink-2 hover:bg-canvas" :aria-label="prefs.modo === 'oscuro' ? 'Cambiar a modo claro' : 'Cambiar a modo oscuro'" :title="prefs.modo === 'oscuro' ? 'Modo claro' : 'Modo oscuro'" @click="prefs.alternarModo()">
              <Icon :name="prefs.modo === 'oscuro' ? 'sol' : 'luna'" :size="20" />
            </button>
            <UserMenu />
          </div>
        </div>
        <!-- Tira de opciones del módulo: se adapta al ancho (las que no caben pasan a «Más») -->
        <CintaOpciones v-if="(diseno === 'cinta' || (esV3 && diseno === 'lateral')) && moduloActivo" :modulo="moduloActivo" :estilo="esV3 ? 'pestanas' : 'cinta'" />
      </header>

      <main class="min-w-0 flex-1 p-4 pb-24 md:p-8 md:pb-8"><RouterView /></main>
    </div>

    <BottomNav />
    <CommandPalette v-if="menu.paleta" />
    <AparienciaPanel v-if="prefs.panel" @close="prefs.panel = false" />
    <CambioPasswordModal v-if="auth.user?.debe_cambiar_password == 1" />
  </div>
</template>
