<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api, errorMessage } from '../lib/api'
import { useToast } from '../stores/toast'

const route = useRoute()
const router = useRouter()
const toast = useToast()
const id = computed(() => (route.params.id ? Number(route.params.id) : null))
const volver = () => router.push('/contabilidad/cuentas')
const f = ref({ codigo: '', nombre: '', tipo: 'ACTIVO', acepta_movimiento: true, es_banco: false, activo: true })
const cuentas = ref([])
const error = ref('')
const guardando = ref(false)
onMounted(async () => {
  try {
    cuentas.value = (await api.get('/contabilidad/cuentas')).data
    if (id.value) {
      const c = cuentas.value.find((x) => x.id == id.value)
      if (!c) throw new Error('Cuenta no encontrada.')
      f.value = { codigo: c.codigo, nombre: c.nombre, tipo: c.tipo, acepta_movimiento: c.acepta_movimiento == 1, es_banco: c.es_banco == 1, activo: c.activo == 1 }
    }
  } catch (e) { toast.error(errorMessage(e)); volver() }
})
const padre = computed(() => { const p = f.value.codigo.split('.').slice(0, -1).join('.'); return p ? cuentas.value.find((c) => c.codigo === p) : null })
const listo = computed(() => /^\d+(\.\d+)*$/.test(f.value.codigo) && f.value.nombre.trim() && (padre.value || f.value.codigo.indexOf('.') < 0))
async function guardar() {
  error.value = ''
  guardando.value = true
  try {
    id.value ? await api.put(`/contabilidad/cuentas/${id.value}`, f.value) : await api.post('/contabilidad/cuentas', f.value)
    toast.ok('Cuenta guardada.')
    volver()
  } catch (e) { error.value = errorMessage(e) } finally { guardando.value = false }
}
</script>

<template>
  <div class="mx-auto flex max-w-2xl flex-col gap-5">
    <div class="flex items-center gap-3"><button type="button" class="btn-ghost h-10 px-3" @click="volver">← Plan de cuentas</button><h1 class="text-xl font-bold">{{ id ? 'Cuenta contable' : 'Nueva cuenta contable' }}</h1></div>
    <section class="card grid gap-4 p-4 sm:grid-cols-2 sm:p-5">
      <div><label for="cc-c" class="label">Código</label><input id="cc-c" v-model="f.codigo" class="input num" maxlength="30" placeholder="1.1.01.03" /><p class="mt-1 text-xs text-muted">{{ padre ? `Dentro de ${padre.codigo} · ${padre.nombre}` : 'Cuenta de primer nivel o falta crear la cuenta superior.' }}</p></div>
      <div><label for="cc-t" class="label">Tipo</label><select id="cc-t" v-model="f.tipo" class="input" :disabled="!!padre"><option v-for="t in ['ACTIVO', 'PASIVO', 'PATRIMONIO', 'INGRESO', 'COSTO', 'GASTO']" :key="t" :value="t">{{ t }}</option></select><p v-if="padre" class="mt-1 text-xs text-muted">Hereda el tipo de la cuenta superior.</p></div>
      <div class="sm:col-span-2"><label for="cc-n" class="label">Nombre</label><input id="cc-n" v-model="f.nombre" class="input" maxlength="150" /></div>
      <label class="flex items-start gap-2 text-sm sm:col-span-2"><input v-model="f.acepta_movimiento" type="checkbox" class="mt-0.5 size-[18px] accent-brand" /><span>Acepta movimientos<span class="block text-xs text-muted">Desmárquela si es una cuenta de grupo que solo agrupa subcuentas.</span></span></label>
      <label class="flex items-start gap-2 text-sm sm:col-span-2"><input v-model="f.es_banco" type="checkbox" class="mt-0.5 size-[18px] accent-brand" /><span>Se concilia con el extracto del banco</span></label>
      <label class="flex items-center gap-2 text-sm sm:col-span-2"><input v-model="f.activo" type="checkbox" class="size-[18px] accent-brand" /> Activa</label>
      <p v-if="error" class="rounded-ctl bg-bad-tint px-3 py-2 text-sm font-medium text-bad-ink sm:col-span-2" role="alert">{{ error }}</p>
    </section>
    <div class="flex justify-end gap-2"><button type="button" class="btn-outline" @click="volver">Cancelar</button><button type="button" class="btn-primary" :disabled="!listo || guardando" @click="guardar">{{ guardando ? 'Guardando…' : 'Guardar' }}</button></div>
  </div>
</template>
