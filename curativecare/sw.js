/* Keeps the app's own files at hand so it opens quickly. Patient data (api.php) is never stored here.
   It also shows the exercise reminder, because it is the only part that runs while the app is closed. */
const CACHE = 'curative-care-1', NOTE = 'curative-care-note';
const SHELL = ['./', 'cloud.js', 'manifest.webmanifest', 'icon-192.png', 'icon-512.png', 'apple-touch-icon.png'];
self.addEventListener('install', e => e.waitUntil(caches.open(CACHE).then(c => c.addAll(SHELL)).then(() => self.skipWaiting())));
self.addEventListener('activate', e => e.waitUntil(caches.keys().then(k => Promise.all(k.filter(x => x !== CACHE && x !== NOTE).map(x => caches.delete(x)))).then(() => self.clients.claim())));
self.addEventListener('fetch', e => {
  const url = new URL(e.request.url);
  if (e.request.method !== 'GET' || url.origin !== location.origin || url.pathname.endsWith('.php') || url.pathname.includes('/get/')) return;
  /* newest first, so an update reaches every device; the copy is only for a moment without internet */
  e.respondWith(fetch(e.request).then(r => {
    if (r.ok) { const copy = r.clone(); caches.open(CACHE).then(c => c.put(e.request, copy)); }
    return r;
  }).catch(() => caches.match(e.request, { ignoreSearch: true }).then(r => r || caches.match('./'))));
});
/* The message that arrives is empty. The words, in the patient's language, were left here by the app. */
async function remind() {
  let n = { title: 'Curative Care', body: 'Time for your exercises.' };
  try {
    const c = await caches.open(NOTE), r = await c.match('note.json');
    if (r) {
      const saved = await r.json();
      n = saved.once || saved;
      if (saved.once) { delete saved.once; await c.put('note.json', new Response(JSON.stringify(saved))); }
    }
  } catch (e) {}
  await self.registration.showNotification(n.title, { body: n.body, icon: 'icon-192.png', tag: 'exercise', renotify: true });
}
self.addEventListener('push', e => e.waitUntil(remind()));
self.addEventListener('notificationclick', e => {
  e.notification.close();
  e.waitUntil(self.clients.matchAll({ type: 'window' }).then(l => {
    const w = l.find(x => new URL(x.url).pathname.startsWith(new URL('./', location.href).pathname));
    return w ? w.focus() : self.clients.openWindow('./?me');
  }));
});
