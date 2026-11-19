/** Lectura de archivos CSV de extractos bancarios (delimitador y formatos de fecha/número automáticos). */

/** @returns {string[][]} filas de celdas */
export function parseCsv(texto) {
  const t = texto.replace(/^﻿/, '')
  const primera = t.split(/\r?\n/).find((l) => l.trim()) ?? ''
  const delim = [';', '\t', ','].map((d) => [d, primera.split(d).length]).sort((a, b) => b[1] - a[1])[0][0]
  const filas = []
  let fila = []
  let celda = ''
  let q = false
  for (let i = 0; i < t.length; i++) {
    const c = t[i]
    if (q) {
      if (c === '"' && t[i + 1] === '"') { celda += '"'; i++ } else if (c === '"') q = false
      else celda += c
    } else if (c === '"') q = true
    else if (c === delim) { fila.push(celda.trim()); celda = '' } else if (c === '\n' || c === '\r') {
      if (c === '\r' && t[i + 1] === '\n') i++
      fila.push(celda.trim()); celda = ''
      if (fila.some((x) => x !== '')) filas.push(fila)
      fila = []
    } else celda += c
  }
  fila.push(celda.trim())
  if (fila.some((x) => x !== '')) filas.push(fila)
  return filas
}

/** Fecha AAAA-MM-DD a partir de dd/mm/aaaa, dd-mm-aaaa, aaaa-mm-dd o aaaa/mm/dd (null si no es válida). */
export function normalizarFecha(v) {
  const s = String(v ?? '').trim().replace(/[T ].*$/, '')
  let m = s.match(/^(\d{4})[-/.](\d{1,2})[-/.](\d{1,2})$/)
  let a, mes, d
  if (m) [, a, mes, d] = m
  else if ((m = s.match(/^(\d{1,2})[-/.](\d{1,2})[-/.](\d{2,4})$/))) { [, d, mes, a] = m; if (a.length === 2) a = `20${a}` } else return null
  const iso = `${a}-${String(mes).padStart(2, '0')}-${String(d).padStart(2, '0')}`
  const dt = new Date(`${iso}T12:00:00`)
  return Number.isNaN(dt.getTime()) || dt.toISOString().slice(0, 10) !== iso ? null : iso
}

/** Número con coma o punto decimal, miles y signos ("1.234,56", "(50.00)", "-50", "$ 1,234.50"). null si no es número. */
export function normalizarNumero(v) {
  let s = String(v ?? '').trim()
  if (!s) return null
  let neg = false
  if (/^\(.*\)$/.test(s)) { neg = true; s = s.slice(1, -1) }
  if (s.endsWith('-')) { neg = true; s = s.slice(0, -1) }
  if (s.startsWith('-')) { neg = !neg; s = s.slice(1) }
  s = s.replace(/[^\d.,]/g, '')
  if (!s) return null
  const ultComa = s.lastIndexOf(','), ultPunto = s.lastIndexOf('.')
  if (ultComa > -1 && ultPunto > -1) s = ultComa > ultPunto ? s.replace(/\./g, '').replace(',', '.') : s.replace(/,/g, '')
  else if (ultComa > -1) s = /,\d{1,2}$/.test(s) && s.split(',').length === 2 ? s.replace(',', '.') : s.replace(/,/g, '')
  const n = Number(s)
  return Number.isFinite(n) ? (neg ? -n : n) : null
}
