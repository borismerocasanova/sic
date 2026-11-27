<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import IdentificacionPersona from '../components/IdentificacionPersona.vue'
import { api, errorMessage } from '../lib/api'
import { TIPOS_DOCUMENTO } from '../lib/entregas'
import { useToast } from '../stores/toast'

/** Ficha de un instalador externo: identificación, contacto, respaldo legal y datos para el pago. */
const route = useRoute()
const router = useRouter()
const toast = useToast()
const id = Number(route.params.id) || null
const TEXTOS = ['nombre_comercial', 'representante_legal', 'representante_identificacion', 'telefono', 'telefono_alterno', 'email', 'direccion', 'ciudad', 'contacto_nombre', 'contacto_telefono', 'especialidades', 'cobertura', 'banco', 'cuenta_tipo', 'cuenta_numero', 'observaciones']
const f = ref(null)
const tipoRep = ref('05')
const error = ref('')
const guardando = ref(false)
const esRuc = computed(() => f.value?.tipo_identificacion === '04')

onMounted(async () => {
  const base = { tipo_identificacion: '05', identificacion: '', nombre: '', activo: true, documentos: [], ...Object.fromEntries(TEXTOS.map((c) => [c, ''])) }
  if (!id) { f.value = base; return }
  try {
    const { data } = await api.get(`/instaladores/${id}`)
    f.value = {
      ...base, tipo_identificacion: data.tipo_identificacion, identificacion: data.identificacion, nombre: data.nombre, activo: data.activo == 1,
      ...Object.fromEntries(TEXTOS.map((c) => [c, data[c] ?? ''])),
      documentos: data.documentos.map((d) => ({ tipo: d.tipo, numero: d.numero ?? '', entidad: d.entidad ?? '', emitido: d.emitido ?? '', vence: d.vence ?? '', detalle: d.detalle ?? '' })),
    }
  } catch (e) { toast.error(errorMessage(e)); router.replace('/instalaciones/instaladores') }
})
const volver = () => router.push(id ? `/instalaciones/instaladores/${id}` : '/instalaciones/instaladores')
const agregarDocumento = () => f.value.documentos.push({ tipo: '', numero: '', entidad: '', emitido: '', vence: '', detalle: '' })

async function guardar() {
  error.value = ''
  guardando.value = true
  try {
    const { data } = id ? await api.put(`/instaladores/${id}`, f.value) : await api.post('/instaladores', f.value)
    toast.ok('Instalador guardado.')
    router.replace(`/instalaciones/instaladores/${data.id}`)
  } catch (e) { error.value = errorMessage(e) } finally { guardando.value = false }
}
</script>

