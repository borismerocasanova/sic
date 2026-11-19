import { r2 } from './format'

/** Utilidades de formularios de pago (forma, documento bancario, tarjeta) compartidas por abonos y planes. */
export const hoy = () => new Date().toLocaleDateString('en-CA') // AAAA-MM-DD en hora local

export const formaDe = (cat, codigo) => cat.formas_pago.find((f) => f.codigo === codigo)
export const requiereDoc = (p, cat) => formaDe(cat, p.codigo)?.requiere_documento == 1
export const esTarjeta = (p, cat) => formaDe(cat, p.codigo)?.es_tarjeta == 1
export const tarjetaObligatoria = (p, cat) => formaDe(cat, p.codigo)?.tarjeta_datos_obligatorios == 1

/** Ajusta los datos adicionales de un pago cuando cambia su forma. */
export function alCambiarForma(p, cat) {
  p.doc = requiereDoc(p, cat) ? (p.doc ?? { tipo: 'TRANSFERENCIA', numero: '', fecha: hoy(), entidad_origen_id: '', cuenta_empresa_id: cat.cuentas_empresa.length === 1 ? cat.cuentas_empresa[0].id : '', archivo: null }) : null
  p.tarjeta = esTarjeta(p, cat) ? (p.tarjeta ?? { tipo: '', voucher: '', lote: '', banco_id: '' }) : null
  if (p.doc) p.doc.tipo = p.codigo === 'CH' ? 'CHEQUE' : p.doc.tipo === 'CHEQUE' ? 'TRANSFERENCIA' : p.doc.tipo
}

export function nuevoPago(cat, codigo = '01', monto = '') {
  const p = { codigo, monto, doc: null, tarjeta: null }
  alCambiarForma(p, cat)
  return p
}

export function pagoCompleto(p, cat) {
  const doc = !requiereDoc(p, cat) || (p.doc.numero.trim().length >= 3 && p.doc.fecha && p.doc.entidad_origen_id && (p.codigo === 'CH' || p.doc.cuenta_empresa_id))
  const tar = !esTarjeta(p, cat) || (!!p.tarjeta.tipo && (!tarjetaObligatoria(p, cat) || (p.tarjeta.voucher.trim() && p.tarjeta.lote.trim() && p.tarjeta.banco_id)))
  return !!doc && !!tar
}

/** Cuerpo que espera el servidor para un pago (forma, documento, tarjeta). */
export function pagoPayload(p, cat) {
  return {
    forma_pago_codigo: p.codigo,
    documento: requiereDoc(p, cat) ? { tipo: p.doc.tipo, numero: p.doc.numero.trim(), fecha: p.doc.fecha, entidad_origen_id: p.doc.entidad_origen_id, cuenta_empresa_id: p.codigo === 'CH' ? undefined : p.doc.cuenta_empresa_id } : undefined,
    tarjeta: esTarjeta(p, cat) ? { tipo: p.tarjeta.tipo, voucher: p.tarjeta.voucher.trim() || undefined, lote: p.tarjeta.lote.trim() || undefined, banco_id: p.tarjeta.banco_id || undefined } : undefined,
  }
}

export const sumaPagos = (pagos) => r2(pagos.reduce((s, p) => s + (Number(p.monto) || 0), 0))
