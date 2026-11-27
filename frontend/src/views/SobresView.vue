<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import Icon from '../components/Icon.vue'
import IdentificacionPersona from '../components/IdentificacionPersona.vue'
import { api, errorMessage } from '../lib/api'
import { useAuth } from '../stores/auth'
import { useToast } from '../stores/toast'

const auth = useAuth()
const toast = useToast()
const vacio = () => ({ razon_social: '', identificacion: '', direccion: '', telefono: '' })
const datosDe = (p) => ({ razon_social: p.razon_social ?? '', identificacion: p.identificacion ?? '', direccion: p.direccion ?? '', telefono: p.telefono ?? '' })

// ---- Remitente
const remitente = ref(vacio())
const tipoRemitente = ref('04')
const predeterminado = ref(vacio())
const personalizado = ref(false)
const editando = ref(false)
const guardando = ref(false)
const puedeGuardar = computed(() => auth.can('admin', 'supervisor'))
function recibir(d) {
  predeterminado.value = datosDe(d.remitente)
  remitente.value = datosDe(d.remitente)
  const id = remitente.value.identificacion
  tipoRemitente.value = /^\d{13}$/.test(id) ? '04' : /^\d{10}$/.test(id) ? '05' : id ? '06' : '05'
  personalizado.value = d.personalizado
}
const modificado = computed(() => JSON.stringify(remitente.value) !== JSON.stringify(predeterminado.value))
async function guardarRemitente(restablecer = false) {
  guardando.value = true
  try {
    recibir((await api.put('/sobres/remitente', restablecer ? { restablecer: true } : remitente.value)).data)
    editando.value = false
    toast.ok(restablecer ? 'Se usarán los datos de la empresa.' : 'Remitente predeterminado guardado.')
  } catch (e) { toast.error(errorMessage(e)) } finally { guardando.value = false }
}
onMounted(async () => { try { recibir((await api.get('/sobres/remitente')).data) } catch (e) { toast.error(errorMessage(e)) } })

// ---- Destinatario
const puedeProveedores = computed(() => auth.can('admin', 'supervisor'))
const origen = ref('clientes')
const q = ref('')
const resultados = ref([])
const buscando = ref(false)
const destinatario = ref(null)
let espera
let consulta = 0
watch([q, origen], () => {
  clearTimeout(espera)
  const actual = ++consulta
  resultados.value = []
  buscando.value = q.value.trim().length >= 2
  if (!buscando.value) return
  espera = setTimeout(async () => {
    try {
      const { data } = await api.get(`/${origen.value}`, { params: { q: q.value.trim(), limit: 8 } })
      if (actual === consulta) resultados.value = data.items.filter((p) => p.identificacion !== '9999999999999')
    } catch (e) { toast.error(errorMessage(e)) } finally { if (actual === consulta) buscando.value = false }
  }, 250)
})
function elegir(p) { destinatario.value = datosDe(p); q.value = '' }
const faltantes = computed(() => (destinatario.value
  ? [['direccion', 'dirección'], ['telefono', 'teléfono']].filter(([k]) => !destinatario.value[k].trim()).map(([, n]) => n)
  : []))

// ---- Sobre
const TAMANOS = [
  { id: 'oficio', nombre: 'Sobre oficio (24,1 × 10,5 cm)', ancho: 241, alto: 105 },
  { id: 'dl', nombre: 'Sobre DL (22 × 11 cm)', ancho: 220, alto: 110 },
  { id: 'c5', nombre: 'Sobre C5 (22,9 × 16,2 cm)', ancho: 229, alto: 162 },
  { id: 'c4', nombre: 'Sobre manila A4 / C4 (32,4 × 22,9 cm)', ancho: 324, alto: 229 },
  { id: 'otro', nombre: 'Otra medida' },
]
const CLAVE = 'sic_sobre'
const leer = () => { try { return JSON.parse(localStorage.getItem(CLAVE)) ?? {} } catch { return {} } }
const guardado = leer()
const tamano = ref(TAMANOS.some((t) => t.id === guardado.tamano) ? guardado.tamano : 'oficio')
const propio = ref({ ancho: guardado.ancho || 230, alto: guardado.alto || 110 })
const conRemitente = ref(guardado.conRemitente ?? true)
watch([tamano, propio, conRemitente], () => {
  try { localStorage.setItem(CLAVE, JSON.stringify({ tamano: tamano.value, ...propio.value, conRemitente: conRemitente.value })) } catch { /* sin almacenamiento */ }
}, { deep: true })
const medida = computed(() => {
  const t = TAMANOS.find((x) => x.id === tamano.value)
  if (t.ancho) return t
  const limitar = (v, min, max) => Math.min(max, Math.max(min, Number(v) || min))
  return { ancho: limitar(propio.value.ancho, 100, 450), alto: limitar(propio.value.alto, 70, 350) }
})
const lineas = (p) => [['C.I./RUC', p.identificacion], ['Dirección', p.direccion], ['Teléfono', p.telefono]].filter(([, v]) => v.trim())
const listo = computed(() => !!destinatario.value?.razon_social.trim() && (!conRemitente.value || !!remitente.value.razon_social.trim()))

