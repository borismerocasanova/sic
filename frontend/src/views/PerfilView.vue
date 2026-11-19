<script setup>
import { nextTick, onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import { api, assetUrl, errorMessage } from '../lib/api'
import { fmtDateTime } from '../lib/format'
import { useAuth } from '../stores/auth'
import { useToast } from '../stores/toast'

const auth = useAuth()
const toast = useToast()
const route = useRoute()

const datos = ref({ nombre: auth.user.nombre, email: auth.user.email, telefono: auth.user.telefono ?? '' })
const errorDatos = ref('')
const guardando = ref(false)

const clave = ref({ actual: '', nueva: '', confirma: '' })
const errorClave = ref('')
const cambiando = ref(false)
const seccionClave = ref(null)

onMounted(async () => {
  // refresca (último ingreso, agencia asignada…) y respeta el ancla #clave del menú de usuario
  try { auth.user = (await api.get('/auth/me')).data.usuario } catch { /* se conserva el usuario en memoria */ }
  if (route.hash === '#clave') {
    await nextTick()
    seccionClave.value?.scrollIntoView({ behavior: 'smooth', block: 'start' })
    seccionClave.value?.querySelector('input')?.focus()
  }
})

async function guardarDatos() {
  errorDatos.value = ''
  guardando.value = true
  try {
    auth.user = (await api.put('/auth/perfil', datos.value)).data.usuario
    toast.ok('Perfil actualizado.')
  } catch (e) { errorDatos.value = errorMessage(e) } finally { guardando.value = false }
}

async function cambiarClave() {
  errorClave.value = ''
  if (clave.value.nueva !== clave.value.confirma) return (errorClave.value = 'La confirmación no coincide con la contraseña nueva.')
  cambiando.value = true
  try {
    await api.post('/auth/password', { actual: clave.value.actual, nueva: clave.value.nueva })
    clave.value = { actual: '', nueva: '', confirma: '' }
    auth.user.debe_cambiar_password = 0
    toast.ok('Contraseña actualizada.')
  } catch (e) { errorClave.value = errorMessage(e) } finally { cambiando.value = false }
}

const rolNombre = { admin: 'Administrador', supervisor: 'Supervisor', cajero: 'Cajero', vendedor: 'Vendedor' }
</script>

<template>
  <div class="mx-auto grid max-w-5xl gap-6 lg:grid-cols-[minmax(0,1fr)_320px]">
    <div class="flex min-w-0 flex-col gap-6">
      <form class="card grid gap-4 p-6 sm:grid-cols-2" @submit.prevent="guardarDatos">
        <div class="sm:col-span-2">
          <h2 class="text-lg font-bold">Datos personales</h2>
          <p class="mt-1 text-sm text-muted">Puede actualizar su nombre y datos de contacto. El usuario, el rol y la agencia los define un administrador.</p>
        </div>
        <div role="alert" v-if="errorDatos" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink sm:col-span-2">{{ errorDatos }}</div>
        <div class="sm:col-span-2"><label for="p-nom" class="label">Nombre completo</label><input id="p-nom" v-model="datos.nombre" class="input" required minlength="3" maxlength="150" autocomplete="name" /></div>
        <div><label for="p-mail" class="label">Correo</label><input id="p-mail" v-model="datos.email" type="email" class="input" required autocomplete="email" /></div>
        <div><label for="p-tel" class="label">Teléfono</label><input id="p-tel" v-model="datos.telefono" class="input" inputmode="tel" autocomplete="tel" placeholder="0990000000" /></div>
        <div class="flex justify-end sm:col-span-2"><button type="submit" class="btn-primary" :disabled="guardando">{{ guardando ? 'Guardando…' : 'Guardar cambios' }}</button></div>
      </form>

      <form id="clave" ref="seccionClave" class="card grid scroll-mt-24 gap-4 p-6 sm:grid-cols-2" @submit.prevent="cambiarClave">
        <div class="sm:col-span-2">
          <h2 class="text-lg font-bold">Cambiar contraseña</h2>
          <p class="mt-1 text-sm text-muted">Use mínimo 8 caracteres y distinta de la actual.</p>
        </div>
        <div role="alert" v-if="errorClave" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink sm:col-span-2">{{ errorClave }}</div>
        <div class="sm:col-span-2"><label for="c-act" class="label">Contraseña actual</label><input id="c-act" v-model="clave.actual" type="password" class="input" required autocomplete="current-password" /></div>
        <div><label for="c-new" class="label">Contraseña nueva</label><input id="c-new" v-model="clave.nueva" type="password" class="input" required minlength="8" autocomplete="new-password" /></div>
        <div><label for="c-con" class="label">Confirmar contraseña nueva</label><input id="c-con" v-model="clave.confirma" type="password" class="input" required minlength="8" autocomplete="new-password" /></div>
        <div class="flex justify-end sm:col-span-2"><button type="submit" class="btn-primary" :disabled="cambiando">{{ cambiando ? 'Actualizando…' : 'Actualizar contraseña' }}</button></div>
      </form>
    </div>

    <aside class="card h-fit p-6">
      <h2 class="text-lg font-bold">Mi cuenta</h2>
      <dl class="mt-4 space-y-3 text-sm">
        <div><dt class="text-muted">Usuario</dt><dd class="num font-medium">{{ auth.user.username }}</dd></div>
        <div><dt class="text-muted">{{ (auth.user.roles?.length ?? 1) > 1 ? 'Roles' : 'Rol' }}</dt><dd class="flex flex-wrap gap-1.5"><span v-for="r in auth.user.roles ?? [auth.user.rol]" :key="r" class="badge bg-brand-tint text-brand-deep">{{ rolNombre[r] }}</span></dd></div>
        <div>
          <dt class="text-muted">Agencia y punto de emisión</dt>
          <dd v-if="auth.user.agencia" class="mt-1 flex items-center gap-3">
            <img v-if="auth.user.agencia.logo_url" :src="assetUrl(auth.user.agencia.logo_url)" :alt="`Logo ${auth.user.agencia.agencia}`" class="size-10 rounded-lg border border-line object-contain" />
            <span><span class="block font-medium">{{ auth.user.agencia.agencia }}</span><span class="num text-xs text-muted">{{ auth.user.agencia.establecimiento }}-{{ auth.user.agencia.punto_emision }} · {{ auth.user.agencia.descripcion }}</span></span>
          </dd>
          <dd v-else class="font-medium">{{ auth.can('cajero') ? 'Sin asignar' : 'Se elige al abrir caja' }}</dd>
        </div>
        <div><dt class="text-muted">Último ingreso</dt><dd class="font-medium">{{ auth.user.ultimo_login ? fmtDateTime(auth.user.ultimo_login) : '—' }}</dd></div>
      </dl>
    </aside>
  </div>
</template>
