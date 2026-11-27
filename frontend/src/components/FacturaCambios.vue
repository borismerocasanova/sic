<script setup>
import { fmtDateTime, fmtMoney } from '../lib/format'

/** Detalle de una factura anulada (los datos que tenía) o editada (lo que cambió en cada edición). Recibe la respuesta de /ventas/reportes/anulaciones/{id}. */
defineProps({ d: { type: Object, required: true } })

const n = (v) => Number(v)
const cant = (v) => String(Number(v))
const etiqueta = { campo: ['Cambio', 'bg-canvas text-ink-2'], producto_agregado: ['Producto agregado', 'bg-ok-tint text-ok-ink'], producto_quitado: ['Producto quitado', 'bg-bad-tint text-bad-ink'], producto_modificado: ['Producto modificado', 'bg-warn-tint text-warn-ink'], pago_agregado: ['Pago agregado', 'bg-ok-tint text-ok-ink'], pago_quitado: ['Pago quitado', 'bg-bad-tint text-bad-ink'], pago_modificado: ['Pago modificado', 'bg-warn-tint text-warn-ink'] }
const valorCampo = (c, v) => (v === null || v === undefined || v === '' ? '—' : c.dinero ? fmtMoney(v) : v)
const cambia = (c, k) => c.campos?.includes(k)
</script>

