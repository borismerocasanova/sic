import { api, errorMessage } from './api'
import { useToast } from '../stores/toast'

/** Abre el RIDE (PDF A4) en una pestaña nueva. La pestaña se abre antes de la petición para evitar el bloqueo de ventanas emergentes. */
export async function abrirRide(ventaId) {
  const w = window.open('', '_blank')
  try {
    const { data } = await api.get(`/ventas/${ventaId}/ride`, { responseType: 'blob' })
    const url = URL.createObjectURL(new Blob([data], { type: 'application/pdf' }))
    if (w) w.location.href = url
    else window.open(url, '_blank')
    setTimeout(() => URL.revokeObjectURL(url), 120000)
  } catch (e) {
    w?.close()
    useToast().error(errorMessage(e))
  }
}

/** Imprime en un iframe oculto un ticket HTML obtenido de `ruta` (diálogo de impresión del navegador). */
async function imprimirTicket(ruta) {
  try {
    const { data } = await api.get(ruta, { responseType: 'text', transformResponse: (r) => r })
    const frame = document.createElement('iframe')
    frame.setAttribute('aria-hidden', 'true')
    frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0'
    frame.onload = () => {
      frame.contentWindow.focus()
      frame.contentWindow.print()
      setTimeout(() => frame.remove(), 60000)
    }
    frame.srcdoc = data
    document.body.appendChild(frame)
  } catch (e) {
    useToast().error(errorMessage(e))
  }
}

/** Imprime el recibo de 80 mm de una venta. */
export const imprimirRecibo = (ventaId) => imprimirTicket(`/ventas/${ventaId}/recibo`)

/** Imprime el recibo del cierre y arqueo de una caja. */
export const imprimirCierreCaja = (sesionId) => imprimirTicket(`/caja/${sesionId}/recibo`)

/** Abre en una pestaña nueva el comprobante (imagen o PDF) de una transferencia/depósito. */
export async function verComprobante(ventaId, pagoId) {
  const w = window.open('', '_blank')
  try {
    const { data } = await api.get(`/ventas/${ventaId}/pagos/${pagoId}/comprobante`, { responseType: 'blob' })
    const url = URL.createObjectURL(data)
    if (w) w.location.href = url
    else window.open(url, '_blank')
    setTimeout(() => URL.revokeObjectURL(url), 120000)
  } catch (e) {
    w?.close()
    useToast().error(errorMessage(e))
  }
}

/** Sube (o reemplaza) el comprobante de un pago. Lanza el error para que el llamador decida cómo avisar. */
export async function subirComprobante(ventaId, pagoId, archivo) {
  const fd = new FormData()
  fd.append('archivo', archivo)
  await api.post(`/ventas/${ventaId}/pagos/${pagoId}/comprobante`, fd)
}

/** Abre el PDF de una proforma en una pestaña nueva. */
export async function abrirProformaPdf(id) {
  const w = window.open('', '_blank')
  try {
    const { data } = await api.get(`/proformas/${id}/pdf`, { responseType: 'blob' })
    const url = URL.createObjectURL(new Blob([data], { type: 'application/pdf' }))
    if (w) w.location.href = url
    else window.open(url, '_blank')
    setTimeout(() => URL.revokeObjectURL(url), 120000)
  } catch (e) {
    w?.close()
    useToast().error(errorMessage(e))
  }
}

/** Abre el RIDE (PDF A4) de una nota de crédito en una pestaña nueva. */
export async function abrirRideNota(notaId) {
  const w = window.open('', '_blank')
  try {
    const { data } = await api.get(`/notas-credito/${notaId}/ride`, { responseType: 'blob' })
    const url = URL.createObjectURL(new Blob([data], { type: 'application/pdf' }))
    if (w) w.location.href = url
    else window.open(url, '_blank')
    setTimeout(() => URL.revokeObjectURL(url), 120000)
  } catch (e) {
    w?.close()
    useToast().error(errorMessage(e))
  }
}

