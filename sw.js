/* Keeps the till usable without a connection: the POS screen and its assets are served
 * from cache only when the network fails. Data (APIs) is never cached here — the till keeps
 * its own product snapshot and sale queue. */
const CACHE = 'calimax-pos-v1';

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (e) => e.waitUntil(
  caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== CACHE).map((k) => caches.delete(k)))).then(() => self.clients.claim())
));
self.addEventListener('message', (e) => { if (e.data === 'clear') caches.delete(CACHE); });

self.addEventListener('fetch', (e) => {
  const url = new URL(e.request.url);
  if (e.request.method !== 'GET' || url.pathname.includes('/api/')) return;
  const isAsset = url.pathname.includes('/assets/') || url.hostname.includes('fonts.g');
  const isPos = url.pathname.endsWith('/pos/index.php');
  if (url.pathname.endsWith('/logout.php') || url.pathname.endsWith('/login.php')) { e.waitUntil(caches.delete(CACHE)); return; }
  if (!isAsset && !isPos) return;
  e.respondWith(
    fetch(e.request).then((r) => {
      if (r.ok && !r.redirected) { const copy = r.clone(); caches.open(CACHE).then((c) => c.put(e.request, copy)); }
      return r;
    }).catch(() => caches.match(e.request, { ignoreSearch: isPos }))
  );
});
