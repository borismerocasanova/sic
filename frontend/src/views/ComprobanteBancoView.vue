<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { imprimirCheques } from '../lib/cheques'
import { ESTADOS, TIPOS } from '../lib/comprobantesBanco'
import { fmtDateTime, fmtMoney, montoEnLetras } from '../lib/format'
import { useDialogo } from '../stores/dialogo'
import { useToast } from '../stores/toast'

const route = useRoute()
const router = useRouter()
const toast = useToast()
const dialogo = useDialogo()
const c = ref(null)
const id = computed(() => Number(route.params.id))
async function cargar() { try { c.value = (await api.get(`/contabilidad/comprobantes/${id.value}`)).data } catch (e) { toast.error(errorMessage(e)) } }
onMounted(cargar)

const listaRuta = computed(() => ({ EGRESO: '/contabilidad/egresos', INGRESO: '/contabilidad/ingresos', NOTA_CREDITO: '/contabilidad/notas-bancarias', NOTA_DEBITO: '/contabilidad/notas-bancarias' }[c.value?.tipo] ?? '/contabilidad/egresos'))
const quienEtiqueta = computed(() => (c.value?.tipo === 'EGRESO' ? 'Pagado a' : 'Recibido de'))
const esc = (v) => String(v ?? '').replace(/[&<>"]/g, (m) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[m]))

const hoy = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10)
const pendiente = computed(() => c.value?.tipo === 'EGRESO' && c.value.estado === 'PENDIENTE')
const pagado = computed(() => c.value?.tipo === 'EGRESO' && c.value.estado === 'PAGADO')

// Pago individual (los egresos de un pago grupal se pagan al confirmar el lote)
const pago = ref(null)
async function pagar() {
  try { c.value = (await api.post(`/contabilidad/comprobantes/${id.value}/pagar`, pago.value)).data; pago.value = null; toast.ok('Pago registrado.') } catch (e) { toast.error(errorMessage(e)) }
}

// Anulación: un egreso pendiente (o ingreso/nota) se anula con motivo; uno pagado, además con código de baja de otro usuario
async function anular() {
  const motivo = await dialogo.pedirTexto(c.value.tipo === 'EGRESO' ? 'El egreso aún no se pagó: se liberan las cuentas por pagar que tenía reservadas.' : 'Se reversará el asiento contable del comprobante.', { titulo: `Anular ${c.value.numero}`, etiqueta: 'Motivo de la anulación', aceptar: 'Anular comprobante', peligro: true })
  if (!motivo) return
  try { c.value = (await api.post(`/contabilidad/comprobantes/${id.value}/anular`, { motivo })).data; toast.ok('Comprobante anulado.') } catch (e) { toast.error(errorMessage(e)) }
}
const baja = ref(null) // { codigo, motivo }
async function anularPagado() {
  try { c.value = (await api.post(`/contabilidad/comprobantes/${id.value}/anular`, baja.value)).data; baja.value = null; toast.ok('Egreso anulado: se restituyeron las cuentas por pagar.') } catch (e) { toast.error(errorMessage(e)) }
}
const generado = ref(null) // { codigo, expira_at } (se muestra una sola vez)
async function generarCodigo() {
  if (!(await dialogo.confirmar('Se emitirá un código de un solo uso para anular este egreso pagado. Debe entregarlo a otro usuario: usted no podrá usarlo. Un código anterior vigente quedará sin efecto.', { titulo: 'Generar código de baja', aceptar: 'Generar código' }))) return
  try { generado.value = (await api.post(`/contabilidad/comprobantes/${id.value}/codigo-baja`)).data; await cargar() } catch (e) { toast.error(errorMessage(e)) }
}

/** Documento imprimible (ventana aparte, sin el menú de la aplicación). */
function imprimir() {
  const x = c.value
  const filas = x.lineas.map((l) => `<tr><td>${esc(l.transaccion_id ? `Cuenta por pagar ${l.cxp_numero ?? ''}${l.cxp_factura ? ` · factura ${l.cxp_factura}` : ''}` : `${l.cuenta_codigo} · ${l.cuenta_nombre}`)}${l.detalle ? `<br><small>${esc(l.detalle)}</small>` : ''}</td><td class="n">${fmtMoney(l.monto)}</td></tr>`).join('')
  const as = x.asiento
  const asientoHtml = as?.lineas?.length
    ? `<div class="as"><h2>ASIENTO CONTABLE N.º ${esc(as.numero)}${x.asiento_compartido ? ' <small>(pago grupal)</small>' : ''}</h2><table><thead><tr><th>Formato</th><th>Detalle</th><th class="n">Debe</th><th class="n">Haber</th></tr></thead><tbody>${as.lineas.map((l) => `<tr><td>${esc(l.codigo)}</td><td>${esc(l.nombre)}${l.detalle ? `<br><small>${esc(l.detalle)}</small>` : ''}</td><td class="n">${Number(l.debe) ? fmtMoney(l.debe) : ''}</td><td class="n">${Number(l.haber) ? fmtMoney(l.haber) : ''}</td></tr>`).join('')}<tr><td></td><td></td><td class="n"><b>${fmtMoney(as.lineas.reduce((a, l) => a + Number(l.debe), 0))}</b></td><td class="n"><b>${fmtMoney(as.lineas.reduce((a, l) => a + Number(l.haber), 0))}</b></td></tr></tbody></table></div>`
    : ''
  const html = `<!doctype html><html lang="es"><head><meta charset="utf-8"><title>${esc(x.numero)}</title><style>
    body{font:13px/1.45 system-ui,sans-serif;color:#111;margin:24px}h1{font-size:18px;margin:0}h2{font-size:15px;margin:18px 0 6px}table{width:100%;border-collapse:collapse}
    td,th{border-bottom:1px solid #ccc;padding:6px 4px;text-align:left}.n{text-align:right;font-variant-numeric:tabular-nums}small{color:#555}.f{display:flex;justify-content:space-between;gap:16px;margin-top:60px}
    .f div{flex:1;text-align:center;border-top:1px solid #111;padding-top:4px}.as{border:1px solid #111;border-radius:8px;padding:2px 10px 6px;margin-top:16px}.as h2{text-align:center;text-decoration:underline;margin:6px 0}.an{color:#b00;font-weight:700;font-size:20px;margin:8px 0}dl{display:grid;grid-template-columns:150px 1fr;gap:3px 12px;margin:10px 0}dt{color:#555}dd{margin:0}
  </style></head><body>
    <div style="display:flex;justify-content:space-between"><div><h1>${esc(x.empresa?.razon_social)}</h1><small>RUC ${esc(x.empresa?.ruc)}${x.empresa?.direccion_matriz ? ` · ${esc(x.empresa.direccion_matriz)}` : ''}</small><br><small>PERÍODO ${esc(String(x.fecha).slice(0, 4))}</small></div><div style="text-align:right"><h1>${esc(TIPOS[x.tipo].nombre)}</h1><b>N.º ${esc(x.numero)}</b></div></div>
    ${x.estado === 'ANULADO' ? `<div class="an">ANULADO — ${esc(x.motivo_anulacion)}</div>` : ''}
    <dl><dt>Fecha</dt><dd>${esc(x.fecha)}</dd>${x.beneficiario ? `<dt>${esc(quienEtiqueta.value)}</dt><dd>${esc(x.beneficiario)}</dd>` : ''}
    <dt>Cuenta</dt><dd>${esc(x.cuenta_bancaria || 'Caja (efectivo)')}</dd>${x.forma_pago ? `<dt>Forma de pago</dt><dd>${esc(x.forma_pago)}</dd>` : ''}${x.referencia ? `<dt>Referencia</dt><dd>${esc(x.referencia)}</dd>` : ''}<dt>Concepto</dt><dd>${esc(x.concepto)}</dd><dt>Total</dt><dd><b>${fmtMoney(x.total)}</b> · SON: ${esc(montoEnLetras(x.total))}</dd></dl>
    <h2>Detalle</h2><table><thead><tr><th>Concepto</th><th class="n">Valor</th></tr></thead><tbody>${filas}<tr><td><b>TOTAL</b></td><td class="n"><b>${fmtMoney(x.total)}</b></td></tr></tbody></table>
    ${asientoHtml}
    <div class="f"><div>Elaborado por<br>${esc(x.usuario)}</div><div>Revisado</div><div>${x.tipo === 'EGRESO' ? 'Recibí conforme' : 'Autorizado'}</div></div>
  </body></html>`
  const w = window.open('', '_blank')
  if (!w) { toast.error('El navegador bloqueó la ventana de impresión. Permita las ventanas emergentes para este sitio.'); return }
  w.document.write(html)
  w.document.close()
  w.focus()
  w.print()
}
</script>

<template>
  <p v-if="!c" class="text-muted">Cargando…</p>
  <div v-else class="mx-auto flex max-w-3xl flex-col gap-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div class="flex flex-wrap items-center gap-3">
        <button type="button" class="btn-ghost h-10 px-3" @click="router.push(listaRuta)">← Volver</button>
        <h1 class="text-xl font-bold">{{ TIPOS[c.tipo].nombre }} <span class="num">{{ c.numero }}</span></h1>
        <span class="badge" :class="ESTADOS[c.estado][1]">{{ ESTADOS[c.estado][0] }}</span>
      </div>
      <div class="flex gap-2">
        <button v-if="c.cheque?.estado === 'EMITIDO'" type="button" class="btn-outline" @click="imprimirCheques([c.cheque.id], toast)"><Icon name="factura" :size="16" /> Imprimir cheque</button>
        <button data-atajo="imprimir" type="button" class="btn-outline" @click="imprimir"><Icon name="factura" :size="16" /> Imprimir</button>
        <button v-if="pendiente && !c.lote" type="button" class="btn-primary" @click="pago = pago ? null : { fecha: hoy, referencia: c.referencia ?? '' }">Registrar pago</button>
        <button v-if="pagado" type="button" class="btn-outline" @click="generarCodigo">Generar código de baja</button>
        <button v-if="pagado" type="button" class="btn-outline text-bad-ink" @click="baja = baja ? null : { codigo: '', motivo: '' }">Anular con código…</button>
        <button v-if="c.estado === 'REGISTRADO' || (pendiente && c.lote?.estado !== 'PAGADO')" type="button" class="btn-outline text-bad-ink" @click="anular">Anular</button>
      </div>
    </div>

    <p v-if="c.estado === 'ANULADO'" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm text-bad-ink" role="status"><b>Anulado</b> · {{ c.motivo_anulacion }} · {{ fmtDateTime(c.anulado_at) }} · {{ c.anulado_por_nombre }}</p>

    <p v-if="pendiente && c.lote" class="rounded-ctl bg-warn-tint px-4 py-3 text-sm text-warn-ink" role="status">Este egreso está en el pago grupal <RouterLink :to="`/contabilidad/pagos-grupales/${c.lote.id}`" class="num font-semibold underline">{{ c.lote.numero }}</RouterLink>: se pagará al confirmar el lote.</p>
    <p v-else-if="pendiente" class="rounded-ctl bg-warn-tint px-4 py-3 text-sm text-warn-ink" role="status">Pendiente de pago: las cuentas por pagar están reservadas, pero todavía no se rebajan ni se genera el asiento. Regístrelo como pagado o inclúyalo en un <RouterLink to="/contabilidad/pagos-grupales/nuevo" class="font-semibold underline">pago grupal</RouterLink>.</p>

    <form v-if="pago" class="card flex flex-wrap items-end gap-3 p-4" @submit.prevent="pagar">
      <div><label for="pg-f" class="label">Fecha del pago</label><input id="pg-f" v-model="pago.fecha" type="date" :max="hoy" class="input" /></div>
      <div class="min-w-[200px] flex-1"><label for="pg-r" class="label">N.º de cheque o transferencia <span class="font-normal text-muted">(opcional)</span></label><input id="pg-r" v-model="pago.referencia" class="input num" maxlength="100" /></div>
      <button type="submit" class="btn-primary">Confirmar pago</button><button type="button" class="btn-ghost" @click="pago = null">Cancelar</button>
    </form>

    <div v-if="generado" class="card border-2 border-brand p-4 text-center" role="status">
      <p class="text-sm text-muted">Código de baja de {{ c.numero }} (se muestra una sola vez)</p>
      <p class="num my-2 text-3xl font-bold tracking-[0.2em]">{{ generado.codigo }}</p>
      <p class="text-xs text-muted">Vence el {{ fmtDateTime(generado.expira_at) }}. Entréguelo a otro usuario con acceso a tesorería: usted no puede usarlo.</p>
      <button type="button" class="btn-ghost mt-2" @click="generado = null">Ocultar</button>
    </div>
    <p v-else-if="pagado && c.codigo_baja" class="rounded-ctl bg-canvas px-4 py-3 text-sm text-ink-2" role="status">Hay un código de baja vigente generado por <b>{{ c.codigo_baja.generado_por_nombre }}</b> ({{ fmtDateTime(c.codigo_baja.generado_at) }}), válido hasta {{ fmtDateTime(c.codigo_baja.expira_at) }}.</p>

    <form v-if="baja" class="card flex flex-col gap-3 p-4" @submit.prevent="anularPagado">
      <p class="text-sm text-bad-ink"><b>Anular un egreso pagado:</b> se anulan los pagos a proveedores y se reversa el asiento{{ c.lote ? ` (también se rehace el del pago grupal ${c.lote.numero})` : '' }}. Necesita el código de baja que le entregue otro usuario.</p>
      <div class="grid gap-3 sm:grid-cols-[200px_1fr]">
        <div><label for="bj-c" class="label">Código de baja</label><input id="bj-c" v-model="baja.codigo" class="input num uppercase" maxlength="12" autocomplete="off" /></div>
        <div><label for="bj-m" class="label">Motivo</label><input id="bj-m" v-model="baja.motivo" class="input" maxlength="300" /></div>
      </div>
      <div class="flex gap-2"><button type="submit" class="btn-primary" :disabled="!baja.codigo || !baja.motivo.trim()">Anular egreso</button><button type="button" class="btn-ghost" @click="baja = null">Cancelar</button></div>
    </form>

    <section class="card p-4 sm:p-5">
      <dl class="grid gap-3 text-sm sm:grid-cols-2">
        <div><dt class="text-muted">Fecha de emisión</dt><dd class="num font-medium">{{ c.fecha }}</dd></div>
        <div v-if="c.fecha_pago"><dt class="text-muted">Fecha de pago</dt><dd class="num font-medium">{{ c.fecha_pago }}<span v-if="c.pagado_por_nombre" class="font-sans text-xs text-muted"> · {{ c.pagado_por_nombre }}</span></dd></div>
        <div v-if="c.lote"><dt class="text-muted">Pago grupal</dt><dd><RouterLink :to="`/contabilidad/pagos-grupales/${c.lote.id}`" class="num text-brand underline">{{ c.lote.numero }}</RouterLink></dd></div>
        <div><dt class="text-muted">Cuenta</dt><dd class="font-medium">{{ c.cuenta_bancaria || 'Caja (efectivo)' }}</dd></div>
        <div v-if="c.beneficiario"><dt class="text-muted">{{ quienEtiqueta }}</dt><dd class="font-medium">{{ c.beneficiario }}</dd></div>
        <div v-if="c.forma_pago"><dt class="text-muted">Forma de pago</dt><dd>{{ c.forma_pago }}</dd></div>
        <div v-if="c.referencia"><dt class="text-muted">Referencia</dt><dd class="num">{{ c.referencia }}</dd></div>
        <div class="sm:col-span-2"><dt class="text-muted">Concepto</dt><dd class="break-words">{{ c.concepto }}</dd></div>
        <div><dt class="text-muted">Registrado por</dt><dd>{{ c.usuario }} · {{ fmtDateTime(c.created_at) }}</dd></div>
        <div v-if="c.asiento"><dt class="text-muted">Asiento contable</dt><dd><RouterLink :to="`/contabilidad/asientos/${c.asiento.id}`" class="num text-brand underline">{{ c.asiento.numero }}</RouterLink></dd></div>
      </dl>
      <div class="mt-4 overflow-x-auto">
        <table class="w-full border-collapse text-sm">
          <thead class="bg-canvas"><tr><th class="th">Detalle</th><th class="th text-right">Valor</th></tr></thead>
          <tbody>
            <tr v-for="l in c.lineas" :key="l.id"><td class="td">
              <template v-if="l.transaccion_id">Cuenta por pagar <b class="num">{{ l.cxp_numero }}</b><span v-if="l.cxp_factura" class="num text-xs text-muted"> · factura {{ l.cxp_factura }}</span></template>
              <template v-else><span class="num text-xs text-muted">{{ l.cuenta_codigo }}</span> {{ l.cuenta_nombre }}</template>
              <div v-if="l.detalle" class="text-xs text-muted">{{ l.detalle }}</div>
            </td><td class="td num text-right">{{ fmtMoney(l.monto) }}</td></tr>
            <tr class="bg-canvas font-semibold"><td class="td">Total</td><td class="td num text-right">{{ fmtMoney(c.total) }}</td></tr>
          </tbody>
        </table>
      </div>
    </section>

    <section v-if="c.asiento?.lineas?.length" class="card p-5">
      <h2 class="mb-1 text-center text-sm font-semibold uppercase">Asiento contable N.º
        <RouterLink :to="`/contabilidad/asientos/${c.asiento.id}`" class="num text-brand underline">{{ c.asiento.numero }}</RouterLink>
      </h2>
      <p v-if="c.asiento_compartido" class="mb-2 text-center text-xs text-muted">Asiento del pago grupal {{ c.lote?.numero }} (incluye los demás egresos del lote).</p>
      <div class="overflow-x-auto">
        <table class="w-full border-collapse text-sm">
          <thead class="bg-canvas"><tr><th class="th">Formato</th><th class="th">Detalle</th><th class="th text-right">Debe</th><th class="th text-right">Haber</th></tr></thead>
          <tbody>
            <tr v-for="(l, i) in c.asiento.lineas" :key="i">
              <td class="td num text-xs">{{ l.codigo }}</td><td class="td">{{ l.nombre }}<span v-if="l.detalle" class="block text-xs text-muted">{{ l.detalle }}</span></td>
              <td class="td num text-right">{{ Number(l.debe) ? fmtMoney(l.debe) : '' }}</td><td class="td num text-right">{{ Number(l.haber) ? fmtMoney(l.haber) : '' }}</td>
            </tr>
            <tr class="bg-canvas font-semibold"><td class="td" colspan="2"></td>
              <td class="td num text-right">{{ fmtMoney(c.asiento.lineas.reduce((a, l) => a + Number(l.debe), 0)) }}</td>
              <td class="td num text-right">{{ fmtMoney(c.asiento.lineas.reduce((a, l) => a + Number(l.haber), 0)) }}</td></tr>
          </tbody>
        </table>
      </div>
    </section>
  </div>
</template>
