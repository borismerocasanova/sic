<script setup>
import { alCambiarForma, hoy, nuevoPago } from '../lib/pagos'

/** Lista editable de pagos (forma, monto y, según la forma, documento bancario o datos de tarjeta). */
const props = defineProps({
  pagos: { type: Array, required: true },
  cat: { type: Object, required: true },
  unico: { type: Boolean, default: false }, // un solo pago (abonos): sin agregar ni quitar
  sinComprobante: { type: Boolean, default: false }, // oculta la imagen del comprobante (cuando el destino no la guarda)
  prefijo: { type: String, default: 'pg' },
})
const agregar = () => props.pagos.push(nuevoPago(props.cat))
const elegirArchivo = (p, ev) => { p.doc.archivo = ev.target.files[0] ?? null }
</script>

<template>
  <ul class="divide-y divide-line rounded-ctl border border-line text-sm">
    <li v-for="(p, i) in pagos" :key="i" class="space-y-3 px-4 py-3">
      <div class="flex flex-wrap items-end gap-3">
        <div class="min-w-[180px] flex-1"><label :for="`${prefijo}-f${i}`" class="label">Forma de pago</label>
          <select :id="`${prefijo}-f${i}`" v-model="p.codigo" class="input" @change="alCambiarForma(p, cat)"><option v-for="f in cat.formas_pago" :key="f.codigo" :value="f.codigo">{{ f.nombre }}</option></select></div>
        <div class="w-36"><label :for="`${prefijo}-m${i}`" class="label">Monto</label><input :id="`${prefijo}-m${i}`" v-model="p.monto" type="number" min="0" step="0.01" class="input num text-right" /></div>
        <button v-if="!unico && pagos.length > 1" type="button" class="btn-ghost h-10 px-3 text-bad-ink" @click="pagos.splice(i, 1)">Quitar</button>
      </div>
      <div v-if="p.tarjeta" class="grid gap-3 sm:grid-cols-4">
        <div><label :for="`${prefijo}-tt${i}`" class="label">Marca de tarjeta</label><select :id="`${prefijo}-tt${i}`" v-model="p.tarjeta.tipo" class="input"><option value="">Seleccione…</option><option v-for="t in cat.tipos_tarjeta" :key="t" :value="t">{{ t }}</option></select></div>
        <div><label :for="`${prefijo}-tv${i}`" class="label">Voucher</label><input :id="`${prefijo}-tv${i}`" v-model="p.tarjeta.voucher" class="input num" maxlength="40" /></div>
        <div><label :for="`${prefijo}-tl${i}`" class="label">Lote</label><input :id="`${prefijo}-tl${i}`" v-model="p.tarjeta.lote" class="input num" maxlength="20" /></div>
        <div><label :for="`${prefijo}-tb${i}`" class="label">Banco emisor</label><select :id="`${prefijo}-tb${i}`" v-model="p.tarjeta.banco_id" class="input"><option value="">Seleccione…</option><option v-for="e in cat.entidades_financieras" :key="e.id" :value="e.id">{{ e.nombre }}</option></select></div>
      </div>
      <div v-if="p.doc" class="grid gap-3 sm:grid-cols-2">
        <div v-if="p.codigo !== 'CH'"><label :for="`${prefijo}-dt${i}`" class="label">Tipo de documento</label><select :id="`${prefijo}-dt${i}`" v-model="p.doc.tipo" class="input"><option value="TRANSFERENCIA">Transferencia</option><option value="DEPOSITO">Depósito</option></select></div>
        <div><label :for="`${prefijo}-dn${i}`" class="label">N° de {{ p.doc.tipo === 'CHEQUE' ? 'cheque' : 'documento' }}</label><input :id="`${prefijo}-dn${i}`" v-model="p.doc.numero" class="input num" maxlength="40" autocomplete="off" /></div>
        <div><label :for="`${prefijo}-df${i}`" class="label">Fecha del documento</label><input :id="`${prefijo}-df${i}`" v-model="p.doc.fecha" type="date" :max="p.doc.tipo === 'CHEQUE' ? undefined : hoy()" class="input" /></div>
        <div><label :for="`${prefijo}-de${i}`" class="label">{{ p.doc.tipo === 'CHEQUE' ? 'Banco emisor' : 'Entidad de origen' }}</label><select :id="`${prefijo}-de${i}`" v-model="p.doc.entidad_origen_id" class="input"><option value="">Seleccione…</option><option v-for="e in cat.entidades_financieras" :key="e.id" :value="e.id">{{ e.nombre }}</option></select></div>
        <div v-if="p.codigo !== 'CH'"><label :for="`${prefijo}-dc${i}`" class="label">Cuenta de la empresa</label><select :id="`${prefijo}-dc${i}`" v-model="p.doc.cuenta_empresa_id" class="input"><option value="">Seleccione…</option><option v-for="c in cat.cuentas_empresa" :key="c.id" :value="c.id">{{ c.entidad }} · {{ c.numero }}</option></select></div>
        <div v-if="unico && !sinComprobante"><label :for="`${prefijo}-da${i}`" class="label">Imagen del comprobante <span class="font-normal text-muted">(opcional)</span></label><input :id="`${prefijo}-da${i}`" type="file" accept="image/jpeg,image/png,image/webp,application/pdf" class="input h-auto py-2 text-xs" @change="elegirArchivo(p, $event)" /></div>
      </div>
    </li>
  </ul>
  <button v-if="!unico" type="button" class="btn-outline mt-2 h-9 px-3" @click="agregar">Agregar pago</button>
</template>
