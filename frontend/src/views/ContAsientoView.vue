<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, errorMessage } from '../lib/api'
import { fmtDateTime, fmtMoney } from '../lib/format'
import { useDialogo } from '../stores/dialogo'
import { useToast } from '../stores/toast'

const route = useRoute()
const router = useRouter()
const toast = useToast()
const dialogo = useDialogo()
const a = ref(null)
async function cargar() { try { a.value = (await api.get(`/contabilidad/asientos/${route.params.id}`)).data } catch (e) { toast.error(errorMessage(e)); router.push('/contabilidad/asientos') } }
onMounted(cargar)
const puedeAnular = computed(() => a.value && a.value.estado === 'REGISTRADO' && a.value.tipo === 'MANUAL')
async function anular() {
  if (!(await dialogo.confirmar('Se generará un asiento de reverso con las líneas invertidas y este quedará anulado. ¿Continuar?', { titulo: 'Anular asiento', aceptar: 'Anular', peligro: true }))) return
  try { const { data } = await api.post(`/contabilidad/asientos/${a.value.id}/anular`, {}); toast.ok(`Reverso ${data.numero} generado.`); router.push(`/contabilidad/asientos/${data.id}`) } catch (e) { toast.error(errorMessage(e)) }
}
const sum = (k) => a.value.lineas.reduce((s, l) => s + Number(l[k]), 0)
</script>

<template>
  <p v-if="!a" class="text-muted">Cargando…</p>
  <div v-else class="mx-auto flex max-w-4xl flex-col gap-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div class="flex items-center gap-3"><button type="button" class="btn-ghost h-10 px-3" @click="router.push('/contabilidad/asientos')">← Asientos</button><h1 class="text-xl font-bold">Asiento <span class="num">{{ a.numero }}</span></h1><span v-if="a.estado === 'ANULADO'" class="badge bg-bad-tint text-bad-ink">Anulado</span></div>
      <button v-if="puedeAnular" type="button" class="btn-outline text-bad-ink" @click="anular">Anular (reverso)</button>
    </div>
    <section class="card p-4 sm:p-5">
      <dl class="grid gap-3 text-sm sm:grid-cols-3">
        <div><dt class="text-muted">Fecha</dt><dd>{{ a.fecha }} · período {{ String(a.mes).padStart(2, '0') }}/{{ a.anio }}</dd></div>
        <div><dt class="text-muted">Tipo</dt><dd class="capitalize">{{ a.tipo.toLowerCase() }}<template v-if="a.origen_tipo"> · {{ a.origen_tipo.startsWith('CAJA:') ? `ventas de la caja #${a.origen_id}` : `${a.origen_tipo} #${a.origen_id}` }}</template></dd></div>
        <div><dt class="text-muted">Registrado</dt><dd>{{ fmtDateTime(a.created_at) }}<template v-if="a.usuario"> · {{ a.usuario }}</template></dd></div>
        <div class="sm:col-span-3"><dt class="text-muted">Concepto</dt><dd class="break-words font-medium">{{ a.concepto }}</dd></div>
        <div v-if="a.reversa_de" class="sm:col-span-3"><dt class="text-muted">Reversa el asiento</dt><dd><button type="button" class="text-brand-deep underline" @click="router.push(`/contabilidad/asientos/${a.reversa_de}`)">#{{ a.reversa_de }}</button></dd></div>
      </dl>
      <div class="mt-4 overflow-x-auto">
        <table class="w-full min-w-[560px] border-collapse text-sm">
          <thead class="bg-canvas"><tr><th class="th">Cuenta</th><th class="th">Detalle</th><th class="th">Centro</th><th class="th text-right">Debe</th><th class="th text-right">Haber</th></tr></thead>
          <tbody><tr v-for="l in a.lineas" :key="l.id"><td class="td"><span class="num text-xs text-muted">{{ l.codigo }}</span> {{ l.cuenta }}</td><td class="td text-muted">{{ l.detalle }}</td><td class="td text-muted">{{ l.centro }}</td><td class="td num text-right">{{ Number(l.debe) ? fmtMoney(l.debe) : '' }}</td><td class="td num text-right">{{ Number(l.haber) ? fmtMoney(l.haber) : '' }}</td></tr></tbody>
          <tfoot><tr class="bg-canvas font-semibold"><td class="td" colspan="3">Totales</td><td class="td num text-right">{{ fmtMoney(sum('debe')) }}</td><td class="td num text-right">{{ fmtMoney(sum('haber')) }}</td></tr></tfoot>
        </table>
      </div>
      <p v-if="a.tipo === 'AUTOMATICO'" class="mt-3 text-xs text-muted">Asiento automático: se corrige anulando o editando el documento de origen; el sistema genera el reverso solo.</p>
    </section>
  </div>
</template>
