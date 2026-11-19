<script setup>
import { onMounted, ref } from 'vue'
import { api, errorMessage } from '../lib/api'
import { useToast } from '../stores/toast'
import { useDialogo } from '../stores/dialogo'

const toast = useToast()
const dialogo = useDialogo()
const f = ref(null)
const puntos = ref([])
const error = ref('')
const sri = ref(null) // resultado de la consulta al SRI
const consultando = ref(false)
const sincronizando = ref(false)
const establecimientos = ref([]) // para elegir la bodega central
const avisos = ref([])

// ---------- Firma electrónica
const firma = ref(null)
const firmaForm = ref({ archivo: null, clave: '' })
const firmaError = ref('')
const firmaAvisos = ref([])
const subiendoFirma = ref(false)
const inputArchivo = ref(null)
async function cargarFirma() { firma.value = (await api.get('/empresa/firma')).data }
function elegirFirma(ev) { firmaForm.value.archivo = ev.target.files[0] ?? null }
async function registrarFirma() {
  firmaError.value = ''
  firmaAvisos.value = []
  subiendoFirma.value = true
  try {
    const fd = new FormData()
    fd.append('archivo', firmaForm.value.archivo)
    fd.append('clave', firmaForm.value.clave)
    const { data } = await api.post('/empresa/firma', fd)
    firmaAvisos.value = data.advertencias || []
    firmaForm.value = { archivo: null, clave: '' } // la clave no se conserva en pantalla
    if (inputArchivo.value) inputArchivo.value.value = ''
    await cargarFirma()
    toast.ok('Firma electrónica registrada.')
  } catch (e) { firmaError.value = errorMessage(e) } finally { subiendoFirma.value = false }
}
async function quitarFirma() {
  if (!(await dialogo.confirmar('¿Eliminar la firma electrónica? No se podrán firmar comprobantes hasta registrar otra.'))) return
  await api.delete('/empresa/firma')
  firmaAvisos.value = []
  await cargarFirma()
  toast.ok('Firma eliminada.')
}
const fechaCorta = (v) => (v ? new Date(v.replace(' ', 'T')).toLocaleDateString('es-EC', { day: '2-digit', month: 'long', year: 'numeric' }) : '')

function hidratar(data) {
  f.value = { ...data.empresa, obligado_contabilidad: data.empresa.obligado_contabilidad == 1, ambiente: String(data.empresa.ambiente), exigir_cliente: data.empresa.exigir_cliente == 1, usar_caja: data.empresa.usar_caja != 0, arqueo_ciego: data.empresa.arqueo_ciego == 1, controlar_descuento_maximo: data.empresa.controlar_descuento_maximo != 0, ride_campos_producto: (data.empresa.ride_campos_producto || '').split(',').filter(Boolean), ride_leyenda: data.empresa.ride_leyenda ?? '', credito_exigir_sistema_financiero: data.empresa.credito_exigir_sistema_financiero != 0, vendedor_modo: data.empresa.vendedor_modo ?? 'USUARIO', bodega_modo: data.empresa.bodega_modo ?? 'AGENCIA', bodega_central_id: data.empresa.bodega_central_id ?? '', credito_dias_gracia: Number(data.empresa.credito_dias_gracia ?? 0), sri_envio_automatico: data.empresa.sri_envio_automatico != 0 }
  puntos.value = data.puntos_emision
}
async function cargar() { hidratar((await api.get('/empresa')).data) }
onMounted(async () => { cargar(); cargarFirma(); try { establecimientos.value = (await api.get('/catalogos')).data.establecimientos ?? [] } catch { /* sin lista */ } })

async function guardar() {
  error.value = ''
  try {
    const { data } = await api.put('/empresa', f.value)
    if (data?.empresa) hidratar(data) // muestra lo que realmente quedó guardado
    toast.ok('Datos de la empresa guardados.')
  } catch (e) { error.value = errorMessage(e) }
}

