/* Service worker mínimo: hace instalable la aplicación sin guardar nada en caché.
   Las ventas y los comprobantes necesitan el servidor, así que todas las peticiones van a la red. */
self.addEventListener('install', () => self.skipWaiting())
self.addEventListener('activate', (e) => e.waitUntil(self.clients.claim()))
self.addEventListener('fetch', () => { /* sin caché: el navegador resuelve la petición normalmente */ })
