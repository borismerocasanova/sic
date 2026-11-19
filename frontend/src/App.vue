<script setup>
import DialogoHost from './components/DialogoHost.vue'
import ToastHost from './components/ToastHost.vue'
</script>

<template>
  <RouterView />
  <ToastHost />
  <DialogoHost />
</template>
