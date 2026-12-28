// Service worker del Panel (solo se registra en el celular): abre la app aunque no haya señal.
// Primero la red, así una versión nueva entra sola; si no contesta a tiempo, la última copia guardada.
// api.php nunca pasa por acá: usuarios, permisos y herramientas se leen siempre del servidor.
const CACHE = 'panel-v1';
const ESPERA = 4000;
const RAIZ = self.registration.scope;

self.addEventListener('install', e => {
  self.skipWaiting();
  e.waitUntil(fetch(RAIZ, { cache: 'no-cache' }).then(guardarPagina).catch(() => {}));
});
self.addEventListener('activate', e => e.waitUntil((async () => {
  for (const k of await caches.keys()) if (k !== CACHE) await caches.delete(k);
  await self.clients.claim();
})()));

self.addEventListener('fetch', e => {
  const r = e.request, u = new URL(r.url);
  if (r.method !== 'GET') return;
  if (u.hostname === 'fonts.googleapis.com' || u.hostname === 'fonts.gstatic.com') return e.respondWith(fuente(e));
  if (!r.url.startsWith(RAIZ)) return;
  const ruta = r.url.slice(RAIZ.length).split(/[?#]/)[0];
  if (r.mode === 'navigate') { if (ruta === '' || ruta === 'index.html') e.respondWith(primeroRed(e, RAIZ, guardarPagina)); return; }
  if (ruta.startsWith('assets/')) e.respondWith(primeroRed(e, r.url, guardarArchivo));
});

async function primeroRed(e, clave, guardar) {
  const red = fetch(e.request, { cache: 'no-cache' });
  e.waitUntil(red.then(r => guardar(r.clone())).catch(() => {})); // se guarda aunque la red llegue tarde
  const copia = await caches.match(clave, { cacheName: CACHE });
  if (!copia) return red;
  const buena = red.then(r => r.status >= 500 || (clave !== RAIZ && !sirve(r, clave)) ? copia : r, () => copia);
  return Promise.race([buena, new Promise(ok => setTimeout(ok, ESPERA, copia))]);
}

// El hosting a veces contesta 200 con una página de verificación ("One moment, please..."):
// se le muestra al navegador, pero nunca se guarda en lugar del panel.
const TIPOS = { js: 'javascript', css: 'text/css' };
const sirve = (r, url) => r.ok && (r.headers.get('content-type') || '').includes(TIPOS[new URL(url).pathname.split('.').pop()] || '');

async function guardarArchivo(r) { if (sirve(r, r.url)) await (await caches.open(CACHE)).put(r.url, r); }

// Guarda la página con los archivos que ella misma pide (sin repetir la lista ni las versiones acá)
// y borra los de versiones anteriores. La página va última: la copia siempre queda completa.
async function guardarPagina(r) {
  if (!r.ok) return;
  const html = await r.clone().text(); if (!html.includes('id="app"')) return;
  const cache = await caches.open(CACHE);
  const pide = [...html.matchAll(/(?:href|src)="(assets\/[^"]*)"/g)].map(m => new URL(m[1], RAIZ).href);
  await Promise.all(pide.map(async u => {
    if (await cache.match(u)) return;
    const a = await fetch(u, { cache: 'no-cache' }); if (!sirve(a, u)) throw new Error('No se pudo guardar ' + u);
    await cache.put(u, a);
  }));
  await cache.put(RAIZ, r);
  for (const k of await cache.keys()) if (k.url.startsWith(RAIZ) && k.url !== RAIZ && !pide.includes(k.url)) await cache.delete(k);
}

// Tipografías: los archivos no cambian nunca; la hoja de Google se actualiza de fondo.
async function fuente(e) {
  const cache = await caches.open(CACHE), copia = await cache.match(e.request);
  if (copia && e.request.url.includes('gstatic')) return copia;
  const red = fetch(e.request).then(r => { if (r.ok) e.waitUntil(cache.put(e.request, r.clone())); return r; });
  if (!copia) return red;
  e.waitUntil(red.catch(() => {}));
  return copia;
}
