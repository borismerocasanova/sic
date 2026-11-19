<script setup>
import { ref } from 'vue'
import { api, errorMessage } from '../lib/api'
import { useAuth } from '../stores/auth'
import { useToast } from '../stores/toast'
import ModalDialog from './ModalDialog.vue'

const auth = useAuth()
const toast = useToast()
const actual = ref('')
const nueva = ref('')
const confirma = ref('')
const error = ref('')

async function guardar() {
  error.value = ''
  if (nueva.value !== confirma.value) return (error.value = 'La confirmación no coincide.')
  try {
    await api.post('/auth/password', { actual: actual.value, nueva: nueva.value })
    auth.user.debe_cambiar_password = 0
    toast.ok('Contraseña actualizada.')
  } catch (e) { error.value = errorMessage(e) }
}
</script>

<template>
  <ModalDialog title="Cambie su contraseña" width="440px" :closable="false">
    <form id="form-pass" class="flex flex-col gap-4" @submit.prevent="guardar">
      <p class="text-sm text-muted">Por seguridad debe definir una contraseña nueva (mínimo 8 caracteres) antes de continuar.</p>
      <div role="alert" v-if="error" class="rounded-ctl bg-bad-tint px-4 py-3 text-sm font-medium text-bad-ink">{{ error }}</div>
      <div><label for="cp-a" class="label">Contraseña actual</label><input id="cp-a" v-model="actual" type="password" class="input" autocomplete="current-password" required /></div>
      <div><label for="cp-n" class="label">Contraseña nueva</label><input id="cp-n" v-model="nueva" type="password" class="input" autocomplete="new-password" minlength="8" required /></div>
      <div><label for="cp-c" class="label">Confirmar contraseña</label><input id="cp-c" v-model="confirma" type="password" class="input" autocomplete="new-password" minlength="8" required /></div>
    </form>
    <template #footer><button type="submit" form="form-pass" class="btn-primary">Guardar contraseña</button></template>
  </ModalDialog>
</template>
