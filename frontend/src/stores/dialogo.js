import { defineStore } from 'pinia'

/**
 * Confirmaciones y preguntas propias del sistema (reemplazan confirm() y prompt() del navegador, que el usuario puede bloquear).
 *   const dialogo = useDialogo()
 *   if (!(await dialogo.confirmar('¿Anular la proforma?'))) return
 *   const motivo = await dialogo.pedirTexto('Motivo de la anulación', { etiqueta: 'Motivo' })   // null si cancela
 */
export const useDialogo = defineStore('dialogo', {
  state: () => ({ actual: null }),
  actions: {
    _abrir(cfg) {
      return new Promise((resolve) => {
        // Si ya hay un diálogo abierto, se cancela antes de mostrar el nuevo
        this.actual?.resolver(this.actual.tipo === 'texto' ? null : false)
        this.actual = { ...cfg, resolver: (v) => { this.actual = null; resolve(v) } }
      })
    },
    /** @returns {Promise<boolean>} */
    confirmar(mensaje, { titulo = 'Confirmar', aceptar = 'Continuar', cancelar = 'Cancelar', peligro = null } = {}) {
      const esPeligro = peligro ?? /anular|eliminar|desactivar|vaciar|dejará de funcionar/i.test(mensaje)
      return this._abrir({ tipo: 'confirmar', titulo, mensaje, aceptar: esPeligro && aceptar === 'Continuar' ? 'Sí, continuar' : aceptar, cancelar, peligro: esPeligro })
    },
    /** @returns {Promise<string|null>} texto ingresado, o null si se cancela */
    pedirTexto(mensaje, { titulo = 'Ingrese un dato', etiqueta = 'Motivo', aceptar = 'Aceptar', cancelar = 'Cancelar', obligatorio = true, peligro = false } = {}) {
      return this._abrir({ tipo: 'texto', titulo, mensaje, etiqueta, aceptar, cancelar, obligatorio, peligro })
    },
  },
})
