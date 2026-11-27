<script setup>
import { onMounted, ref } from 'vue'
import CuentaSelect from '../components/CuentaSelect.vue'
import { api, errorMessage } from '../lib/api'
import { useToast } from '../stores/toast'

const toast = useToast()
const p = ref(null)
const error = ref('')
const guardando = ref(false)
const etiquetas = [
  ['Dinero', [['caja', 'Caja (cobros en efectivo)'], ['bancos', 'Bancos (transferencias, depósitos, cheques)'], ['tarjetas', 'Tarjetas de crédito y débito por cobrar'], ['otras_cxc', 'Otras cuentas por cobrar (retiros de caja)']]],
  ['Ventas y clientes', [['clientes', 'Clientes (cuentas por cobrar)'], ['anticipos_clientes', 'Anticipos de clientes (planes acumulativos)'], ['ventas', 'Ventas (facturas)'], ['ventas_notas', 'Ventas por notas de venta (cuenta independiente de las facturas)'], ['devoluciones_ventas', 'Descuentos y devoluciones en ventas'], ['iva_ventas', 'IVA en ventas por pagar'], ['otros_ingresos', 'Otros ingresos'], ['costo_ventas', 'Costo de ventas'], ['inventario', 'Inventario de mercaderías']]],
  ['Compras y proveedores', [['proveedores', 'Proveedores (cuentas por pagar)'], ['iva_credito', 'Crédito tributario de IVA'], ['gastos_generales', 'Gastos (cuando la categoría no tiene cuenta)'], ['gastos_varios', 'Gastos varios de caja']]],
  ['Retenciones', [['ret_renta_cobrar', 'Retenciones de renta recibidas'], ['ret_iva_cobrar', 'Retenciones de IVA recibidas'], ['ret_renta_pagar', 'Retenciones en la fuente por pagar'], ['ret_iva_pagar', 'Retenciones de IVA por pagar']]],
  ['Patrimonio', [['resultado_ejercicio', 'Resultado del ejercicio (destino del cierre anual)']]],
]
onMounted(async () => { try { p.value = (await api.get('/contabilidad/parametros')).data } catch (e) { toast.error(errorMessage(e)) } })
async function guardar() {
  error.value = ''
  guardando.value = true
  try { p.value = (await api.put('/contabilidad/parametros', p.value)).data; toast.ok('Configuración contable guardada.') } catch (e) { error.value = errorMessage(e) } finally { guardando.value = false }
}
</script>

<template>
  <div v-if="p" class="mx-auto flex max-w-4xl flex-col gap-5 pb-6">
    <p class="text-sm text-muted">Cuentas que usan los asientos automáticos. El plan inicial ya viene configurado; cámbielas si adapta el plan de cuentas.</p>
    <section v-for="[titulo, filas] in etiquetas" :key="titulo" class="card p-4 sm:p-5">
      <h2 class="text-base font-bold">{{ titulo }}</h2>
      <div class="mt-3 grid gap-3 sm:grid-cols-2"><div v-for="[k, n] in filas" :key="k"><label :for="`pa-${k}`" class="label">{{ n }}</label><CuentaSelect :id="`pa-${k}`" v-model="p.cuentas[k]" vacio="Sin configurar" /></div></div>
    </section>
    <section class="card p-4 sm:p-5">
      <h2 class="text-base font-bold">Cuentas bancarias de la empresa</h2>
      <p class="mt-1 text-xs text-muted">Si una cuenta bancaria tiene su propia cuenta contable, los cobros y pagos hechos con ella se registran ahí (si no, en «Bancos»).</p>
      <div v-if="!p.bancarias.length" class="py-3 text-sm text-muted">No hay cuentas bancarias registradas (Configuración › Bancos y cuentas).</div>
      <div class="mt-3 grid gap-3 sm:grid-cols-2"><div v-for="b in p.bancarias" :key="b.id"><label :for="`pb-${b.id}`" class="label">{{ b.entidad }} · {{ b.numero }}<template v-if="b.alias"> ({{ b.alias }})</template></label><CuentaSelect :id="`pb-${b.id}`" v-model="b.cuenta_contable_id" vacio="Usar «Bancos»" /></div></div>
    </section>
    <section class="card p-4 sm:p-5">
      <h2 class="text-base font-bold">Categorías de gasto</h2>
      <p class="mt-1 text-xs text-muted">Cuenta de gasto de cada categoría de las facturas de gasto de proveedores.</p>
      <div class="mt-3 grid gap-3 sm:grid-cols-2"><div v-for="c in p.categorias_gasto" :key="c.id"><label :for="`pg-${c.id}`" class="label">{{ c.nombre }}</label><CuentaSelect :id="`pg-${c.id}`" v-model="c.cuenta_contable_id" vacio="Usar «Gastos»" /></div></div>
    </section>
    <p v-if="error" class="rounded-ctl bg-bad-tint px-3 py-2 text-sm font-medium text-bad-ink" role="alert">{{ error }}</p>
    <div class="flex justify-end"><button type="button" class="btn-primary" :disabled="guardando" @click="guardar">{{ guardando ? 'Guardando…' : 'Guardar configuración' }}</button></div>
  </div>
  <p v-else class="text-muted">Cargando…</p>
</template>
