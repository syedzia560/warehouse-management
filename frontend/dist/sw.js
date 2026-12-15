// Cache only the application shell. API responses, documents and credentials are never cached.
const CACHE = "hides-shell-v05";
self.addEventListener("install", (event) => {
  event.waitUntil(caches.open(CACHE).then((cache) => cache.add("/")));
});
self.addEventListener("activate", (event) => {
  event.waitUntil(
    caches
      .keys()
      .then((keys) =>
        Promise.all(
          keys
            .filter((k) => k.startsWith("hides-shell-") && k !== CACHE)
            .map((k) => caches.delete(k)),
        ),
      ),
  );
});
self.addEventListener("fetch", (event) => {
  const url = new URL(event.request.url);
  if (
    event.request.method !== "GET" ||
    url.origin !== self.location.origin ||
    url.pathname.startsWith("/api") ||
    !(event.request.mode === "navigate" || url.pathname.startsWith("/assets/"))
  )
    return;
  event.respondWith(
    fetch(event.request)
      .then((response) => {
        if (response.ok) {
          const copy = response.clone();
          caches
            .open(CACHE)
            .then((cache) =>
              cache.put(
                event.request.mode === "navigate" ? "/" : event.request,
                copy,
              ),
            );
        }
        return response;
      })
      .catch(() =>
        caches
          .match(event.request.mode === "navigate" ? "/" : event.request)
          .then((response) => response || Response.error()),
      ),
  );
});
