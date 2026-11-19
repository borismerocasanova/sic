<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import PagosEditor from '../components/PagosEditor.vue'
import { api, errorMessage } from '../lib/api'
import { imprimirReciboAbono, subirComprobanteAbono } from '../lib/documentos'
import { fmtMoney } from '../lib/format'
import { nuevoPago, pagoCompleto, pagoPayload } from '../lib/pagos'
import { useToast } from '../stores/toast'

const route = useRoute()
const router = useRouter()
const plan = ref(null)
const volver = () => router.push(`/planes/${route.params.id}`)
const toast = useToast()
const cat = ref({ formas_pago: [], entidades_financieras: [], cuentas_empresa: [], tipos_tarjeta: [] })
const pagos = ref([])
const observaciones = ref('')
const imprimir = ref(true)
const error = ref('')
const enviando = ref(false)
const pago = computed(() => pagos.value[0])
const listo = computed(() => pago.value && Number(pago.value.monto) > 0 && pagoCompleto(pago.value, cat.value))

onMounted(async () => {
  try {
    ;[cat.value, plan.value] = (await Promise.all([api.get('/catalogos'), api.get(`/planes/${route.params.id}`)])).map((r) => r.data)
  } catch (e) { toast.error(errorMessage(e)); return volver() }
  if (plan.value.estado !== 'ACTIVO') { toast.error('El plan ya no admite abonos.'); return volver() }
  pagos.value = [nuevoPago(cat.value)]
})

async function guardar() {
  error.value = ''
  enviando.value = true
  try {
    const p = pago.value
    const { data } = await api.post(`/planes/${plan.value.id}/abonos`, { ...pagoPayload(p, cat.value), monto: Number(p.monto), observaciones: observaciones.value.trim() || undefined })
    if (p.doc?.archivo) {
      try { await subirComprobanteAbono(plan.value.id, data.id, p.doc.archivo) } catch (e) { toast.error(`El abono se registró, pero no se pudo subir el comprobante: ${errorMessage(e)}`) }
    }
    toast.ok(`Abono de ${fmtMoney(p.monto)} registrado. Acumulado: ${fmtMoney(data.saldo)}.`)
    if (imprimir.value) imprimirReciboAbono(plan.value.id, data.id)
    volver()
  } catch (e) { error.value = errorMessage(e) } finally { enviando.value = false }
}
</script>

<template>
  <p v-if="!plan" class="text-muted">Cargando…</p>
  <div v-else class="mx-auto flex max-w-3xl flex-col gap-5">
    <div class="flex items-center gap-3">
      <button type="button" class="btn-ghost h-10 px-3" @click="volver">← Volver al plan</button>
      <h1 class="text-xl font-bold">Registrar abono · <span class="num">{{ plan.numero }}</span></h1>
    </div>
    <section class="card p-4 sm:p-5">
      <p class="text-sm text-ink-2">Cliente <b>{{ plan.cliente }}</b> · acumulado actual <b class="num">{{ fmtMoney(plan.acumulado) }}</b><template v-if="plan.pendiente_referencial > 0"> · pendiente referencial <span class="num">{{ fmtMoney(plan.pendiente_referencial) }}</span></template></p>
      <div class="mt-4"><PagosEditor v-if="pagos.length" :pagos="pagos" :cat="cat" unico prefijo="ab" /></div>
      <div class="mt-4"><label for="ab-ob" class="label">Observación <span class="font-normal text-muted">(opcional)</span></label><input id="ab-ob" v-model="observaciones" class="input" maxlength="300" autocomplete="off" /></div>
      <label class="mt-3 flex items-center gap-2 text-sm"><input v-model="imprimir" type="checkbox" class="size-4" /> Imprimir el recibo del abono</label>
      <p v-if="error" class="mt-3 rounded-ctl bg-bad-tint px-3 py-2 text-sm font-medium text-bad-ink" role="alert">{{ error }}</p>
    </section>
    <div class="flex flex-wrap justify-end gap-2">
      <button type="button" class="btn-outline" @click="volver">Cancelar</button>
      <button type="button" class="btn-primary" :disabled="!listo || enviando" @click="guardar">{{ enviando ? 'Guardando…' : 'Registrar abono' }}</button>
    </div>
  </div>
</template>
