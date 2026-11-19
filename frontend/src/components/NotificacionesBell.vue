<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { api } from '../lib/api'
import { fmtMoney } from '../lib/format'
import { useAuth } from '../stores/auth'
import Icon from './Icon.vue'

/** Alertas del negocio (comprobantes por autorizar, stock mínimo, cartera vencida) tomadas del panel. */
const auth = useAuth()
const router = useRouter()
const d = ref(null)
const tr = ref(null)
const abierto = ref(false)
const raiz = ref(null)

const alertas = computed(() => {
  if (!d.value) return []
  const a = []
  if (d.value.comprobantes_pendientes > 0) a.push({ to: '/comprobantes', texto: `${d.value.comprobantes_pendientes} comprobante(s) por autorizar en el SRI` })
  if (d.value.productos_bajo_minimo > 0) a.push({ to: '/productos', texto: `${d.value.productos_bajo_minimo} producto(s) bajo el stock mínimo` })
  if (d.value.cuentas_por_cobrar?.vencido > 0) a.push({ to: '/cuentas-por-cobrar', texto: `Cartera vencida: ${fmtMoney(d.value.cuentas_por_cobrar.vencido)}` })
  if (d.value.cuentas_por_pagar?.vencido > 0) a.push({ to: '/cuentas-por-pagar', texto: `Pagos vencidos a proveedores: ${fmtMoney(d.value.cuentas_por_pagar.vencido)}` })
  if (tr.value?.por_recibir > 0) a.push({ to: '/transferencias?estado=ENVIADA', texto: `${tr.value.por_recibir} transferencia(s) en tránsito por recibir` })
  if (tr.value?.revisiones > 0) a.push({ to: '/transferencias?revision=PENDIENTE', texto: `${tr.value.revisiones} transferencia(s) con faltantes o sobrantes por revisar` })
  return a
})
async function cargar() {
  if (!auth.can('admin', 'supervisor', 'cajero')) return
  try { d.value = (await api.get('/dashboard')).data } catch { /* sin alertas */ }
  try { tr.value = (await api.get('/transferencias/pendientes')).data } catch { /* módulo de inventario apagado o sin acceso */ }
}
const ir = (to) => { abierto.value = false; router.push(to) }
const fuera = (e) => { if (raiz.value && !raiz.value.contains(e.target)) abierto.value = false }
let t
onMounted(() => { cargar(); t = setInterval(cargar, 5 * 60_000); document.addEventListener('mousedown', fuera) })
onBeforeUnmount(() => { clearInterval(t); document.removeEventListener('mousedown', fuera) })
</script>

<template>
  <div v-if="auth.can('admin', 'supervisor', 'cajero')" ref="raiz" class="relative">
    <button type="button" class="relative grid size-11 cursor-pointer place-items-center rounded-ctl border border-line-3 text-ink hover:bg-canvas" aria-haspopup="menu" :aria-expanded="abierto" :aria-label="alertas.length ? `Notificaciones (${alertas.length})` : 'Notificaciones'" @click="abierto = !abierto; cargar()">
      <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9M10 21h4" /></svg>
      <span v-if="alertas.length" class="absolute right-2 top-2 size-2.5 rounded-full border-2 border-surface bg-accent" />
    </button>
    <div v-if="abierto" role="menu" class="card absolute right-0 top-full z-40 mt-2 w-80 overflow-hidden p-1.5 shadow-xl">
      <p class="px-3 py-2 text-xs font-semibold uppercase tracking-wider text-muted">Notificaciones</p>
      <p v-if="!alertas.length" class="px-3 pb-3 text-sm text-muted">No hay alertas pendientes.</p>
      <button v-for="a in alertas" :key="a.to" type="button" role="menuitem" class="flex w-full cursor-pointer items-start gap-3 rounded-lg px-3 py-2.5 text-left text-sm hover:bg-canvas" @click="ir(a.to)">
        <Icon name="alert" :size="18" class="mt-0.5 shrink-0 text-warn" /><span>{{ a.texto }}</span>
      </button>
    </div>
  </div>
</template>
