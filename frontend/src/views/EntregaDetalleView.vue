<script setup>
import { computed, nextTick, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import AgendarInstalacion from '../components/AgendarInstalacion.vue'
import Icon from '../components/Icon.vue'
import IdentificacionPersona from '../components/IdentificacionPersona.vue'
import { api, errorMessage } from '../lib/api'
import { ESTADOS_INSTALACION, hora, iso } from '../lib/entregas'
import { fmtDateTime, fmtMoney } from '../lib/format'
import { useAuth } from '../stores/auth'
import { useDialogo } from '../stores/dialogo'
import { useToast } from '../stores/toast'

const route = useRoute()
const router = useRouter()
const auth = useAuth()
const toast = useToast()
const dialogo = useDialogo()
const d = ref(null)
const form = ref(null)
const tipoReceptor = ref('05')
const guardando = ref(false)
const agendando = ref(null) // { actual }
const ventaId = Number(route.params.id)

function cargarFormulario(x) {
  const e = x.entrega
  form.value = {
    articulos: JSON.parse(JSON.stringify(x.articulos)),
    requiere_instalacion: e?.requiere_instalacion == 1,
    recibe_identificacion: e?.recibe_identificacion ?? '', recibe_nombre: e?.recibe_nombre ?? '', observaciones: e?.observaciones ?? '',
  }
  const id = form.value.recibe_identificacion
  tipoReceptor.value = /^\d{13}$/.test(id) ? '04' : !id || /^\d{10}$/.test(id) ? '05' : '06'
}
onMounted(async () => {
  try { d.value = (await api.get(`/entregas/${ventaId}`)).data; cargarFormulario(d.value) } catch (e) { toast.error(errorMessage(e)); router.replace('/entregas') }
})

const entregada = computed(() => d.value?.entrega?.estado === 'ENTREGADA')
const anulada = computed(() => d.value?.venta.estado !== 'EMITIDA')
const puedeEscribir = computed(() => auth.can('admin', 'supervisor', 'cajero') && !anulada.value)
const puedeEditar = computed(() => puedeEscribir.value && (!entregada.value || auth.can('admin', 'supervisor')))
const esConsumidorFinal = computed(() => d.value?.venta.cliente_identificacion === '9999999999999')
const unidades = computed(() => form.value?.articulos.flatMap((a) => a.unidades) ?? [])
const faltan = computed(() => unidades.value.filter((u) => !u.sin_serie && !u.serie.trim()).length)
const conSerie = computed(() => unidades.value.filter((u) => !u.sin_serie).length)
const programada = computed(() => d.value?.instalaciones.find((i) => i.estado === 'PROGRAMADA'))
const realizada = computed(() => d.value?.instalaciones.some((i) => i.estado === 'REALIZADA'))

function sinSerie(a, v) { a.unidades.forEach((u) => { u.sin_serie = v; if (v) u.serie = '' }) }
// con lector de código de barras: Enter pasa a la siguiente casilla
function siguiente(e) {
  const casillas = [...document.querySelectorAll('input[data-serie]:not(:disabled)')]
  const i = casillas.indexOf(e.target)
  nextTick(() => casillas[i + 1]?.focus())
}
function recibeCliente() {
  form.value.recibe_identificacion = d.value.venta.cliente_identificacion
  form.value.recibe_nombre = d.value.venta.cliente
  tipoReceptor.value = d.value.venta.cliente_identificacion.length === 13 ? '04' : d.value.venta.cliente_identificacion.length === 10 ? '05' : '06'
}

async function guardar(confirmar = false) {
  guardando.value = true
  try {
    d.value = (await api.put(`/entregas/${ventaId}`, { ...form.value, confirmar })).data
    cargarFormulario(d.value)
    return true
  } catch (e) { toast.error(errorMessage(e)); return false } finally { guardando.value = false }
}
async function guardarAvance() { if (await guardar()) toast.ok(entregada.value ? 'Cambios guardados.' : 'Avance guardado. La entrega sigue pendiente de confirmar.') }
async function confirmarEntrega() {
  if (!(await dialogo.confirmar('Se registrará que los artículos fueron entregados. Después solo un administrador o supervisor podrá corregir las series.', { titulo: 'Confirmar entrega', aceptar: 'Confirmar entrega' }))) return
  if (await guardar(true)) toast.ok('Entrega confirmada.')
}
async function abrirAgenda(actual = null) {
  // la instalación se agenda sobre una entrega ya guardada con «requiere instalación»
  if (d.value.entrega?.requiere_instalacion != 1 && !(await guardar())) return
  agendando.value = { actual }
}
const sugeridos = computed(() => ({ direccion: d.value?.venta.cliente_direccion, contacto: form.value?.recibe_nombre || (esConsumidorFinal.value ? '' : d.value?.venta.cliente), telefono: d.value?.venta.cliente_telefono }))
// estas acciones no recargan el formulario para no perder series aún sin guardar
async function accionInstalacion(fn, ok) {
  guardando.value = true
  try { d.value = (await fn()).data; agendando.value = null; toast.ok(ok) } catch (e) { toast.error(errorMessage(e)) } finally { guardando.value = false }
}
const agendar = (datos) => accionInstalacion(() => api.post(`/entregas/${ventaId}/instalacion`, datos), 'Instalación agendada.')
async function cerrar(i, estado) {
  const cancela = estado === 'CANCELADA'
  const notas = await dialogo.pedirTexto(cancela ? 'El horario del instalador quedará libre.' : 'Registre el resultado de la instalación.', { titulo: cancela ? 'Cancelar instalación' : 'Instalación realizada', etiqueta: cancela ? 'Motivo de la cancelación' : 'Resultado u observaciones', aceptar: cancela ? 'Cancelar instalación' : 'Marcar realizada', peligro: cancela })
  if (!notas) return
  await accionInstalacion(() => api.post(`/instalaciones/${i.id}/cerrar`, { estado, notas }), cancela ? 'Instalación cancelada.' : 'Instalación realizada.')
}

const esc = (v) => String(v ?? '').replace(/[&<>"]/g, (m) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[m]))
/** Acta de entrega (usa lo guardado, no lo que esté a medio escribir). */
function imprimir() {
  const { venta: v, entrega: e, articulos, empresa } = d.value
  if (!e) { toast.error('Guarde la entrega antes de imprimir el acta.'); return }
  const filas = articulos.map((a) => `<tr><td>${esc(a.codigo)}</td><td>${esc(a.descripcion)}</td><td class="n">${a.cantidad}</td><td>${a.unidades.every((u) => u.sin_serie) ? '—' : a.unidades.map((u) => esc(u.sin_serie ? 'sin serie' : u.serie || '________')).join('<br>')}</td></tr>`).join('')
  const i = d.value.instalaciones.find((x) => x.estado !== 'CANCELADA')
  const html = `<!doctype html><html lang="es"><head><meta charset="utf-8"><title>Entrega ${esc(v.numero)}</title><style>
    body{font:12.5px/1.45 system-ui,sans-serif;color:#111;margin:24px}h1{font-size:17px;margin:0}h2{font-size:14px;margin:16px 0 6px}table{width:100%;border-collapse:collapse}
    td,th{border-bottom:1px solid #ccc;padding:5px 4px;text-align:left;vertical-align:top}.n{text-align:right}small{color:#555}dl{display:grid;grid-template-columns:150px 1fr;gap:3px 12px;margin:10px 0}dt{color:#555}dd{margin:0}
    .f{display:flex;gap:40px;margin-top:70px}.f div{flex:1;text-align:center;border-top:1px solid #111;padding-top:4px}</style></head><body>
    <h1>${esc(empresa?.razon_social)}</h1><small>RUC ${esc(empresa?.ruc)}${empresa?.direccion_matriz ? ` · ${esc(empresa.direccion_matriz)}` : ''}</small>
    <h2>ACTA DE ENTREGA · ${v.tipo_comprobante === 'NV' ? 'Nota de venta' : 'Factura'} ${esc(v.numero)}</h2>${e.estado !== 'ENTREGADA' ? '<b>BORRADOR — entrega sin confirmar</b>' : ''}
    <dl><dt>Cliente</dt><dd>${esc(v.cliente)} · ${esc(v.cliente_identificacion)}</dd>${e.entregada_at ? `<dt>Fecha de entrega</dt><dd>${esc(fmtDateTime(e.entregada_at))}</dd>` : ''}${e.recibe_nombre ? `<dt>Recibe</dt><dd>${esc(e.recibe_nombre)} · ${esc(e.recibe_identificacion)}</dd>` : ''}${e.observaciones ? `<dt>Observaciones</dt><dd>${esc(e.observaciones)}</dd>` : ''}</dl>
    <table><thead><tr><th>Código</th><th>Artículo</th><th class="n">Cant.</th><th>Números de serie</th></tr></thead><tbody>${filas}</tbody></table>
    ${i ? `<h2>Instalación</h2><dl><dt>Instalador</dt><dd>${esc(i.instalador)} · ${esc(i.instalador_identificacion)}${i.instalador_telefono ? ` · ${esc(i.instalador_telefono)}` : ''}</dd><dt>Fecha y hora</dt><dd>${esc(i.inicio.slice(0, 10))}, ${hora(i.inicio)} a ${hora(i.fin)}</dd><dt>Dirección</dt><dd>${esc(i.direccion)}</dd>${i.contacto || i.telefono ? `<dt>Contacto</dt><dd>${esc([i.contacto, i.telefono].filter(Boolean).join(' · '))}</dd>` : ''}${i.notas ? `<dt>Indicaciones</dt><dd>${esc(i.notas)}</dd>` : ''}</dl>` : ''}
    <div class="f"><div>Entregado por<br>${esc(e.entregada_por_nombre)}</div><div>Recibí conforme<br>${esc(e.recibe_nombre)}<br>C.I.:</div></div></body></html>`
  const w = window.open('', '_blank')
  if (!w) { toast.error('El navegador bloqueó la ventana de impresión. Permita las ventanas emergentes para este sitio.'); return }
  w.document.write(html)
  w.document.close()
  w.focus()
  w.print()
}
</script>

<template>
  <p v-if="!form" class="text-muted">Cargando…</p>
  <div v-else class="mx-auto flex max-w-4xl flex-col gap-5 pb-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div class="flex flex-wrap items-center gap-3">
        <button type="button" class="btn-ghost h-10 px-3" @click="router.push('/entregas')">← Entregas</button>
        <h1 class="text-xl font-bold">Entrega · <span class="num">{{ d.venta.numero }}</span></h1>
        <span class="badge" :class="entregada ? 'bg-ok-tint text-ok-ink' : d.entrega ? 'bg-warn-tint text-warn-ink' : 'bg-canvas text-muted'">{{ entregada ? 'Entregada' : d.entrega ? 'En proceso' : 'Pendiente' }}</span>
      </div>
      <button v-if="d.entrega" data-atajo="imprimir" type="button" class="btn-outline" @click="imprimir"><Icon name="factura" :size="16" /> Acta de entrega</button>
    </div>

    <p v-if="anulada" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink" role="alert">La venta está anulada: la entrega queda solo de consulta y sus series quedan libres.{{ programada ? ' Cancele la instalación programada.' : '' }}</p>
    <p v-if="d.notas_credito.length" class="rounded-ctl bg-warn-tint px-4 py-3 text-sm text-warn-ink" role="status">Esta venta tiene nota de crédito ({{ d.notas_credito.join(', ') }}). Revise si hubo devolución antes de entregar.</p>
    <p v-if="entregada && faltan" class="rounded-ctl bg-warn-tint px-4 py-3 text-sm text-warn-ink" role="status">La venta cambió después de confirmar la entrega: faltan {{ faltan }} serie(s).</p>

    <section class="card grid gap-2 p-4 text-sm sm:grid-cols-3 sm:p-5">
      <div class="sm:col-span-2"><span class="text-muted">Cliente</span><div class="font-medium">{{ d.venta.cliente }} · <span class="num">{{ d.venta.cliente_identificacion }}</span></div></div>
      <div><span class="text-muted">{{ d.venta.tipo_comprobante === 'NV' ? 'Nota de venta' : 'Factura' }}</span><div class="num">{{ fmtDateTime(d.venta.fecha_emision) }} · {{ fmtMoney(d.venta.importe_total) }}</div></div>
      <div v-if="d.entrega?.entregada_at" class="sm:col-span-3"><span class="text-muted">Entregada</span> {{ fmtDateTime(d.entrega.entregada_at) }} por {{ d.entrega.entregada_por_nombre }}</div>
    </section>

    <section class="card p-4 sm:p-5">
      <div class="flex flex-wrap items-baseline justify-between gap-2"><h2 class="text-base font-bold">Números de serie</h2><p class="text-sm text-muted" role="status">{{ conSerie - faltan }} de {{ conSerie }} registrados</p></div>
      <p class="mt-1 text-xs text-muted">Escriba o escanee cada serie; Enter pasa a la siguiente casilla.</p>
      <ul class="mt-3 flex flex-col gap-4">
        <li v-for="a in form.articulos" :key="a.producto_id" class="rounded-ctl border border-line p-3">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="text-sm"><b>{{ a.descripcion }}</b> <span class="num text-xs text-muted">{{ a.codigo }} · cantidad {{ a.cantidad }}</span></p>
            <label v-if="!a.por_lote" class="flex items-center gap-2 text-sm"><input type="checkbox" class="size-[18px] accent-brand" :checked="a.unidades.every((u) => u.sin_serie)" :disabled="!puedeEditar" @change="sinSerie(a, $event.target.checked)" /> No lleva serie</label>
            <span v-else class="badge bg-canvas text-muted">Se entrega por cantidad, sin serie</span>
          </div>
          <ol v-if="!a.unidades.every((u) => u.sin_serie)" class="mt-2 grid gap-2 sm:grid-cols-2">
            <li v-for="u in a.unidades" :key="u.orden" class="flex items-center gap-2">
              <span class="num w-7 shrink-0 text-right text-xs text-muted">{{ u.orden }}.</span>
              <input v-model="u.serie" data-serie class="input num h-10 uppercase" maxlength="100" autocomplete="off" :disabled="!puedeEditar || u.sin_serie" :placeholder="u.sin_serie ? 'Sin serie' : 'N.º de serie'" :aria-label="`Serie ${u.orden} de ${a.descripcion}`" @keydown.enter.prevent="siguiente" />
              <label v-if="a.unidades.length > 1" class="flex shrink-0 items-center gap-1 text-xs text-muted" title="Esta unidad no tiene número de serie"><input v-model="u.sin_serie" type="checkbox" class="accent-brand" :disabled="!puedeEditar" @change="u.sin_serie && (u.serie = '')" /> s/s</label>
            </li>
          </ol>
        </li>
      </ul>
    </section>

    <section class="card flex flex-col gap-4 p-4 sm:p-5">
      <div class="flex flex-wrap items-center justify-between gap-2"><h2 class="text-base font-bold">Quién recibe <span class="text-sm font-normal text-muted">(opcional)</span></h2><button v-if="puedeEditar && !esConsumidorFinal" type="button" class="btn-outline h-9 px-3" @click="recibeCliente">Recibe el cliente</button></div>
      <fieldset :disabled="!puedeEditar" class="flex flex-col gap-3">
        <IdentificacionPersona id="en-rec" v-model:identificacion="form.recibe_identificacion" v-model:tipo="tipoReceptor" v-model:nombre="form.recibe_nombre" :required="false" />
        <div><label for="en-obs" class="label">Observaciones</label><input id="en-obs" v-model="form.observaciones" class="input" maxlength="500" /></div>
        <label class="flex items-center gap-2 text-sm font-medium"><input v-model="form.requiere_instalacion" type="checkbox" class="size-[18px] accent-brand" /> Esta venta requiere instalación</label>
      </fieldset>
    </section>

    <section v-if="form.requiere_instalacion || d.instalaciones.length" class="card flex flex-col gap-3 p-4 sm:p-5">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 class="text-base font-bold">Instalación</h2>
        <button v-if="form.requiere_instalacion && !programada && !agendando && puedeEscribir && (puedeEditar || d.entrega?.requiere_instalacion == 1)" type="button" class="btn-primary h-9 px-3" :disabled="guardando" @click="abrirAgenda()"><Icon name="plus" :size="16" /> {{ realizada ? 'Agendar otra visita' : 'Agendar instalación' }}</button>
      </div>
      <p v-if="!d.instalaciones.length && !agendando" class="text-sm text-muted">Aún no está agendada. Puede hacerlo ahora o después.</p>
      <AgendarInstalacion v-if="agendando" :actual="agendando.actual" :sugeridos="sugeridos" :guardando="guardando" @guardar="agendar" @cancelar="agendando = null" />
      <ul v-if="d.instalaciones.length" class="divide-y divide-line rounded-ctl border border-line text-sm">
        <li v-for="i in d.instalaciones" :key="i.id" class="flex flex-wrap items-start justify-between gap-3 p-3">
          <div class="min-w-0">
            <p><span class="badge mr-2" :class="ESTADOS_INSTALACION[i.estado][1]">{{ ESTADOS_INSTALACION[i.estado][0] }}</span><b>{{ i.instalador }}</b> · <span class="num">{{ i.inicio.slice(0, 10) }}, {{ hora(i.inicio) }}–{{ hora(i.fin) }}</span></p>
            <p class="break-words text-muted">{{ [i.direccion, i.contacto, i.telefono].filter(Boolean).join(' · ') }}</p>
            <p v-if="i.notas" class="break-words text-muted">{{ i.notas }}</p>
            <p v-if="i.cierre_notas" class="break-words">{{ i.estado === 'CANCELADA' ? 'Motivo' : 'Resultado' }}: {{ i.cierre_notas }}</p>
          </div>
          <div v-if="i.estado === 'PROGRAMADA' && auth.can('admin', 'supervisor', 'cajero')" class="flex flex-wrap gap-2">
            <button v-if="!anulada && i.inicio.slice(0, 10) <= iso()" type="button" class="btn-outline h-9 px-3" @click="cerrar(i, 'REALIZADA')">Realizada</button>
            <button v-if="!anulada && !agendando" type="button" class="btn-outline h-9 px-3" @click="abrirAgenda(i)">Reprogramar</button>
            <button type="button" class="btn-ghost h-9 px-3 text-bad-ink" @click="cerrar(i, 'CANCELADA')">Cancelar</button>
          </div>
        </li>
      </ul>
    </section>

    <div v-if="puedeEditar" class="flex flex-wrap items-center justify-end gap-3">
      <p v-if="!entregada && faltan" class="text-sm text-muted">Para confirmar faltan {{ faltan }} serie(s).</p>
      <button type="button" :class="entregada ? 'btn-primary' : 'btn-outline'" :disabled="guardando" @click="guardarAvance">{{ entregada ? 'Guardar cambios' : 'Guardar avance' }}</button>
      <button v-if="!entregada" type="button" class="btn-primary" :disabled="guardando || faltan > 0" @click="confirmarEntrega">Confirmar entrega</button>
    </div>
  </div>
</template>
