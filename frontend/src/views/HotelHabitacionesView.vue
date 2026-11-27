<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { fmtMoney } from '../lib/format'
import { useAuth } from '../stores/auth'
import { useToast } from '../stores/toast'

const router = useRouter()
const toast = useToast()
const auth = useAuth()
const administra = computed(() => auth.can('admin', 'supervisor'))
const tipos = ref([])
const habs = ref([])
const clase = { OCUPADA: 'bg-ok-tint text-ok-ink', LIMPIEZA: 'bg-warn-tint text-warn-ink', MANTENIMIENTO: 'bg-bad-tint text-bad-ink', DISPONIBLE: 'bg-brand-tint text-brand-deep' }
const txt = { OCUPADA: 'Ocupada', LIMPIEZA: 'En limpieza', MANTENIMIENTO: 'Mantenimiento', DISPONIBLE: 'Disponible' }
async function cargar() {
  try { [tipos.value, habs.value] = (await Promise.all([api.get('/hotel/tipos'), api.get('/hotel/habitaciones', { params: { activas: 0 } })])).map((r) => r.data) } catch (e) { toast.error(errorMessage(e)) }
}
onMounted(cargar)
async function estado(h, e) {
  try { await api.post(`/hotel/habitaciones/${h.id}/estado`, { estado: e }); toast.ok(`Habitación ${h.numero}: ${txt[e].toLowerCase()}.`); cargar() } catch (er) { toast.error(errorMessage(er)) }
}
</script>

<template>
  <section class="flex flex-col gap-5">
    <div class="card p-4 sm:p-5">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 class="text-base font-bold">Tipos de habitación y tarifas</h2>
        <button data-atajo="nuevo" v-if="administra" type="button" class="btn-primary h-10" @click="router.push('/hotel/tipos/nuevo')"><Icon name="plus" :size="18" /> Nuevo tipo</button>
      </div>
      <p v-if="!tipos.length" class="py-6 text-center text-sm text-muted">Cree primero los tipos (Sencilla, Doble, Suite…). Cada tipo factura un servicio de hospedaje creado en Productos.</p>
      <div v-else class="mt-3 overflow-x-auto">
        <table class="w-full min-w-[620px] border-collapse text-sm">
          <thead class="bg-canvas"><tr><th class="th">Tipo</th><th class="th text-right">Capacidad</th><th class="th text-right">Tarifa/noche</th><th class="th">Servicio facturado</th><th class="th text-right">Habitaciones</th><th class="th" /></tr></thead>
          <tbody><tr v-for="t in tipos" :key="t.id" :class="t.activo == 1 ? '' : 'opacity-50'">
            <td class="td font-medium">{{ t.nombre }}</td><td class="td num text-right">{{ t.capacidad }}</td><td class="td num text-right">{{ fmtMoney(t.tarifa_noche) }}</td>
            <td class="td"><span class="num text-xs text-muted">{{ t.producto_codigo }}</span> {{ t.producto }}</td><td class="td num text-right">{{ t.habitaciones }}</td>
            <td class="td text-right"><button v-if="administra" type="button" class="btn-ghost h-9 px-3" @click="router.push(`/hotel/tipos/${t.id}`)">Editar</button></td>
          </tr></tbody>
        </table>
      </div>
    </div>

    <div class="card p-4 sm:p-5">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 class="text-base font-bold">Habitaciones</h2>
        <button v-if="administra" type="button" class="btn-primary h-10" :disabled="!tipos.length" @click="router.push('/hotel/habitaciones/nueva')"><Icon name="plus" :size="18" /> Nueva habitación</button>
      </div>
      <p v-if="!habs.length" class="py-6 text-center text-sm text-muted">No hay habitaciones registradas.</p>
      <div v-else class="mt-3 overflow-x-auto">
        <table class="w-full min-w-[720px] border-collapse text-sm">
          <thead class="bg-canvas"><tr><th class="th">N°</th><th class="th">Tipo</th><th class="th">Agencia</th><th class="th">Piso</th><th class="th">Estado</th><th class="th" /></tr></thead>
          <tbody><tr v-for="h in habs" :key="h.id" :class="h.activo == 1 ? '' : 'opacity-50'">
            <td class="td font-medium">{{ h.numero }}</td><td class="td">{{ h.tipo }}</td><td class="td">{{ h.agencia }}</td><td class="td">{{ h.piso }}</td>
            <td class="td"><span class="badge" :class="clase[h.estado_actual]">{{ txt[h.estado_actual] }}</span><span v-if="h.huesped" class="block text-xs text-muted">{{ h.huesped }}</span></td>
            <td class="td whitespace-nowrap text-right">
              <template v-if="h.estado_actual !== 'OCUPADA'">
                <button v-if="h.estado !== 'DISPONIBLE'" type="button" class="btn-outline h-9 px-3" @click="estado(h, 'DISPONIBLE')">Marcar disponible</button>
                <button v-if="h.estado === 'DISPONIBLE'" type="button" class="btn-ghost h-9 px-3" @click="estado(h, 'LIMPIEZA')">Limpieza</button>
                <button v-if="h.estado === 'DISPONIBLE'" type="button" class="btn-ghost h-9 px-3" @click="estado(h, 'MANTENIMIENTO')">Mantenimiento</button>
              </template>
              <button v-if="administra" type="button" class="btn-ghost h-9 px-3" @click="router.push(`/hotel/habitaciones/${h.id}`)">Editar</button>
            </td>
          </tr></tbody>
        </table>
      </div>
    </div>
  </section>
</template>
