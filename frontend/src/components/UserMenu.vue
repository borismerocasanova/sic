<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useAuth } from '../stores/auth'
import { usePreferencias } from '../stores/preferencias'
import Icon from './Icon.vue'

const auth = useAuth()
const prefs = usePreferencias()
const router = useRouter()
const abierto = ref(false)
const raiz = ref(null)

const iniciales = computed(() => (auth.user?.nombre || '').split(' ').filter(Boolean).slice(0, 2).map((w) => w[0]).join('').toUpperCase())

function ir(to) {
  abierto.value = false
  router.push(to)
}
function salir() {
  abierto.value = false
  auth.logout()
  router.push('/login')
}
const fuera = (e) => { if (raiz.value && !raiz.value.contains(e.target)) abierto.value = false }
const esc = (e) => { if (e.key === 'Escape') abierto.value = false }
onMounted(() => { document.addEventListener('mousedown', fuera); document.addEventListener('keydown', esc) })
onBeforeUnmount(() => { document.removeEventListener('mousedown', fuera); document.removeEventListener('keydown', esc) })
</script>

<template>
  <div ref="raiz" class="relative">
    <button
      type="button" class="flex cursor-pointer items-center gap-3 rounded-full py-1 pl-1 pr-2 text-left hover:bg-canvas sm:pl-3"
      aria-haspopup="menu" :aria-expanded="abierto" aria-label="Menú de usuario" @click="abierto = !abierto"
    >
      <span class="hidden leading-tight sm:block">
        <span class="block text-right text-sm font-semibold">{{ auth.user?.nombre }}</span>
        <span class="block text-right text-xs capitalize text-muted">{{ (auth.user?.roles ?? [auth.user?.rol]).join(' · ') }}</span>
      </span>
      <span class="grid size-10 place-items-center rounded-full bg-brand-tint text-sm font-bold text-brand-deep">{{ iniciales }}</span>
      <Icon name="chevron" :size="16" class="text-muted transition-transform" :class="abierto ? 'rotate-180' : ''" />
    </button>

    <div v-if="abierto" role="menu" class="card absolute right-0 top-full z-40 mt-2 w-64 overflow-hidden p-1.5 shadow-xl">
      <div class="border-b border-line px-3 pb-2.5 pt-2">
        <div class="truncate text-sm font-semibold">{{ auth.user?.nombre }}</div>
        <div class="truncate text-xs text-muted">{{ auth.user?.email }}</div>
      </div>
      <button type="button" role="menuitem" class="mt-1 flex w-full cursor-pointer items-center gap-3 rounded-lg px-3 py-2.5 text-left text-sm hover:bg-canvas" @click="ir('/perfil')"><Icon name="user" :size="18" />Mi perfil</button>
      <button type="button" role="menuitem" class="flex w-full cursor-pointer items-center gap-3 rounded-lg px-3 py-2.5 text-left text-sm hover:bg-canvas" @click="abierto = false; prefs.panel = true"><Icon name="paleta" :size="18" />Apariencia</button>
      <button type="button" role="menuitem" class="flex w-full cursor-pointer items-center gap-3 rounded-lg px-3 py-2.5 text-left text-sm hover:bg-canvas" @click="ir({ path: '/perfil', hash: '#clave' })"><Icon name="lock" :size="18" />Cambiar contraseña</button>
      <button type="button" role="menuitem" class="flex w-full cursor-pointer items-center gap-3 rounded-lg px-3 py-2.5 text-left text-sm text-bad-ink hover:bg-bad-tint" @click="salir"><Icon name="logout" :size="18" />Cerrar sesión</button>
    </div>
  </div>
</template>
