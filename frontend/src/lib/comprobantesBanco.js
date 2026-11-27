/** Textos y estilos compartidos de los comprobantes de tesorería (egreso, ingreso y notas bancarias). */
export const TIPOS = {
  EGRESO: { nombre: 'Comprobante de egreso', corto: 'Egreso', clase: 'bg-bad-tint text-bad-ink', signo: -1 },
  INGRESO: { nombre: 'Comprobante de ingreso', corto: 'Ingreso', clase: 'bg-ok-tint text-ok-ink', signo: 1 },
  NOTA_CREDITO: { nombre: 'Nota de crédito bancaria', corto: 'Nota de crédito', clase: 'bg-ok-tint text-ok-ink', signo: 1 },
  NOTA_DEBITO: { nombre: 'Nota de débito bancaria', corto: 'Nota de débito', clase: 'bg-bad-tint text-bad-ink', signo: -1 },
}
export const ESTADOS = {
  REGISTRADO: ['Registrado', 'bg-ok-tint text-ok-ink'], PENDIENTE: ['Pendiente de pago', 'bg-warn-tint text-warn-ink'],
  PAGADO: ['Pagado', 'bg-ok-tint text-ok-ink'], ANULADO: ['Anulado', 'bg-bad-tint text-bad-ink'],
}
/** Estados que puede tener cada tipo: el egreso se paga después; los demás nacen registrados. */
export const ESTADOS_DE = (tipos) => (tipos.includes('EGRESO') ? ['PENDIENTE', 'PAGADO', 'ANULADO'] : ['REGISTRADO', 'ANULADO'])
