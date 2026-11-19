<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, errorMessage } from '../lib/api'
import { abrirPdf } from '../lib/documentos'
import { fmtDateTime, fmtMoney } from '../lib/format'
import { useAuth } from '../stores/auth'
import { useDialogo } from '../stores/dialogo'
import { useToast } from '../stores/toast'

const route = useRoute()
const router = useRouter()
const toast = useToast()
const dialogo = useDialogo()
const auth = useAuth()
const t = ref(null)
const estados = { BORRADOR: ['Borrador', 'bg-canvas text-ink-2'], ENVIADA: ['En tránsito', 'bg-accent-tint text-accent-ink'], RECIBIDA: ['Recibida', 'bg-ok-tint text-ok-ink'], ANULADA: ['Anulada', 'bg-bad-tint text-bad-ink'] }
const sri = { PENDIENTE: 'Por enviar al SRI', ENVIADO: 'Enviada al SRI', AUTORIZADO: 'Autorizada por el SRI', RECHAZADO: 'Rechazada por el SRI', NO_AUTORIZADO: 'No autorizada por el SRI' }
async function cargar() { try { t.value = (await api.get(`/transferencias/${route.params.id}`)).data } catch (e) { toast.error(errorMessage(e)); router.push('/transferencias') } }
onMounted(cargar)
const dif = (d) => d.cantidad_recibida !== null && Math.abs(Number(d.cantidad_recibida) - Number(d.cantidad)) > 0.00005
const origen = computed(() => t.value?.puede_operar_origen)
const destino = computed(() => t.value?.puede_operar_destino)
const supervisa = computed(() => auth.can('admin', 'supervisor'))

async function anular() {
  const motivo = await dialogo.pedirTexto(t.value.estado === 'ENVIADA' ? 'Lo que está en tránsito volverá al origen y se anulará la guía de remisión.' : 'La transferencia en borrador quedará anulada.', { titulo: `Anular ${t.value.numero}`, etiqueta: 'Motivo', aceptar: 'Anular', peligro: true })
  if (motivo === null) return
  try { t.value = (await api.post(`/transferencias/${t.value.id}/anular`, { motivo })).data; toast.ok(t.value.guia_estado_sri === 'AUTORIZADO' ? 'Transferencia anulada. La guía ya estaba autorizada: anúlela también en el portal del SRI.' : 'Transferencia anulada.') } catch (e) { toast.error(errorMessage(e)) }
}
async function atender() {
  const nota = await dialogo.pedirTexto('Indique qué se revisó y cómo se resolvió el faltante o sobrante.', { titulo: 'Atender revisión', etiqueta: 'Resolución', aceptar: 'Marcar atendida' })
  if (nota === null) return
  try { t.value = (await api.post(`/transferencias/${t.value.id}/atender`, { nota })).data; toast.ok('Revisión atendida.') } catch (e) { toast.error(errorMessage(e)) }
}
</script>

