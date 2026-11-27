<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { abrirVentana, escribirEImprimir, htmlCheques, lugarYFecha, textoLetras, textoValor } from '../lib/cheques'
import { useToast } from '../stores/toast'

const route = useRoute()
const router = useRouter()
const toast = useToast()
const cuenta = ref(null)
const f = ref(null)
const guardando = ref(false)
const hoy = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10)
const muestra = { beneficiario: 'NOMBRE DEL BENEFICIARIO DE PRUEBA', monto: 2314.4, fecha: hoy }

onMounted(async () => {
  try {
    cuenta.value = (await api.get('/cheques/cuentas')).data.items.find((c) => c.id == route.params.id) ?? null
    if (!cuenta.value) { toast.error('Cuenta bancaria no encontrada.'); router.replace('/cheques'); return }
    f.value = JSON.parse(JSON.stringify(cuenta.value.formato))
  } catch (e) { toast.error(errorMessage(e)) }
})

const CAMPOS = [['beneficiario', 'Páguese a la orden de'], ['valor', 'Valor en números'], ['letras', 'Valor en letras'], ['lugar', 'Ciudad y fecha']]
// vista previa en porcentajes del cheque
const caja = (clave) => ({ left: `${((Number(f.value[clave].x) + Number(f.value.dx)) / f.value.ancho) * 100}%`, top: `${((Number(f.value[clave].y) + Number(f.value.dy)) / f.value.alto) * 100}%` })
const textos = computed(() => (f.value ? { beneficiario: muestra.beneficiario, valor: textoValor(muestra.monto), letras: textoLetras(muestra.monto), lugar: lugarYFecha(muestra.fecha, f.value) } : {}))

function probar() {
  const w = abrirVentana(toast)
  if (w) escribirEImprimir(w, htmlCheques([{ cheque: muestra, formato: JSON.parse(JSON.stringify(f.value)) }], true))
}
async function guardar() {
  guardando.value = true
  try { f.value = (await api.put(`/cheques/formato/${route.params.id}`, f.value)).data.formato; toast.ok('Formato guardado.') } catch (e) { toast.error(errorMessage(e)) } finally { guardando.value = false }
}
</script>

<template>
  <p v-if="!f" class="text-muted">Cargando…</p>
  <form v-else class="mx-auto flex max-w-4xl flex-col gap-5 pb-6" @submit.prevent="guardar">
    <div class="flex flex-wrap items-center gap-3"><button type="button" class="btn-ghost h-10 px-3" @click="router.push('/cheques')">← Cheques</button><h1 class="text-xl font-bold">Formato de cheque · {{ cuenta.entidad }} {{ cuenta.numero }}</h1></div>

    <section class="card p-4 sm:p-5">
      <p class="mb-2 text-xs text-muted">Vista previa (referencial). Solo se imprimen estos datos, sobre el cheque preimpreso.</p>
      <div class="relative mx-auto w-full max-w-2xl overflow-hidden rounded-ctl border border-dashed border-line bg-white text-[9px] text-black sm:text-xs" :style="{ aspectRatio: `${f.ancho} / ${f.alto}` }">
        <span class="absolute whitespace-nowrap" :style="caja('beneficiario')">{{ textos.beneficiario }}</span>
        <span class="absolute whitespace-nowrap font-bold" :style="caja('valor')">{{ textos.valor }}</span>
        <span class="absolute leading-loose" :style="{ ...caja('letras'), width: `${(f.letras.ancho / f.ancho) * 100}%` }">{{ textos.letras }}</span>
        <span class="absolute whitespace-nowrap" :style="caja('lugar')">{{ textos.lugar }}</span>
      </div>
    </section>

    <section class="card grid gap-4 p-4 sm:grid-cols-4 sm:p-5">
      <h2 class="text-base font-bold sm:col-span-4">Hoja y texto</h2>
      <div><label for="cf-an" class="label">Ancho del cheque (mm)</label><input id="cf-an" v-model.number="f.ancho" type="number" min="100" max="300" step="0.5" class="input num" required /></div>
      <div><label for="cf-al" class="label">Alto del cheque (mm)</label><input id="cf-al" v-model.number="f.alto" type="number" min="50" max="300" step="0.5" class="input num" required /></div>
      <div><label for="cf-dx" class="label">Mover todo a la derecha (mm)</label><input id="cf-dx" v-model.number="f.dx" type="number" min="-50" max="50" step="0.5" class="input num" required /></div>
      <div><label for="cf-dy" class="label">Mover todo abajo (mm)</label><input id="cf-dy" v-model.number="f.dy" type="number" min="-50" max="50" step="0.5" class="input num" required /></div>
      <div><label for="cf-lt" class="label">Tamaño de letra (pt)</label><input id="cf-lt" v-model.number="f.letra" type="number" min="6" max="16" step="0.5" class="input num" required /></div>
      <div><label for="cf-ci" class="label">Ciudad</label><input id="cf-ci" v-model="f.ciudad" class="input" maxlength="60" /></div>
      <div class="sm:col-span-2"><label for="cf-fe" class="label">Formato de fecha</label><select id="cf-fe" v-model="f.formato_fecha" class="input"><option value="iso">Año-mes-día (2026-11-26)</option><option value="dmy">Día/mes/año (26/11/2026)</option><option value="largo">En palabras (26 de noviembre de 2026)</option></select></div>
    </section>

    <section class="card p-4 sm:p-5">
      <h2 class="text-base font-bold">Posición de cada dato <span class="text-sm font-normal text-muted">(mm desde la esquina superior izquierda del cheque)</span></h2>
      <div class="mt-3 flex flex-col gap-3">
        <fieldset v-for="[clave, nombre] in CAMPOS" :key="clave" class="grid items-end gap-3 sm:grid-cols-[1fr_120px_120px_120px]">
          <legend class="sr-only">{{ nombre }}</legend><span class="self-center text-sm font-medium">{{ nombre }}</span>
          <div><label :for="`cf-${clave}-x`" class="label">Izquierda</label><input :id="`cf-${clave}-x`" v-model.number="f[clave].x" type="number" min="0" max="300" step="0.5" class="input num" required /></div>
          <div><label :for="`cf-${clave}-y`" class="label">Arriba</label><input :id="`cf-${clave}-y`" v-model.number="f[clave].y" type="number" min="0" max="300" step="0.5" class="input num" required /></div>
          <div v-if="clave === 'letras'"><label for="cf-letras-w" class="label">Ancho</label><input id="cf-letras-w" v-model.number="f.letras.ancho" type="number" min="30" max="300" step="0.5" class="input num" required /></div>
        </fieldset>
      </div>
    </section>

    <p class="text-sm text-muted">Imprima la prueba en una hoja en blanco (con escala 100 % y sin márgenes), superpóngala a contraluz sobre un cheque y ajuste hasta que coincida. El borde punteado solo sale en la prueba.</p>
    <div class="flex flex-wrap justify-end gap-2"><button data-atajo="imprimir" type="button" class="btn-outline" @click="probar"><Icon name="factura" :size="16" /> Imprimir prueba</button><button type="submit" class="btn-primary" :disabled="guardando">{{ guardando ? 'Guardando…' : 'Guardar formato' }}</button></div>
  </form>
</template>
