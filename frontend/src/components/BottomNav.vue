<script setup>
import { computed, ref } from 'vue'
import { useRoute } from 'vue-router'
import { accesosPorRol, opcionPorRuta } from '../lib/menu'
import { useAuth } from '../stores/auth'
import { useMenu } from '../stores/menu'
import Icon from './Icon.vue'
import MasSheet from './MasSheet.vue'

const auth = useAuth()
const menu = useMenu()
const route = useRoute()
const mas = ref(false)

const MAX = 4
// Primero los favoritos del usuario; el resto de lugares, con los accesos habituales de su rol
const items = computed(() => {
  const rutas = [...menu.favoritos, ...accesosPorRol(auth.user.rol)]
  const vistos = new Set()
  const out = []
  for (const to of rutas) {
    const o = opcionPorRuta(to, auth)
    if (o && !vistos.has(to)) { vistos.add(to); out.push(o) }
    if (out.length === MAX) break
  }
  return out
})
const activa = (to) => (to === '/' ? route.path === '/' : route.path === to || route.path.startsWith(to + '/'))
// «Nueva proforma» y «Proformas» comparten prefijo: gana la ruta más específica
const esActiva = (o) => activa(o.to) && !items.value.some((x) => x.to !== o.to && x.to.length > o.to.length && activa(x.to))
const etiqueta = (o) => ({ 'Punto de venta': 'Vender', 'Registrar factura de proveedor': 'Registrar', 'Nueva nota de crédito': 'N. crédito', 'Ventas y facturación': 'Ventas', 'Facturas de proveedores': 'Compras', 'Nueva proforma': 'Nueva', 'Registrar factura': 'Registrar' }[o.label] ?? o.label)
</script>

<template>
  <nav aria-label="Accesos principales" class="fixed inset-x-0 bottom-0 z-40 border-t border-line bg-surface pb-[env(safe-area-inset-bottom)] shadow-[0_-4px_16px_rgba(14,23,38,0.08)] md:hidden">
    <ul class="mx-auto flex max-w-xl items-stretch">
      <li v-for="o in items" :key="o.to" class="flex-1">
        <RouterLink :to="o.to" class="flex h-16 flex-col items-center justify-center gap-1 text-[11px] font-semibold no-underline" :class="esActiva(o) ? 'text-brand' : 'text-muted'" :aria-current="esActiva(o) ? 'page' : undefined">
          <Icon :name="o.icon" :size="22" /><span class="max-w-full truncate px-1">{{ etiqueta(o) }}</span>
        </RouterLink>
      </li>
      <li class="flex-1">
        <button type="button" class="flex h-16 w-full cursor-pointer flex-col items-center justify-center gap-1 text-[11px] font-semibold" :class="mas ? 'text-brand' : 'text-muted'" aria-haspopup="dialog" @click="mas = true">
          <Icon name="mas" :size="22" /><span>Más</span>
        </button>
      </li>
    </ul>
  </nav>
  <MasSheet v-if="mas" @close="mas = false" />
</template>