const esc = (v) => String(v ?? '').replace(/[&<>"]/g, (m) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[m]))
function imprimir() {
  if (!listo.value) { toast.error(destinatario.value ? 'Complete el nombre del remitente y del destinatario.' : 'Seleccione el destinatario.'); return }
  const { ancho, alto } = medida.value
  const grande = ancho >= 300
  const bloque = (clase, titulo, p) => `<div class="${clase}"><div class="t">${titulo}</div><div class="n">${esc(p.razon_social)}</div>${lineas(p).map(([k, v]) => `<div><b>${k}:</b> ${esc(v)}</div>`).join('')}</div>`
  const html = `<!doctype html><html lang="es"><head><meta charset="utf-8"><title>Sobre · ${esc(destinatario.value.razon_social)}</title><style>
    @page{size:${ancho}mm ${alto}mm;margin:0}*{box-sizing:border-box}html,body{margin:0;padding:0}
    .sobre{position:relative;width:${ancho}mm;height:${alto - 1}mm;overflow:hidden;font-family:Arial,Helvetica,sans-serif;color:#000;line-height:1.35;overflow-wrap:anywhere}
    .rem{position:absolute;left:10mm;top:9mm;width:45%;font-size:${grande ? 11 : 9}pt}
    .des{position:absolute;left:44%;right:10mm;top:46%;font-size:${grande ? 15 : 12}pt}
    .t{font-size:.75em;font-weight:700;letter-spacing:.08em;border-bottom:1px solid #000;margin-bottom:1.5mm}.n{font-weight:700;font-size:1.15em;text-transform:uppercase}
  </style></head><body><div class="sobre">${conRemitente.value ? bloque('rem', 'REMITENTE', remitente.value) : ''}${bloque('des', 'DESTINATARIO', destinatario.value)}</div></body></html>`
  const w = window.open('', '_blank')
  if (!w) { toast.error('El navegador bloqueó la ventana de impresión. Permita las ventanas emergentes para este sitio.'); return }
  w.document.write(html)
  w.document.close()
  w.focus()
  w.print()
}
</script>

<template>
  <div class="mx-auto flex max-w-5xl flex-col gap-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <p class="text-sm text-muted">Imprima los datos de envío directamente en el sobre.</p>
      <button data-atajo="imprimir" type="button" class="btn-primary" :disabled="!listo" @click="imprimir"><Icon name="factura" :size="16" /> Imprimir sobre</button>
    </div>

    <div class="grid items-start gap-5 lg:grid-cols-2">
      <section class="card flex flex-col gap-3 p-5">
        <div class="flex items-center justify-between gap-3">
          <h2 class="font-semibold">Remitente</h2>
          <button v-if="!editando" type="button" class="btn-outline h-9 px-3" @click="editando = true">Editar</button>
          <button v-else type="button" class="btn-ghost h-9 px-3" @click="editando = false">Listo</button>
        </div>
        <template v-if="editando">
          <IdentificacionPersona id="rem" v-model:identificacion="remitente.identificacion" v-model:tipo="tipoRemitente" v-model:nombre="remitente.razon_social" v-model:direccion="remitente.direccion" con-direccion :required="false" />
          <div><label for="rem-tel" class="label">Teléfono</label><input id="rem-tel" v-model="remitente.telefono" class="input" maxlength="30" /></div>
          <div class="flex flex-wrap gap-2">
            <button v-if="puedeGuardar" type="button" class="btn-primary h-9 px-3" :disabled="guardando || !modificado || !remitente.razon_social.trim()" @click="guardarRemitente()">Guardar como predeterminado</button>
            <button v-if="modificado" type="button" class="btn-ghost h-9 px-3" @click="remitente = { ...predeterminado }">Deshacer cambios</button>
            <button v-if="puedeGuardar && personalizado" type="button" class="btn-ghost h-9 px-3" :disabled="guardando" @click="guardarRemitente(true)">Usar datos de la empresa</button>
          </div>
          <p class="text-xs text-muted">{{ puedeGuardar ? 'Si no guarda, los cambios se aplican solo a esta impresión.' : 'Los cambios se aplican solo a esta impresión. El predeterminado lo guarda un administrador o supervisor.' }}</p>
        </template>
        <dl v-else class="grid gap-1 text-sm">
          <dd class="font-semibold">{{ remitente.razon_social || 'Sin nombre' }}</dd>
          <dd v-for="[k, v] in lineas(remitente)" :key="k" class="break-words"><span class="text-muted">{{ k }}:</span> {{ v }}</dd>
        </dl>
        <label class="flex items-center gap-2 text-sm"><input v-model="conRemitente" type="checkbox" class="size-[18px] accent-brand" /> Imprimir el remitente (desmarque si el sobre ya viene membretado)</label>
      </section>

      <section class="card flex flex-col gap-3 p-5">
        <h2 class="font-semibold">Destinatario</h2>
        <div v-if="puedeProveedores" class="flex gap-4 text-sm" role="radiogroup" aria-label="Buscar en">
          <label class="flex items-center gap-2"><input v-model="origen" type="radio" value="clientes" class="accent-brand" /> Cliente</label>
          <label class="flex items-center gap-2"><input v-model="origen" type="radio" value="proveedores" class="accent-brand" /> Proveedor</label>
        </div>
        <div>
          <label for="des-q" class="label">Buscar {{ origen === 'clientes' ? 'cliente' : 'proveedor' }} por nombre, cédula o RUC</label>
          <input id="des-q" v-model="q" class="input" autocomplete="off" />
          <p v-if="buscando" class="mt-1 text-xs text-muted" role="status">Buscando…</p>
          <p v-else-if="q.trim().length >= 2 && !resultados.length" class="mt-1 text-xs text-muted" role="status">Sin resultados.</p>
          <ul v-if="resultados.length" class="mt-2 divide-y divide-line rounded-ctl border border-line">
            <li v-for="p in resultados" :key="p.id"><button type="button" class="flex w-full cursor-pointer items-center justify-between gap-3 px-3 py-2 text-left hover:bg-canvas" @click="elegir(p)"><span class="break-words text-sm font-medium">{{ p.razon_social }}</span><span class="num text-xs text-muted">{{ p.identificacion }}</span></button></li>
          </ul>
        </div>
        <template v-if="destinatario">
          <p v-if="faltantes.length" class="rounded-ctl bg-warn-tint px-3 py-2 text-[13px] text-warn-ink" role="status">El registro no tiene {{ faltantes.join(' ni ') }}. Puede completarlo aquí.</p>
          <div><label for="des-n" class="label">Nombres completos / razón social</label><input id="des-n" v-model="destinatario.razon_social" class="input" maxlength="300" /></div>
          <div><label for="des-id" class="label">Cédula o RUC</label><input id="des-id" v-model="destinatario.identificacion" class="input num" maxlength="20" /></div>
          <div><label for="des-d" class="label">Dirección</label><textarea id="des-d" v-model="destinatario.direccion" class="input h-auto py-2" rows="2" maxlength="300"></textarea></div>
          <div><label for="des-t" class="label">Teléfono</label><input id="des-t" v-model="destinatario.telefono" class="input" maxlength="30" /></div>
          <p class="text-xs text-muted">Lo que modifique aquí solo cambia el sobre, no la ficha del {{ origen === 'clientes' ? 'cliente' : 'proveedor' }}.</p>
        </template>
      </section>
    </div>

    <section class="card flex flex-col gap-4 p-5">
      <div class="flex flex-wrap items-end gap-3">
        <div class="min-w-64"><label for="sob-tam" class="label">Tamaño del sobre</label><select id="sob-tam" v-model="tamano" class="input"><option v-for="t in TAMANOS" :key="t.id" :value="t.id">{{ t.nombre }}</option></select></div>
        <template v-if="tamano === 'otro'">
          <div class="w-28"><label for="sob-an" class="label">Ancho (mm)</label><input id="sob-an" v-model.number="propio.ancho" type="number" min="100" max="450" class="input num" /></div>
          <div class="w-28"><label for="sob-al" class="label">Alto (mm)</label><input id="sob-al" v-model.number="propio.alto" type="number" min="70" max="350" class="input num" /></div>
        </template>
      </div>
      <div>
        <p class="mb-1 text-xs text-muted">Vista previa (referencial)</p>
        <div class="relative mx-auto w-full max-w-2xl overflow-hidden rounded-ctl border border-line bg-white text-black" :style="{ aspectRatio: `${medida.ancho} / ${medida.alto}` }">
          <div v-if="conRemitente" class="absolute left-[4%] top-[7%] w-[45%] break-words text-[9px] leading-snug sm:text-xs">
            <p class="border-b border-black text-[0.75em] font-bold tracking-wider">REMITENTE</p>
            <p class="font-bold uppercase">{{ remitente.razon_social }}</p>
            <p v-for="[k, v] in lineas(remitente)" :key="k"><b>{{ k }}:</b> {{ v }}</p>
          </div>
          <div class="absolute left-[44%] right-[4%] top-[46%] break-words text-[11px] leading-snug sm:text-sm">
            <p class="border-b border-black text-[0.75em] font-bold tracking-wider">DESTINATARIO</p>
            <template v-if="destinatario">
              <p class="font-bold uppercase">{{ destinatario.razon_social }}</p>
              <p v-for="[k, v] in lineas(destinatario)" :key="k"><b>{{ k }}:</b> {{ v }}</p>
            </template>
            <p v-else class="text-gray-500">Seleccione un destinatario.</p>
          </div>
        </div>
      </div>
      <p class="text-xs text-muted">En el cuadro de impresión elija el mismo tamaño de papel del sobre, escala 100 % y márgenes «Ninguno», sin encabezados ni pies de página.</p>
    </section>
  </div>
</template>
