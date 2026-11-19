import { api, errorMessage } from './api'

/**
 * Consulta nombre/razón social por cédula o RUC y completa el formulario.
 * Devuelve { ok, mensaje } para mostrarlo al usuario.
 */
export async function consultarIdentificacion(form) {
  const largo = form.tipo_identificacion === '04' ? 13 : form.tipo_identificacion === '05' ? 10 : 0
  const id = (form.identificacion || '').trim()
  if (!largo) return { ok: false, mensaje: 'La consulta automática aplica solo a cédula o RUC.' }
  if (id.length !== largo) return { ok: false, mensaje: `Ingrese los ${largo} dígitos de la identificación.` }
  try {
    const { data } = await api.get('/clientes/consulta', { params: { tipo: form.tipo_identificacion, identificacion: id, id: form.id || undefined } })
    if (data.existe) return { ok: false, mensaje: `Ya está registrado como «${data.cliente.razon_social}».`, existente: data.cliente }
    form.razon_social = data.cliente.razon_social
    if (data.cliente.direccion && !form.direccion) form.direccion = data.cliente.direccion
    form.contribuyente_especial = !!data.cliente.contribuyente_especial
    return data.advertencias?.length
      ? { ok: false, mensaje: `Datos completados, pero atención: ${data.advertencias.join(' ')}` }
      : { ok: true, mensaje: 'Datos completados. Verifique el nombre antes de guardar.' }
  } catch (e) {
    return { ok: false, mensaje: errorMessage(e) }
  }
}

/**
 * Consulta razón social, nombre comercial y dirección de un proveedor por RUC o cédula y completa el formulario.
 * Devuelve { ok, mensaje, existente? }.
 */
export async function consultarProveedor(form) {
  const largo = form.tipo_identificacion === '04' ? 13 : form.tipo_identificacion === '05' ? 10 : 0
  const id = (form.identificacion || '').trim()
  if (!largo) return { ok: false, mensaje: 'La consulta automática aplica solo a cédula o RUC.' }
  if (id.length !== largo) return { ok: false, mensaje: `Ingrese los ${largo} dígitos de la identificación.` }
  try {
    const { data } = await api.get('/proveedores/consulta', { params: { tipo: form.tipo_identificacion, identificacion: id, id: form.id || undefined } })
    if (data.existe) return { ok: false, mensaje: `Ya está registrado como «${data.proveedor.razon_social}».`, existente: data.proveedor }
    form.razon_social = data.proveedor.razon_social
    if (data.proveedor.nombre_comercial && !form.nombre_comercial) form.nombre_comercial = data.proveedor.nombre_comercial
    if (data.proveedor.direccion && !form.direccion) form.direccion = data.proveedor.direccion
    return data.advertencias?.length
      ? { ok: false, mensaje: `Datos completados, pero atención: ${data.advertencias.join(' ')}` }
      : { ok: true, mensaje: 'Datos completados. Verifique el nombre antes de guardar.' }
  } catch (e) {
    return { ok: false, mensaje: errorMessage(e) }
  }
}
