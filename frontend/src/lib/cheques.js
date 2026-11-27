/** Impresión de cheques: solo se imprimen los datos variables sobre el cheque preimpreso, en las posiciones (mm) de cada cuenta bancaria. */
import { api, errorMessage } from './api'
import { montoEnLetras } from './format'

const esc = (v) => String(v ?? '').replace(/[&<>"]/g, (m) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[m]))
const MESES = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre']

export function lugarYFecha(fecha, f) {
  const [a, m, d] = String(fecha).slice(0, 10).split('-')
  const texto = f.formato_fecha === 'dmy' ? `${d}/${m}/${a}` : f.formato_fecha === 'largo' ? `${Number(d)} de ${MESES[Number(m) - 1]} de ${a}` : `${a}-${m}-${d}`
  return f.ciudad ? `${f.ciudad}, ${texto}` : texto
}
// los asteriscos evitan que se agreguen cifras o palabras
export const textoValor = (v) => `**${(Number(v) || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}**`
export const textoLetras = (v) => `${montoEnLetras(v)} ***`

/** @param hojas lista de { cheque, formato }  @param guia dibuja el borde del cheque (impresión de prueba) */
export function htmlCheques(hojas, guia = false) {
  // todas las hojas comparten el tamaño de página: se usa el del primer formato
  const { ancho, alto } = hojas[0].formato
  const pagina = ({ cheque, formato: f }) => {
    const campo = (pos, texto, extra = '') => `<div style="left:${pos.x + f.dx}mm;top:${pos.y + f.dy}mm;font-size:${f.letra}pt;${extra}">${esc(texto)}</div>`
    return `<section>${campo(f.beneficiario, String(cheque.beneficiario).toUpperCase(), 'white-space:nowrap')}${campo(f.valor, textoValor(cheque.monto), 'white-space:nowrap;font-weight:700')}`
      + `${campo(f.letras, textoLetras(cheque.monto), `width:${f.letras.ancho}mm;line-height:2.2`)}${campo(f.lugar, lugarYFecha(cheque.fecha, f), 'white-space:nowrap')}</section>`
  }
  return `<!doctype html><html lang="es"><head><meta charset="utf-8"><title>Cheques</title><style>
    @page{size:${ancho}mm ${alto}mm;margin:0}html,body{margin:0;padding:0}
    section{position:relative;width:${ancho}mm;height:${alto - 1}mm;overflow:hidden;font-family:Arial,Helvetica,sans-serif;color:#000;break-after:page}
    section:last-child{break-after:auto}section div{position:absolute}${guia ? 'section{outline:.3mm dashed #000;outline-offset:-.5mm}' : ''}
  </style></head><body>${hojas.map(pagina).join('')}</body></html>`
}

/** Abre la ventana de impresión. Debe llamarse directamente desde el clic (antes de cualquier espera) para que el navegador no la bloquee. */
export function abrirVentana(toast) {
  const w = window.open('', '_blank')
  if (!w) toast.error('El navegador bloqueó la ventana de impresión. Permita las ventanas emergentes para este sitio.')
  return w
}
export function escribirEImprimir(w, html) {
  w.document.write(html)
  w.document.close()
  w.focus()
  w.print()
}

/** Imprime los cheques indicados (uno por hoja, en orden de número) y los marca como impresos. Devuelve true si se enviaron. */
export async function imprimirCheques(ids, toast) {
  const w = abrirVentana(toast)
  if (!w) return false
  try {
    const [{ data: lista }, { data: cuentas }] = await Promise.all([api.get('/cheques', { params: { ids: ids.join(','), limit: 100 } }), api.get('/cheques/cuentas')])
    const cheques = lista.items.filter((c) => c.estado === 'EMITIDO').sort((a, b) => a.cuenta_bancaria_id - b.cuenta_bancaria_id || Number(a.numero) - Number(b.numero))
    if (!cheques.length) throw new Error('No hay cheques vigentes para imprimir.')
    const cuentaDe = (c) => cuentas.items.find((x) => x.id == c.cuenta_bancaria_id)
    if (cheques.some((c) => !cuentaDe(c))) throw new Error('La cuenta bancaria de un cheque está inactiva.')
    const hojas = cheques.map((cheque) => ({ cheque, formato: cuentaDe(cheque).formato }))
    if (new Set(hojas.map((h) => `${h.formato.ancho}x${h.formato.alto}`)).size > 1) throw new Error('Los cheques elegidos tienen tamaños distintos: imprima por separado los de cada cuenta bancaria.')
    escribirEImprimir(w, htmlCheques(hojas))
    await api.post('/cheques/impresos', { ids: cheques.map((c) => c.id) })
    if (cheques.some((c) => !cuentaDe(c).configurado)) toast.error('Aviso: hay una cuenta sin formato de cheque guardado; se usaron posiciones de ejemplo. Ajústelo en Cheques › Formato.')
    return true
  } catch (e) {
    w.close()
    toast.error(e.response ? errorMessage(e) : e.message)
    return false
  }
}
