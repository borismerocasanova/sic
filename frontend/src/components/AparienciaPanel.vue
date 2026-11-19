<script setup>
import { computed } from 'vue'
import DrawerDialog from './DrawerDialog.vue'
import Icon from './Icon.vue'
import { COLORES, PLANTILLAS } from '../lib/tema'
import { usePreferencias } from '../stores/preferencias'

const emit = defineEmits(['close'])
const prefs = usePreferencias()

const disenos = [
  { id: 'cinta', nombre: 'Tira de opciones', texto: 'Las opciones del módulo en una tira bajo la barra superior.' },
  { id: 'lateral', nombre: 'Menú lateral', texto: 'Menú a la izquierda con los módulos y sus opciones.' },
  { id: 'minimo', nombre: 'Sin tira ni menú', texto: 'Solo la barra superior; se navega con Módulos y Ctrl + K.' },
]
const temas = [
  { id: 'claro', nombre: 'Claro', icono: 'sol' },
  { id: 'oscuro', nombre: 'Oscuro', icono: 'luna' },
  { id: 'sistema', nombre: 'Automático', texto: 'Sigue al dispositivo', icono: 'config' },
  { id: 'horario', nombre: 'Por horario', texto: 'Oscuro de noche', icono: 'clock' },
]
const horas = Array.from({ length: 24 }, (_, h) => h)
const hh = (h) => `${String(h).padStart(2, '0')}:00`
const colores = computed(() => Object.entries(COLORES))
</script>

<template>
  <DrawerDialog title="Apariencia" width="520px" @close="emit('close')">
    <div class="flex flex-col gap-7">
      <section aria-labelledby="ap-pla">
        <h3 id="ap-pla" class="text-base font-bold">Plantilla de diseño</h3>
        <p class="mt-0.5 text-sm text-muted">Cambia la identidad visual completa. Puede volver a la anterior cuando quiera.</p>
        <div class="mt-3 grid gap-2 sm:grid-cols-2">
          <label v-for="(pl, id) in PLANTILLAS" :key="id" class="flex cursor-pointer flex-col gap-2 rounded-ctl border-2 p-3" :class="prefs.plantilla === id ? 'border-brand bg-brand-tint' : 'border-line'">
            <input type="radio" name="plantilla" :value="id" :checked="prefs.plantilla === id" class="sr-only" @change="prefs.cambiar({ plantilla: id })" />
            <span class="flex h-14 overflow-hidden rounded-lg border border-line" aria-hidden="true">
              <span class="w-5" :style="{ background: id === 'sic3' ? '#16233a' : '#1e2b45' }" />
              <span class="flex flex-1 flex-col gap-1 bg-[#f7f8fa] p-1.5"><span class="h-2 w-2/3 rounded" :style="{ background: id === 'sic3' ? '#1e4d8c' : '#3d68c4' }" /><span class="h-2 w-1/3 rounded" :style="{ background: id === 'sic3' ? '#2fb3bc' : '#e07b45' }" /></span>
            </span>
            <span><span class="block font-semibold">{{ pl.nombre }}</span><span class="text-xs text-muted">{{ pl.texto }}</span></span>
          </label>
        </div>
      </section>

      <section aria-labelledby="ap-dis">
        <h3 id="ap-dis" class="text-base font-bold">Distribución</h3>
        <p class="mt-0.5 text-sm text-muted">En celulares siempre se usa la barra inferior.<template v-if="prefs.plantilla === 'sic3'"> SIC v3 usa el menú lateral por módulos con pestañas; aquí puede elegir «Sin tira ni menú».</template></p>
        <div class="mt-3 grid gap-2">
          <label v-for="d in disenos" :key="d.id" class="flex cursor-pointer items-start gap-3 rounded-ctl border-2 p-3" :class="prefs.diseno === d.id ? 'border-brand bg-brand-tint' : 'border-line'">
            <input type="radio" name="diseno" :value="d.id" :checked="prefs.diseno === d.id" class="mt-1 accent-brand" @change="prefs.cambiar({ diseno: d.id })" />
            <span><span class="block font-semibold">{{ d.nombre }}</span><span class="text-xs text-muted">{{ d.texto }}</span></span>
          </label>
        </div>
      </section>

      <section aria-labelledby="ap-tema">
        <h3 id="ap-tema" class="text-base font-bold">Modo día / noche</h3>
        <div class="mt-3 grid grid-cols-2 gap-2">
          <label v-for="t in temas" :key="t.id" class="flex cursor-pointer items-center gap-3 rounded-ctl border-2 p-3" :class="prefs.tema === t.id ? 'border-brand bg-brand-tint' : 'border-line'">
            <input type="radio" name="tema" :value="t.id" :checked="prefs.tema === t.id" class="sr-only" @change="prefs.cambiar({ tema: t.id })" />
            <Icon :name="t.icono" :size="20" class="text-brand" />
            <span><span class="block text-sm font-semibold">{{ t.nombre }}</span><span v-if="t.texto" class="text-xs text-muted">{{ t.texto }}</span></span>
          </label>
        </div>
        <div v-if="prefs.tema === 'horario'" class="mt-3 grid grid-cols-2 gap-3">
          <div><label for="ap-hn" class="label">Oscuro desde</label><select id="ap-hn" class="input" :value="prefs.horaOscuro" @change="prefs.cambiar({ horaOscuro: Number($event.target.value) })"><option v-for="h in horas" :key="h" :value="h">{{ hh(h) }}</option></select></div>
          <div><label for="ap-hd" class="label">Claro desde</label><select id="ap-hd" class="input" :value="prefs.horaClaro" @change="prefs.cambiar({ horaClaro: Number($event.target.value) })"><option v-for="h in horas" :key="h" :value="h">{{ hh(h) }}</option></select></div>
        </div>
        <p class="mt-2 text-xs text-muted">Ahora se muestra el modo {{ prefs.modo }}.</p>
      </section>

      <section aria-labelledby="ap-col">
        <h3 id="ap-col" class="text-base font-bold">Color del sistema</h3>
        <div class="mt-3 grid grid-cols-3 gap-2">
          <button v-for="[id, c] in colores" :key="id" type="button" class="flex cursor-pointer items-center gap-2.5 rounded-ctl border-2 p-2.5 text-left text-sm font-medium" :class="prefs.color === id ? 'border-brand bg-brand-tint' : 'border-line'" :aria-pressed="prefs.color === id" @click="prefs.cambiar({ color: id })">
            <span class="grid size-7 shrink-0 place-items-center rounded-full" :style="{ background: c.brand }"><Icon v-if="prefs.color === id" name="check" :size="14" class="text-white" /></span>{{ c.nombre }}
          </button>
        </div>
      </section>
    </div>
    <template #footer><button type="button" class="btn-primary" @click="emit('close')">Listo</button></template>
  </DrawerDialog>
</template>
