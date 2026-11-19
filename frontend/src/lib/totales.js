import { r2 } from './format'

/** PVP (con impuesto) de un producto a partir de su precio sin IVA. */
export const pvp = (p) => r2(Number(p.precio) * (1 + Number(p.tarifa) / 100))

/**
 * Línea con el mismo criterio del servidor: el precio final con IVA por unidad (`pvp`) manda, así el total de la línea es
 * cantidad × PVP y no se factura un centavo de más. Sin `pvp` se deriva del precio de lista y el % de descuento (`pct`).
 */
export function lineaTotales(l) {
  const tarifa = Number(l.producto.tarifa)
  const precio = Number(l.precio ?? l.producto.precio)
  const bruto = r2(l.cantidad * precio)
  const lista = r2(precio * (1 + tarifa / 100))
  const pvp = l.pvp != null ? Number(l.pvp) : Number(l.pct) > 0 ? r2(lista * (1 - Number(l.pct) / 100)) : lista
  const total = r2(l.cantidad * pvp)
  let base = r2(total / (1 + tarifa / 100))
  const descuento = Math.max(0, r2(bruto - base))
  base = r2(bruto - descuento)
  return { bruto, descuento, base, iva: r2(total - base), total, pvp }
}

/**
 * Totales de un carrito con el mismo criterio del backend (redondeo por línea).
 * @param {{producto: object, cantidad: number, descuento: number}[]} lineas
 */
export function calcularTotales(lineas) {
  const grupos = new Map()
  let sinImpuestos = 0
  let descuento = 0
  let iva = 0
  for (const l of lineas) {
    const { base, descuento: dto, iva: v } = lineaTotales(l)
    const key = Number(l.producto.tarifa)
    grupos.set(key, r2((grupos.get(key) || 0) + base))
    sinImpuestos = r2(sinImpuestos + base)
    descuento = r2(descuento + dto)
    iva = r2(iva + v)
  }
  return {
    sinImpuestos,
    descuento,
    iva,
    total: r2(sinImpuestos + iva),
    porTarifa: [...grupos.entries()].sort((a, b) => b[0] - a[0]).map(([tarifa, base]) => ({ tarifa, base })),
  }
}

/**
 * Reparte un total deseado (con IVA) entre las líneas como un mismo % de descuento sobre la lista.
 * Con `controlaMinimo` ningún precio baja del mínimo de su producto (esa línea queda en su mínimo y el resto absorbe la diferencia).
 * `lineas`: [{ cantidad, lista, minimo }] con precios unitarios con IVA. Devuelve { pvps, pct, total } (pvps en el mismo orden).
 */
export function repartirTotal(lineas, totalDeseado, controlaMinimo) {
  const precio = (l, p) => {
    const nuevo = r2(l.lista * (1 - p))
    return Math.min(l.lista, controlaMinimo ? Math.max(l.minimo, nuevo) : Math.max(0.01, nuevo))
  }
  const sumar = (p) => r2(lineas.reduce((s, l) => s + r2(l.cantidad * precio(l, p)), 0))
  let lo = 0
  let hi = 1
  if (sumar(0) <= totalDeseado) return { pvps: lineas.map((l) => l.lista), pct: 0, total: sumar(0) }
  for (let i = 0; i < 40; i++) {
    const mid = (lo + hi) / 2
    if (sumar(mid) > totalDeseado) lo = mid
    else hi = mid
  }
  const pvps = lineas.map((l) => precio(l, hi))
  // Con el mismo % los centavos rara vez cuadran justo: lo que falta para llegar exactamente al total pedido se reparte en
  // centavos entre los precios (sin pasar de la lista). Primero las líneas de menor cantidad, que tienen el paso más fino.
  const totalLinea = (v, i) => r2(lineas[i].cantidad * v[i])
  const suma = (v) => r2(v.reduce((t, _, i) => t + totalLinea(v, i), 0))
  const orden = lineas.map((_, i) => i).sort((x, y) => lineas[x].cantidad - lineas[y].cantidad)
  const completar = (v) => {
    let falta = r2(totalDeseado - suma(v))
    for (let vuelta = 0; falta >= 0.005 && vuelta < 500; vuelta++) {
      let cambio = false
      for (const i of orden) {
        const antes = totalLinea(v, i)
        const previo = v[i]
        v[i] = r2(previo + 0.01)
        const sube = r2(totalLinea(v, i) - antes)
        if (v[i] <= lineas[i].lista + 1e-9 && sube > 0 && sube <= falta + 1e-9) { falta = r2(falta - sube); cambio = true; if (falta < 0.005) break } else v[i] = previo
      }
      if (!cambio) break
    }
    return falta
  }
  let falta = completar(pvps)
  // Si todas las cantidades son mayores a 1, un centavo suelto no se puede repartir: se baja unos centavos un precio (sin pasar del mínimo) y se vuelve a completar
  for (let k = 1; falta >= 0.005 && k <= 6; k++) {
    for (const i of orden) {
      const prueba = [...pvps]
      prueba[i] = r2(prueba[i] - 0.01 * k)
      if (prueba[i] < (controlaMinimo ? lineas[i].minimo : 0.01) - 1e-9) continue
      if (completar(prueba) < 0.005) { prueba.forEach((x, j) => { pvps[j] = x }); falta = 0; break }
    }
  }
  return { pvps, pct: hi * 100, total: suma(pvps) }
}
