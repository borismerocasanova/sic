const money = new Intl.NumberFormat('es-EC', { style: 'currency', currency: 'USD' })
const dateTime = new Intl.DateTimeFormat('es-EC', { dateStyle: 'short', timeStyle: 'short' })

export const fmtMoney = (v) => money.format(Number(v) || 0)
export const fmtDateTime = (v) => (v ? dateTime.format(new Date(String(v).replace(' ', 'T'))) : '')
/** Redondeo a centavos (mismo criterio que el backend). */
export const r2 = (v) => Math.round((Number(v) + 1e-9 * Math.sign(v)) * 100) / 100

/** «01/11 → 19/11» (con año si el período cruza años o no es el actual). */
export const fmtPeriodo = (desde, hasta) => {
  const d = (s) => `${String(s).slice(8, 10)}/${String(s).slice(5, 7)}`
  const y = String(new Date().getFullYear())
  const conAnio = String(desde).slice(0, 4) !== String(hasta).slice(0, 4) || String(hasta).slice(0, 4) !== y
  return `${d(desde)}${conAnio ? '/' + String(desde).slice(0, 4) : ''} → ${d(hasta)}${conAnio ? '/' + String(hasta).slice(0, 4) : ''}`
}
