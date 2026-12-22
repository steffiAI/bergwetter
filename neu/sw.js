// Keeps the app itself available without signal. Weather data is cached by the page, not here.
const CACHE = "bergwetter-app-18";
const SHELL = ["./", "index.html", "manifest.json", "icon-48.png", "icon-180.png", "icon-512.png", "winter.jpg", "front.png"];

self.addEventListener("install", event => {
  event.waitUntil(caches.open(CACHE).then(cache => cache.addAll(SHELL)).then(() => self.skipWaiting()));
});
self.addEventListener("activate", event => event.waitUntil(
  caches.keys().then(names => Promise.all(names.filter(name => name.startsWith("bergwetter-app-") && name !== CACHE).map(name => caches.delete(name)))).then(() => self.clients.claim())
));
self.addEventListener("fetch", event => {
  const url = new URL(event.request.url);
  if (event.request.method !== "GET" || url.origin !== self.location.origin) return;
  // Network first so updates arrive; fall back to the saved copy when offline.
  event.respondWith(
    fetch(event.request).then(response => {
      if (response.ok) { const copy = response.clone(); caches.open(CACHE).then(cache => cache.put(event.request, copy)); }
      return response;
    }).catch(() => caches.match(event.request).then(hit => hit || caches.match("index.html")))
  );
});
