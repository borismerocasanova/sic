<script setup>
import { onMounted, ref } from 'vue'
import Icon from '../components/Icon.vue'
import DrawerDialog from '../components/DrawerDialog.vue'
import { api, assetUrl, errorMessage } from '../lib/api'
import { useDialogo } from '../stores/dialogo'
import { useToast } from '../stores/toast'

const toast = useToast()
const dialogo = useDialogo()
const items = ref([])
const tipos = ref({})
const cargando = ref(true)
const formE = ref(null) // establecimiento en edición
const formP = ref(null) // punto de emisión en edición
const error = ref('')
const subiendo = ref(null)

async function cargar() {
  const { data } = await api.get('/establecimientos')
  items.value = data.items
  tipos.value = data.tipos
  cargando.value = false
}
onMounted(cargar)

// ---------- Establecimiento
const nuevoE = () => { error.value = ''; formE.value = { codigo: String(items.value.length + 1).padStart(3, '0'), nombre: '', tipo: items.value.length ? 'SUCURSAL' : 'MATRIZ', nombre_comercial: '', direccion: '', telefono: '', email: '', permite_venta_sin_stock: false, activo: true } }
const editarE = (e) => { error.value = ''; formE.value = { ...e, permite_venta_sin_stock: e.permite_venta_sin_stock == 1, nombre_comercial: e.nombre_comercial ?? '', telefono: e.telefono ?? '', email: e.email ?? '', activo: e.activo == 1 } }
async function guardarE() {
  error.value = ''
  try {
    const f = formE.value
    if (f.id) await api.put(`/establecimientos/${f.id}`, f)
    else await api.post('/establecimientos', f)
    toast.ok('Establecimiento guardado.')
    formE.value = null
    cargar()
  } catch (e) { error.value = errorMessage(e) }
}

async function subirLogo(e, ev) {
  const file = ev.target.files[0]
  ev.target.value = ''
  if (!file) return
  subiendo.value = e.id
  try {
    const fd = new FormData()
    fd.append('logo', file)
    await api.post(`/establecimientos/${e.id}/logo`, fd)
    toast.ok('Logo actualizado.')
    await cargar()
  } catch (err) { toast.error(errorMessage(err)) } finally { subiendo.value = null }
}

// ---------- Punto de emisión
const nuevoP = (e) => {
  error.value = ''
  const sig = String(Math.max(0, ...e.puntos.map((p) => Number(p.codigo))) + 1).padStart(3, '0')
  formP.value = { establecimiento_id: e.id, establecimiento: e.codigo, codigo: sig, descripcion: '', secuencial_inicial: 1, activo: true, ventas: 0 }
}
const editarP = (e, p) => {
  error.value = ''
  formP.value = { ...p, establecimiento: e.codigo, secuencial_inicial: Number(p.ultimo_secuencial) + 1, activo: p.activo == 1, ventas: Number(p.ventas) }
}
async function guardarP() {
  error.value = ''
  try {
    const f = formP.value
    if (f.id) await api.put(`/puntos-emision/${f.id}`, f)
    else await api.post('/puntos-emision', f)
    toast.ok('Punto de emisión guardado.')
    formP.value = null
    cargar()
  } catch (e) { error.value = errorMessage(e) }
}
async function cambiarEstado(ruta, activo, aviso) {
  if (!activo && !(await dialogo.confirmar(aviso, { titulo: 'Anular', aceptar: 'Anular', peligro: true }))) return
  try {
    await api.put(ruta, { activo })
    toast.ok(activo ? 'Reactivado.' : 'Anulado.')
    cargar()
  } catch (e) { toast.error(errorMessage(e)) }
}
const anularE = (e) => cambiarEstado(`/establecimientos/${e.id}/estado`, e.activo != 1, `¿Anular el establecimiento ${e.codigo} · ${e.nombre}? Se anularán también sus puntos de emisión y dejará de ofrecerse para vender, comprar y asignar stock. Los comprobantes emitidos se conservan.`)
const anularP = (e, p) => cambiarEstado(`/puntos-emision/${p.id}/estado`, p.activo != 1, `¿Anular el punto de emisión ${e.codigo}-${p.codigo}? Los usuarios asignados no podrán abrir caja en él. Los comprobantes emitidos y la numeración se conservan.`)
const proximo = (p) => String(Number(p.ultimo_secuencial) + 1).padStart(9, '0')
</script>

