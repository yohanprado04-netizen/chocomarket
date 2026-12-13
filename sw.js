/* ChocoMarket · service worker: instalación (PWA), modo sin conexión básico y notificaciones push */
const V = 'cm-v6';
const SHELL = ['./', 'index.html', 'style.css?v=5', 'app.js?v=5', 'db.js?v=5', 'store.js?v=5', 'manifest.webmanifest', 'icon-192.png', 'icon-512.png', 'badge-96.png'];

self.addEventListener('install', e => {
  e.waitUntil(
    caches.open(V)
      .then(c => Promise.all(SHELL.map(u => c.add(u).catch(() => {}))))
      .then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', e => {
  e.waitUntil(
    caches.keys()
      .then(k => Promise.all(k.filter(n => n !== V).map(n => caches.delete(n))))
      .then(() => self.clients.claim())
  );
});

/* Red primero (siempre la versión nueva); si no hay conexión, lo guardado */
self.addEventListener('fetch', e => {
  const r = e.request;
  if (r.method !== 'GET') return;
  const u = new URL(r.url);
  if (u.origin !== location.origin) return;
  // La API y los archivos privados (chat, cédulas) NUNCA se guardan en caché: son datos personales y cambian en cada visita.
  if (u.pathname.endsWith('/api.php') || u.pathname.endsWith('/conexion-test.php') || u.pathname.endsWith('/google.php')) return;
  e.respondWith(
    fetch(r)
      .then(res => {
        if (res && res.ok) { const cp = res.clone(); caches.open(V).then(c => c.put(r, cp)); }
        return res;
      })
      .catch(() =>
        caches.match(r, { ignoreSearch: true })
          .then(m => m || (r.mode === 'navigate' ? caches.match('index.html') : null))
          .then(m => m || Response.error())
      )
  );
});

/* Push del servidor (cifrado, ver push.php): { id, title, body, ts, data:{ tab, th, to } }
 * - Si la app está abierta y a la vista, no se muestra nada del sistema: se le entrega a la app para su aviso interior.
 * - Si no (minimizada, en segundo plano o cerrada), se muestra la notificación del sistema. */
self.addEventListener('push', e => {
  let d = {};
  try { d = e.data ? e.data.json() : {}; } catch (_) { d = { body: e.data ? e.data.text() : '' }; }
  const data = d.data || {};
  const tag = d.tag || (data.th ? 'chat-' + data.th : (d.id ? 'n' + d.id : undefined));
  e.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(list => {
      const vis = list.filter(c => c.visibilityState === 'visible');
      if (vis.length) { vis.forEach(c => c.postMessage({ type: 'nf-push', n: { id: d.id, t: d.title, m: d.body, ts: d.ts, data } })); return; }
      return self.registration.showNotification(d.title || 'ChocoMarket', {
        body: d.body || '',
        icon: 'icon-192.png',
        badge: 'badge-96.png',
        tag,
        renotify: !!tag,
        data
      });
    })
  );
});

/* Al tocar la notificación: abre o enfoca la app y lleva a la pantalla correcta */
self.addEventListener('notificationclick', e => {
  e.notification.close();
  const d = e.notification.data || {};
  e.waitUntil(
    self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(list => {
      const c = list.find(w => w.url.startsWith(self.registration.scope)) || list[0];
      if (c) {
        c.postMessage({ type: 'nf-click', data: d });
        return c.focus ? c.focus() : undefined;
      }
      return self.clients.openWindow(self.registration.scope + (d.tab ? '?nf=' + encodeURIComponent(JSON.stringify(d)) : ''));
    })
  );
});