<template>
  <div class="mt-3 flex min-w-0 flex-col gap-4 rounded-ctl border border-line bg-canvas/40 p-3 text-sm sm:p-4">
    <!-- Anulada: los datos que tenía -->
    <section v-if="d.factura">
      <h3 class="text-xs font-semibold uppercase tracking-wider text-muted">Datos de la factura anulada</h3>
      <p class="mt-1 text-bad-ink"><b>Motivo:</b> {{ d.anulacion.motivo || 'sin motivo' }} · {{ fmtDateTime(d.anulacion.fecha) }} · {{ d.anulacion.por || '—' }}</p>
      <dl class="mt-2 grid gap-x-6 gap-y-1 sm:grid-cols-2">
        <div><dt class="inline text-muted">Cliente: </dt><dd class="inline">{{ d.factura.cliente }} <span class="num text-xs text-muted">{{ d.factura.identificacion }}</span></dd></div>
        <div><dt class="inline text-muted">Vendedor: </dt><dd class="inline">{{ d.factura.vendedor || '—' }}</dd></div>
        <div><dt class="inline text-muted">Cajero: </dt><dd class="inline">{{ d.factura.cajero }}</dd></div>
        <div v-if="d.factura.orden_compra"><dt class="inline text-muted">Orden de compra: </dt><dd class="inline">{{ d.factura.orden_compra }}</dd></div>
        <div v-if="d.factura.observaciones" class="sm:col-span-2"><dt class="inline text-muted">Observaciones: </dt><dd class="inline">{{ d.factura.observaciones }}</dd></div>
      </dl>
      <ul class="mt-2 divide-y divide-line rounded-ctl border border-line bg-surface">
        <li v-for="(l, i) in d.factura.detalles" :key="i" class="flex flex-wrap items-center justify-between gap-x-3 px-3 py-2">
          <span class="min-w-0 flex-1 basis-48 break-words"><span class="num text-xs text-muted">{{ l.codigo }}</span> {{ l.descripcion }}</span>
          <span class="num text-xs text-muted">{{ cant(l.cantidad) }} × {{ fmtMoney(l.precio_unitario) }}<template v-if="n(l.descuento_pct) > 0"> · desc. {{ n(l.descuento_pct) }}%</template></span>
          <span class="num w-24 text-right font-medium">{{ fmtMoney(l.total) }}</span>
        </li>
      </ul>
      <p class="mt-2 text-right"><span class="text-muted">Subtotal {{ fmtMoney(d.factura.subtotal_con_iva) }} · Desc. {{ fmtMoney(d.factura.descuento_con_iva) }} · IVA incluido {{ fmtMoney(d.factura.total_iva) }} ·</span> <b class="num">Total {{ fmtMoney(d.factura.importe_total) }}</b></p>
      <p class="mt-1"><span class="text-muted">Pagos:</span> <span v-for="(p, i) in d.factura.pagos" :key="i">{{ i ? ' · ' : '' }}{{ p.forma }}{{ p.credito ? ' (crédito)' : '' }} <b class="num">{{ fmtMoney(p.total) }}</b></span><template v-if="!d.factura.pagos.length"> —</template></p>
    </section>

    <!-- Editada: qué cambió en cada edición -->
    <section v-for="(e, ei) in d.ediciones" :key="ei">
      <h3 class="text-xs font-semibold uppercase tracking-wider text-muted">{{ d.ediciones.length > 1 ? `Edición ${d.ediciones.length - ei}` : 'Edición' }} · {{ fmtDateTime(e.fecha) }} · {{ e.por || '—' }}</h3>
      <p class="mt-1"><b>Motivo:</b> {{ e.motivo }}</p>
      <p v-if="!e.cambios.length" class="mt-2 text-muted">Se guardó sin cambios en los datos de la factura.</p>
      <ul v-else class="mt-2 flex flex-col gap-2">
        <li v-for="(c, i) in e.cambios" :key="i" class="rounded-ctl border border-line bg-surface p-2.5">
          <div class="flex flex-wrap items-center gap-2"><span class="badge" :class="etiqueta[c.tipo][1]">{{ etiqueta[c.tipo][0] }}</span><b class="min-w-0 break-words">{{ c.titulo }}</b></div>

          <p v-if="c.tipo === 'campo'" class="mt-1"><s class="text-muted">{{ valorCampo(c, c.antes) }}</s> → <b>{{ valorCampo(c, c.despues) }}</b></p>

          <template v-else-if="c.tipo.startsWith('producto')">
            <div class="mt-1 grid gap-x-4 gap-y-0.5 sm:grid-cols-2">
              <p v-if="c.antes" class="num text-xs"><span class="font-sans text-muted">Antes:</span> <span :class="cambia(c, 'cantidad') ? 'font-bold text-bad-ink' : ''">{{ cant(c.antes.cantidad) }} u.</span> × <span :class="cambia(c, 'precio_unitario') ? 'font-bold text-bad-ink' : ''">{{ fmtMoney(c.antes.precio_unitario) }}</span> · desc. <span :class="cambia(c, 'descuento_pct') ? 'font-bold text-bad-ink' : ''">{{ n(c.antes.descuento_pct) }}%</span> · <span :class="cambia(c, 'total') ? 'font-bold text-bad-ink' : ''">{{ fmtMoney(c.antes.total) }}</span></p>
              <p v-if="c.despues" class="num text-xs"><span class="font-sans text-muted">Después:</span> <span :class="cambia(c, 'cantidad') ? 'font-bold text-ok-ink' : ''">{{ cant(c.despues.cantidad) }} u.</span> × <span :class="cambia(c, 'precio_unitario') ? 'font-bold text-ok-ink' : ''">{{ fmtMoney(c.despues.precio_unitario) }}</span> · desc. <span :class="cambia(c, 'descuento_pct') ? 'font-bold text-ok-ink' : ''">{{ n(c.despues.descuento_pct) }}%</span> · <span :class="cambia(c, 'total') ? 'font-bold text-ok-ink' : ''">{{ fmtMoney(c.despues.total) }}</span></p>
            </div>
          </template>

          <p v-else class="num mt-1 text-xs">
            <template v-if="c.antes"><span class="font-sans text-muted">Antes:</span> {{ fmtMoney(c.antes.total) }}{{ c.antes.credito ? ' (crédito)' : '' }}</template>
            <template v-if="c.antes && c.despues"> → </template>
            <template v-if="c.despues"><span class="font-sans text-muted">Después:</span> <b>{{ fmtMoney(c.despues.total) }}</b>{{ c.despues.credito ? ' (crédito)' : '' }}</template>
          </p>
        </li>
      </ul>
    </section>
  </div>
</template>
