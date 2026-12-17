// Ethan Allen Condos app: pages load fresh from the network and fall back to the
// last copy saved on this device when offline. Sign-in pages are never saved.
const VERSION = "__VERSION__";
const CACHE = "eac-" + VERSION;

self.addEventListener("install", () => self.skipWaiting());
self.addEventListener("activate", (e) => {
  e.waitUntil((async () => {
    for (const k of await caches.keys()) if (k !== CACHE) await caches.delete(k);
    await self.clients.claim();
  })());
});

self.addEventListener("fetch", (e) => {
  const req = e.request;
  if (req.method !== "GET") return;
  const url = new URL(req.url);
  if (url.origin !== location.origin) return;
  if (url.pathname.startsWith("/account/") || url.pathname.endsWith(".php")) return;

  // Versioned styles, scripts, fonts and images: use the saved copy first.
  if (url.pathname.startsWith("/assets/")) {
    e.respondWith(caches.match(req).then((hit) => hit || fetch(req).then((res) => save(req, res))));
    return;
  }
  // Pages, data and documents: always try the network first.
  e.respondWith((async () => {
    try {
      const res = await fetch(req);
      if (res.redirected) return req.mode === "navigate" ? Response.redirect(res.url, 302) : res;
      return save(req, res);
    } catch (err) {
      const hit = await caches.match(req, { ignoreSearch: req.mode === "navigate" });
      if (hit) return hit;
      if (req.mode === "navigate") return new Response(
        '<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><body style="font-family:sans-serif;background:#0d1411;color:#e7eee9;padding:40px 24px"><h1>You are offline</h1><p>This page has not been opened on this device yet. Connect to the internet and try again.</p>',
        { headers: { "Content-Type": "text/html; charset=utf-8" } });
      throw err;
    }
  })());
});

function save(req, res) {
  if (res.ok && res.type === "basic") {
    const copy = res.clone();
    caches.open(CACHE).then((c) => c.put(req, copy));
  }
  return res;
}

// Signing out clears everything saved on this device.
self.addEventListener("message", (e) => {
  if (e.data === "clear") e.waitUntil(caches.keys().then((ks) => Promise.all(ks.map((k) => caches.delete(k)))));
});

// Notifications sent from the member portal.
self.addEventListener("push", (e) => {
  let d = {};
  try { d = e.data ? e.data.json() : {}; } catch (err) { d = { body: e.data ? e.data.text() : "" }; }
  e.waitUntil(self.registration.showNotification(d.title || "Ethan Allen Condos", {
    body: d.body || "",
    icon: "/assets/icons/icon-192.png",
    badge: "/assets/icons/favicon-32.png",
    tag: d.tag,
    data: { url: d.url || "/portal/index.html" },
  }));
});

self.addEventListener("notificationclick", (e) => {
  e.notification.close();
  const url = new URL(e.notification.data && e.notification.data.url || "/portal/index.html", self.location.origin);
  if (url.origin !== self.location.origin) return;
  e.waitUntil((async () => {
    for (const c of await self.clients.matchAll({ type: "window", includeUncontrolled: true })) {
      if ("focus" in c) { await c.focus(); if ("navigate" in c) return c.navigate(url.href); return; }
    }
    return self.clients.openWindow(url.href);
  })());
});
