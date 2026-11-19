<script setup>
import { computed, onMounted, ref } from 'vue'
import { api, errorMessage } from '../lib/api'

/**
 * Identificación de una persona (cédula o RUC) con recuperación automática de datos.
 *  - Solo dígitos; el tipo se deduce por la longitud: 10 = cédula, 13 = RUC (el pasaporte y la identificación del exterior se eligen aparte).
 *  - Al completar los dígitos consulta el servicio (o el registro local) y completa nombre y, si se pide, dirección.
 * Convención del proyecto: usar siempre este componente cuando se pidan datos de una persona por su número de identificación.
 *
 * v-model:identificacion, v-model:tipo ('04' RUC, '05' cédula, '06' pasaporte, '08' exterior), v-model:nombre, v-model:direccion (opcional)
 */
const props = defineProps({
  identificacion: { type: String, default: '' },
  tipo: { type: String, default: '05' },
  nombre: { type: String, default: '' },
  direccion: { type: String, default: null }, // null: no se maneja dirección
  conDireccion: { type: Boolean, default: false },
  etiqueta: { type: String, default: 'Cédula o RUC' },
  id: { type: String, default: 'idp' },
  /** Registros guardados (p. ej. transportistas): se usan antes de consultar el servicio. */
  locales: { type: Array, default: () => [] },
  required: { type: Boolean, default: true },
})
const emit = defineEmits(['update:identificacion', 'update:tipo', 'update:nombre', 'update:direccion', 'encontrado'])

const estado = ref(null) // { ok, mensaje }
const consultando = ref(false)
const otro = ref(['06', '08'].includes(props.tipo))
const esSoloNumeros = computed(() => ['04', '05'].includes(props.tipo))

async function alEscribir(e) {
  let v = e.target.value
  if (esSoloNumeros.value) v = v.replace(/\D/g, '').slice(0, 13)
  emit('update:identificacion', v)
  estado.value = null
  if (!esSoloNumeros.value) return
  // El tipo sigue a la longitud: 10 dígitos, cédula; 13, RUC
  if (v.length === 10) emit('update:tipo', '05')
  if (v.length === 13) emit('update:tipo', '04')
  if (v.length === 10 || v.length === 13) await consultar(v, v.length === 13 ? '04' : '05')
}

// Si llega con una identificación ya escrita (p. ej. la que se buscó), recupera los datos de una vez
onMounted(() => {
  const v = String(props.identificacion ?? '')
  if (esSoloNumeros.value && !props.nombre && (v.length === 10 || v.length === 13)) consultar(v, v.length === 13 ? '04' : '05')
})

async function consultar(id, tipo) {
  const local = props.locales.find((l) => l.identificacion === id)
  if (local) {
    emit('update:nombre', local.razon_social)
    emit('encontrado', local)
    estado.value = { ok: true, mensaje: 'Datos recuperados del registro guardado.' }
    return
  }
  consultando.value = true
  try {
    const { data } = await api.get('/clientes/consulta', { params: { tipo, identificacion: id } })
    const c = data.cliente
    emit('update:nombre', c.razon_social)
    if (props.conDireccion && c.direccion && !props.direccion) emit('update:direccion', c.direccion)
    emit('encontrado', c)
    const adv = data.advertencias?.length ? ` Atención: ${data.advertencias.join(' ')}` : ''
    estado.value = { ok: !adv, mensaje: (data.existe ? 'Datos recuperados del registro de clientes.' : 'Datos recuperados del servicio de consulta. Verifique el nombre.') + adv }
  } catch (e) {
    const sinServicio = [404, 501, 502].includes(e.response?.status)
    estado.value = { ok: false, mensaje: sinServicio ? `${errorMessage(e)} Ingréselos manualmente.` : errorMessage(e) }
  } finally { consultando.value = false }
}

function cambiarTipo(t) {
  emit('update:tipo', t)
  emit('update:identificacion', '')
  estado.value = null
}
function usarCedulaRuc() { otro.value = false; cambiarTipo('05') }
</script>

<template>
  <div class="grid gap-3 sm:grid-cols-2">
    <div>
      <label :for="id" class="label">{{ otro ? 'Documento de identificación' : etiqueta }}</label>
      <div class="flex gap-2">
        <select v-if="otro" :value="tipo" class="input w-36 shrink-0" aria-label="Tipo de documento" @change="cambiarTipo($event.target.value)"><option value="06">Pasaporte</option><option value="08">Exterior</option></select>
        <input :id="id" :value="identificacion" class="input num" :inputmode="esSoloNumeros ? 'numeric' : 'text'" :maxlength="esSoloNumeros ? 13 : 20" :required="required" autocomplete="off" @input="alEscribir" />
      </div>
      <p v-if="consultando" class="mt-1 text-xs text-muted" role="status">Consultando…</p>
      <p v-else-if="estado" class="mt-1 text-xs font-medium" :class="estado.ok ? 'text-ok-ink' : 'text-warn-ink'" role="status">{{ estado.mensaje }}</p>
      <button v-if="!otro" type="button" class="mt-1 cursor-pointer text-xs font-semibold text-brand-deep" @click="otro = true; cambiarTipo('06')">Pasaporte o identificación del exterior</button>
      <button v-else type="button" class="mt-1 cursor-pointer text-xs font-semibold text-brand-deep" @click="usarCedulaRuc">Usar cédula o RUC</button>
    </div>
    <div>
      <label :for="id + '-n'" class="label">Nombre o razón social</label>
      <input :id="id + '-n'" :value="nombre" class="input" maxlength="300" :required="required" @input="emit('update:nombre', $event.target.value)" />
    </div>
    <div v-if="conDireccion" class="sm:col-span-2">
      <label :for="id + '-d'" class="label">Dirección</label>
      <input :id="id + '-d'" :value="direccion ?? ''" class="input" maxlength="300" :required="required" @input="emit('update:direccion', $event.target.value)" />
    </div>
  </div>
</template>