/** Trae del SRI los datos del RUC y completa el formulario (no guarda hasta pulsar "Guardar"). */
async function consultar() {
  error.value = ''
  avisos.value = []
  consultando.value = true
  try {
    const { data } = await api.get('/empresa/consulta-sri', { params: { ruc: f.value.ruc } })
    sri.value = data
    f.value.razon_social = data.razon_social
    f.value.regimen = data.regimen
    f.value.obligado_contabilidad = data.obligado_contabilidad
    if (data.direccion_matriz) f.value.direccion_matriz = data.direccion_matriz
    avisos.value = [...data.advertencias]
    // El SRI solo informa SI/NO: el número de resolución lo debe ingresar el usuario
    if (data.contribuyente_especial && !f.value.contribuyente_especial) avisos.value.push('Es contribuyente especial: ingrese el número de resolución.')
    if (data.agente_retencion && !f.value.agente_retencion) avisos.value.push('Es agente de retención: ingrese el número de resolución.')
    if (!data.contribuyente_especial) f.value.contribuyente_especial = ''
    if (!data.agente_retencion) f.value.agente_retencion = ''
    toast.ok('Datos del SRI cargados. Revíselos y pulse Guardar.')
  } catch (e) { error.value = errorMessage(e) } finally { consultando.value = false }
}

async function sincronizar() {
  if (!(await dialogo.confirmar('Se actualizarán el nombre comercial y la dirección de los establecimientos con lo registrado en el SRI, y se crearán los que falten. ¿Continuar?'))) return
  sincronizando.value = true
  try {
    const { data } = await api.post('/empresa/sincronizar-sri')
    toast.ok(`Establecimientos: ${data.creados.length} creados, ${data.actualizados.length} actualizados, ${data.sin_cambios.length} sin cambios.`)
    await consultar()
    await cargar()
  } catch (e) { toast.error(errorMessage(e)) } finally { sincronizando.value = false }
}
</script>

