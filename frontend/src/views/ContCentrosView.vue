<script setup>
import { onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { useToast } from '../stores/toast'

const router = useRouter()
const toast = useToast()
const centros = ref([])
onMounted(async () => { try { centros.value = (await api.get('/contabilidad/centros')).data } catch (e) { toast.error(errorMessage(e)) } })
</script>

<template>
  <section class="flex flex-col gap-4">
    <div class="flex items-center justify-between gap-3"><p class="text-sm text-muted">Los centros de costo se asignan a las líneas de los asientos manuales y filtran el mayor y el estado de resultados.</p><button data-atajo="nuevo" type="button" class="btn-primary" @click="router.push('/contabilidad/centros/nuevo')"><Icon name="plus" :size="18" /> Nuevo centro</button></div>
    <div class="card p-2 sm:p-4">
      <ul class="divide-y divide-line text-sm"><li v-for="c in centros" :key="c.id" class="flex items-center justify-between gap-3 px-2 py-2.5" :class="c.activo == 1 ? '' : 'opacity-50'"><span><span class="num text-xs text-muted">{{ c.codigo }}</span> <b>{{ c.nombre }}</b></span><button type="button" class="btn-ghost h-9 px-3" @click="router.push(`/contabilidad/centros/${c.id}`)">Editar</button></li></ul>
    </div>
  </section>
</template>
