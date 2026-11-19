<script setup>
import { onMounted, ref, watch } from 'vue'
import { api, errorMessage } from '../lib/api'
import { fmtDateTime } from '../lib/format'
import { useDialogo } from '../stores/dialogo'
import { useToast } from '../stores/toast'

const toast = useToast()
const dialogo = useDialogo()
const anio = ref(new Date().getFullYear())
const periodos = ref([])
const meses = ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre']
async function cargar() { try { periodos.value = (await api.get('/contabilidad/periodos', { params: { anio: anio.value } })).data } catch (e) { toast.error(errorMessage(e)) } }
onMounted(cargar)
watch(anio, cargar)
async function accion(p, que) {
  if (que === 'cerrar' && !(await dialogo.confirmar(`Al cerrar ${meses[p.mes - 1]} ${p.anio} no se podrán registrar asientos con fecha en ese mes. ¿Continuar?`, { titulo: 'Cerrar período', aceptar: 'Cerrar' }))) return
  try { await api.post(`/contabilidad/periodos/${p.id}/${que}`); toast.ok(que === 'cerrar' ? 'Período cerrado.' : 'Período reabierto.'); cargar() } catch (e) { toast.error(errorMessage(e)) }
}
async function cerrarEjercicio() {
  if (!(await dialogo.confirmar(`Se generará el asiento de cierre del ejercicio ${anio.value} (los ingresos, costos y gastos pasan al resultado del ejercicio) y se cerrarán sus 12 períodos. ¿Continuar?`, { titulo: 'Cierre del ejercicio', aceptar: 'Cerrar ejercicio', peligro: true }))) return
  try { const { data } = await api.post(`/contabilidad/ejercicios/${anio.value}/cerrar`); toast.ok(`Ejercicio ${anio.value} cerrado. Resultado: ${data.resultado}.`); cargar() } catch (e) { toast.error(errorMessage(e)) }
}
async function anularCierre() {
  if (!(await dialogo.confirmar(`Se reversará el asiento de cierre del ejercicio ${anio.value} y se reabrirán sus períodos. ¿Continuar?`, { titulo: 'Anular cierre', aceptar: 'Anular cierre', peligro: true }))) return
  try { await api.post(`/contabilidad/ejercicios/${anio.value}/anular-cierre`); toast.ok('Cierre anulado; los períodos están abiertos.'); cargar() } catch (e) { toast.error(errorMessage(e)) }
}
</script>

<template>
  <section class="flex flex-col gap-4">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div><label for="pe-a" class="label">Ejercicio</label><input id="pe-a" v-model.number="anio" type="number" min="2000" max="2100" class="input num w-28" /></div>
      <div class="flex gap-2"><button type="button" class="btn-outline" @click="anularCierre">Anular cierre del ejercicio</button><button type="button" class="btn-primary" @click="cerrarEjercicio">Cerrar ejercicio {{ anio }}</button></div>
    </div>
    <div class="card p-2 sm:p-4">
      <ul class="divide-y divide-line text-sm">
        <li v-for="p in periodos" :key="p.id" class="flex flex-wrap items-center justify-between gap-3 px-2 py-2.5">
          <span><b>{{ meses[p.mes - 1] }}</b> <span class="text-xs text-muted">· {{ p.asientos }} asiento(s)</span></span>
          <span class="flex items-center gap-3"><span class="badge" :class="p.estado === 'CERRADO' ? 'bg-bad-tint text-bad-ink' : 'bg-ok-tint text-ok-ink'">{{ p.estado === 'CERRADO' ? 'Cerrado' : 'Abierto' }}</span><span v-if="p.cerrado_at" class="text-xs text-muted">{{ fmtDateTime(p.cerrado_at) }}</span>
            <button v-if="p.estado === 'ABIERTO'" type="button" class="btn-outline h-9 px-3" @click="accion(p, 'cerrar')">Cerrar</button><button v-else type="button" class="btn-ghost h-9 px-3" @click="accion(p, 'reabrir')">Reabrir</button></span>
        </li>
      </ul>
    </div>
    <p class="text-xs text-muted">Un período cerrado impide asientos manuales y la contabilización de documentos con fecha en ese mes; esos documentos quedan pendientes hasta reabrirlo.</p>
  </section>
</template>
