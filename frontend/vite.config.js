import tailwindcss from '@tailwindcss/vite'
import vue from '@vitejs/plugin-vue'
import { readFileSync } from 'node:fs'
import { defineConfig } from 'vite'

const { version } = JSON.parse(readFileSync(new URL('./package.json', import.meta.url), 'utf8'))

export default defineConfig({
  plugins: [vue(), tailwindcss()],
  // La versión sale de package.json: se cambia en un solo lugar
  define: { __APP_VERSION__: JSON.stringify(version) },
  server: {
    port: 5173,
    // En desarrollo el API de CodeIgniter (php spark serve) se consume por proxy
    proxy: { '/api': { target: 'http://localhost:8080', changeOrigin: true } },
  },
})
