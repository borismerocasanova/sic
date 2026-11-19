<script setup>
import { computed, ref, watch } from 'vue'
import { api, errorMessage } from '../lib/api'
import Icon from './Icon.vue'
import ModalDialog from './ModalDialog.vue'
import IdentificacionPersona from './IdentificacionPersona.vue'

/**
 * Área del cliente en el punto de venta (sin ventanas): muestra el cliente actual y permite cambiarlo en el mismo lugar.
 *  - Una sola caja: se escribe cédula/RUC o parte del nombre; busca entre los clientes registrados.
 *  - Si es una cédula/RUC nueva, los datos se recuperan solos y solo falta el correo.
 */
const props = defineProps({
  cliente: { type: Object, required: true },
  bloqueado: { type: Boolean, default: false }, // una orden de venta fija el cliente
  permitirConsumidorFinal: { type: Boolean, default: false },
})
const emit = defineEmits(['elegir'])

const CF = { id: 1, tipo_identificacion: '07', identificacion: '9999999999999', razon_social: 'CONSUMIDOR FINAL' }
const abierto = ref(false)
const q = ref('')
const resultados = ref([])
const buscando = ref(false)
const nuevo = ref(null)
const error = ref('')
const guardando = ref(false)

const esCF = computed(() => props.cliente.tipo_identificacion === '07')
const faltaCliente = computed(() => esCF.value && !props.permitirConsumidorFinal)

function abrir() {
  if (props.bloqueado) return
  abierto.value = true
  q.value = ''
  resultados.value = []
  nuevo.value = null
  error.value = ''
}
const cerrar = () => { abierto.value = false; nuevo.value = null }
function elegir(c) { emit('elegir', c); cerrar() }

let t
watch(q, () => {
  clearTimeout(t)
  nuevo.value = null
  const v = q.value.trim()
  if (v.length < 2) { resultados.value = []; return }
  t = setTimeout(async () => {
    buscando.value = true
    try {
      resultados.value = (await api.get('/clientes', { params: { q: v, limit: 6 } })).data.items
      // Cédula o RUC completos que aún no son clientes: se abre el formulario con los datos recuperados
      if (!resultados.value.length && /^\d{10}$|^\d{13}$/.test(v)) crearConIdentificacion(v)
    } finally { buscando.value = false }
  }, 250)
})
function crearConIdentificacion(id = '') {
  id = id.trim()
  nuevo.value = { tipo_identificacion: /^\d{13}$/.test(id) ? '04' : /^\d{10}$/.test(id) || /^\d+$/.test(id) ? '05' : id ? '06' : '05', identificacion: id, razon_social: '', email: '', telefono: '', direccion: '', contribuyente_especial: false }
  error.value = ''
}
async function guardar() {
  error.value = ''
  guardando.value = true
  try { elegir((await api.post('/clientes', nuevo.value)).data) } catch (e) { error.value = errorMessage(e) } finally { guardando.value = false }
}
</script>

<template>
  <div class="border-b border-line">
    <!-- Cliente actual -->
    <div class="flex items-center gap-3 p-4">
      <span class="grid size-10 shrink-0 place-items-center rounded-full" :class="faltaCliente ? 'bg-warn-tint text-warn-ink' : 'bg-brand-tint text-brand-deep'"><Icon name="user" :size="20" /></span>
      <span class="min-w-0 flex-1">
        <span class="block break-words text-sm font-semibold leading-snug">{{ faltaCliente ? 'Seleccione el cliente' : cliente.razon_social }}</span>
        <span class="num block text-xs text-muted">{{ faltaCliente ? 'Cédula, RUC o nombre' : cliente.identificacion }}<template v-if="cliente.email"> · {{ cliente.email }}</template></span>
      </span>
      <slot name="acciones" />
      <button v-if="!bloqueado && !abierto" type="button" class="cursor-pointer text-[13px] font-semibold text-brand-deep hover:underline" @click="abrir">{{ faltaCliente ? 'Elegir' : 'Cambiar' }}</button>
      <button v-else-if="abierto" type="button" class="cursor-pointer text-[13px] font-semibold text-muted hover:underline" @click="cerrar">Cerrar</button>
    </div>

    <!-- Búsqueda y alta, en el mismo lugar -->
    <div v-if="abierto" class="border-t border-line bg-canvas/60 p-4">
      <label for="ca-q" class="sr-only">Cédula, RUC o nombre del cliente</label>
      <div class="relative">
        <Icon name="search" :size="18" class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted" />
        <input id="ca-q" v-model="q" class="input pl-10" placeholder="Cédula, RUC o nombre del cliente" autocomplete="off" autofocus inputmode="search" />
      </div>
      <ul v-if="resultados.length" class="mt-2 divide-y divide-line rounded-ctl border border-line bg-surface">
        <li v-for="c in resultados" :key="c.id">
          <button type="button" class="flex w-full cursor-pointer items-center justify-between gap-3 px-3 py-2.5 text-left hover:bg-canvas" @click="elegir(c)">
            <span class="min-w-0 break-words text-sm font-medium">{{ c.razon_social }}</span><span class="num shrink-0 text-xs text-muted">{{ c.identificacion }}</span>
          </button>
        </li>
      </ul>
      <p v-else-if="q.trim().length >= 2 && !buscando && !nuevo" class="mt-2 text-sm text-muted">Sin coincidencias.</p>

      <div class="mt-2 flex flex-wrap gap-2">
        <button v-if="permitirConsumidorFinal" type="button" class="btn-outline h-10 px-3" @click="elegir(CF)">Consumidor final</button>
        <button v-if="!nuevo" type="button" class="btn-outline h-10 px-3" @click="crearConIdentificacion(q.trim())"><Icon name="plus" :size="16" /> Nuevo cliente</button>
      </div>

    </div>
  </div>
  <!-- Alta de cliente: ventana flotante -->
  <Teleport to="body">
    <ModalDialog v-if="nuevo" title="Nuevo cliente" width="560px" @close="nuevo = null">
      <form id="form-ca" class="flex flex-col gap-3" @submit.prevent="guardar">
        <div role="alert" v-if="error" class="rounded-ctl bg-bad-tint px-3 py-2 text-sm font-medium text-bad-ink">{{ error }}</div>
        <IdentificacionPersona id="ca-id" v-model:identificacion="nuevo.identificacion" v-model:tipo="nuevo.tipo_identificacion" v-model:nombre="nuevo.razon_social" v-model:direccion="nuevo.direccion" :con-direccion="true" etiqueta="Cédula o RUC" @encontrado="(c) => { if (c.contribuyente_especial !== undefined) nuevo.contribuyente_especial = !!c.contribuyente_especial }" />
        <div class="grid gap-3 sm:grid-cols-2">
          <div><label for="ca-em" class="label">Correo</label><input id="ca-em" v-model="nuevo.email" type="email" class="input" inputmode="email" /></div>
          <div><label for="ca-tel" class="label">Teléfono</label><input id="ca-tel" v-model="nuevo.telefono" class="input" inputmode="tel" /></div>
          <label class="flex items-center gap-2 text-sm sm:col-span-2"><input v-model="nuevo.contribuyente_especial" type="checkbox" class="size-[18px] accent-brand" /> Contribuyente especial</label>
        </div>
      </form>
      <template #footer>
        <button type="button" class="btn-ghost" @click="nuevo = null">Cancelar</button>
        <button type="submit" form="form-ca" class="btn-primary" :disabled="guardando || !nuevo.razon_social.trim()">{{ guardando ? 'Guardando…' : 'Guardar y usar' }}</button>
      </template>
    </ModalDialog>
  </Teleport>
</template>
