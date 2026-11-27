<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import ChequeCampos from '../components/ChequeCampos.vue'
import Icon from '../components/Icon.vue'
import ModalDialog from '../components/ModalDialog.vue'
import { api, errorMessage } from '../lib/api'
import { imprimirCheques } from '../lib/cheques'
import { descargarCsv } from '../lib/documentos'
import { fmtMoney } from '../lib/format'
import { useDialogo } from '../stores/dialogo'
import { useToast } from '../stores/toast'

const toast = useToast()
const dialogo = useDialogo()
const router = useRouter()
const data = ref(null)
const al = ref(new Date().toISOString().slice(0, 10))
const abierto = ref(null) // proveedor_id expandido
const formasPago = ref([])
const pago = ref(null)
const error = ref('')

async function cargar() { data.value = (await api.get('/reportes/cuentas-por-pagar', { params: { al: al.value } })).data }
onMounted(async () => { cargar(); formasPago.value = (await api.get('/catalogos')).data.formas_pago ?? [] })
watch(al, cargar)

const rangos = [['por_vencer', 'Por vencer', ''], ['d1_30', '1 a 30 días', 'text-warn-ink'], ['d31_60', '31 a 60 días', 'text-accent-ink'], ['d61_90', '61 a 90 días', 'text-bad-ink'], ['d91_mas', 'Más de 90 días', 'text-bad-ink']]
const itemsDe = (pid) => (data.value?.items ?? []).filter((i) => i.proveedor_id == pid)
const etiquetaRango = { por_vencer: 'Al día', d1_30: '1-30', d31_60: '31-60', d61_90: '61-90', d91_mas: '+90' }

function abrirPago(p) {
  error.value = ''
  pago.value = { proveedor: p, monto: p.saldo.toFixed(2), forma_pago_codigo: formasPago.value[0]?.codigo ?? '01', fecha: new Date().toISOString().slice(0, 10), referencia: '' }
}
async function ofrecerImpresion(chequeId) {
  if (chequeId && (await dialogo.confirmar('El pago quedó registrado con cheque. ¿Desea imprimirlo ahora? También puede hacerlo después desde Cheques.', { titulo: 'Imprimir cheque', aceptar: 'Imprimir cheque' }))) await imprimirCheques([chequeId], toast)
}
async function guardarPago() {
  error.value = ''
  try {
    const { data: r } = await api.post(`/proveedores/${pago.value.proveedor.proveedor_id}/pagos`, { monto: pago.value.monto, forma_pago_codigo: pago.value.forma_pago_codigo, fecha: pago.value.fecha, referencia: pago.value.referencia, cuenta_bancaria_id: pago.value.cuenta_bancaria_id, cheque_numero: pago.value.cheque_numero, cheque_fecha: pago.value.cheque_fecha })
    toast.ok(`Pago de ${fmtMoney(r.monto)} aplicado a ${r.aplicados.length} cuenta(s).`)
    pago.value = null
    cargar()
    await ofrecerImpresion(r.cheque_id)
  } catch (e) { error.value = errorMessage(e) }
}
const estadoCuenta = (p) => router.push({ path: '/reportes-compras', query: { proveedor: p.proveedor_id } })
const hayDatos = computed(() => (data.value?.proveedores?.length ?? 0) > 0)
</script>