/** Abre en una pestaña nueva un PDF servido por la API (retenciones y otros comprobantes). */
export async function abrirPdf(ruta) {
  const w = window.open('', '_blank')
  try {
    const { data } = await api.get(ruta, { responseType: 'blob' })
    const url = URL.createObjectURL(new Blob([data], { type: 'application/pdf' }))
    if (w) w.location.href = url
    else window.open(url, '_blank')
    setTimeout(() => URL.revokeObjectURL(url), 120000)
  } catch (e) {
    w?.close()
    useToast().error(errorMessage(e))
  }
}

/** Descarga un reporte en CSV desde la API (se agrega formato=csv a los parámetros). */
export async function descargarCsv(ruta, params = {}, nombre = 'reporte') {
  try {
    const { data } = await api.get(ruta, { params: { ...params, formato: 'csv' }, responseType: 'blob' })
    const a = document.createElement('a')
    a.href = URL.createObjectURL(data)
    a.download = `${nombre}.csv`
    a.click()
    URL.revokeObjectURL(a.href)
  } catch (e) {
    useToast().error(errorMessage(e))
  }
}

/** Abre el archivo (imagen o PDF) de la orden de compra de una venta. */
export async function verOrdenCompra(ventaId) {
  const w = window.open('', '_blank')
  try {
    const { data } = await api.get(`/ventas/${ventaId}/orden-compra`, { responseType: 'blob' })
    const url = URL.createObjectURL(data)
    if (w) w.location.href = url
    else window.open(url, '_blank')
    setTimeout(() => URL.revokeObjectURL(url), 120000)
  } catch (e) {
    w?.close()
    useToast().error(errorMessage(e))
  }
}

/** Sube (o reemplaza) el archivo de la orden de compra. Lanza el error para que el llamador decida cómo avisar. */
export async function subirOrdenCompra(ventaId, archivo) {
  const fd = new FormData()
  fd.append('archivo', archivo)
  await api.post(`/ventas/${ventaId}/orden-compra`, fd)
}

/** Imprime el recibo de 80 mm de un abono o devolución de un plan acumulativo. */
export const imprimirReciboAbono = (planId, movId) => imprimirTicket(`/planes/${planId}/abonos/${movId}/recibo`)

/** Abre el comprobante (imagen o PDF) de un abono hecho por transferencia/depósito. */
export async function verComprobanteAbono(planId, movId) {
  const w = window.open('', '_blank')
  try {
    const { data } = await api.get(`/planes/${planId}/abonos/${movId}/comprobante`, { responseType: 'blob' })
    const url = URL.createObjectURL(data)
    if (w) w.location.href = url
    else window.open(url, '_blank')
    setTimeout(() => URL.revokeObjectURL(url), 120000)
  } catch (e) {
    w?.close()
    useToast().error(errorMessage(e))
  }
}

/** Sube la imagen del comprobante de un abono. */
export async function subirComprobanteAbono(planId, movId, archivo) {
  const fd = new FormData()
  fd.append('archivo', archivo)
  await api.post(`/planes/${planId}/abonos/${movId}/comprobante`, fd)
}

/** Abre el comprobante de cualquier pago bancario (origen: VENTA, PLAN o COBRO). */
export async function verComprobantePago(origen, id) {
  const w = window.open('', '_blank')
  try {
    const { data } = await api.get(`/pagos-bancarios/${origen}/${id}/comprobante`, { responseType: 'blob' })
    const url = URL.createObjectURL(data)
    if (w) w.location.href = url
    else window.open(url, '_blank')
    setTimeout(() => URL.revokeObjectURL(url), 120000)
  } catch (e) {
    w?.close()
    useToast().error(errorMessage(e))
  }
}

/** Sube o reemplaza la imagen del comprobante de cualquier pago bancario. Lanza el error para que el llamador decida cómo avisar. */
export async function subirComprobantePago(origen, id, archivo) {
  const fd = new FormData()
  fd.append('archivo', archivo)
  await api.post(`/pagos-bancarios/${origen}/${id}/comprobante`, fd)
}
