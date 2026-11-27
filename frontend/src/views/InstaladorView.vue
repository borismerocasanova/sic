<script setup>
import { onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { DIAS, TIPOS_DOCUMENTO, vigencia } from '../lib/entregas'
import { fmtDateTime } from '../lib/format'
import { useDialogo } from '../stores/dialogo'
import { useToast } from '../stores/toast'

/** Ficha del instalador externo, con su horario semanal y ausencias. */
const route = useRoute()
const router = useRouter()
const toast = useToast()
const dialogo = useDialogo()
const base = `/instaladores/${Number(route.params.id)}`
const i = ref(null)
const horario = ref([])
const ausencia = ref({ desde: '', hasta: '', motivo: '' })
const guardando = ref(false)

function recibir(d) { i.value = d; horario.value = d.horario.map((h) => ({ ...h })) }
onMounted(async () => { try { recibir((await api.get(base)).data) } catch (e) { toast.error(errorMessage(e)); router.replace('/instalaciones/instaladores') } })

async function enviar(fn, ok) {
  guardando.value = true
  try { const { data } = await fn(); toast.ok(ok); return data } catch (e) { toast.error(errorMessage(e)); return null } finally { guardando.value = false }
}
async function guardarHorario() {
  const d = await enviar(() => api.put(`${base}/horario`, { horario: horario.value }), 'Horario guardado.')
  if (d) recibir(d)
}
async function agregarAusencia() {
  const d = await enviar(() => api.post(`${base}/ausencias`, ausencia.value), 'Ausencia registrada.')
  if (d) { i.value = d; ausencia.value = { desde: '', hasta: '', motivo: '' } }
}
async function quitarAusencia(a) {
  if (!(await dialogo.confirmar('El instalador volverá a estar disponible en ese lapso.', { titulo: 'Quitar ausencia', aceptar: 'Quitar' }))) return
  const d = await enviar(() => api.delete(`${base}/ausencias/${a.id}`), 'Ausencia eliminada.')
  if (d) i.value = d
}
const turnos = (dia) => horario.value.filter((h) => h.dia === dia)
const datos = () => [
  ['Cédula o RUC', i.value.identificacion], ['Nombre comercial', i.value.nombre_comercial],
  ['Representante legal', [i.value.representante_legal, i.value.representante_identificacion].filter(Boolean).join(' · ')],
  ['Teléfonos', [i.value.telefono, i.value.telefono_alterno].filter(Boolean).join(' · ')], ['Correo', i.value.email], ['Dirección', [i.value.direccion, i.value.ciudad].filter(Boolean).join(', ')],
  ['Contacto o emergencia', [i.value.contacto_nombre, i.value.contacto_telefono].filter(Boolean).join(' · ')], ['Especialidades', i.value.especialidades], ['Zonas que atiende', i.value.cobertura],
  ['Cuenta para pagos', [i.value.banco, i.value.cuenta_tipo, i.value.cuenta_numero].filter(Boolean).join(' · ')], ['Observaciones', i.value.observaciones],
].filter(([, v]) => v)
</script>

<template>
  <p v-if="!i" class="text-muted">Cargando…</p>
  <div v-else class="mx-auto flex max-w-3xl flex-col gap-5 pb-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div class="flex flex-wrap items-center gap-3"><button type="button" class="btn-ghost h-10 px-3" @click="router.push('/instalaciones/instaladores')">← Instaladores</button><h1 class="text-xl font-bold">{{ i.nombre }}</h1><span v-if="i.activo != 1" class="badge bg-bad-tint text-bad-ink">Inactivo</span></div>
      <RouterLink :to="`/instalaciones/instaladores/${i.id}/editar`" class="btn-outline"><Icon name="edit" :size="16" /> Editar datos</RouterLink>
    </div>

    <section class="card flex flex-col gap-4 p-4 sm:p-5">
      <dl class="grid gap-3 text-sm sm:grid-cols-2">
        <div v-for="[k, v] in datos()" :key="k"><dt class="text-muted">{{ k }}</dt><dd class="break-words font-medium">{{ v }}</dd></div>
      </dl>
      <div>
        <h2 class="mb-2 text-base font-bold">Documentos legales</h2>
        <p v-if="!i.documentos.length" class="rounded-ctl bg-warn-tint px-3 py-2 text-sm text-warn-ink">No hay documentos registrados.</p>
        <ul v-else class="divide-y divide-line rounded-ctl border border-line text-sm">
          <li v-for="d in i.documentos" :key="d.id" class="flex flex-wrap items-center justify-between gap-2 p-3">
            <div class="min-w-0"><b>{{ TIPOS_DOCUMENTO[d.tipo] }}</b><span v-if="d.numero" class="num"> · {{ d.numero }}</span><p class="break-words text-xs text-muted">{{ [d.entidad, d.emitido ? `Emitido ${d.emitido}` : '', d.vence ? `Vence ${d.vence}` : '', d.detalle].filter(Boolean).join(' · ') }}</p></div>
            <span class="badge" :class="vigencia(d.vence)[1]">{{ vigencia(d.vence)[0] }}</span>
          </li>
        </ul>
      </div>
    </section>

    <p v-if="i.activo != 1" class="text-sm text-muted">Para modificar su horario o ausencias, primero actívelo desde «Editar datos».</p>
    <form v-if="i.activo == 1" class="card flex flex-col gap-3 p-4 sm:p-5" @submit.prevent="guardarHorario">
      <h2 class="text-base font-bold">Horario semanal</h2>
      <p class="text-xs text-muted">Un día puede tener dos turnos (por ejemplo, con pausa de almuerzo). Si quita todos, se usa el horario por defecto: lunes a viernes de 08:00 a 17:00. Los cambios no mueven lo ya agendado.</p>
      <div v-for="(nombre, d) in DIAS" :key="nombre" class="flex flex-wrap items-center gap-2 border-b border-line pb-2">
        <span class="w-24 text-sm font-medium">{{ nombre }}</span>
        <span v-if="!turnos(d + 1).length" class="text-sm text-muted">No trabaja</span>
        <span v-for="(h, n) in turnos(d + 1)" :key="n" class="flex items-center gap-1">
          <input v-model="h.desde" type="time" class="input h-9 w-28" required :aria-label="`${nombre}, inicio`" /> a <input v-model="h.hasta" type="time" class="input h-9 w-28" required :aria-label="`${nombre}, fin`" />
          <button type="button" class="btn-ghost h-9 px-2 text-bad-ink" :aria-label="`Quitar turno del ${nombre}`" @click="horario.splice(horario.indexOf(h), 1)"><Icon name="x" :size="14" /></button>
        </span>
        <button v-if="turnos(d + 1).length < 2" type="button" class="btn-ghost h-9 px-2 text-sm" @click="horario.push({ dia: d + 1, desde: turnos(d + 1).length ? '14:00' : '08:00', hasta: turnos(d + 1).length ? '17:00' : '13:00' })"><Icon name="plus" :size="14" /> Turno</button>
      </div>
      <div class="flex justify-end"><button type="submit" class="btn-primary" :disabled="guardando">Guardar horario</button></div>
    </form>

    <section v-if="i.activo == 1" class="card flex flex-col gap-3 p-4 sm:p-5">
      <h2 class="text-base font-bold">Ausencias <span class="text-sm font-normal text-muted">(vacaciones, permisos, capacitación)</span></h2>
      <form class="grid items-end gap-3 sm:grid-cols-[1fr_1fr_1fr_auto]" @submit.prevent="agregarAusencia">
        <div><label for="au-d" class="label">Desde</label><input id="au-d" v-model="ausencia.desde" type="datetime-local" class="input" required /></div>
        <div><label for="au-h" class="label">Hasta</label><input id="au-h" v-model="ausencia.hasta" type="datetime-local" class="input" required /></div>
        <div><label for="au-m" class="label">Motivo</label><input id="au-m" v-model="ausencia.motivo" class="input" maxlength="200" /></div>
        <button type="submit" class="btn-outline h-11" :disabled="guardando">Agregar</button>
      </form>
      <ul class="divide-y divide-line text-sm">
        <li v-for="a in i.ausencias" :key="a.id" class="flex flex-wrap items-center justify-between gap-2 py-2"><span>{{ fmtDateTime(a.desde) }} a {{ fmtDateTime(a.hasta) }}<span v-if="a.motivo" class="text-muted"> · {{ a.motivo }}</span></span><button type="button" class="btn-ghost h-8 px-2 text-bad-ink" @click="quitarAusencia(a)">Quitar</button></li>
        <li v-if="!i.ausencias.length" class="py-2 text-muted">Sin ausencias vigentes o futuras.</li>
      </ul>
    </section>
  </div>
</template>
