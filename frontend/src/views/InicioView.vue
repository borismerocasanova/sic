<script setup>
import { computed } from 'vue'
import Icon from '../components/Icon.vue'
import { filasDeModulo, inicio, modulosVisibles, opcionPorRuta, opcionesRapidas } from '../lib/menu'
import { useAuth } from '../stores/auth'
import { useMenu } from '../stores/menu'

const auth = useAuth()
const menu = useMenu()

const hora = new Date().getHours()
const saludo = hora < 12 ? 'Buenos días' : hora < 19 ? 'Buenas tardes' : 'Buenas noches'
const primerNombre = computed(() => (auth.user?.nombre || '').split(' ')[0])

const modulos = computed(() => modulosVisibles(auth))
const rapidas = computed(() => opcionesRapidas(auth))
const aRuta = (rutas) => rutas.map((to) => opcionPorRuta(to, auth)).filter((o) => o && o.to !== '/inicio')
const favoritas = computed(() => aRuta(menu.favoritos))
const recientes = computed(() => aRuta(menu.recientes).filter((o) => !menu.favoritos.includes(o.to)).slice(0, 5))
const verPanel = computed(() => auth.can(...inicio.roles))

const esFav = (to) => menu.favoritos.includes(to)
const alternar = (to) => menu.alternarFavorito(to, auth.user.id)
</script>

<template>
  <div class="mx-auto flex max-w-6xl flex-col gap-8">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <h2 class="text-2xl font-extrabold md:text-3xl">{{ saludo }}, {{ primerNombre }}</h2>
        <p class="mt-1 text-muted">¿A dónde quiere ir? Escriba <kbd class="rounded border border-line px-1.5 font-mono text-xs">Ctrl</kbd> + <kbd class="rounded border border-line px-1.5 font-mono text-xs">K</kbd> para buscar cualquier pantalla o acción.</p>
      </div>
      <RouterLink v-if="verPanel" to="/" class="btn-outline no-underline"><Icon name="panel" :size="18" /> Panel con indicadores</RouterLink>
    </div>

    <section v-if="favoritas.length || rapidas.length" aria-labelledby="h-rapidos">
      <h3 id="h-rapidos" class="mb-3 text-sm font-semibold uppercase tracking-wider text-muted">Accesos rápidos</h3>
      <div class="flex flex-wrap gap-3">
        <RouterLink v-for="o in favoritas" :key="'f' + o.to" :to="o.to" class="flex h-12 items-center gap-2 rounded-ctl border border-line bg-surface px-4 text-[15px] font-medium no-underline hover:border-brand hover:bg-brand-tint">
          <Icon name="star" :size="16" class="fill-amber stroke-amber text-amber" />{{ o.label }}
        </RouterLink>
        <RouterLink v-for="o in rapidas.filter((r) => !esFav(r.to))" :key="'r' + o.to" :to="o.to" class="flex h-12 items-center gap-2 rounded-ctl bg-brand px-4 text-[15px] font-semibold text-white no-underline hover:bg-brand-deep">
          <Icon :name="o.icon" :size="16" />{{ o.label }}
        </RouterLink>
      </div>
    </section>

    <section aria-labelledby="h-modulos">
      <h3 id="h-modulos" class="mb-3 text-sm font-semibold uppercase tracking-wider text-muted">Módulos</h3>
      <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
        <article v-for="m in modulos" :key="m.id" class="card flex flex-col p-5">
          <RouterLink :to="m.items[0].to" class="flex items-center gap-3 no-underline">
            <span class="grid size-12 place-items-center rounded-xl bg-brand-tint text-brand-deep"><Icon :name="m.icon" :size="26" /></span>
            <span><span class="block text-lg font-bold text-ink">{{ m.label }}</span><span class="text-xs text-muted">{{ m.items.length }} {{ m.items.length === 1 ? 'opción' : 'opciones' }}</span></span>
          </RouterLink>
          <ul class="mt-4 flex flex-col">
            <template v-for="i in filasDeModulo(m, menu.gruposAbiertos)" :key="i.tipo === 'grupo' ? i.id : i.to">
            <li v-if="i.tipo === 'grupo'">
              <button type="button" class="flex min-h-10 w-full cursor-pointer items-center gap-2.5 rounded-lg px-2 text-left text-[15px] font-semibold text-ink-2 hover:bg-canvas hover:text-ink" :aria-expanded="i.abierto" @click="menu.alternarGrupo(i.id, auth.user.id)">
                <Icon :name="i.icon" :size="16" class="text-muted" /><span class="flex-1">{{ i.label }}</span><span class="text-xs font-normal text-muted">{{ i.cantidad }}</span><Icon name="chevron" :size="14" class="text-muted transition-transform" :class="i.abierto ? 'rotate-180' : ''" />
              </button>
            </li>
            <li v-else class="group flex items-center" :class="i.hijo ? 'ml-4 border-l border-line pl-1' : ''">
              <RouterLink :to="i.to" class="flex min-h-10 flex-1 items-center gap-2.5 rounded-lg px-2 text-[15px] text-ink-2 no-underline hover:bg-canvas hover:text-ink"><Icon :name="i.icon" :size="16" class="text-muted" />{{ i.label }}</RouterLink>
              <button type="button" class="grid size-10 shrink-0 cursor-pointer place-items-center opacity-0 transition-opacity focus-visible:opacity-100 group-hover:opacity-100 max-md:opacity-100" :class="esFav(i.to) ? '!opacity-100' : ''" :aria-label="esFav(i.to) ? `Quitar ${i.label} de favoritos` : `Agregar ${i.label} a favoritos`" :aria-pressed="esFav(i.to)" @click="alternar(i.to)">
                <Icon name="star" :size="18" :class="esFav(i.to) ? 'fill-amber stroke-amber text-amber' : 'text-muted'" />
              </button>
            </li>
            </template>
          </ul>
        </article>
      </div>
    </section>

    <section v-if="recientes.length" aria-labelledby="h-rec">
      <h3 id="h-rec" class="mb-3 text-sm font-semibold uppercase tracking-wider text-muted">Abiertas recientemente</h3>
      <div class="flex flex-wrap gap-2">
        <RouterLink v-for="o in recientes" :key="o.to" :to="o.to" class="flex h-10 items-center gap-2 rounded-full border border-line bg-surface px-4 text-sm no-underline hover:bg-canvas"><Icon :name="o.icon" :size="14" class="text-muted" />{{ o.label }}</RouterLink>
      </div>
    </section>
  </div>
</template>
