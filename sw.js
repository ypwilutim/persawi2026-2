const CACHE_NAME = 'persawi-media-v3';
const API_CACHE = 'persawi-api-v2';
const SHELL = [
  './',
  'index.html',
  'public.html',
  'media.html',
  'admin.html',
  'login.html',
  'register.html',
  'pendaftaran.html',
  'pendamping.html',
  'penilaian.html',
  'config.js',
  'manifest.json',
  'icon.svg',
  'sw.js'
];

// API endpoints that should be cached for offline use
const CACHEABLE_API = [
  'getConfig',
  'getCompetitions',
  'getCompetitionSchedule',
  'getRundown',
  'getMedia'
];

self.addEventListener('message', function (event) {
  if (event.data && event.data.type === 'SKIP_WAITING') {
    self.skipWaiting();
  }
});

self.addEventListener('install', function (event) {
  event.waitUntil(
    caches.open(CACHE_NAME).then(function (cache) {
      return Promise.all(SHELL.map(function (url) {
        return cache.add(url).catch(function () { return null; });
      }));
    }).then(function () { return self.skipWaiting(); })
  );
});

self.addEventListener('activate', function (event) {
  event.waitUntil(
    caches.keys().then(function (keys) {
      return Promise.all(keys.map(function (key) {
        if (key !== CACHE_NAME && key !== API_CACHE) return caches.delete(key);
        return null;
      }));
    }).then(function () { return self.clients.claim(); })
  );
});

self.addEventListener('fetch', function (event) {
  const request = event.request;
  if (request.method !== 'GET') return;

  const url = new URL(request.url);
  if (url.origin !== self.location.origin) return;

  // Skip favicon.ico
  if (url.pathname === '/favicon.ico') return;

  // API requests: network-first with cache fallback
  if (url.pathname.endsWith('/api.php')) {
    const action = url.searchParams.get('action');
    if (action && CACHEABLE_API.indexOf(action) !== -1) {
      event.respondWith(
        fetch(request, { cache: 'no-store' }).then(function (response) {
          if (response && response.ok) {
            const copy = response.clone();
            caches.open(API_CACHE).then(function (cache) {
              cache.put(request, copy);
            });
          }
          return response;
        }).catch(function () {
          return caches.match(request).then(function (cached) {
            if (cached) return cached;
            return new Response(JSON.stringify({ status: 'error', message: 'Offline - data tidak tersedia' }), {
              status: 200,
              headers: { 'Content-Type': 'application/json' }
            });
          });
        })
      );
      return;
    }
    // Non-cacheable API: network only, fail gracefully
    event.respondWith(
      fetch(request, { cache: 'no-store' }).catch(function () {
        return new Response(JSON.stringify({ status: 'error', message: 'Offline' }), {
          status: 200,
          headers: { 'Content-Type': 'application/json' }
        });
      })
    );
    return;
  }

  // Navigation: network-first with cache fallback
  if (request.mode === 'navigate') {
    event.respondWith(
      fetch(request, { cache: 'no-store' }).then(function (response) {
        const copy = response.clone();
        caches.open(CACHE_NAME).then(function (cache) { cache.put(request, copy); });
        return response;
      }).catch(function () {
        return caches.match(request).then(function (cached) {
          return cached || caches.match('index.html');
        });
      })
    );
    return;
  }

  // config.js, sw.js: network-first
  if (url.pathname.endsWith('/config.js') || url.pathname.endsWith('/sw.js')) {
    event.respondWith(
      fetch(request, { cache: 'no-store' }).then(function (response) {
        const copy = response.clone();
        caches.open(CACHE_NAME).then(function (cache) { cache.put(request, copy); });
        return response;
      }).catch(function () {
        return caches.match(request);
      })
    );
    return;
  }

  // Static assets: cache-first with network fallback
  event.respondWith(
    caches.match(request).then(function (cached) {
      if (cached) return cached;
      return fetch(request).then(function (response) {
        if (response && response.ok) {
          const copy = response.clone();
          caches.open(CACHE_NAME).then(function (cache) { cache.put(request, copy); }).catch(function () {});
        }
        return response;
      }).catch(function () {
        return new Response('', { status: 404, statusText: 'Not Found' });
      });
    }).catch(function () {
      return new Response('', { status: 404, statusText: 'Not Found' });
    })
  );
});