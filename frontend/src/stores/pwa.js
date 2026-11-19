import { defineStore } from 'pinia'

/** Instalación como aplicación: guarda el aviso del navegador (Android/escritorio) y detecta si ya está instalada. */
export const usePwa = defineStore('pwa', {
  state: () => ({ evento: null, instalada: false }),
  getters: {
    puedeInstalar: (s) => !!s.evento && !s.instalada,
    esIos: () => /iphone|ipad|ipod/i.test(navigator.userAgent) && !window.MSStream,
  },
  actions: {
    iniciar() {
      this.instalada = window.matchMedia?.('(display-mode: standalone)').matches || window.navigator.standalone === true
      window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); this.evento = e })
      window.addEventListener('appinstalled', () => { this.instalada = true; this.evento = null })
    },
    async instalar() {
      if (!this.evento) return
      this.evento.prompt()
      await this.evento.userChoice.catch(() => null)
      this.evento = null
    },
  },
})
