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

/** Importe en letras al estilo de los comprobantes: «DOS MIL TRESCIENTOS CATORCE 00/100». */
export function montoEnLetras(v) {
  const U = ['', 'UN', 'DOS', 'TRES', 'CUATRO', 'CINCO', 'SEIS', 'SIETE', 'OCHO', 'NUEVE', 'DIEZ', 'ONCE', 'DOCE', 'TRECE', 'CATORCE', 'QUINCE', 'DIECISEIS', 'DIECISIETE', 'DIECIOCHO', 'DIECINUEVE', 'VEINTE', 'VEINTIUN', 'VEINTIDOS', 'VEINTITRES', 'VEINTICUATRO', 'VEINTICINCO', 'VEINTISEIS', 'VEINTISIETE', 'VEINTIOCHO', 'VEINTINUEVE']
  const D = ['', '', '', 'TREINTA', 'CUARENTA', 'CINCUENTA', 'SESENTA', 'SETENTA', 'OCHENTA', 'NOVENTA']
  const C = ['', 'CIENTO', 'DOSCIENTOS', 'TRESCIENTOS', 'CUATROCIENTOS', 'QUINIENTOS', 'SEISCIENTOS', 'SETECIENTOS', 'OCHOCIENTOS', 'NOVECIENTOS']
  const menor1000 = (n) => {
    if (n === 100) return 'CIEN'
    const c = Math.floor(n / 100); const r = n % 100
    const dec = r < 30 ? U[r] : D[Math.floor(r / 10)] + (r % 10 ? ` Y ${U[r % 10]}` : '')
    return [C[c], dec].filter(Boolean).join(' ')
  }
  const total = Math.round((Number(v) || 0) * 100)
  const ent = Math.floor(total / 100); const cts = String(total % 100).padStart(2, '0')
  const mil = Math.floor(ent / 1000); const resto = ent % 1000
  const millones = Math.floor(mil / 1000); const miles = mil % 1000
  const partes = []
  if (millones) partes.push(millones === 1 ? 'UN MILLON' : `${menor1000(millones)} MILLONES`)
  if (miles) partes.push(miles === 1 ? 'MIL' : `${menor1000(miles)} MIL`)
  if (resto) partes.push(menor1000(resto))
  return `${partes.join(' ') || 'CERO'} ${cts}/100`
}
