/* Service worker de l'application (proposition A et partage de la proposition E).
 * Ecrit a la main: aucun outil de compilation ni processus permanent.
 *
 * Ce qu'il garde dans l'appareil, et rien d'autre:
 *  - les fichiers compiles (/build/...), pour que l'ecran s'ouvre sans reseau;
 *  - la page « Mes courses » (/courses et /courses/shopping-lists/{id}), qui embarque le catalogue, les prix et la liste;
 *  - un fichier partage vers l'application, le temps de le remettre a l'ecran d'envoi des tickets.
 * Tout le reste passe directement au reseau: ni les ecrans de la Banque, ni aucun envoi (POST) ne sont gardes.
 * Les gestes faits hors ligne ne sont pas ici: ils attendent dans IndexedDB (assets/lib/offline.js).
 */
const VERSION = 'v1';
const STATIC = 'courses-statique-' + VERSION;
const PAGES = 'courses-pages-' + VERSION;
const SHARE = 'courses-partage';
const KEEP = [STATIC, PAGES, SHARE];

// Pages gardees: la liste et son ecran. Rien d'autre n'est mis de cote (donnees personnelles).
const PAGE_PATTERN = /^\/courses(\/shopping-lists\/[0-9A-HJKMNP-TV-Z]{26})?\/?$/;
const SHARE_PATH = '/courses/upload/partage';
// Au-dela de ce delai sans reponse du serveur (mauvais reseau en magasin), la copie gardee est servie.
const NETWORK_TIMEOUT = 4000;
// Un fichier compile pour la production porte son empreinte dans son nom (app.1a2b3c4d.js).
const HASHED = /\.[0-9a-f]{8,}(\.[a-z0-9]+)+$/i;

self.addEventListener('install', () => {
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        const names = await caches.keys();
        await Promise.all(names.filter((name) => !KEEP.includes(name)).map((name) => caches.delete(name)));
        await self.clients.claim();
    })());
});

self.addEventListener('message', (event) => {
    const data = event.data || {};
    if (data.type === 'purge') {
        // Deconnexion: plus rien de l'utilisateur ne reste dans l'appareil.
        event.waitUntil(caches.keys().then((names) => Promise.all(names.map((name) => caches.delete(name)))));
    } else if (data.type === 'precache' && Array.isArray(data.urls)) {
        event.waitUntil(precache(data.urls));
    }
});

// La page deja ouverte demande de garder ses fichiers compiles et elle-meme (premiere visite: le service worker
// n'etait pas encore la quand ils sont arrives).
async function precache(urls) {
    for (const raw of urls) {
        let url;
        try { url = new URL(raw, self.location.origin); } catch (error) { continue; }
        if (url.origin !== self.location.origin) continue;
        const isBuild = url.pathname.startsWith('/build/');
        const isPage = PAGE_PATTERN.test(url.pathname);
        if (!isBuild && !isPage) continue;
        try {
            const cache = await caches.open(isBuild ? STATIC : PAGES);
            if (isBuild && HASHED.test(url.pathname) && await cache.match(url.pathname)) continue;
            const response = await fetch(url.pathname + (isPage ? url.search : ''), { credentials: 'same-origin', headers: { 'X-Requested-With': 'precache' } });
            if (keepable(response, isPage)) await cache.put(isPage ? pageKey(url) : url.pathname, response);
        } catch (error) { /* hors ligne ou erreur: rien a garder */ }
    }
}

// Une page n'est gardee que si c'est bien la page: pas une redirection vers la connexion, pas une erreur.
function keepable(response, isPage) {
    if (!response || !response.ok || response.redirected || response.type === 'opaque') return false;
    return !isPage || (response.headers.get('Content-Type') || '').includes('text/html');
}

function pageKey(url) {
    return new Request(url.origin + url.pathname.replace(/\/$/, ''));
}

self.addEventListener('fetch', (event) => {
    const request = event.request;
    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;

    // Fichier partage vers l'application.
    if (request.method === 'POST' && url.pathname === SHARE_PATH) {
        event.respondWith(takeShared(request));
        return;
    }
    if (request.method !== 'GET') return;
    // La barre de developpement de Symfony et son profileur ne sont jamais gardes.
    if (url.pathname.startsWith('/_wdt') || url.pathname.startsWith('/_profiler')) return;

    if (url.pathname.startsWith('/build/')) {
        event.respondWith(HASHED.test(url.pathname) ? fromCacheThenNetwork(request, url) : buildThenCache(request, url));
        return;
    }
    if (request.mode === 'navigate' && PAGE_PATTERN.test(url.pathname)) {
        event.respondWith(networkThenCache(request, url));
    }
});

// Fichier compile dont le nom porte l'empreinte: la copie gardee est toujours la bonne.
async function fromCacheThenNetwork(request, url) {
    const cache = await caches.open(STATIC);
    const hit = await cache.match(url.pathname);
    if (hit) return hit;
    const response = await fetch(request);
    if (response.ok) {
        await cache.put(url.pathname, response.clone());
        dropOlder(cache, url.pathname);
    }
    return response;
}

// Une nouvelle compilation vient d'arriver: les anciennes versions du meme fichier ne serviront plus.
async function dropOlder(cache, pathname) {
    const stem = (path) => path.replace(/\.[0-9a-f]{8,}(?=(\.[a-z0-9]+)+$)/i, '');
    try {
        const wanted = stem(pathname);
        for (const request of await cache.keys()) {
            const path = new URL(request.url).pathname;
            if (path !== pathname && HASHED.test(path) && stem(path) === wanted) await cache.delete(request);
        }
    } catch (error) { /* rien a retirer */ }
}

// Fichier compile sans empreinte (compilation de developpement): son nom ne change pas quand il change. Le
// reseau d'abord, donc; la copie ne sert que sans reseau.
async function buildThenCache(request, url) {
    const cache = await caches.open(STATIC);
    try {
        const response = await fetch(request);
        if (response.ok) cache.put(url.pathname, response.clone());
        return response;
    } catch (error) {
        const hit = await cache.match(url.pathname);
        if (hit) return hit;
        throw error;
    }
}

// Page: le reseau d'abord, pour que la liste soit a jour; sans reseau (ou trop lent), la derniere copie.
async function networkThenCache(request, url) {
    const cache = await caches.open(PAGES);
    const key = pageKey(url);
    const network = fetch(request).then((response) => {
        if (keepable(response, true)) cache.put(key, response.clone());
        return response;
    });
    try {
        const response = await Promise.race([
            network,
            new Promise((resolve, reject) => setTimeout(() => reject(new Error('lent')), NETWORK_TIMEOUT)),
        ]);
        return response;
    } catch (error) {
        const copy = await cache.match(key);
        if (copy) {
            // La requete reseau continue et mettra la copie a jour a son retour.
            network.catch(() => null);
            return copy;
        }
        // Rien de garde: on laisse la reponse du reseau, ou l'erreur du navigateur.
        return network;
    }
}

// Le fichier partage est garde sous une cle fixe, puis la page d'envoi des tickets le reprend.
async function takeShared(request) {
    try {
        const form = await request.formData();
        const file = form.get('file');
        if (file && typeof file !== 'string') {
            const cache = await caches.open(SHARE);
            await cache.put('/partage/fichier', new Response(file, {
                headers: { 'Content-Type': file.type || 'application/octet-stream', 'X-Nom': encodeURIComponent(file.name || 'ticket') },
            }));
        }
    } catch (error) { /* le fichier ne pourra pas etre repris: la page le dira */ }
    return Response.redirect('/courses/upload?partage=1', 303);
}
