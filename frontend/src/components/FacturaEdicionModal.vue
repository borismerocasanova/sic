<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import AjustePrecioModal from './AjustePrecioModal.vue'
import ClienteSelector from './ClienteSelector.vue'
import Icon from './Icon.vue'
import ModalDialog from './ModalDialog.vue'
import { api, errorMessage } from '../lib/api'
import { fmtMoney, r2 } from '../lib/format'
import { calcularTotales, repartirTotal } from '../lib/totales'
import { useToast } from '../stores/toast'

/**
 * Edición de una factura que el SRI aún no autorizó (solo administrador). Conserva el número y la fecha; al guardar se
 * recalculan stock, pagos y XML, y se genera una nueva clave de acceso.
 */
const props = defineProps({ venta: { type: Object, required: true } })
const emit = defineEmits(['close', 'guardada'])
const toast = useToast()

const cat = ref({ formas_pago: [], entidades_financieras: [], cuentas_empresa: [], tipos_tarjeta: [], exigir_cliente: true })
const v = props.venta
const cliente = ref({ id: v.cliente_id, razon_social: v.cliente, identificacion: v.identificacion })
const eligiendoCliente = ref(false)
const observaciones = ref(v.observaciones ?? '')
const ordenCompra = ref(v.orden_compra_numero ?? '')
const motivo = ref('')
const error = ref('')
const enviando = ref(false)

// Líneas: precio de lista, precio mínimo y PVP (todo con IVA, por unidad). Sin cambios, se conserva el PVP original exacto.
const controlaMinimo = computed(() => cat.value.controlar_descuento_maximo !== false)
const conIva = (sinIva, t) => r2(Number(sinIva) * (1 + Number(t) / 100))
const lineas = ref(v.detalles.map((d) => {
  const cantidad = Number(d.cantidad)
  const tarifa = Number(d.tarifa)
  const pvp = (Number(d.base_imponible) + Number(d.valor_iva)) / cantidad
  const lista = conIva(d.precio_unitario, tarifa)
  return {
    producto_id: d.producto_id, codigo: d.codigo, descripcion: d.descripcion,
    producto: { tarifa, precio: Number(d.precio_unitario) },
    cantidad, pvp, lista, minimo: lista, original: { cantidad, pvp }, precio_fijo: Number(d.precio_unitario),
  }
}))
const pct = (l) => (l.lista > 0 ? Math.max(0, (1 - Number(l.pvp) / l.lista) * 100) : 0)
const bajoMinimo = (l) => controlaMinimo.value && pct(l) > 0.004 && Number(l.pvp) < l.minimo - 0.004
const paraTotales = (l) => ({ producto: l.producto, cantidad: Number(l.cantidad) || 0, precio: l.precio_fijo ?? l.producto.precio, pvp: Number(l.pvp) })
const totales = computed(() => calcularTotales(lineas.value.map(paraTotales)))
const totalLista = computed(() => r2(lineas.value.reduce((s, l) => s + r2((Number(l.cantidad) || 0) * l.lista), 0)))
const totalMinimo = computed(() => (controlaMinimo.value ? r2(lineas.value.reduce((s, l) => s + r2((Number(l.cantidad) || 0) * l.minimo), 0)) : 0))

// Ajuste de precio por producto y descuento sobre el total (mismo control que proformas y punto de venta)
const lineaAjuste = ref(null)
const ajusteTotal = ref(false)
function aplicarTotal(deseado) {
  const r = repartirTotal(lineas.value.map((l) => ({ cantidad: Number(l.cantidad) || 0, lista: l.lista, minimo: l.minimo })), Number(deseado), controlaMinimo.value)
  lineas.value.forEach((l, i) => { l.pvp = Number(r.pvps[i]) })
  ajusteTotal.value = false
  if (r.pct > 0 && Math.abs(r.total - Number(deseado)) > 0.004) toast.error(`No se puede cuadrar exactamente ${fmtMoney(deseado)} con esos precios y cantidades (el precio por unidad es en centavos). Quedó en ${fmtMoney(r.total)}.`)
  else toast.ok(r.pct > 0 ? `Descuento de ${r.pct.toFixed(2)}% aplicado a ${lineas.value.length} producto(s). Total: ${fmtMoney(r.total)}.` : 'Descuentos quitados.')
}

