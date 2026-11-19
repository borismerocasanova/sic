<script setup>
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { homePorRol, inicio, moduloDe, modulosVisibles, opcionPorRuta } from '../lib/menu'
import { useAuth } from '../stores/auth'
import { useMenu } from '../stores/menu'
import { usePreferencias } from '../stores/preferencias'
import Icon from './Icon.vue'

const props = defineProps({ soloModulos: { type: Boolean, default: false } })
const auth = useAuth()
const menu = useMenu()
const prefs = usePreferencias()
const route = useRoute()
const router = useRouter()

const modulos = computed(() => modulosVisibles(auth))
const activo = computed(() => moduloDe(route.path, auth))
const abierto = ref(activo.value?.id ?? null)
watch(activo, (m) => { if (m) abierto.value = m.id })
const plegado = computed(() => prefs.lateralPlegado)
const favoritos = computed(() => menu.favoritos.map((to) => opcionPorRuta(to, auth)).filter((o) => o && o.to !== '/inicio'))

const enRuta = (to) => (to === '/' ? route.path === '/' : route.path === to || route.path.startsWith(to + '/'))
const cls = (a) => (a ? 'bg-brand font-semibold text-white' : 'text-[#cdd4e2] hover:bg-white/10')

function clickModulo(m) {
  if (plegado.value || props.soloModulos) { router.push(m.items[0].to); return }
  abierto.value = abierto.value === m.id ? null : m.id
}
</script>

<template>
  <nav aria-label="Menú lateral" class="sticky top-0 hidden h-screen shrink-0 flex-col gap-1 overflow-y-auto bg-navy py-4 text-white transition-[width] md:flex" :class="plegado ? 'w-[72px] items-center px-2' : 'w-64 px-3'">
    <RouterLink :to="homePorRol(auth.user.rol)" class="mb-3 flex items-center gap-3 px-2" aria-label="SIC ERP"><template v-if="prefs.plantilla === 'sic3'"><img v-if="plegado" src="/brand/sic3/isotipo-oscuro.svg" alt="SIC" class="h-9" /><img v-else src="/brand/sic3/logo-oscuro.svg" alt="SIC · Sistema Contable &amp; Facturación" class="h-14 w-full object-contain object-left" /></template><template v-else><img src="/brand/isotipo.svg" alt="" class="h-9" /><span v-if="!plegado" class="font-display text-lg font-extrabold tracking-wide">SIC ERP</span></template></RouterLink>

    <RouterLink v-if="auth.can(...inicio.roles)" :to="inicio.to" class="flex h-11 items-center gap-3 rounded-ctl px-3 text-[15px] no-underline" :class="[cls(enRuta(inicio.to)), plegado ? 'w-12 justify-center px-0' : 'w-full']" :title="inicio.label">
      <Icon :name="inicio.icon" :size="20" /><span v-if="!plegado">{{ inicio.label }}</span>
    </RouterLink>
    <RouterLink to="/inicio" class="flex h-11 items-center gap-3 rounded-ctl px-3 text-[15px] no-underline" :class="[cls(enRuta('/inicio')), plegado ? 'w-12 justify-center px-0' : 'w-full']" title="Módulos">
      <Icon name="mas" :size="20" /><span v-if="!plegado">Todos los módulos</span>
    </RouterLink>

    <template v-if="favoritos.length && !plegado && !soloModulos">
      <p class="mt-3 px-3 text-[11px] font-semibold uppercase tracking-wider text-[#a3aec4]">Favoritos</p>
      <RouterLink v-for="o in favoritos" :key="o.to" :to="o.to" class="flex h-10 items-center gap-2.5 rounded-lg px-3 text-sm no-underline" :class="cls(enRuta(o.to))"><Icon :name="o.icon" :size="16" />{{ o.label }}</RouterLink>
    </template>

    <p v-if="!plegado" class="mt-3 px-3 text-[11px] font-semibold uppercase tracking-wider text-[#a3aec4]">Módulos</p>
    <div v-for="m in modulos" :key="m.id" class="flex w-full flex-col items-stretch gap-0.5" :class="plegado ? 'items-center' : ''">
      <button
        type="button" class="flex h-11 cursor-pointer items-center gap-3 rounded-ctl px-3 text-left text-[15px] hover:bg-white/10"
        :class="[activo?.id === m.id ? (soloModulos ? 'bg-brand font-semibold text-white' : 'font-semibold text-white') : 'text-[#cdd4e2]', plegado ? 'w-12 justify-center px-0' : 'w-full']" :title="m.label" :aria-expanded="soloModulos ? undefined : abierto === m.id" @click="clickModulo(m)"
      >
        <Icon :name="m.icon" :size="20" /><template v-if="!plegado"><span class="flex-1">{{ m.label }}</span><Icon v-if="!soloModulos" name="chevron" :size="16" class="transition-transform" :class="abierto === m.id ? 'rotate-180' : ''" /></template>
      </button>
      <ul v-if="!plegado && !soloModulos && abierto === m.id" class="ml-5 flex flex-col gap-0.5 border-l border-white/15 pl-3">
        <li v-for="i in m.items" :key="i.to"><RouterLink :to="i.to" class="flex h-10 items-center gap-2.5 rounded-lg px-3 text-sm no-underline" :class="cls(enRuta(i.to))"><Icon :name="i.icon" :size="16" />{{ i.label }}</RouterLink></li>
      </ul>
    </div>

    <button type="button" class="mt-auto flex h-11 cursor-pointer items-center gap-3 rounded-ctl px-3 text-sm text-[#cdd4e2] hover:bg-white/10" :class="plegado ? 'w-12 justify-center px-0' : 'w-full'" :aria-label="plegado ? 'Expandir menú' : 'Plegar menú'" @click="prefs.cambiar({ lateralPlegado: !plegado })">
      <Icon name="arrow" :size="18" :class="plegado ? '' : 'rotate-180'" /><span v-if="!plegado">Plegar menú</span>
    </button>
  </nav>
</template>
