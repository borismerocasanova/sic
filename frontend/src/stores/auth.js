import { defineStore } from 'pinia'
import { api, tokenStore } from '../lib/api'

export const useAuth = defineStore('auth', {
  state: () => ({ user: null, loaded: false }),
  getters: {
    isAuth: (s) => !!s.user,
    // Un usuario puede tener varios roles: basta con tener uno de los indicados
    can: (s) => (...roles) => !!s.user && roles.some((r) => (s.user.roles ?? [s.user.rol]).includes(r)),
  },
  actions: {
    async login(username, password) {
      const { data } = await api.post('/auth/login', { username, password })
      tokenStore.set(data.token)
      this.user = data.usuario
      this.loaded = true
    },
    async restore() {
      if (this.loaded) return
      if (tokenStore.get()) {
        try {
          this.user = (await api.get('/auth/me')).data.usuario
        } catch {
          tokenStore.clear()
        }
      }
      this.loaded = true
    },
    /** Vuelve a leer el usuario (p. ej. tras cambiar los módulos habilitados). */
    async refrescar() {
      this.user = (await api.get('/auth/me')).data.usuario
    },
    logout() {
      tokenStore.clear()
      this.user = null
    },
  },
})
