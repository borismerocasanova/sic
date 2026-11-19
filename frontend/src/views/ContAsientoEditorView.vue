<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import CuentaSelect from '../components/CuentaSelect.vue'
import Icon from '../components/Icon.vue'
import { api, errorMessage } from '../lib/api'
import { fmtMoney, r2 } from '../lib/format'
import { useToast } from '../stores/toast'

const router = useRouter()
const toast = useToast()
const fecha = ref(new Date().toLocaleDateString('en-CA'))
const concepto = ref('')
const centros = ref([])
const nueva = () => ({ cuenta_id: '', detalle: '', centro_id: '', debe: '', haber: '' })
const lineas = ref([nueva(), nueva()])
const error = ref('')
const guardando = ref(false)
onMounted(async () => { centros.value = (await api.get('/contabilidad/centros')).data.filter((c) => c.activo == 1) })
const td = computed(() => r2(lineas.value.reduce((s, l) => s + (Number(l.debe) || 0), 0)))
const th = computed(() => r2(lineas.value.reduce((s, l) => s + (Number(l.haber) || 0), 0)))
const cuadra = computed(() => td.value > 0 && Math.abs(td.value - th.value) < 0.005)
const listo = computed(() => concepto.value.trim() && cuadra.value && lineas.value.filter((l) => l.cuenta_id && (Number(l.debe) > 0 || Number(l.haber) > 0)).length >= 2 && lineas.value.every((l) => !(Number(l.debe) > 0 || Number(l.haber) > 0) || l.cuenta_id))
// Una línea lleva debe o haber, no ambos
const soloUno = (l, campo) => { if (Number(l[campo]) > 0) l[campo === 'debe' ? 'haber' : 'debe'] = '' }
async function guardar() {
  error.value = ''
  guardando.value = true
  try {
    const { data } = await api.post('/contabilidad/asientos', { fecha: fecha.value, concepto: concepto.value, lineas: lineas.value.filter((l) => Number(l.debe) > 0 || Number(l.haber) > 0).map((l) => ({ cuenta_id: l.cuenta_id, detalle: l.detalle, centro_id: l.centro_id || null, debe: Number(l.debe) || 0, haber: Number(l.haber) || 0 })) })
    toast.ok(`Asiento ${data.numero} registrado.`)
    router.push(`/contabilidad/asientos/${data.id}`)
  } catch (e) { error.value = errorMessage(e) } finally { guardando.value = false }
}
</script>

<template>
  <div class="mx-auto flex max-w-5xl flex-col gap-5 pb-6">
    <div class="flex items-center gap-3"><button type="button" class="btn-ghost h-10 px-3" @click="router.push('/contabilidad/asientos')">← Asientos</button><h1 class="text-xl font-bold">Nuevo asiento manual</h1></div>
    <section class="card grid gap-4 p-4 sm:grid-cols-[180px_1fr] sm:p-5">
      <div><label for="am-f" class="label">Fecha</label><input id="am-f" v-model="fecha" type="date" class="input" /></div>
      <div><label for="am-c" class="label">Concepto</label><input id="am-c" v-model="concepto" class="input" maxlength="300" placeholder="Ej.: Pago de arriendo de noviembre" /></div>
    </section>
    <section class="card p-4 sm:p-5">
      <ul class="flex flex-col gap-3">
        <li v-for="(l, i) in lineas" :key="i" class="grid items-end gap-2 rounded-ctl border border-line p-3 lg:grid-cols-[2fr_1.2fr_1fr_110px_110px_auto]">
          <div><label :for="`am-cu${i}`" class="label">Cuenta</label><CuentaSelect :id="`am-cu${i}`" v-model="l.cuenta_id" /></div>
          <div><label :for="`am-d${i}`" class="label">Detalle</label><input :id="`am-d${i}`" v-model="l.detalle" class="input" maxlength="200" /></div>
          <div><label :for="`am-ce${i}`" class="label">Centro</label><select :id="`am-ce${i}`" v-model="l.centro_id" class="input"><option value="">—</option><option v-for="c in centros" :key="c.id" :value="c.id">{{ c.codigo }}</option></select></div>
          <div><label :for="`am-de${i}`" class="label">Debe</label><input :id="`am-de${i}`" v-model="l.debe" type="number" min="0" step="0.01" class="input num text-right" @input="soloUno(l, 'debe')" /></div>
          <div><label :for="`am-ha${i}`" class="label">Haber</label><input :id="`am-ha${i}`" v-model="l.haber" type="number" min="0" step="0.01" class="input num text-right" @input="soloUno(l, 'haber')" /></div>
          <button v-if="lineas.length > 2" type="button" class="btn-ghost h-11 px-3 text-bad-ink" :aria-label="`Quitar la línea ${i + 1}`" @click="lineas.splice(i, 1)"><Icon name="trash" :size="18" /></button>
        </li>
      </ul>
      <button type="button" class="btn-outline mt-3 h-10" @click="lineas.push(nueva())"><Icon name="plus" :size="16" /> Agregar línea</button>
      <div class="mt-4 flex flex-wrap items-center justify-end gap-6 text-sm"><span>Debe <b class="num">{{ fmtMoney(td) }}</b></span><span>Haber <b class="num">{{ fmtMoney(th) }}</b></span><span class="font-semibold" :class="cuadra ? 'text-ok-ink' : 'text-bad-ink'">{{ cuadra ? 'Cuadrado' : `Diferencia ${fmtMoney(td - th)}` }}</span></div>
      <p v-if="error" class="mt-3 rounded-ctl bg-bad-tint px-3 py-2 text-sm font-medium text-bad-ink" role="alert">{{ error }}</p>
    </section>
    <div class="flex justify-end gap-2"><button type="button" class="btn-outline" @click="router.push('/contabilidad/asientos')">Cancelar</button><button type="button" class="btn-primary" :disabled="!listo || guardando" @click="guardar">{{ guardando ? 'Guardando…' : 'Registrar asiento' }}</button></div>
  </div>
</template>