<template>
  <p v-if="!t" class="text-muted">Cargando…</p>
  <div v-else class="mx-auto flex min-w-0 max-w-3xl flex-col gap-5 pb-6">
    <div class="flex flex-wrap items-center gap-3">
      <button type="button" class="btn-ghost h-10 px-3" @click="router.push('/transferencias')">← Transferencias</button>
      <h1 class="text-xl font-bold"><span class="num">{{ t.numero }}</span></h1>
      <span class="badge" :class="estados[t.estado][1]">{{ estados[t.estado][0] }}</span>
      <span v-if="t.revision === 'PENDIENTE'" class="badge bg-bad-tint text-bad-ink">Revisión pendiente</span>
      <span v-else-if="t.revision === 'ATENDIDA'" class="badge bg-ok-tint text-ok-ink">Revisión atendida</span>
    </div>

    <section class="card flex flex-col gap-3 p-4 sm:p-5">
      <div class="grid gap-3 text-sm sm:grid-cols-2">
        <div><span class="text-xs text-muted">Origen</span><p class="font-medium">{{ t.origen_codigo }} · {{ t.origen }}</p><p class="text-xs text-muted">{{ t.origen_direccion }}</p></div>
        <div><span class="text-xs text-muted">Destino</span><p class="font-medium">{{ t.destino_codigo }} · {{ t.destino }}</p><p class="text-xs text-muted">{{ t.destino_direccion }}</p></div>
        <div><span class="text-xs text-muted">Creada</span><p>{{ fmtDateTime(t.created_at) }} · {{ t.creada_por }}</p></div>
        <div v-if="t.fecha_envio"><span class="text-xs text-muted">Enviada</span><p>{{ fmtDateTime(t.fecha_envio) }} · {{ t.enviada_por_nombre }}</p></div>
        <div v-if="t.fecha_recepcion"><span class="text-xs text-muted">Recibida</span><p>{{ fmtDateTime(t.fecha_recepcion) }} · {{ t.recibida_por_nombre }}</p></div>
        <div v-if="t.guia_numero"><span class="text-xs text-muted">Guía de remisión</span><p><span class="num">{{ t.guia_numero }}</span> · {{ sri[t.guia_estado_sri] ?? t.guia_estado_sri }}
          <button type="button" class="ml-1 cursor-pointer text-brand-deep underline" @click="abrirPdf(`/guias-remision/${t.guia_remision_id}/ride`)">Ver PDF</button></p></div>
      </div>
      <p v-if="t.observaciones" class="text-sm"><span class="text-xs text-muted">Observaciones:</span> {{ t.observaciones }}</p>
      <p v-if="t.motivo_anulacion" class="text-sm text-bad-ink">Anulada: {{ t.motivo_anulacion }}</p>
    </section>

    <section class="card p-4 sm:p-5">
      <h2 class="text-base font-bold">Productos</h2>
      <ul class="mt-2 divide-y divide-line text-sm">
        <li v-for="d in t.detalles" :key="d.id" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 py-2.5" :class="dif(d) ? 'bg-bad-tint/40' : ''">
          <span class="min-w-0 flex-1 basis-48"><span class="num text-xs text-muted">{{ d.codigo }}</span> {{ d.nombre }}</span>
          <span class="num text-right">Enviado {{ Number(d.cantidad) }}<template v-if="d.cantidad_recibida !== null"> · <b :class="dif(d) ? 'text-bad-ink' : ''">Contado {{ Number(d.cantidad_recibida) }}</b></template></span>
          <span class="num w-24 text-right text-xs text-muted">{{ fmtMoney(d.costo_total) }}</span>
        </li>
      </ul>
      <p v-if="t.estado !== 'BORRADOR'" class="mt-2 text-right text-sm text-muted">Costo total: <b class="num text-ink">{{ fmtMoney(t.costo_total) }}</b></p>
    </section>

    <section v-if="t.obs_recepcion || t.revision_nota" class="card flex flex-col gap-2 p-4 text-sm sm:p-5">
      <p v-if="t.obs_recepcion"><span class="text-xs text-muted">Observaciones de la recepción:</span> {{ t.obs_recepcion }}</p>
      <p v-if="t.revision_nota"><span class="text-xs text-muted">Resolución de la revisión ({{ t.revision_por_nombre }}, {{ fmtDateTime(t.revision_fecha) }}):</span> {{ t.revision_nota }}</p>
    </section>

    <div class="flex flex-wrap justify-end gap-2">
      <template v-if="t.estado === 'BORRADOR' && origen">
        <button type="button" class="btn-outline text-bad-ink" @click="anular">Anular</button>
        <button type="button" class="btn-outline" @click="router.push(`/transferencias/${t.id}/editar`)">Editar</button>
        <button type="button" class="btn-primary" @click="router.push(`/transferencias/${t.id}/enviar`)">Enviar…</button>
      </template>
      <template v-if="t.estado === 'ENVIADA'">
        <button v-if="origen" type="button" class="btn-outline text-bad-ink" @click="anular">Anular y devolver al origen</button>
        <button v-if="destino" type="button" class="btn-primary" @click="router.push(`/transferencias/${t.id}/recibir`)">Recibir</button>
      </template>
      <button v-if="t.revision === 'PENDIENTE' && supervisa" type="button" class="btn-primary" @click="atender">Atender revisión</button>
    </div>
  </div>
</template>