<template>
  <div v-if="f" class="mx-auto flex max-w-3xl flex-col gap-5">
    <form class="card grid gap-4 p-6 sm:grid-cols-2" @submit.prevent="guardar">
      <div class="sm:col-span-2">
        <h2 class="text-xl font-bold">Datos del emisor (SRI)</h2>
        <p class="mt-1 text-sm text-muted">Información de la razón social que emite los comprobantes. El nombre comercial, la dirección y el contacto de cada agencia se configuran en <b>Establecimientos</b>.</p>
      </div>
      <div role="alert" v-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink sm:col-span-2">{{ error }}</div>

      <div>
        <label for="e-ruc" class="label">RUC</label>
        <div class="flex gap-2">
          <input id="e-ruc" v-model="f.ruc" class="input num" maxlength="13" inputmode="numeric" required />
          <button type="button" class="btn-outline shrink-0 px-3" :disabled="consultando || f.ruc.length !== 13" @click="consultar">{{ consultando ? '…' : 'Consultar SRI' }}</button>
        </div>
      </div>
      <div><label for="e-reg" class="label">Régimen</label>
        <select id="e-reg" v-model="f.regimen" class="input"><option value="GENERAL">General</option><option value="RIMPE_EMPRENDEDOR">RIMPE – Emprendedor</option><option value="RIMPE_NEGOCIO_POPULAR">RIMPE – Negocio popular</option></select></div>

      <ul v-if="avisos.length" class="space-y-1 rounded-ctl bg-warn-tint px-4 py-3 text-sm font-medium text-warn-ink sm:col-span-2" role="status">
        <li v-for="a in avisos" :key="a">{{ a }}</li>
      </ul>

      <div class="sm:col-span-2"><label for="e-rs" class="label">Razón social</label><input id="e-rs" v-model="f.razon_social" class="input" required /></div>
      <div class="sm:col-span-2"><label for="e-dir" class="label">Dirección de la matriz</label><input id="e-dir" v-model="f.direccion_matriz" class="input" required /></div>
      <div><label for="e-tel" class="label">Teléfono de la empresa</label><input id="e-tel" v-model="f.telefono" class="input" /></div>
      <div><label for="e-mail" class="label">Correo de la empresa</label><input id="e-mail" v-model="f.email" type="email" class="input" /></div>
      <div><label for="e-ce" class="label">Contribuyente especial (Nº resolución)</label><input id="e-ce" v-model="f.contribuyente_especial" class="input" /></div>
      <div><label for="e-ar" class="label">Agente de retención (Nº resolución)</label><input id="e-ar" v-model="f.agente_retencion" class="input" /></div>
      <label class="flex h-11 items-center gap-2 text-sm"><input v-model="f.obligado_contabilidad" type="checkbox" class="size-[18px] accent-brand" /> Obligado a llevar contabilidad</label>
      <label class="flex items-start gap-2 text-sm sm:col-span-2"><input v-model="f.usar_caja" type="checkbox" class="mt-0.5 size-[18px] accent-brand" />
        <span>Usar apertura y cierre de caja<span class="block text-xs text-muted">Si se desactiva, el cajero vende directamente en su punto de emisión, sin efectivo inicial ni cuadre de caja.</span></span></label>
      <label v-if="f.usar_caja" class="flex items-start gap-2 text-sm sm:col-span-2"><input v-model="f.arqueo_ciego" type="checkbox" class="mt-0.5 size-[18px] accent-brand" />
        <span>Arqueo ciego<span class="block text-xs text-muted">Si se activa, no se muestra el efectivo esperado ni la diferencia al cerrar la caja; se ven recién en el recibo del cierre.</span></span></label>
      <fieldset class="sm:col-span-2">
        <legend class="label">RIDE de la factura (solo impresión; no se envía en el XML al SRI)</legend>
        <p class="mb-2 text-xs text-muted">La marca y el modelo se imprimen en columnas y se envían en el XML (detalle adicional de cada ítem). Opcionalmente, bajo la descripción:</p>
        <div class="flex flex-wrap gap-x-5 gap-y-2">
          <label v-for="c in [['codigo_barras', 'Código de barras'], ['categoria', 'Grupo']]" :key="c[0]" class="flex items-center gap-2 text-sm"><input v-model="f.ride_campos_producto" type="checkbox" :value="c[0]" class="size-[18px] accent-brand" /> {{ c[1] }}</label>
        </div>
        <label for="e-ley" class="label mt-3">Leyenda al pie del RIDE</label>
        <textarea id="e-ley" v-model="f.ride_leyenda" rows="2" maxlength="500" class="input" placeholder="Ej.: No se aceptan devoluciones después de 8 días. Gracias por su compra."></textarea>
        <p class="mt-1 text-xs text-muted">Se imprime en el RIDE de las facturas (también en el PDF descargable). Máximo 500 caracteres.</p>
      </fieldset>
      <fieldset class="sm:col-span-2">
        <legend class="label">Bodega de la que se descuenta el stock (ventas, proformas y órdenes de venta)</legend>
        <div class="grid gap-2 sm:grid-cols-3">
          <label class="flex cursor-pointer items-start gap-3 rounded-ctl border-2 p-3 has-[:checked]:border-brand has-[:checked]:bg-brand-tint">
            <input v-model="f.bodega_modo" type="radio" value="AGENCIA" class="mt-1 accent-brand" /><span><span class="block text-sm font-semibold">La agencia de quien vende</span><span class="text-xs text-muted">Cada agencia vende de su propio stock.</span></span>
          </label>
          <label class="flex cursor-pointer items-start gap-3 rounded-ctl border-2 p-3 has-[:checked]:border-brand has-[:checked]:bg-brand-tint">
            <input v-model="f.bodega_modo" type="radio" value="ELEGIR" class="mt-1 accent-brand" /><span><span class="block text-sm font-semibold">El vendedor elige la bodega</span><span class="text-xs text-muted">Por defecto la propia; puede despachar desde otra agencia.</span></span>
          </label>
          <label class="flex cursor-pointer items-start gap-3 rounded-ctl border-2 p-3 has-[:checked]:border-brand has-[:checked]:bg-brand-tint">
            <input v-model="f.bodega_modo" type="radio" value="CENTRAL" class="mt-1 accent-brand" /><span><span class="block text-sm font-semibold">Una sola bodega central</span><span class="text-xs text-muted">Todas las agencias descuentan de la misma bodega.</span></span>
          </label>
        </div>
        <div v-if="f.bodega_modo === 'CENTRAL'" class="mt-3 max-w-sm"><label for="e-bc" class="label">Bodega central</label>
          <select id="e-bc" v-model="f.bodega_central_id" class="input" required><option value="">Seleccione…</option><option v-for="e in establecimientos" :key="e.id" :value="e.id">{{ e.codigo }} · {{ e.nombre }}</option></select></div>
      </fieldset>
      <fieldset class="sm:col-span-2">
        <legend class="label">Vendedor de la venta</legend>
        <div class="grid gap-2 sm:grid-cols-2">
          <label class="flex cursor-pointer items-start gap-3 rounded-ctl border-2 p-3 has-[:checked]:border-brand has-[:checked]:bg-brand-tint">
            <input v-model="f.vendedor_modo" type="radio" value="USUARIO" class="mt-1 accent-brand" /><span><span class="block text-sm font-semibold">El usuario que registra la venta</span><span class="text-xs text-muted">Aparece por defecto (con su empleado vinculado) y el cajero puede cambiarlo.</span></span>
          </label>
          <label class="flex cursor-pointer items-start gap-3 rounded-ctl border-2 p-3 has-[:checked]:border-brand has-[:checked]:bg-brand-tint">
            <input v-model="f.vendedor_modo" type="radio" value="EMPLEADO" class="mt-1 accent-brand" /><span><span class="block text-sm font-semibold">Designar al empleado vendedor</span><span class="text-xs text-muted">Es obligatorio elegir un empleado con cargo de vendedor; sirve para comisiones.</span></span>
          </label>
        </div>
      </fieldset>
      <label class="flex items-start gap-2 text-sm sm:col-span-2"><input v-model="f.credito_exigir_sistema_financiero" type="checkbox" class="mt-0.5 size-[18px] accent-brand" />
        <span>Cumplir la regla del sistema financiero al cobrar créditos<span class="block text-xs text-muted">Los cobros de facturas de monto igual o superior al límite (más abajo) no se aceptan en efectivo.</span></span></label>
      <div><label for="e-gr" class="label">Días de gracia antes de bloquear crédito</label><input id="e-gr" v-model.number="f.credito_dias_gracia" type="number" min="0" max="365" class="input num max-w-[140px]" />
        <span class="mt-1 block text-xs text-muted">Un cliente con facturas vencidas más allá de estos días necesita autorización de un supervisor para un nuevo crédito.</span></div>
      <label class="flex items-start gap-2 text-sm sm:col-span-2"><input v-model="f.exigir_cliente" type="checkbox" class="mt-0.5 size-[18px] accent-brand" />
        <span>Exigir un cliente identificado (no consumidor final) en todas las ventas<span class="block text-xs text-muted">Si se desactiva, el consumidor final se admite hasta el tope legal (USD 50). Las proformas siempre requieren un cliente identificado.</span></span></label>
      <div class="sm:col-span-2">
        <label for="e-msf" class="label">Monto desde el cual se exige pago por el sistema financiero (USD)</label>
        <input id="e-msf" v-model="f.monto_sistema_financiero" class="input num max-w-[200px]" inputmode="decimal" required />
        <p class="mt-1 text-xs text-muted">Las ventas con total igual o mayor a este valor no admiten efectivo: solo transferencia, depósito, tarjeta u otras formas bancarias. Use 0 para desactivar la regla.</p>
      </div>
      <div>
        <label for="e-mar" class="label">Margen mínimo sobre el costo (%)</label>
        <input id="e-mar" v-model="f.margen_minimo_pct" class="input num" inputmode="decimal" required />
        <p class="mt-1 text-xs text-muted">Precio mínimo de venta = costo × (1 + margen). Es el piso del vendedor cuando el producto no define un precio mínimo propio.</p>
      </div>
      <label class="flex items-start gap-2 text-sm sm:col-span-2"><input v-model="f.controlar_descuento_maximo" type="checkbox" class="mt-0.5 size-[18px] accent-brand" />
        <span>Controlar el descuento máximo (precio mínimo)<span class="block text-xs text-muted">Activo: ninguna venta ni proforma puede bajar del precio mínimo del producto. Desactivado: el vendedor o el cajero decide el descuento (el precio nunca supera el de lista).</span></span></label>
      <div>
        <label for="e-pfd" class="label">Vigencia de proformas (días)</label>
        <input id="e-pfd" v-model="f.proforma_dias" type="number" min="1" max="365" class="input num" required />
      </div>
      <div><label for="e-amb" class="label">Ambiente SRI</label>
        <select id="e-amb" v-model="f.ambiente" class="input"><option value="1">Pruebas</option><option value="2">Producción</option></select></div>
      <label class="flex items-start gap-2 text-sm sm:col-span-2"><input v-model="f.sri_envio_automatico" type="checkbox" class="mt-0.5 size-[18px] accent-brand" />
        <span>Enviar los comprobantes al SRI automáticamente<span class="block text-xs text-muted">Al emitir una factura, nota de crédito, guía o retención se firma y envía sola (y se reintenta con la tarea programada del servidor). Si lo desactiva, el envío es manual desde Comprobantes electrónicos.</span></span></label>
      <div class="flex items-center justify-between gap-4 border-t border-line pt-4 sm:col-span-2">
        <span class="text-sm text-muted">Firma electrónica: <b>{{ firma?.cargada ? 'registrada' : 'pendiente' }}</b></span>
        <button type="submit" class="btn-primary">Guardar</button>
      </div>
    </form>

    <section v-if="firma" class="card flex flex-col gap-4 p-6">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h3 class="text-lg font-bold">Firma electrónica</h3>
          <p class="text-sm text-muted">Certificado .p12 con el que se firman las facturas antes de enviarlas al SRI. El archivo y su clave se guardan cifrados.</p>
        </div>
        <span class="badge" :class="!firma.cargada ? 'bg-warn-tint text-warn-ink' : !firma.vigente ? 'bg-bad-tint text-bad-ink' : firma.dias_restantes < 30 ? 'bg-accent-tint text-accent-ink' : 'bg-ok-tint text-ok-ink'">
          {{ !firma.cargada ? 'No registrada' : !firma.vigente ? 'Vencida' : firma.dias_restantes < 30 ? `Vence en ${firma.dias_restantes} días` : 'Vigente' }}
        </span>
      </div>
      <p v-if="firma.archivo_perdido" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink" role="alert">El archivo de la firma ya no está en el servidor (probablemente se reemplazó la carpeta writable al actualizar). Vuelva a registrarla.</p>

      <dl v-if="firma.cargada" class="grid gap-x-6 gap-y-2 rounded-ctl bg-canvas p-4 text-sm sm:grid-cols-2">
        <div><dt class="text-muted">Titular</dt><dd class="font-medium">{{ firma.titular }}</dd></div>
        <div><dt class="text-muted">Entidad certificadora</dt><dd class="font-medium">{{ firma.emisor }}</dd></div>
        <div><dt class="text-muted">Válida desde</dt><dd>{{ fechaCorta(firma.desde) }}</dd></div>
        <div><dt class="text-muted">Vence</dt><dd class="font-medium">{{ fechaCorta(firma.vence) }}</dd></div>
        <div class="sm:col-span-2"><dt class="text-muted">N° de serie</dt><dd class="num text-xs">{{ firma.serial }}</dd></div>
      </dl>

      <ul v-if="firmaAvisos.length" class="space-y-1 rounded-ctl bg-warn-tint px-4 py-3 text-sm font-medium text-warn-ink" role="status"><li v-for="a in firmaAvisos" :key="a">{{ a }}</li></ul>

      <form class="grid gap-4 sm:grid-cols-2" autocomplete="off" @submit.prevent="registrarFirma">
        <h4 class="text-sm font-semibold sm:col-span-2">{{ firma.cargada ? 'Reemplazar la firma' : 'Registrar la firma' }}</h4>
        <div role="alert" v-if="firmaError" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink sm:col-span-2">{{ firmaError }}</div>
        <div>
          <label for="fi-arch" class="label">Archivo (.p12 o .pfx)</label>
          <input id="fi-arch" ref="inputArchivo" type="file" accept=".p12,.pfx" required class="block w-full text-sm file:mr-3 file:h-11 file:cursor-pointer file:rounded-ctl file:border file:border-line-3 file:bg-surface file:px-3 file:text-sm file:font-semibold" @change="elegirFirma" />
        </div>
        <div>
          <label for="fi-clave" class="label">Clave de la firma</label>
          <input id="fi-clave" v-model="firmaForm.clave" type="password" class="input" required autocomplete="new-password" />
        </div>
        <div class="flex flex-wrap items-center justify-between gap-3 sm:col-span-2">
          <span class="text-xs text-muted">La clave se valida al registrar y no se puede volver a consultar.</span>
          <div class="flex gap-2">
            <button v-if="firma.cargada" type="button" class="btn-ghost text-bad-ink" @click="quitarFirma">Eliminar firma</button>
            <button type="submit" class="btn-primary" :disabled="subiendoFirma || !firmaForm.archivo || !firmaForm.clave">{{ subiendoFirma ? 'Validando…' : firma.cargada ? 'Reemplazar' : 'Registrar firma' }}</button>
          </div>
        </div>
      </form>
    </section>

    <section class="card p-6">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h3 class="text-lg font-bold">Establecimientos en el SRI</h3>
          <p class="text-sm text-muted">Compare lo registrado en el SRI con las agencias del sistema.</p>
        </div>
        <div class="flex gap-2">
          <button type="button" class="btn-outline" :disabled="consultando" @click="consultar">{{ sri ? 'Volver a consultar' : 'Consultar SRI' }}</button>
          <button v-if="sri" type="button" class="btn-primary" :disabled="sincronizando" @click="sincronizar">{{ sincronizando ? 'Sincronizando…' : 'Sincronizar' }}</button>
        </div>
      </div>

      <div v-if="sri" class="mt-4 overflow-x-auto">
        <table class="w-full min-w-[620px] border-collapse text-sm">
          <thead class="bg-canvas"><tr><th class="th">Cód.</th><th class="th">Nombre comercial</th><th class="th">Dirección</th><th class="th">SRI</th><th class="th">Sistema</th></tr></thead>
          <tbody>
            <tr v-for="e in sri.establecimientos" :key="e.codigo">
              <td class="td num">{{ e.codigo }}<span v-if="e.matriz" class="badge ml-2 bg-brand-tint text-brand-deep">Matriz</span></td>
              <td class="td font-medium">{{ e.nombre_comercial || '—' }}</td>
              <td class="td text-ink-2">{{ e.direccion }}</td>
              <td class="td"><span class="badge" :class="e.abierto ? 'bg-ok-tint text-ok-ink' : 'bg-bad-tint text-bad-ink'">{{ e.abierto ? 'Abierto' : 'Cerrado' }}</span></td>
              <td class="td"><span class="badge" :class="!e.local ? 'bg-warn-tint text-warn-ink' : e.al_dia ? 'bg-ok-tint text-ok-ink' : 'bg-accent-tint text-accent-ink'">{{ !e.local ? 'No existe' : e.al_dia ? 'Al día' : 'Difiere' }}</span></td>
            </tr>
          </tbody>
        </table>
      </div>

      <h4 class="mt-6 text-sm font-semibold">Puntos de emisión activos</h4>
      <ul class="mt-2 flex flex-wrap gap-2"><li v-for="p in puntos" :key="p.id" class="badge bg-brand-tint text-brand-deep"><span class="num">{{ p.establecimiento }}-{{ p.punto_emision }}</span>&nbsp;· {{ p.descripcion }}</li></ul>
    </section>
  </div>
</template>