<template>
  <section class="flex flex-col gap-4">
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div><label for="cp-al" class="label">Antigüedad al</label><input id="cp-al" v-model="al" type="date" class="input" /></div>
      <button type="button" class="btn-outline" :disabled="!hayDatos" @click="descargarCsv('/reportes/cuentas-por-pagar', { al }, `cuentas-por-pagar-${al}`)"><Icon name="download" :size="16" /> Exportar CSV</button>
    </div>

    <div v-if="data" class="grid grid-cols-2 gap-3 lg:grid-cols-6">
      <div class="card col-span-2 p-4 lg:col-span-1"><p class="text-xs text-muted">Total por pagar</p><p class="num text-2xl font-medium">{{ fmtMoney(data.total) }}</p></div>
      <div v-for="[k, n, c] in rangos" :key="k" class="card p-4"><p class="text-xs text-muted">{{ n }}</p><p class="num text-xl font-medium" :class="Number(data.rangos[k]) > 0 ? c : 'text-muted'">{{ fmtMoney(data.rangos[k]) }}</p></div>
    </div>

    <div class="card p-4 sm:p-5">
      <p v-if="!hayDatos" class="py-8 text-center text-sm text-muted">No hay cuentas por pagar pendientes.</p>
      <ul v-else class="divide-y divide-line">
        <li v-for="p in data.proveedores" :key="p.proveedor_id" class="py-3">
          <div class="flex flex-wrap items-center justify-between gap-3">
            <button type="button" class="flex min-w-0 flex-1 cursor-pointer items-center gap-2 text-left" :aria-expanded="abierto === p.proveedor_id" @click="abierto = abierto === p.proveedor_id ? null : p.proveedor_id">
              <span class="text-muted">{{ abierto === p.proveedor_id ? '▾' : '▸' }}</span>
              <span class="min-w-0"><span class="block break-words font-semibold">{{ p.proveedor }}</span><span class="num text-xs text-muted">{{ p.identificacion }}</span></span>
            </button>
            <div class="flex flex-wrap items-center gap-3">
              <span class="text-right"><span class="num block font-medium">{{ fmtMoney(p.saldo) }}</span><span v-if="p.vencido > 0" class="num block text-xs font-medium text-bad-ink">Vencido {{ fmtMoney(p.vencido) }}</span></span>
              <button type="button" class="btn-ghost h-9 px-3" @click="estadoCuenta(p)">Estado de cuenta</button>
              <button type="button" class="btn-primary h-9 px-3" @click="abrirPago(p)">Pagar</button>
            </div>
          </div>
          <div v-if="abierto === p.proveedor_id" class="mt-2 overflow-x-auto pl-6">
            <table class="w-full min-w-[560px] border-collapse text-sm">
              <thead class="bg-canvas"><tr><th class="th">Factura</th><th class="th">Transacción</th><th class="th">Vence</th><th class="th">Rango</th><th class="th text-right">Total</th><th class="th text-right">Saldo</th></tr></thead>
              <tbody>
                <tr v-for="i in itemsDe(p.proveedor_id)" :key="i.id">
                  <td class="td num">{{ i.factura }}</td><td class="td num text-muted">{{ i.numero }}</td>
                  <td class="td">{{ i.vencimiento }}<span v-if="i.dias_vencido > 0" class="block text-xs font-medium text-bad-ink">{{ i.dias_vencido }} días vencida</span></td>
                  <td class="td">{{ etiquetaRango[i.rango] }}</td><td class="td num text-right">{{ fmtMoney(i.importe_total) }}</td><td class="td num text-right font-medium">{{ fmtMoney(i.saldo) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </li>
      </ul>
    </div>
  </section>

  <ModalDialog v-if="pago" :title="`Pagar a ${pago.proveedor.proveedor}`" width="480px" @close="pago = null">
    <form id="form-pp" class="grid gap-3" @submit.prevent="guardarPago">
      <p class="text-sm text-muted">El pago se reparte entre sus cuentas pendientes, empezando por las que vencen primero.</p>
      <div role="alert" v-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink">{{ error }}</div>
      <div><label for="pp-m" class="label">Monto (adeudado {{ fmtMoney(pago.proveedor.saldo) }})</label><input id="pp-m" v-model="pago.monto" class="input num h-12 text-right text-lg" inputmode="decimal" required autofocus /></div>
      <div><label for="pp-f" class="label">Forma de pago</label><select id="pp-f" v-model="pago.forma_pago_codigo" class="input"><option v-for="f in formasPago" :key="f.codigo" :value="f.codigo">{{ f.nombre }}</option></select></div>
      <div class="grid gap-3 sm:grid-cols-2">
        <div><label for="pp-d" class="label">Fecha</label><input id="pp-d" v-model="pago.fecha" type="date" class="input" required /></div>
        <div v-if="pago.forma_pago_codigo !== 'CH'"><label for="pp-r" class="label">Referencia</label><input id="pp-r" v-model="pago.referencia" class="input" maxlength="100" placeholder="N° de transferencia, cheque…" /></div>
      </div>
      <ChequeCampos v-if="pago.forma_pago_codigo === 'CH'" :datos="pago" prefijo="pp-chq" />
    </form>
    <template #footer><button type="button" class="btn-ghost" @click="pago = null">Cancelar</button><button type="submit" form="form-pp" class="btn-primary">Registrar pago</button></template>
  </ModalDialog>
</template>
