<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import ProductoBuscador from '../components/ProductoBuscador.vue'
import { api, errorMessage } from '../lib/api'
import { useToast } from '../stores/toast'

const route = useRoute()
const router = useRouter()
const toast = useToast()
const id = computed(() => (route.params.id ? Number(route.params.id) : null))
const volver = () => router.push(id.value ? `/transferencias/${id.value}` : '/transferencias')
const ests = ref([])
const f = ref({ origen_id: '', destino_id: '', observaciones: '', lineas: [] })
const nuevo = ref(null)
const error = ref('')
const guardando = ref(false)

async function stockOrigen(pid, codigo) {
  if (!f.value.origen_id) return null
  const r = (await api.get('/productos', { params: { q: codigo, limit: 10, establecimiento_id: f.value.origen_id } })).data.items.find((p) => p.id === pid)
  return r ? Number(r.stock) : null
}
onMounted(async () => {
  const cat = (await api.get('/catalogos')).data
  ests.value = cat.establecimientos
  if (!id.value) { f.value.origen_id = cat.agencia_id || ''; return }
  try {
    const t = (await api.get(`/transferencias/${id.value}`)).data
    if (t.estado !== 'BORRADOR') { toast.error('Solo se edita una transferencia en borrador.'); return volver() }
    f.value = { origen_id: t.origen_id, destino_id: t.destino_id, observaciones: t.observaciones ?? '', lineas: t.detalles.map((d) => ({ producto_id: d.producto_id, codigo: d.codigo, nombre: d.nombre, cantidad: Number(d.cantidad), stock: Number(d.stock_origen) })) }
  } catch (e) { toast.error(errorMessage(e)); router.push('/transferencias') }
})
// Al cambiar el origen se vuelve a consultar la existencia de cada línea
watch(() => f.value.origen_id, async () => { for (const l of f.value.lineas) l.stock = await stockOrigen(l.producto_id, l.codigo) })

async function agregar(p) {
  if (!p) return
  nuevo.value = null
  const ex = f.value.lineas.find((l) => l.producto_id === p.id)
  if (ex) { ex.cantidad += 1; return }
  if (p.tipo !== 'BIEN') { toast.error('Solo se transfieren productos (bienes), no servicios.'); return }
  f.value.lineas.push({ producto_id: p.id, codigo: p.codigo, nombre: p.nombre, cantidad: 1, stock: await stockOrigen(p.id, p.codigo) })
}
const excede = (l) => l.stock !== null && Number(l.cantidad) > l.stock
const valido = computed(() => f.value.origen_id && f.value.destino_id && f.value.origen_id !== f.value.destino_id && f.value.lineas.length && f.value.lineas.every((l) => Number(l.cantidad) > 0))
async function guardar() {
  error.value = ''
  guardando.value = true
  try {
    const body = { ...f.value, lineas: f.value.lineas.map((l) => ({ producto_id: l.producto_id, cantidad: Number(l.cantidad) })) }
    const { data } = id.value ? await api.put(`/transferencias/${id.value}`, body) : await api.post('/transferencias', body)
    toast.ok('Transferencia guardada como borrador.')
    router.push(`/transferencias/${data.id}`)
  } catch (e) { error.value = errorMessage(e) } finally { guardando.value = false }
}
</script>

<template>
  <div class="mx-auto flex min-w-0 max-w-3xl flex-col gap-5">
    <div class="flex items-center gap-3"><button type="button" class="btn-ghost h-10 px-3" @click="volver">← {{ id ? 'Transferencia' : 'Transferencias' }}</button><h1 class="text-xl font-bold">{{ id ? 'Editar transferencia' : 'Nueva transferencia' }}</h1></div>

    <section class="card grid gap-4 p-4 sm:grid-cols-2 sm:p-5">
      <div><label for="te-o" class="label">Origen</label><select id="te-o" v-model="f.origen_id" class="input"><option value="">Seleccione…</option><option v-for="e in ests" :key="e.id" :value="e.id">{{ e.codigo }} · {{ e.nombre }}</option></select></div>
      <div><label for="te-d" class="label">Destino</label><select id="te-d" v-model="f.destino_id" class="input"><option value="">Seleccione…</option><option v-for="e in ests.filter((x) => x.id !== f.origen_id)" :key="e.id" :value="e.id">{{ e.codigo }} · {{ e.nombre }}</option></select></div>
      <div class="sm:col-span-2"><label for="te-ob" class="label">Observaciones <span class="font-normal text-muted">(opcional)</span></label><input id="te-ob" v-model="f.observaciones" class="input" maxlength="300" /></div>
    </section>

    <section class="card flex flex-col gap-3 p-4 sm:p-5">
      <h2 class="text-base font-bold">Productos</h2>
      <div><span class="label">Agregar producto</span><ProductoBuscador id="te-prod" :model-value="nuevo" @update:model-value="agregar" /></div>
      <p v-if="!f.lineas.length" class="py-4 text-center text-sm text-muted">Busque y agregue los productos a transferir.</p>
      <ul v-else class="divide-y divide-line">
        <li v-for="(l, i) in f.lineas" :key="l.producto_id" class="flex flex-wrap items-center gap-3 py-3">
          <span class="min-w-0 flex-1 basis-48 text-sm"><span class="num text-xs text-muted">{{ l.codigo }}</span> {{ l.nombre }}
            <span class="block text-xs" :class="excede(l) ? 'font-medium text-bad-ink' : 'text-muted'">{{ l.stock === null ? '' : `Disponible en el origen: ${l.stock}${excede(l) ? ' (insuficiente)' : ''}` }}</span></span>
          <input v-model.number="l.cantidad" type="number" min="0" step="any" class="input num w-28 text-right" :aria-label="`Cantidad de ${l.nombre}`" />
          <button type="button" class="btn-ghost h-10 px-3" :aria-label="`Quitar ${l.nombre}`" @click="f.lineas.splice(i, 1)"><Icon name="x" :size="16" /></button>
        </li>
      </ul>
      <p v-if="f.lineas.some(excede)" class="text-xs text-muted">Hay productos sin existencia suficiente en el origen: no se podrán enviar hasta ajustar la cantidad (salvo que el origen permita vender sin stock).</p>
    </section>

    <p v-if="error" class="rounded-ctl bg-bad-tint px-3 py-2 text-sm font-medium text-bad-ink" role="alert">{{ error }}</p>
    <div class="flex flex-wrap justify-end gap-2"><button type="button" class="btn-outline" @click="volver">Cancelar</button><button type="button" class="btn-primary" :disabled="!valido || guardando" @click="guardar">Guardar borrador</button></div>
  </div>
</template>