// Búsqueda de productos para agregar
const qProd = ref('')
const resultados = ref([])
let t
watch(qProd, () => {
  clearTimeout(t)
  t = setTimeout(async () => {
    resultados.value = qProd.value.trim().length < 2 ? [] : (await api.get('/productos', { params: { q: qProd.value.trim(), limit: 6 } })).data.items
  }, 250)
})
function agregar(p) {
  const existente = lineas.value.find((l) => l.producto_id === p.id)
  if (existente) existente.cantidad = Number(existente.cantidad) + 1
  else {
    const lista = conIva(p.precio, p.tarifa)
    lineas.value.push({ producto_id: p.id, codigo: p.codigo, descripcion: p.nombre, producto: { tarifa: Number(p.tarifa), precio: Number(p.precio) }, cantidad: 1, pvp: lista, lista, minimo: conIva(p.precio_minimo_efectivo ?? p.precio, p.tarifa), original: null, precio_fijo: null })
  }
  qProd.value = ''
  resultados.value = []
}
const quitar = (i) => lineas.value.splice(i, 1)

// Pagos: se parte de los originales (con su documento / tarjeta y el comprobante adjunto)
const forma = (codigo) => cat.value.formas_pago.find((f) => f.codigo === codigo)
const hoy = () => new Date().toLocaleDateString('en-CA')
const requiereDoc = (p) => !p.credito && forma(p.codigo)?.requiere_documento == 1
const esTarjeta = (p) => !p.credito && forma(p.codigo)?.es_tarjeta == 1
const tarjetaObligatoria = (p) => forma(p.codigo)?.tarjeta_datos_obligatorios == 1
const pagos = ref(v.pagos.map((p) => ({
  codigo: p.forma_pago_codigo, monto: String(Number(p.total).toFixed(2)), credito: p.credito == 1, conservar: p.tiene_comprobante == 1 ? p.id : null,
  doc: p.numero_documento ? { tipo: p.tipo_documento, numero: p.numero_documento, fecha: p.fecha_documento, entidad_origen_id: p.entidad_origen_id ?? '', cuenta_empresa_id: p.cuenta_empresa_id ?? '' } : null,
  tarjeta: p.tarjeta_tipo ? { tipo: p.tarjeta_tipo, voucher: p.numero_voucher ?? '', lote: p.tarjeta_lote ?? '', banco_id: p.banco_tarjeta_id ?? '' } : null,
})))
function alCambiarForma(p) {
  p.doc = requiereDoc(p) ? (p.doc ?? { tipo: p.codigo === 'CH' ? 'CHEQUE' : 'TRANSFERENCIA', numero: '', fecha: hoy(), entidad_origen_id: '', cuenta_empresa_id: cat.value.cuentas_empresa.length === 1 ? cat.value.cuentas_empresa[0].id : '' }) : null
  p.tarjeta = esTarjeta(p) ? (p.tarjeta ?? { tipo: '', voucher: '', lote: '', banco_id: '' }) : null
  if (p.doc) p.doc.tipo = p.codigo === 'CH' ? 'CHEQUE' : p.doc.tipo === 'CHEQUE' ? 'TRANSFERENCIA' : p.doc.tipo
  if (!p.doc) p.conservar = null
}
function agregarPago() {
  const p = { codigo: '01', monto: Math.max(0, faltante.value).toFixed(2), credito: false, conservar: null, doc: null, tarjeta: null }
  pagos.value.push(p)
}
const quitarPago = (i) => pagos.value.splice(i, 1)
const pagado = computed(() => r2(pagos.value.reduce((s, p) => s + (Number(p.monto) || 0), 0)))
const faltante = computed(() => r2(totales.value.total - pagado.value))
// Con un único pago (sin crédito) el monto acompaña al total para no tener que reescribirlo
watch(() => totales.value.total, (nuevo) => {
  if (pagos.value.length === 1 && !pagos.value[0].credito) pagos.value[0].monto = nuevo.toFixed(2)
})
const docOk = (p) => (!requiereDoc(p) || (p.doc.numero.trim().length >= 3 && p.doc.fecha && p.doc.entidad_origen_id && (p.codigo === 'CH' || p.doc.cuenta_empresa_id)))
const tarjetaOk = (p) => !esTarjeta(p) || (!!p.tarjeta.tipo && (!tarjetaObligatoria(p) || (p.tarjeta.voucher.trim() && p.tarjeta.lote.trim() && p.tarjeta.banco_id)))
const lineasOk = computed(() => lineas.value.length > 0 && lineas.value.every((l) => Number(l.cantidad) > 0 && Number(l.pvp) > 0 && !bajoMinimo(l)))
const listo = computed(() => lineasOk.value && motivo.value.trim().length >= 5 && faltante.value <= 0.004 && pagos.value.every((p) => !(Number(p.monto) > 0) || (docOk(p) && tarjetaOk(p))) && /^[A-Za-z0-9]{0,20}$/.test(ordenCompra.value))
const sobra = computed(() => Math.max(0, -faltante.value))

