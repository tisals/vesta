/* ============================================================================
   Service Worker de la PWA de lectura BRP.

   Regla que no se negocia: el SW cachea SOLO el shell (documento, estilos,
   módulos, manifiesto e íconos). Las respuestas de la API NUNCA se cachean:
   son datos por cliente y una copia en el navegador podría servirse de una
   sesión a otra en el mismo dispositivo.

   Estrategia: network-first con fallback a caché. Si hay red, el usuario ve
   la versión fresca; si no, arranca igual desde la copia local.
   ============================================================================ */

const CACHE_NAME = 'brp-lectura-v19';

const SHELL = [
  './index.html',
  './config.js',
  './css/estilos.css',
  './js/app.mjs',
  './js/baremos.mjs',
  './manifest.json',
  './iconos/icon-192.png',
  './iconos/icon-512.png',
];

self.addEventListener('install', () => {
  self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((claves) =>
      Promise.all(claves.map((clave) => (clave === CACHE_NAME ? null : caches.delete(clave))))),
  );
  self.clients.claim();
});

self.addEventListener('fetch', (event) => {
  /* Solo GET: un POST es una acción, no un recurso. */
  if (event.request.method !== 'GET') return;

  const url = new URL(event.request.url);

  /* Otro origen: no lo toca el SW. */
  if (url.origin !== self.location.origin) return;

  /* La API queda explícitamente afuera del caché. */
  if (url.pathname.includes('/api/')) return;

  event.respondWith(
    /*
     * `cache: 'reload'` es lo que hace que el "network-first" sea de verdad:
     * sin esto, el fetch del SW respeta la caché HTTP del navegador y puede
     * devolver un app.mjs viejo (el shell se queda viejo sin que se note).
     */
    fetch(event.request, { cache: 'reload' })
      .then((respuesta) => {
        if (respuesta && respuesta.status === 200) {
          const copia = respuesta.clone();
          caches.open(CACHE_NAME).then((cache) => {
            cache.put(event.request, copia);
          });
        }
        return respuesta;
      })
      .catch(() => caches.match(event.request).then((enCache) => enCache || Response.error())),
  );
});
