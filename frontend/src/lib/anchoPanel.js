import { ref, watch } from 'vue'

/**
 * Ancho ajustable (px) del panel lateral de una pantalla de dos secciones. Se recuerda en el navegador con la `clave` dada.
 * Arrastrar el divisor a la izquierda ensancha el panel; el resto del ancho es para la sección principal.
 */
export function useAnchoPanel(clave, porDefecto, minimo = 320) {
  const ancho = ref(porDefecto)
  const ajustando = ref(false)
  const limitar = (n) => Math.round(Math.min(Math.max(n, minimo), Math.max(minimo + 40, window.innerWidth * 0.6)))
  try { const g = Number(localStorage.getItem(clave)); if (g) ancho.value = limitar(g) } catch { /* sin almacenamiento */ }
  watch(ancho, (v) => { try { localStorage.setItem(clave, String(v)) } catch { /* sin almacenamiento */ } })

  const ajustar = (delta) => { ancho.value = limitar(ancho.value + delta) }
  const restablecer = () => { ancho.value = porDefecto }
  function iniciar(ev) {
    ev.preventDefault()
    ajustando.value = true
    const x0 = ev.clientX
    const w0 = ancho.value
    const mover = (e) => { ancho.value = limitar(w0 + (x0 - e.clientX)) }
    const soltar = () => { ajustando.value = false; window.removeEventListener('pointermove', mover); window.removeEventListener('pointerup', soltar) }
    window.addEventListener('pointermove', mover)
    window.addEventListener('pointerup', soltar)
  }
  return { ancho, ajustando, ajustar, restablecer, iniciar }
}