async function guardar() {
  error.value = ''
  enviando.value = true
  try {
    const { data } = await api.post(`/ventas/${v.id}/editar`, {
      cliente_id: cliente.value.id,
      motivo_edicion: motivo.value.trim(),
      observaciones: observaciones.value.trim(),
      orden_compra: ordenCompra.value.trim(),
      items: lineas.value.map((l) => ({
        producto_id: l.producto_id, cantidad: Number(l.cantidad),
        precio_override: l.precio_fijo ?? l.producto.precio, // precio de lista sin IVA
        descuento_pct: Number(pct(l).toFixed(4)),
        pvp: Number(Number(l.pvp).toFixed(6)), // precio final con IVA por unidad
      
      })),
      pagos: pagos.value.filter((p) => Number(p.monto) > 0).map((p) => (p.credito
        ? { forma_pago_codigo: '20', total: Number(p.monto), credito: true }
        : {
          forma_pago_codigo: p.codigo, total: Number(p.monto),
          documento: requiereDoc(p) ? { tipo: p.doc.tipo, numero: p.doc.numero.trim(), fecha: p.doc.fecha, entidad_origen_id: p.doc.entidad_origen_id, cuenta_empresa_id: p.codigo === 'CH' ? undefined : p.doc.cuenta_empresa_id } : undefined,
          tarjeta: esTarjeta(p) ? { tipo: p.tarjeta.tipo, voucher: p.tarjeta.voucher.trim() || undefined, lote: p.tarjeta.lote.trim() || undefined, banco_id: p.tarjeta.banco_id || undefined } : undefined,
          conservar_comprobante_de: p.conservar || undefined,
        })),
    })
    toast.ok(`Factura ${data.numero} actualizada. Tiene una nueva clave de acceso y quedó pendiente de enviar al SRI.`)
    emit('guardada', data)
  } catch (e) { error.value = errorMessage(e) } finally { enviando.value = false }
}

onMounted(async () => {
  cat.value = (await api.get('/catalogos')).data
  // Precio mínimo vigente de los productos de la factura (para validar los descuentos)
  try {
    const ids = lineas.value.map((l) => l.producto_id).join(',')
    const r = (await api.get('/productos', { params: { ids, limit: 200, activos: 0 } })).data.items
    for (const l of lineas.value) {
      const p = r.find((x) => x.id === l.producto_id)
      if (p) l.minimo = conIva(p.precio_minimo_efectivo ?? p.precio, p.tarifa)
    }
  } catch { for (const l of lineas.value) l.minimo = 0 /* sin mínimo conocido: el servidor valida igualmente */ }
})
</script>

