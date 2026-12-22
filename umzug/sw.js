// The app has moved: this replaces the old offline script and removes itself.
self.addEventListener("install", () => self.skipWaiting());
self.addEventListener("activate", event => event.waitUntil(self.registration.unregister().then(() => self.clients.matchAll({ type: "window" })).then(pages => pages.forEach(page => page.navigate(page.url)))));
