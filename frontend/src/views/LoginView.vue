<script setup>
import { ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { errorMessage } from '../lib/api'
import { homePorRol } from '../lib/menu'
import { useAuth } from '../stores/auth'

const auth = useAuth()
const router = useRouter()
const route = useRoute()

const version = __APP_VERSION__
const username = ref('')
const password = ref('')
const error = ref('')
const loading = ref(false)

async function submit() {
  error.value = ''
  loading.value = true
  try {
    await auth.login(username.value.trim(), password.value)
    router.push(route.query.redirect || homePorRol(auth.user.rol))
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}

</script>

<template>
  <div class="flex min-h-screen">
    <aside class="relative hidden w-[40%] max-w-[640px] items-center justify-center bg-navy p-12 lg:flex">
      <img src="/brand/sic3/logo-oscuro.svg" alt="SIC · Sistema Contable &amp; Facturación" class="h-auto w-full max-w-[420px]" />
      <p class="absolute inset-x-0 bottom-8 text-center font-mono text-xs text-[#a3aec4]">Versión {{ version }}</p>
    </aside>

    <section class="flex flex-1 flex-col items-center justify-center bg-canvas p-5 sm:p-10">
      <form class="card flex w-full max-w-[440px] flex-col gap-5 p-8 shadow-[0_12px_32px_rgba(10,31,92,0.08)] sm:p-10" @submit.prevent="submit">
        <div class="lg:hidden"><img src="/brand/sic3/logo.svg" alt="SIC · Sistema Contable &amp; Facturación" class="h-16 w-56 object-contain object-left" /></div>
        <div>
          <h2 class="text-[28px] font-bold">Iniciar sesión</h2>
          <p class="mt-1 text-[15px] text-muted">Ingrese con su usuario corporativo.</p>
        </div>

        <div role="alert" v-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink">{{ error }}</div>

        <div>
          <label for="l-user" class="label">Usuario o correo</label>
          <input id="l-user" v-model="username" class="input h-12" autocomplete="username" required autofocus placeholder="usuario@empresa.com" />
        </div>
        <div>
          <label for="l-pass" class="label">Contraseña</label>
          <input id="l-pass" v-model="password" type="password" class="input h-12" autocomplete="current-password" required />
        </div>

        <button type="submit" class="btn-primary h-[52px] rounded-xl text-base" :disabled="loading">
          {{ loading ? 'Ingresando…' : 'Ingresar' }} <Icon v-if="!loading" name="arrow" :size="18" />
        </button>
      </form>
      <p class="mt-6 text-center text-sm text-muted lg:hidden">Versión {{ version }}</p>
    </section>
  </div>
</template>