<template>
  <ModalDialog :title="`Editar factura ${venta.numero}`" width="920px" @close="emit('close')">
    <p class="rounded-ctl bg-warn-tint px-4 py-3 text-sm font-medium text-warn-ink">
      Se conserva el número y la fecha de emisión. Al guardar se corrige el stock, se regeneran el XML y la clave de acceso, y la factura vuelve a quedar pendiente de enviar al SRI. Queda registrada la edición con su motivo.
    </p>

    <div class="mt-4 grid gap-3 sm:grid-cols-2">
      <div>
        <span class="label">Cliente</span>
        <div class="flex items-center gap-2 rounded-ctl border border-line px-3 py-2 text-sm">
          <span class="min-w-0 flex-1 break-words"><b>{{ cliente.razon_social }}</b> <span class="num text-xs text-muted">{{ cliente.identificacion }}</span></span>
          <button type="button" class="cursor-pointer text-xs font-semibold text-brand-deep" @click="eligiendoCliente = true">Cambiar</button>
        </div>
      </div>
      <div><label for="fe-oc" class="label">N° orden de compra del cliente</label><input id="fe-oc" v-model="ordenCompra" class="input num" maxlength="20" autocomplete="off" /></div>
      <div class="sm:col-span-2"><label for="fe-ob" class="label">Observaciones</label><input id="fe-ob" v-model="observaciones" class="input" maxlength="300" autocomplete="off" /></div>
    </div>

    <h3 class="mt-5 text-sm font-semibold">Productos</h3>
    <div class="relative mt-2">
      <label for="fe-bp" class="sr-only">Agregar producto</label>
      <input id="fe-bp" v-model="qProd" class="input h-10" placeholder="Agregar producto: buscar por nombre o código…" autocomplete="off" />
      <ul v-if="resultados.length" class="card absolute left-0 right-0 top-full z-20 mt-1 max-h-60 overflow-y-auto p-1 shadow-xl" role="listbox">
        <li v-for="p in resultados" :key="p.id"><button type="button" class="flex w-full cursor-pointer items-center justify-between gap-3 rounded-lg px-3 py-2 text-left hover:bg-brand-tint" @click="agregar(p)"><span class="min-w-0"><span class="block break-words text-sm font-medium">{{ p.nombre }}</span><span class="num text-xs text-muted">{{ p.codigo }}</span></span><span class="num text-sm">{{ fmtMoney(Number(p.precio) * (1 + Number(p.tarifa) / 100)) }}</span></button></li>
      </ul>
    </div>
    <div class="mt-2 overflow-x-auto">
      <table class="w-full min-w-[760px] border-collapse text-sm">
        <thead class="bg-canvas"><tr><th class="th">Descripción</th><th class="th text-right">Cantidad</th><th class="th text-right">Precio de lista</th><th class="th text-right">Descuento</th><th class="th text-right">PVP</th><th class="th text-right">Total</th><th class="th"><span class="sr-only">Acciones</span></th></tr></thead>
        <tbody>
          <tr v-for="(l, i) in lineas" :key="l.producto_id">
            <td class="td"><div class="flex items-start gap-1"><span class="min-w-0 flex-1"><span class="num text-xs text-muted">{{ l.codigo }}</span> {{ l.descripcion }}</span><button type="button" class="mt-0.5 grid size-7 shrink-0 cursor-pointer place-items-center rounded-md text-muted opacity-60 transition-opacity hover:bg-canvas hover:opacity-100 focus-visible:opacity-100" aria-label="Ajustar precio" title="Ajustar precio o descuento" @click="lineaAjuste = l"><Icon name="tag" :size="15" /></button></div><p v-if="bajoMinimo(l)" class="text-xs font-medium text-bad-ink" role="alert">Precio por debajo del mínimo permitido ({{ fmtMoney(l.minimo) }}).</p></td>
            <td class="td text-right"><input v-model.number="l.cantidad" type="number" min="0.0001" step="any" class="input num h-9 w-24 text-right" :aria-label="`Cantidad de ${l.descripcion}`" /></td>
            <td class="td num text-right">{{ fmtMoney(l.lista) }}</td>
            <td class="td num text-right"><template v-if="pct(l) >= 0.005"><span class="font-medium text-brand-deep">−{{ pct(l).toFixed(2) }}%</span><div class="text-xs text-muted">−{{ fmtMoney(r2((l.lista - Number(l.pvp)) * (Number(l.cantidad) || 0))) }}</div></template><span v-else class="text-muted">—</span></td>
            <td class="td num text-right">{{ fmtMoney(Number(l.pvp)) }}</td>
            <td class="td num text-right font-medium">{{ fmtMoney(calcularTotales([paraTotales(l)]).total) }}</td>
            <td class="td text-right"><button type="button" class="btn-ghost h-8 px-2 text-xs text-bad-ink" :disabled="lineas.length === 1" @click="quitar(i)">Quitar</button></td>
          </tr>
        </tbody>
      </table>
    </div>
    <dl class="mt-3 ml-auto grid max-w-xs grid-cols-2 gap-1.5 text-sm">
      <dt class="text-muted">Subtotal</dt><dd class="num text-right">{{ fmtMoney(totales.sinImpuestos) }}</dd>
      <dt class="text-muted">IVA</dt><dd class="num text-right">{{ fmtMoney(totales.iva) }}</dd>
      <dt class="flex items-center gap-1 font-semibold">Total<button v-if="lineas.length" type="button" class="grid size-7 cursor-pointer place-items-center rounded-md text-muted hover:bg-canvas hover:text-ink" aria-label="Descuento sobre el total" title="Descuento sobre el total" @click="ajusteTotal = true"><Icon name="tag" :size="15" /></button></dt><dd class="num text-right text-lg font-medium">{{ fmtMoney(totales.total) }}</dd>
    </dl>

    <h3 class="mt-5 text-sm font-semibold">Pagos</h3>
    <ul class="mt-2 divide-y divide-line rounded-ctl border border-line text-sm">
      <li v-for="(p, i) in pagos" :key="i" class="space-y-3 px-4 py-3">
        <div class="flex flex-wrap items-end gap-3">
          <div v-if="p.credito" class="min-w-[180px] flex-1"><span class="label">Forma de pago</span><div class="input flex items-center bg-canvas">Crédito</div></div>
          <div v-else class="min-w-[180px] flex-1"><label :for="`fe-f${i}`" class="label">Forma de pago</label>
            <select :id="`fe-f${i}`" v-model="p.codigo" class="input" @change="alCambiarForma(p)"><option v-for="f in cat.formas_pago" :key="f.codigo" :value="f.codigo">{{ f.nombre }}</option></select></div>
          <div class="w-36"><label :for="`fe-m${i}`" class="label">Monto</label><input :id="`fe-m${i}`" v-model="p.monto" type="number" min="0" step="0.01" class="input num text-right" /></div>
          <button v-if="pagos.length > 1" type="button" class="btn-ghost h-10 px-3 text-bad-ink" @click="quitarPago(i)">Quitar</button>
        </div>
        <div v-if="p.tarjeta" class="grid gap-3 sm:grid-cols-4">
          <div><label :for="`fe-tt${i}`" class="label">Marca de tarjeta</label><select :id="`fe-tt${i}`" v-model="p.tarjeta.tipo" class="input"><option value="">Seleccione…</option><option v-for="t in cat.tipos_tarjeta" :key="t" :value="t">{{ t }}</option></select></div>
          <div><label :for="`fe-tv${i}`" class="label">Voucher</label><input :id="`fe-tv${i}`" v-model="p.tarjeta.voucher" class="input num" maxlength="40" /></div>
          <div><label :for="`fe-tl${i}`" class="label">Lote</label><input :id="`fe-tl${i}`" v-model="p.tarjeta.lote" class="input num" maxlength="20" /></div>
          <div><label :for="`fe-tb${i}`" class="label">Banco emisor</label><select :id="`fe-tb${i}`" v-model="p.tarjeta.banco_id" class="input"><option value="">Seleccione…</option><option v-for="e in cat.entidades_financieras" :key="e.id" :value="e.id">{{ e.nombre }}</option></select></div>
        </div>
        <div v-if="p.doc" class="grid gap-3 sm:grid-cols-2">
          <div v-if="p.codigo !== 'CH'"><label :for="`fe-dt${i}`" class="label">Tipo de documento</label><select :id="`fe-dt${i}`" v-model="p.doc.tipo" class="input"><option value="TRANSFERENCIA">Transferencia</option><option value="DEPOSITO">Depósito</option></select></div>
          <div><label :for="`fe-dn${i}`" class="label">N° de {{ p.doc.tipo === 'CHEQUE' ? 'cheque' : 'documento' }}</label><input :id="`fe-dn${i}`" v-model="p.doc.numero" class="input num" maxlength="40" autocomplete="off" /></div>
          <div><label :for="`fe-df${i}`" class="label">Fecha del documento</label><input :id="`fe-df${i}`" v-model="p.doc.fecha" type="date" :max="p.doc.tipo === 'CHEQUE' ? undefined : hoy()" class="input" /></div>
          <div><label :for="`fe-de${i}`" class="label">{{ p.doc.tipo === 'CHEQUE' ? 'Banco emisor' : 'Entidad de origen' }}</label><select :id="`fe-de${i}`" v-model="p.doc.entidad_origen_id" class="input"><option value="">Seleccione…</option><option v-for="e in cat.entidades_financieras" :key="e.id" :value="e.id">{{ e.nombre }}</option></select></div>
          <div v-if="p.codigo !== 'CH'"><label :for="`fe-dc${i}`" class="label">Cuenta de la empresa</label><select :id="`fe-dc${i}`" v-model="p.doc.cuenta_empresa_id" class="input"><option value="">Seleccione…</option><option v-for="c in cat.cuentas_empresa" :key="c.id" :value="c.id">{{ c.entidad }} · {{ c.numero }}</option></select></div>
          <p v-if="p.conservar" class="text-xs text-muted sm:col-span-2">Se conserva la imagen del comprobante ya adjunta.</p>
        </div>
      </li>
    </ul>
    <div class="mt-2 flex flex-wrap items-center justify-between gap-2">
      <button type="button" class="btn-outline h-9 px-3" @click="agregarPago">Agregar pago</button>
      <p class="text-sm" :class="faltante > 0.004 ? 'font-medium text-bad-ink' : 'text-muted'" aria-live="polite">
        <template v-if="faltante > 0.004">Falta cubrir {{ fmtMoney(faltante) }}</template>
        <template v-else-if="sobra > 0.004">Vuelto {{ fmtMoney(sobra) }} (solo si hay pago en efectivo)</template>
        <template v-else>Pagos cubren el total</template>
      </p>
    </div>

    <div class="mt-5"><label for="fe-mo" class="label">Motivo de la edición</label><input id="fe-mo" v-model="motivo" class="input" maxlength="300" placeholder="Por qué se corrige la factura (mínimo 5 caracteres)" autocomplete="off" /></div>
    <p v-if="error" class="mt-3 rounded-ctl bg-bad-tint px-3 py-2 text-sm font-medium text-bad-ink" role="alert">{{ error }}</p>

    <template #footer>
      <button type="button" class="btn-outline" @click="emit('close')">Cancelar</button>
      <button type="button" class="btn-primary" :disabled="!listo || enviando" @click="guardar">{{ enviando ? 'Guardando…' : 'Guardar cambios' }}</button>
    </template>
  </ModalDialog>

  <AjustePrecioModal
    v-if="ajusteTotal" titulo="Descuento sobre el total" :nombre="`Total de ${lineas.length} ítem(s): se aplica el mismo % a todos`" :lista="totalLista" :minimo="totalMinimo" :pvp="totales.total"
    etiqueta="Total con IVA" etiquetaLista="Total a precios de lista" etiquetaMinimo="Total mínimo" boton="Aplicar descuento"
    @close="ajusteTotal = false" @aplicar="aplicarTotal"
  />
  <AjustePrecioModal
    v-if="lineaAjuste" :nombre="lineaAjuste.descripcion" :lista="lineaAjuste.lista" :minimo="controlaMinimo ? lineaAjuste.minimo : 0" :pvp="lineaAjuste.pvp"
    @close="lineaAjuste = null" @aplicar="(x) => { lineaAjuste.pvp = Number(x); lineaAjuste = null }"
  />
  <ClienteSelector v-if="eligiendoCliente" :permitir-consumidor-final="!cat.exigir_cliente" @close="eligiendoCliente = false" @elegir="(c) => { cliente = c; eligiendoCliente = false }" />
</template>
