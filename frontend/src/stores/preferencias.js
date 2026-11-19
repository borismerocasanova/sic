import { defineStore } from 'pinia'
import { aplicarTema, modoEfectivo } from '../lib/tema'

const POR_DEFECTO = {
  plantilla: 'clasica', // 'clasica' | 'sic3' (identidad SIC v3)
  diseno: 'cinta', // 'cinta' (tira de opciones arriba), 'lateral' (menú lateral) o 'minimo' (sin tira ni menú lateral)
  tema: 'sistema', // 'claro', 'oscuro', 'sistema' (automático según el dispositivo) o 'horario' (automático por hora)
  color: 'azul',
  horaOscuro: 19,
  horaClaro: 6,
  lateralPlegado: false,
}
const key = (uid) => `sic_prefs_${uid}`
const KEY_ULTIMO = 'sic_prefs_ultimo' // para aplicar el tema antes de iniciar sesión

const leer = (k) => {
  try { return { ...POR_DEFECTO, ...JSON.parse(localStorage.getItem(k) || '{}') } } catch { return { ...POR_DEFECTO } }
}

export const usePreferencias = defineStore('preferencias', {
  state: () => ({ ...POR_DEFECTO, uid: null, panel: false, modo: 'claro' }),
  actions: {
    /** Carga las preferencias guardadas (del usuario, o las últimas usadas en el equipo) y aplica el tema. */
    cargar(uid = null) {
      const p = leer(uid ? key(uid) : KEY_ULTIMO)
      this.uid = uid
      Object.assign(this, p)
      this.aplicar()
    },
    guardar() {
      const p = { plantilla: this.plantilla, diseno: this.diseno, tema: this.tema, color: this.color, horaOscuro: this.horaOscuro, horaClaro: this.horaClaro, lateralPlegado: this.lateralPlegado }
      try {
        localStorage.setItem(KEY_ULTIMO, JSON.stringify(p))
        if (this.uid) localStorage.setItem(key(this.uid), JSON.stringify(p))
      } catch { /* sin almacenamiento */ }
    },
    aplicar() {
      this.modo = aplicarTema(this)
    },
    cambiar(cambios) {
      Object.assign(this, cambios)
      this.guardar()
      this.aplicar()
    },
    /** Botón rápido sol/luna: fija manualmente el modo contrario al actual. */
    alternarModo() {
      this.cambiar({ tema: modoEfectivo(this) === 'oscuro' ? 'claro' : 'oscuro' })
    },
    /** Mantiene el modo automático al día: cambios del sistema operativo y paso de la hora. */
    vigilar() {
      window.matchMedia?.('(prefers-color-scheme: dark)').addEventListener?.('change', () => this.tema === 'sistema' && this.aplicar())
      setInterval(() => this.tema === 'horario' && this.aplicar(), 60_000)
    },
  },
})
