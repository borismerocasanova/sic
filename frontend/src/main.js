import { createPinia } from 'pinia'
import { createApp } from 'vue'
import App from './App.vue'
import router from './router'
import { usePreferencias } from './stores/preferencias'
import { usePwa } from './stores/pwa'
import './style.css'

const pinia = createPinia()
// Tema aplicado antes de montar, para evitar el destello claro al abrir en modo oscuro
const prefs = usePreferencias(pinia)
prefs.cargar(null)
prefs.vigilar()
createApp(App).use(pinia).use(router).mount('#app')

// Aplicación instalable: aviso de instalación y service worker mínimo (solo en producción, que usa HTTPS)
usePwa(pinia).iniciar()
if ('serviceWorker' in navigator && import.meta.env.PROD) {
  window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js').catch(() => {}))
}
