import { defineStore } from 'pinia'

const MAX = 6
const key = (uid) => `sic_recientes_${uid}`
const keyFav = (uid) => `sic_favoritos_${uid}`
const keyGrp = (uid) => `sic_grupos_${uid}`

export const useMenu = defineStore('menu', {
  state: () => ({ recientes: [], favoritos: [], gruposAbiertos: [], paleta: false }),
  actions: {
    cargar(uid) {
      try { this.recientes = JSON.parse(localStorage.getItem(key(uid)) || '[]') } catch { this.recientes = [] }
      try { this.favoritos = JSON.parse(localStorage.getItem(keyFav(uid)) || '[]') } catch { this.favoritos = [] }
      try { this.gruposAbiertos = JSON.parse(localStorage.getItem(keyGrp(uid)) || '[]') } catch { this.gruposAbiertos = [] }
    },
    /** Expande o contrae un grupo de opciones del menú (p. ej. «Reportes»); se recuerda por usuario. */
    alternarGrupo(id, uid) {
      this.gruposAbiertos = this.gruposAbiertos.includes(id) ? this.gruposAbiertos.filter((g) => g !== id) : [...this.gruposAbiertos, id]
      try { localStorage.setItem(keyGrp(uid), JSON.stringify(this.gruposAbiertos)) } catch { /* sin almacenamiento */ }
    },
    abrirGrupo(id, uid) {
      if (this.gruposAbiertos.includes(id)) return
      this.gruposAbiertos = [...this.gruposAbiertos, id]
      try { localStorage.setItem(keyGrp(uid), JSON.stringify(this.gruposAbiertos)) } catch { /* sin almacenamiento */ }
    },
    /** Marca o desmarca una opción como favorita (aparece primero en la barra inferior del móvil). */
    alternarFavorito(to, uid) {
      this.favoritos = this.favoritos.includes(to) ? this.favoritos.filter((f) => f !== to) : [...this.favoritos, to]
      try { localStorage.setItem(keyFav(uid), JSON.stringify(this.favoritos)) } catch { /* sin almacenamiento */ }
    },
    abrirPaleta() { this.paleta = true },
    cerrarPaleta() { this.paleta = false },
    /** Registra la opción abierta (la más reciente primero, sin repetidos). */
    visitar(to, uid) {
      this.recientes = [to, ...this.recientes.filter((r) => r !== to)].slice(0, MAX)
      try { localStorage.setItem(key(uid), JSON.stringify(this.recientes)) } catch { /* sin almacenamiento */ }
    },
  },
})