<template>
  <div class="flex flex-col gap-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <p class="max-w-2xl text-sm text-muted">
        Cada establecimiento corresponde a una agencia registrada en el SRI (serie <span class="num">001</span>, <span class="num">002</span>…). Dentro de cada uno, los puntos de emisión llevan su propia numeración de facturas.
      </p>
      <button data-atajo="nuevo" type="button" class="btn-primary" @click="nuevoE"><Icon name="plus" :size="18" /> Nuevo establecimiento</button>
    </div>

    <p v-if="cargando" class="text-muted">Cargando…</p>

    <section v-for="e in items" :key="e.id" class="card overflow-hidden" :class="e.activo == 1 ? '' : 'opacity-70'">
      <header class="flex flex-wrap items-center gap-4 border-b border-line p-5">
        <div class="grid size-16 shrink-0 place-items-center overflow-hidden rounded-xl border border-line bg-surface">
          <img v-if="e.logo_url" :src="assetUrl(e.logo_url)" :alt="`Logo ${e.nombre}`" class="max-h-full max-w-full object-contain" />
          <Icon v-else name="empresa" :size="28" class="text-muted" />
        </div>
        <div class="min-w-0 flex-1">
          <div class="flex flex-wrap items-center gap-2">
            <h2 class="text-lg font-bold">{{ e.nombre }}</h2>
            <span class="badge num bg-brand-tint text-brand-deep">{{ e.codigo }}</span>
            <span class="badge bg-canvas text-ink-2">{{ tipos[e.tipo] ?? e.tipo }}</span>
            <span v-if="e.activo != 1" class="badge bg-bad-tint text-bad-ink">Anulado</span>
            <span v-if="e.permite_venta_sin_stock == 1" class="badge bg-accent-tint text-accent-ink">Vende sin stock</span>
          </div>
          <p v-if="e.nombre_comercial" class="text-sm font-medium text-ink-2">{{ e.nombre_comercial }}</p>
          <p class="text-sm text-ink-2">{{ e.direccion }}</p>
          <p class="text-xs text-muted">{{ [e.telefono, e.email].filter(Boolean).join(' · ') }}</p>
        </div>
        <div class="flex flex-wrap gap-2">
          <label class="btn-outline cursor-pointer" :class="subiendo === e.id ? 'pointer-events-none opacity-50' : ''">
            {{ subiendo === e.id ? 'Subiendo…' : 'Cambiar logo' }}
            <input type="file" accept="image/jpeg,image/png,image/webp" class="sr-only" @change="subirLogo(e, $event)" />
          </label>
          <button type="button" class="btn-outline" @click="editarE(e)"><Icon name="edit" :size="16" /> Editar</button>
          <button type="button" class="btn-outline" :class="e.activo == 1 ? 'text-bad-ink' : ''" @click="anularE(e)">{{ e.activo == 1 ? 'Anular' : 'Reactivar' }}</button>
        </div>
      </header>

      <div class="p-5">
        <div class="mb-3 flex items-center justify-between">
          <h3 class="text-base font-semibold">Puntos de emisión</h3>
          <button type="button" class="btn-ghost h-9" @click="nuevoP(e)"><Icon name="plus" :size="16" /> Agregar punto</button>
        </div>
        <div class="overflow-x-auto">
          <table class="w-full min-w-[640px] border-collapse text-sm">
            <thead class="bg-canvas"><tr><th class="th">Serie</th><th class="th">Descripción</th><th class="th">Próxima factura</th><th class="th text-right">Emitidas</th><th class="th text-right">Usuarios</th><th class="th">Estado</th><th class="th"><span class="sr-only">Acciones</span></th></tr></thead>
            <tbody>
              <tr v-for="p in e.puntos" :key="p.id">
                <td class="td num font-medium">{{ e.codigo }}-{{ p.codigo }}</td>
                <td class="td">{{ p.descripcion }}</td>
                <td class="td num text-ink-2">{{ e.codigo }}-{{ p.codigo }}-{{ proximo(p) }}</td>
                <td class="td num text-right">{{ p.ventas }}</td>
                <td class="td num text-right">{{ p.usuarios }}</td>
                <td class="td"><span class="badge" :class="p.activo == 1 ? 'bg-ok-tint text-ok-ink' : 'bg-bad-tint text-bad-ink'">{{ p.activo == 1 ? 'Activo' : 'Anulado' }}</span></td>
                <td class="td whitespace-nowrap text-right"><button type="button" class="btn-outline h-9 px-3" aria-label="Editar punto de emisión" @click="editarP(e, p)"><Icon name="edit" :size="16" /></button>
                  <button type="button" class="btn-ghost h-9 px-3" :class="p.activo == 1 ? 'text-bad-ink' : ''" :disabled="p.activo != 1 && e.activo != 1" @click="anularP(e, p)">{{ p.activo == 1 ? 'Anular' : 'Reactivar' }}</button></td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </section>
  </div>

  <DrawerDialog v-if="formE" :title="formE.id ? 'Editar establecimiento' : 'Nuevo establecimiento'" width="620px" @close="formE = null">
    <form id="form-est" class="grid gap-4 sm:grid-cols-2" @submit.prevent="guardarE">
      <div role="alert" v-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink sm:col-span-2">{{ error }}</div>
      <div><label for="e-cod" class="label">Código SRI (3 dígitos)</label><input id="e-cod" v-model="formE.codigo" class="input num" maxlength="3" inputmode="numeric" required :disabled="formE.ventas > 0" /><p v-if="formE.ventas > 0" class="mt-1 text-xs text-muted">Ya tiene comprobantes: el código no se puede cambiar.</p></div>
      <div><label for="e-nom" class="label">Nombre interno de la agencia</label><input id="e-nom" v-model="formE.nombre" class="input" required /></div>
      <div><label for="e-tipo" class="label">Tipo de establecimiento</label><select id="e-tipo" v-model="formE.tipo" class="input" required><option v-for="(n, k) in tipos" :key="k" :value="k">{{ n }}</option></select></div>
      <div class="sm:col-span-2"><label for="e-nc" class="label">Nombre comercial (fantasía en el SRI)</label><input id="e-nc" v-model="formE.nombre_comercial" class="input" /><p class="mt-1 text-xs text-muted">Se imprime como nombre comercial en las facturas de este establecimiento.</p></div>
      <div class="sm:col-span-2"><label for="e-dir" class="label">Dirección del establecimiento</label><input id="e-dir" v-model="formE.direccion" class="input" required /><p class="mt-1 text-xs text-muted">Debe coincidir con la registrada en el SRI: se imprime en la factura.</p></div>
      <div><label for="e-tel" class="label">Teléfonos del establecimiento</label><input id="e-tel" v-model="formE.telefono" class="input" /></div>
      <div><label for="e-em" class="label">Correo del establecimiento</label><input id="e-em" v-model="formE.email" type="email" class="input" /></div>
      <label class="flex items-start gap-2 text-sm sm:col-span-2"><input v-model="formE.permite_venta_sin_stock" type="checkbox" class="mt-0.5 size-[18px] accent-brand" /><span>Permitir facturar productos sin stock<span class="block text-xs text-muted">Si se activa, las ventas y las órdenes que despachan de este establecimiento no se bloquean por falta de existencias: el stock queda en negativo hasta registrar la compra o el ajuste.</span></span></label>
      <p v-if="!formE.id" class="text-xs text-muted sm:col-span-2">Se creará con el punto de emisión 001 (Caja 1).</p>
    </form>
    <template #footer><button type="button" class="btn-ghost" @click="formE = null">Cancelar</button><button type="submit" form="form-est" class="btn-primary">Guardar</button></template>
  </DrawerDialog>

  <DrawerDialog v-if="formP" :title="formP.id ? 'Editar punto de emisión' : 'Nuevo punto de emisión'" width="520px" @close="formP = null">
    <form id="form-pto" class="grid gap-4 sm:grid-cols-2" @submit.prevent="guardarP">
      <div role="alert" v-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink sm:col-span-2">{{ error }}</div>
      <div><label for="p-cod" class="label">Código (3 dígitos)</label><input id="p-cod" v-model="formP.codigo" class="input num" maxlength="3" inputmode="numeric" required :disabled="formP.ventas > 0" /></div>
      <div><label for="p-ser" class="label">Serie</label><input id="p-ser" class="input num" :value="`${formP.establecimiento}-${formP.codigo}`" disabled /></div>
      <div class="sm:col-span-2"><label for="p-des" class="label">Descripción</label><input id="p-des" v-model="formP.descripcion" class="input" placeholder="Caja 2, Mostrador…" required /></div>
      <div class="sm:col-span-2">
        <label for="p-sec" class="label">Primer secuencial de factura</label>
        <input id="p-sec" v-model.number="formP.secuencial_inicial" type="number" min="1" class="input num" :disabled="formP.ventas > 0" />
        <p class="mt-1 text-xs text-muted">{{ formP.ventas > 0 ? 'Ya emitió comprobantes: la numeración la controla el sistema.' : 'Use el siguiente número al último autorizado en el SRI si ya facturó con esta serie.' }}</p>
      </div>
    </form>
    <template #footer><button type="button" class="btn-ghost" @click="formP = null">Cancelar</button><button type="submit" form="form-pto" class="btn-primary">Guardar</button></template>
  </DrawerDialog>
</template>
