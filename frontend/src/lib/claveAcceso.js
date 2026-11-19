/** Clave de acceso del SRI (49 dígitos): fecha ddmmaaaa + tipo + RUC + ambiente + serie(15) + código numérico(8) + tipo de emisión + dígito verificador (módulo 11). */

export function digitoVerificador(base48) {
  let suma = 0
  let factor = 2
  for (let i = base48.length - 1; i >= 0; i--) {
    suma += Number(base48[i]) * factor
    factor = factor === 7 ? 2 : factor + 1
  }
  const dv = 11 - (suma % 11)
  return dv === 11 ? 0 : dv === 10 ? 1 : dv
}

export const claveValida = (c) => /^\d{49}$/.test(c) && digitoVerificador(c.slice(0, 48)) === Number(c[48])

/** Tipo de comprobante del SRI a partir del tipo de documento del formulario (null si no genera clave). */
export const tipoComprobante = (tipoDoc) => ({ '01': '01', '03': '03' })[tipoDoc] ?? null

/**
 * Sugiere la clave de acceso. Devuelve { clave } o { error }.
 * @param {{fecha: string (AAAA-MM-DD), tipoDoc: string, ruc: string, numero: string (001-001-000000123), ambiente?: 1|2, codigo?: string, emision?: number}} p
 */
export function sugerirClave({ fecha, tipoDoc, ruc, numero, ambiente = 2, codigo = '12345678', emision = 1 }) {
  const tipo = tipoComprobante(tipoDoc)
  if (!tipo) return { error: 'Solo las facturas y liquidaciones de compra electrónicas tienen clave de acceso.' }
  if (!/^\d{4}-\d{2}-\d{2}$/.test(fecha || '')) return { error: 'Ingrese la fecha de emisión.' }
  if (!/^\d{13}$/.test(ruc || '')) return { error: 'El proveedor debe tener un RUC de 13 dígitos.' }
  if (!/^\d{3}-\d{3}-\d{9}$/.test(numero || '')) return { error: 'Ingrese el número con el formato 001-001-000000123.' }
  if (!/^\d{8}$/.test(codigo)) return { error: 'El código numérico debe tener 8 dígitos.' }
  const [a, m, d] = fecha.split('-')
  const base = `${d}${m}${a}${tipo}${ruc}${ambiente}${numero.replaceAll('-', '')}${codigo}${emision}`
  return { clave: base + digitoVerificador(base) }
}

/** Revisa que una clave de 49 dígitos corresponda a la factura (fecha, número y RUC); devuelve la lista de diferencias. */
export function inconsistencias(clave, { fecha, ruc, numero }) {
  if (!claveValida(clave)) return ['La clave de acceso no es válida (dígito verificador incorrecto).']
  const out = []
  if (/^\d{4}-\d{2}-\d{2}$/.test(fecha || '')) {
    const [a, m, d] = fecha.split('-')
    if (clave.slice(0, 8) !== `${d}${m}${a}`) out.push('la fecha de la clave no coincide con la fecha de emisión')
  }
  if (/^\d{3}-\d{3}-\d{9}$/.test(numero || '') && clave.slice(24, 39) !== numero.replaceAll('-', '')) out.push('la serie de la clave no coincide con el número de la factura')
  if (/^\d{13}$/.test(ruc || '') && clave.slice(10, 23) !== ruc) out.push('el RUC de la clave no coincide con el del proveedor')
  return out
}
