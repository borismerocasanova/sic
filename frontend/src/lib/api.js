import axios from 'axios'

const TOKEN_KEY = 'sic_token'

/**
 * URL del API. Prioridad: /config.js del servidor (editable sin recompilar) → VITE_API_URL (al compilar) → ruta relativa (desarrollo con proxy).
 */
export const API_URL = (window.SIC_CONFIG?.API_URL || import.meta.env.VITE_API_URL || '/api/v1').replace(/\/+$/, '')

export const api = axios.create({ baseURL: API_URL })

export const tokenStore = {
  get: () => localStorage.getItem(TOKEN_KEY),
  set: (t) => localStorage.setItem(TOKEN_KEY, t),
  clear: () => localStorage.removeItem(TOKEN_KEY),
}

api.interceptors.request.use((config) => {
  const t = tokenStore.get()
  if (t) config.headers.Authorization = `Bearer ${t}`
  return config
})

api.interceptors.response.use(
  (r) => r,
  (error) => {
    // Sesión vencida: volver al login (excepto en el propio login)
    if (error.response?.status === 401 && !error.config.url.includes('auth/login')) {
      tokenStore.clear()
      if (location.pathname !== '/login') location.assign('/login')
    }
    return Promise.reject(error)
  },
)

/** Mensaje legible de un error de la API (incluye errores por campo). */
export function errorMessage(e) {
  const d = e.response?.data
  if (d?.errores) return Object.values(d.errores).join(' ')
  return d?.mensaje || d?.messages?.error || e.message || 'Error inesperado'
}

/**
 * URL absoluta para recursos servidos por el API (p. ej. logos). En desarrollo (proxy) queda relativa;
 * en producción, con el API en otro subdominio, se antepone su origen.
 */
export function assetUrl(path) {
  if (!path) return null
  return /^https?:\/\//.test(API_URL) ? new URL(path, API_URL).href : path
}