<template>
  <p v-if="!f" class="text-muted">Cargando…</p>
  <form v-else class="mx-auto flex max-w-4xl flex-col gap-5 pb-6" @submit.prevent="guardar">
    <div class="flex items-center gap-3"><button type="button" class="btn-ghost h-10 px-3" @click="volver">← Volver</button><h1 class="text-xl font-bold">{{ id ? 'Editar instalador' : 'Nuevo instalador' }}</h1></div>

    <section class="card flex flex-col gap-4 p-4 sm:p-5">
      <h2 class="text-base font-bold">Identificación</h2>
      <IdentificacionPersona id="ie-id" v-model:identificacion="f.identificacion" v-model:tipo="f.tipo_identificacion" v-model:nombre="f.nombre" v-model:direccion="f.direccion" con-direccion />
      <div><label for="ie-nc" class="label">Nombre comercial <span class="font-normal text-muted">(opcional)</span></label><input id="ie-nc" v-model="f.nombre_comercial" class="input" maxlength="200" /></div>
      <fieldset class="flex flex-col gap-2">
        <legend class="text-sm font-semibold">Representante legal <span class="font-normal text-muted">({{ esRuc ? 'si es una empresa' : 'opcional' }})</span></legend>
        <IdentificacionPersona id="ie-rep" v-model:identificacion="f.representante_identificacion" v-model:tipo="tipoRep" v-model:nombre="f.representante_legal" :required="false" etiqueta="Cédula del representante" />
      </fieldset>
    </section>

    <section class="card grid gap-3 p-4 sm:grid-cols-2 sm:p-5">
      <h2 class="text-base font-bold sm:col-span-2">Contacto</h2>
      <div><label for="ie-tel" class="label">Teléfono</label><input id="ie-tel" v-model="f.telefono" class="input" maxlength="30" inputmode="tel" required /></div>
      <div><label for="ie-tel2" class="label">Teléfono alterno</label><input id="ie-tel2" v-model="f.telefono_alterno" class="input" maxlength="30" inputmode="tel" /></div>
      <div><label for="ie-em" class="label">Correo</label><input id="ie-em" v-model="f.email" type="email" class="input" maxlength="150" /></div>
      <div><label for="ie-ci" class="label">Ciudad</label><input id="ie-ci" v-model="f.ciudad" class="input" maxlength="80" /></div>
      <div><label for="ie-cn" class="label">Persona de contacto o emergencia</label><input id="ie-cn" v-model="f.contacto_nombre" class="input" maxlength="200" /></div>
      <div><label for="ie-ct" class="label">Teléfono de esa persona</label><input id="ie-ct" v-model="f.contacto_telefono" class="input" maxlength="30" inputmode="tel" /></div>
      <div><label for="ie-es" class="label">Especialidades</label><input id="ie-es" v-model="f.especialidades" class="input" maxlength="300" placeholder="Ej.: aire acondicionado, cámaras, electricidad" /></div>
      <div><label for="ie-co" class="label">Zonas que atiende</label><input id="ie-co" v-model="f.cobertura" class="input" maxlength="300" /></div>
    </section>

    <section class="card flex flex-col gap-3 p-4 sm:p-5">
      <div class="flex flex-wrap items-center justify-between gap-2"><h2 class="text-base font-bold">Documentos legales</h2><button type="button" class="btn-outline h-9 px-3" @click="agregarDocumento"><Icon name="plus" :size="16" /> Agregar documento</button></div>
      <p class="text-xs text-muted">Contrato, certificaciones, licencias, pólizas, IESS, permisos… Con fecha de vencimiento, el sistema avisa cuando estén por vencer o vencidos.</p>
      <p v-if="!f.documentos.length" class="text-sm text-muted">Sin documentos registrados.</p>
      <fieldset v-for="(d, n) in f.documentos" :key="n" class="grid gap-3 rounded-ctl border border-line p-3 sm:grid-cols-3">
        <legend class="sr-only">Documento {{ n + 1 }}</legend>
        <div><label :for="`doc-t${n}`" class="label">Tipo</label><select :id="`doc-t${n}`" v-model="d.tipo" class="input" required><option value="" disabled>Seleccione…</option><option v-for="(nombre, k) in TIPOS_DOCUMENTO" :key="k" :value="k">{{ nombre }}</option></select></div>
        <div><label :for="`doc-n${n}`" class="label">Número</label><input :id="`doc-n${n}`" v-model="d.numero" class="input num" maxlength="60" /></div>
        <div><label :for="`doc-e${n}`" class="label">Emitido por</label><input :id="`doc-e${n}`" v-model="d.entidad" class="input" maxlength="200" /></div>
        <div><label :for="`doc-f${n}`" class="label">Fecha de emisión</label><input :id="`doc-f${n}`" v-model="d.emitido" type="date" class="input" /></div>
        <div><label :for="`doc-v${n}`" class="label">Vence</label><input :id="`doc-v${n}`" v-model="d.vence" type="date" class="input" /></div>
        <div><label :for="`doc-d${n}`" class="label">Detalle</label><input :id="`doc-d${n}`" v-model="d.detalle" class="input" maxlength="300" /></div>
        <div class="flex justify-end sm:col-span-3"><button type="button" class="btn-ghost h-8 px-2 text-bad-ink" @click="f.documentos.splice(n, 1)">Quitar documento</button></div>
      </fieldset>
    </section>

    <section class="card grid gap-3 p-4 sm:grid-cols-3 sm:p-5">
      <h2 class="text-base font-bold sm:col-span-3">Datos para el pago <span class="text-sm font-normal text-muted">(opcional)</span></h2>
      <div><label for="ie-bn" class="label">Banco</label><input id="ie-bn" v-model="f.banco" class="input" maxlength="100" /></div>
      <div><label for="ie-bt" class="label">Tipo de cuenta</label><select id="ie-bt" v-model="f.cuenta_tipo" class="input"><option value="">—</option><option>Ahorros</option><option>Corriente</option></select></div>
      <div><label for="ie-bc" class="label">Número de cuenta</label><input id="ie-bc" v-model="f.cuenta_numero" class="input num" maxlength="30" /></div>
      <div class="sm:col-span-3"><label for="ie-ob" class="label">Observaciones</label><input id="ie-ob" v-model="f.observaciones" class="input" maxlength="500" /></div>
      <label v-if="id" class="flex items-center gap-2 text-sm sm:col-span-3"><input v-model="f.activo" type="checkbox" class="size-[18px] accent-brand" /> Instalador activo (disponible para agendar)</label>
    </section>

    <p v-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink" role="alert">{{ error }}</p>
    <div class="flex justify-end gap-2"><button type="button" class="btn-outline" @click="volver">Cancelar</button><button type="submit" class="btn-primary" :disabled="guardando">{{ guardando ? 'Guardando…' : 'Guardar' }}</button></div>
  </form>
</template>
