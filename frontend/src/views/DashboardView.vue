<script setup>
import { computed, onMounted, ref } from 'vue'
import { useAuth } from '../stores/auth'
import { usePreferencias } from '../stores/preferencias'
import { RouterLink } from 'vue-router'
import Icon from '../components/Icon.vue'
import { api } from '../lib/api'
import { fmtMoney } from '../lib/format'

const d = ref(null)
onMounted(async () => (d.value = (await api.get('/dashboard')).data))

const max = computed(() => Math.max(1, ...(d.value?.serie || []).map((s) => Number(s.total))))
const dia = (s) => new Date(s + 'T00:00:00').toLocaleDateString('es-EC', { day: '2-digit', month: 'short' })

const auth = useAuth()
const prefs = usePreferencias()
const oscuro = computed(() => prefs.modo === 'oscuro')
const saludo = computed(() => { const h = new Date().getHours(); return h < 12 ? 'Buenos días' : h < 19 ? 'Buenas tardes' : 'Buenas noches' })
const primerNombre = computed(() => (auth.user?.nombre || '').split(' ')[0])
const opera = computed(() => auth.can('admin', 'supervisor', 'cajero'))
const mes = new Date().toLocaleDateString('es-EC', { month: 'long', year: 'numeric' })
</script>

<template>
  <div v-if="d" class="grid grid-cols-[minmax(0,1fr)] gap-4 overflow-x-clip md:gap-6 xl:grid-cols-[minmax(0,1fr)_360px]">
    <!-- Principal: el logotipo del sistema, saludo y accesos -->
    <div class="flex min-w-0 flex-col gap-4 md:gap-6">
      <RouterLink
        v-if="d.firma && (!d.firma.cargada || d.firma.dias_restantes < 30)" to="/empresa"
        class="flex items-center gap-3 rounded-card border px-5 py-4 text-sm font-medium no-underline"
        :class="!d.firma.cargada || !d.firma.vigente ? 'border-bad/30 bg-bad-tint text-bad-ink' : 'border-warn/30 bg-warn-tint text-warn-ink'"
      >
        <Icon name="alert" :size="20" class="shrink-0" />
        <span v-if="!d.firma.cargada">No hay firma electrónica registrada: no se podrán firmar ni enviar facturas al SRI. Registrarla en Empresa y SRI.</span>
        <span v-else-if="!d.firma.vigente">La firma electrónica está vencida. Reemplácela en Empresa y SRI.</span>
        <span v-else>La firma electrónica vence en {{ d.firma.dias_restantes }} días. Renueve el certificado a tiempo.</span>
      </RouterLink>

      <section class="card flex flex-col items-center justify-center gap-5 px-4 py-6 text-center md:min-h-[380px] md:gap-8 md:px-6 md:py-12">
        <!-- El logotipo sigue a la plantilla elegida -->
        <img v-if="prefs.plantilla === 'sic3'" :src="oscuro ? '/brand/sic3/logo-oscuro.svg' : '/brand/sic3/logo.svg'" alt="SIC · Sistema Contable &amp; Facturación" class="h-auto w-full max-w-[280px] md:max-w-[520px]" />
        <div v-else class="flex flex-wrap items-center justify-center gap-6" role="img" aria-label="SIC ERP">
          <img src="/brand/isotipo.svg" alt="" class="h-16 md:h-28" />
          <img :src="oscuro ? '/brand/wordmark-oscuro.svg' : '/brand/wordmark.svg'" alt="" class="h-9 md:h-14" />
        </div>
        <div>
          <h2 class="text-2xl font-extrabold md:text-3xl">{{ saludo }}, {{ primerNombre }}</h2>
          <p class="mt-1 text-[15px] capitalize text-muted">Resumen de {{ mes }}</p>
        </div>
        <div class="flex flex-wrap justify-center gap-2">
          <template v-if="opera">
            <RouterLink data-atajo="nuevo" to="/pos" class="btn-accent"><Icon name="plus" :size="18" /> Nueva venta</RouterLink>
            <RouterLink to="/ventas" class="btn-outline">Ver ventas</RouterLink>
          </template>
          <template v-else>
            <RouterLink to="/reporte-ingresos" class="btn-accent">Reporte de ingresos</RouterLink>
            <RouterLink to="/revision-ventas" class="btn-outline">Revisión de ventas</RouterLink>
          </template>
          <RouterLink to="/inicio" class="btn-outline">Todos los módulos</RouterLink>
        </div>
      </section>

      <section class="card p-4 md:p-6">
        <h2 class="text-lg font-bold">Ventas — últimos 14 días</h2>
        <p v-if="!d.serie.length" class="py-10 text-center text-sm text-muted">Aún no hay ventas en el período.</p>
        <ul v-else class="mt-5 flex h-48 items-end gap-1 md:gap-2" aria-label="Ventas por día">
          <li v-for="(s, i) in d.serie" :key="s.dia" class="flex h-full min-w-0 flex-1 flex-col justify-end gap-1.5 text-center">
            <span class="num text-[11px] text-muted max-md:hidden">{{ Math.round(s.total) }}</span>
            <span class="w-full rounded-t-md bg-brand" :style="{ height: Math.max(4, (Number(s.total) / max) * 100) + '%' }" :title="fmtMoney(s.total)" />
            <span class="whitespace-nowrap text-[10px] text-muted md:text-[11px]" :class="i % 3 ? 'max-md:invisible' : ''">{{ dia(s.dia) }}</span>
          </li>
        </ul>
      </section>
    </div>

    <!-- Derecha: indicadores -->
    <aside class="flex min-w-0 flex-col gap-3 md:gap-4" aria-label="Indicadores">
      <div class="card flex flex-col gap-1.5 p-5"><span class="text-[13px] text-muted">Ventas de hoy</span><span class="num text-2xl">{{ fmtMoney(d.hoy.total) }}</span><span class="text-xs text-muted">{{ d.hoy.ventas }} comprobantes · IVA {{ fmtMoney(d.hoy.iva) }}</span></div>
      <div class="card flex flex-col gap-1.5 p-5"><span class="text-[13px] text-muted">Ventas del mes</span><span class="num text-2xl">{{ fmtMoney(d.mes_total) }}</span></div>
      <RouterLink v-if="d.cuentas_por_cobrar" to="/cuentas-por-cobrar" class="card flex flex-col gap-1.5 p-5 no-underline hover:bg-canvas"><span class="text-[13px] text-muted">Cuentas por cobrar</span><span class="num text-2xl text-ink">{{ fmtMoney(d.cuentas_por_cobrar.total) }}</span><span v-if="d.cuentas_por_cobrar.vencido > 0" class="num text-xs font-medium text-bad-ink">Vencido {{ fmtMoney(d.cuentas_por_cobrar.vencido) }}</span></RouterLink>
      <RouterLink v-if="d.cuentas_por_pagar" to="/cuentas-por-pagar" class="card flex flex-col gap-1.5 p-5 no-underline hover:bg-canvas"><span class="text-[13px] text-muted">Cuentas por pagar</span><span class="num text-2xl text-ink">{{ fmtMoney(d.cuentas_por_pagar.total) }}</span><span v-if="d.cuentas_por_pagar.vencido > 0" class="num text-xs font-medium text-bad-ink">Vencido {{ fmtMoney(d.cuentas_por_pagar.vencido) }}</span></RouterLink>
      <div class="grid grid-cols-2 gap-4">
        <div class="card flex flex-col gap-1.5 p-4"><span class="text-[13px] text-muted">Por autorizar (SRI)</span><span class="num text-2xl" :class="d.comprobantes_pendientes ? 'text-accent-ink' : ''">{{ d.comprobantes_pendientes }}</span></div>
        <div class="card flex flex-col gap-1.5 p-4"><span class="text-[13px] text-muted">Bajo mínimo</span><span class="num text-2xl" :class="d.productos_bajo_minimo ? 'text-accent-ink' : ''">{{ d.productos_bajo_minimo }}</span></div>
      </div>

      <section class="card p-5">
        <h2 class="text-base font-bold">Más vendidos del mes</h2>
        <p v-if="!d.top_productos.length" class="py-6 text-center text-sm text-muted">Sin datos todavía.</p>
        <ol v-else class="mt-3 divide-y divide-line">
          <li v-for="(p, i) in d.top_productos" :key="p.descripcion" class="flex items-center gap-3 py-2.5">
            <span class="num grid size-7 place-items-center rounded-lg bg-brand-tint text-xs text-brand-deep">{{ i + 1 }}</span>
            <span class="min-w-0 flex-1 truncate text-sm font-medium">{{ p.descripcion }}</span>
            <span class="num text-sm">{{ fmtMoney(p.total) }}</span>
          </li>
        </ol>
      </section>
    </aside>
  </div>
  <p v-else class="text-muted">Cargando…</p>
</template>
