<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, errorMessage } from '../lib/api'
import { useDialogo } from '../stores/dialogo'
import { useToast } from '../stores/toast'

const route = useRoute()
const router = useRouter()
const toast = useToast()
const dialogo = useDialogo()
const id = Number(route.params.id)
const volver = () => router.push(`/transferencias/${id}`)
const t = ref(null)
const lineas = ref([])
const observaciones = ref('')
const pedirRevision = ref(false)
const error = ref('')
const enviando = ref(false)
onMounted(async () => {
  try {
    t.value = (await api.get(`/transferencias/${id}`)).data
    if (t.value.estado !== 'ENVIADA' || !t.value.puede_operar_destino) { toast.error('Esta transferencia no se puede recibir.'); return volver() }
    lineas.value = t.value.detalles.map((d) => ({ ...d, contado: Number(d.cantidad) }))
  } catch (e) { toast.error(errorMessage(e)); router.push('/transferencias') }
})
const dif = (l) => Math.abs(Number(l.contado) - Number(l.cantidad)) > 0.00005
const hayDif = computed(() => lineas.value.some(dif))
const valido = computed(() => lineas.value.every((l) => l.contado !== '' && Number(l.contado) >= 0) && (!hayDif.value || observaciones.value.trim()))
async function recibir() {
  const msg = hayDif.value ? 'Se recibirá TODO lo enviado en el inventario y se creará una revisión pendiente por las diferencias contadas. ¿Confirmar la recepción?' : 'Se recibirá toda la mercadería en el inventario de ' + t.value.destino + '. ¿Confirmar la recepción?'
  if (!(await dialogo.confirmar(msg, { titulo: 'Recibir transferencia', aceptar: 'Recibir', peligro: false }))) return
  error.value = ''
  enviando.value = true
  try {
    await api.post(`/transferencias/${id}/recibir`, { lineas: lineas.value.map((l) => ({ producto_id: l.producto_id, cantidad_recibida: Number(l.contado) })), observaciones: observaciones.value, solicitar_revision: pedirRevision.value })
    toast.ok(hayDif.value || pedirRevision.value ? 'Transferencia recibida. Quedó una revisión pendiente para un supervisor.' : 'Transferencia recibida.')
    router.push(`/transferencias/${id}`)
  } catch (e) { error.value = errorMessage(e) } finally { enviando.value = false }
}
</script>

<template>
  <p v-if="!t" class="text-muted">Cargando…</p>
  <div v-else class="mx-auto flex min-w-0 max-w-3xl flex-col gap-5 pb-6">
    <div class="flex items-center gap-3"><button type="button" class="btn-ghost h-10 px-3" @click="volver">← Transferencia</button><h1 class="text-xl font-bold">Recibir · <span class="num">{{ t.numero }}</span></h1></div>
    <section class="card p-4 text-sm sm:p-5">
      <p>De <b>{{ t.origen }}</b> a <b>{{ t.destino }}</b>. Cuente la mercadería y registre lo que llegó. El inventario recibe <b>todo lo enviado</b>; si lo contado es distinto, quedará una revisión para que un supervisor la atienda.</p>
    </section>
    <section class="card p-4 sm:p-5">
      <ul class="divide-y divide-line text-sm">
        <li v-for="l in lineas" :key="l.producto_id" class="flex flex-wrap items-center gap-3 py-3">
          <span class="min-w-0 flex-1 basis-48"><span class="num text-xs text-muted">{{ l.codigo }}</span> {{ l.nombre }}<span class="block text-xs text-muted">Enviado: {{ Number(l.cantidad) }}</span></span>
          <div class="flex items-center gap-2"><label :for="`rc-${l.producto_id}`" class="text-xs text-muted">Contado</label><input :id="`rc-${l.producto_id}`" v-model.number="l.contado" type="number" min="0" step="any" class="input num w-28 text-right" :class="dif(l) ? 'border-bad' : ''" /></div>
          <span v-if="dif(l)" class="num w-24 text-right text-xs font-medium text-bad-ink">{{ Number(l.contado) < Number(l.cantidad) ? 'Faltan' : 'Sobran' }} {{ Math.abs(Number(l.contado) - Number(l.cantidad)).toFixed(2).replace(/\.?0+$/, '') }}</span>
        </li>
      </ul>
    </section>
    <section class="card flex flex-col gap-3 p-4 sm:p-5">
      <div><label for="rc-ob" class="label">Observaciones <span v-if="hayDif" class="text-bad-ink" aria-hidden="true">*</span><span v-else class="font-normal text-muted">(opcional)</span></label><input id="rc-ob" v-model="observaciones" class="input" maxlength="300" :placeholder="hayDif ? 'Explique el faltante o sobrante' : ''" /></div>
      <label v-if="!hayDif" class="flex items-center gap-2 text-sm"><input v-model="pedirRevision" type="checkbox" class="size-[18px] accent-brand" /> Solicitar revisión a un supervisor</label>
      <p v-else class="text-sm font-medium text-bad-ink">Hay diferencias: se creará una revisión pendiente.</p>
    </section>
    <p v-if="error" class="rounded-ctl bg-bad-tint px-3 py-2 text-sm font-medium text-bad-ink" role="alert">{{ error }}</p>
    <div class="flex flex-wrap justify-end gap-2"><button type="button" class="btn-outline" @click="volver">Cancelar</button><button type="button" class="btn-primary" :disabled="!valido || enviando" @click="recibir">{{ enviando ? 'Procesando…' : 'Confirmar recepción' }}</button></div>
  </div>
</template>
