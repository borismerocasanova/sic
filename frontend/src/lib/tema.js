/**
 * Tema visual: modo claro/oscuro y color del sistema. Se aplica poniendo variables CSS en <html>,
 * así todos los componentes (que usan los tokens de style.css) cambian sin tocar su código.
 */

const CLARO = {
  cyan: '#7db6db', accent: '#e07b45', 'accent-deep': '#b0582a',
  canvas: '#f7f8fa', surface: '#ffffff', ink: '#0e1726', 'ink-2': '#3a4358', muted: '#5a6478',
  line: '#e2e7f0', 'line-2': '#c9d1df', 'line-3': '#d5dce8',
  'accent-tint': '#faefe7', 'accent-ink': '#8a4320',
  'ok-tint': '#e7f6ee', 'ok-ink': '#0b5a33', 'warn-tint': '#faf3e3', 'warn-ink': '#74501a', 'bad-tint': '#fde8e6', 'bad-ink': '#8e1a12',
}
const OSCURO = {
  cyan: '#7db6db', accent: '#e07b45', 'accent-deep': '#b0582a',
  canvas: '#0e1522', surface: '#162033', ink: '#e8ecf4', 'ink-2': '#c3cad9', muted: '#9aa5ba',
  line: '#26324a', 'line-2': '#36445f', 'line-3': '#2e3b56',
  'accent-tint': '#3a2a1f', 'accent-ink': '#ffb48a',
  'ok-tint': '#12322a', 'ok-ink': '#7fe3ad', 'warn-tint': '#38300f', 'warn-ink': '#f3d38a', 'bad-tint': '#3d1f20', 'bad-ink': '#ff9e95',
}

/** Colores del sistema: brand (botones y énfasis), deep (hover/texto), tint (fondo suave), navy (paneles oscuros). */
export const COLORES = {
  azul:     { nombre: 'Azul SIC',  brand: '#3d68c4', deep: '#2c4e99', tint: '#ecf0f8', navy: '#1e2b45', deepOscuro: '#8fb0ff', tintOscuro: '#1b2744' },
  verde:    { nombre: 'Verde',     brand: '#1f8a5b', deep: '#176b47', tint: '#e6f5ee', navy: '#14332a', deepOscuro: '#6fd9a8', tintOscuro: '#15302a' },
  turquesa: { nombre: 'Turquesa',  brand: '#1b8a9a', deep: '#13697a', tint: '#e4f4f6', navy: '#11303a', deepOscuro: '#6fd6e6', tintOscuro: '#12303a' },
  morado:   { nombre: 'Morado',    brand: '#7a4fc4', deep: '#5d3a9c', tint: '#f1ecf9', navy: '#2a1f45', deepOscuro: '#c3a6ff', tintOscuro: '#261c3d' },
  granate:  { nombre: 'Granate',   brand: '#b3425a', deep: '#8c2f44', tint: '#fbebee', navy: '#3a1a24', deepOscuro: '#ff9db1', tintOscuro: '#3a1d26' },
  naranja:  { nombre: 'Naranja',   brand: '#d9772b', deep: '#b05c1a', tint: '#fdf0e4', navy: '#3a2412', deepOscuro: '#ffb878', tintOscuro: '#3a2a1a' },
}

/** Plantillas de diseño: cada una define sus tokens base, tipografía de títulos y paleta de acento. */
export const PLANTILLAS = {
  clasica: { nombre: 'Clásica', texto: 'Diseño actual de SIC ERP: azul y naranja, menú por módulos.', fuenteTitulos: '"Exo 2", ui-sans-serif, system-ui, sans-serif' },
  sic3: { nombre: 'SIC versión 2', texto: 'Nueva identidad: logotipo propuesto, marino, azul y turquesa, menú lateral por módulos y pestañas.', fuenteTitulos: '"Montserrat", ui-sans-serif, system-ui, sans-serif' },
}

/** Acento (en SIC v3 el turquesa reemplaza al naranja) y azul de marca propio de la plantilla v3. */
const ACENTO_SIC3_CLARO = { cyan: '#8fd3dc', accent: '#2fb3bc', 'accent-deep': '#1a7880', 'accent-tint': '#e3f5f6', 'accent-ink': '#135a61' }
const ACENTO_SIC3_OSCURO = { cyan: '#8fd3dc', accent: '#2fb3bc', 'accent-deep': '#1a7880', 'accent-tint': '#12333a', 'accent-ink': '#7fdbe3' }
const AZUL_SIC3 = { nombre: 'Azul SIC', brand: '#1e4d8c', deep: '#183f73', tint: '#eaf1f8', navy: '#16233a', deepOscuro: '#8fb0ff', tintOscuro: '#1b2744' }

/** ¿Es de noche según el horario configurado? (horaOscuro 19 → de 19:00 a horaClaro 6:00) */
export function esNochePorHorario(horaOscuro, horaClaro, ahora = new Date()) {
  const h = ahora.getHours()
  return horaOscuro > horaClaro ? h >= horaOscuro || h < horaClaro : h >= horaOscuro && h < horaClaro
}

/** Modo efectivo: 'claro' u 'oscuro' según la preferencia. */
export function modoEfectivo(p, ahora = new Date()) {
  if (p.tema === 'claro' || p.tema === 'oscuro') return p.tema
  if (p.tema === 'horario') return esNochePorHorario(p.horaOscuro, p.horaClaro, ahora) ? 'oscuro' : 'claro'
  return window.matchMedia?.('(prefers-color-scheme: dark)').matches ? 'oscuro' : 'claro'
}

export function aplicarTema(p) {
  const modo = modoEfectivo(p)
  const v3 = p.plantilla === 'sic3'
  const c = v3 && (p.color === 'azul' || !COLORES[p.color]) ? AZUL_SIC3 : (COLORES[p.color] ?? COLORES.azul)
  const oscuro = modo === 'oscuro'
  const vars = {
    ...(oscuro ? OSCURO : CLARO),
    ...(v3 ? (oscuro ? ACENTO_SIC3_OSCURO : ACENTO_SIC3_CLARO) : {}),
    brand: c.brand, 'brand-deep': oscuro ? c.deepOscuro : c.deep, 'brand-tint': oscuro ? c.tintOscuro : c.tint,
    navy: oscuro ? '#0a101c' : c.navy,
  }
  const r = document.documentElement
  for (const [k, v] of Object.entries(vars)) r.style.setProperty(`--color-${k}`, v)
  r.dataset.tema = modo
  r.dataset.plantilla = v3 ? 'sic3' : 'clasica'
  r.style.setProperty('--font-display', (PLANTILLAS[p.plantilla] ?? PLANTILLAS.clasica).fuenteTitulos)
  r.style.colorScheme = modo === 'oscuro' ? 'dark' : 'light'
  document.querySelector('meta[name="theme-color"]')?.setAttribute('content', oscuro ? '#0a101c' : c.navy)

  return modo
}
