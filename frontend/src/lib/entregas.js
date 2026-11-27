/** Utilidades compartidas del control de entregas y la agenda de instalaciones. */
export const DIAS = ['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado', 'Domingo']
export const ESTADOS_INSTALACION = { PROGRAMADA: ['Programada', 'bg-warn-tint text-warn-ink'], REALIZADA: ['Realizada', 'bg-ok-tint text-ok-ink'], CANCELADA: ['Cancelada', 'bg-bad-tint text-bad-ink'] }
/** Fecha local en formato AAAA-MM-DD. */
export const iso = (d = new Date()) => new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10)
export const hora = (v) => String(v).slice(11, 16)
export const fechaLarga = (v) => new Intl.DateTimeFormat('es-EC', { weekday: 'long', day: 'numeric', month: 'long' }).format(new Date(`${String(v).slice(0, 10)}T12:00:00`))

export const TIPOS_DOCUMENTO = {
  CONTRATO: 'Contrato de servicios', CERTIFICACION: 'Certificación técnica', LICENCIA: 'Licencia o título profesional', SEGURO: 'Póliza de seguro',
  IESS: 'Afiliación o certificado IESS', PERMISO: 'Permiso de trabajo (altura, riesgo eléctrico…)', ANTECEDENTES: 'Certificado de antecedentes', OTRO: 'Otro documento',
}
/** [texto, clases] según la vigencia de un documento (avisa con 30 días). */
export function vigencia(vence) {
  if (!vence) return ['Sin vencimiento', 'bg-canvas text-muted']
  const limite = new Date(); limite.setDate(limite.getDate() + 30)
  if (vence < iso()) return ['Vencido', 'bg-bad-tint text-bad-ink']
  return vence <= iso(limite) ? ['Por vencer', 'bg-warn-tint text-warn-ink'] : ['Vigente', 'bg-ok-tint text-ok-ink']
}
