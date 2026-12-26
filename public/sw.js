/*
 * Service worker de Maisonnee (toute l'application). Ecrit a la main: aucun outil de compilation ni processus
 * permanent.
 *
 * Ce qu'il garde dans l'appareil:
 *  - les fichiers compiles (/build/...) et les icones, pour que les ecrans s'ouvrent sans reseau;
 *  - les pages de l'application, ce qu'elles demandent pour s'afficher (JSON des graphiques et du planning, fiches
 *    produit) et les photos de produits: le reseau d'abord, la copie gardee quand le serveur ne repond pas;
 *  - un fichier partage vers l'application, le temps de le remettre a l'ecran d'envoi des tickets.
 * Ce qu'il ne garde jamais (NEVER): la connexion et la seconde etape, l'administration, la cle du prestataire bancaire,
 * les images et pieces jointes des tickets, les documents et exports, la barre de developpement, et aucun envoi (POST).
 * Une redirection vers la connexion, une erreur ou une page rendue sans session ne remplace jamais une bonne copie.
 *
 * Compte proprietaire des copies: chaque page gardee porte le compte pour lequel elle a ete rendue
 * (X-Maisonnee-Compte). Le compte des copies est note (« compte »); la premiere reponse rendue pour un autre compte
 * retire tout ce qui etait au precedent, et une copie d'un autre compte n'est jamais servie. Entre l'envoi du
 * formulaire de connexion et la premiere page rendue pour le compte connecte (« connexion en cours »), aucune copie
 * n'est servie: sur un reseau lent, le compte qui vient de se connecter ne voit pas les pages du compte precedent.
 *
 * Apres une deconnexion (« parti »), rien n'est garde, quelle que soit la reponse, jusqu'a la page rendue apres une
 * nouvelle connexion (confirm) ou jusqu'a ce qu'une page rendue pour un compte le dise (message « present »).
 *
 * Une page retrouvee par « Précédent » est toujours redemandee au serveur (display): le navigateur la prendrait sinon
 * dans son propre cache, sans que le serveur dise si la session vaut encore.
 *
 * Il va aussi chercher lui-meme, en arriere-plan, la liste d'adresses que donne /offline/manifest
 * (App\Service\OfflineManifest): une adresse a la fois, avec une pause egale au temps de la reponse, et en laissant
 * passer d'abord les pages que l'utilisateur ouvre. Ordre: les fichiers, puis les adresses groupe par groupe, dans
 * l'ordre des groupes de la liste. Application fermee, le navigateur qui le propose (Periodic Background Sync) le
 * reveille de temps en temps pour la meme lecture.
 *
 * Suivi de cette lecture (« Synchronisation » a l'ecran): l'enregistrement « rechauffage » porte, pour la lecture en
 * cours, le nombre d'adresses a jour sur le total, par groupe aussi; les pages en sont prevenues par des messages
 * « rechauffage ». Le message « inventaire » dit, groupe par groupe, combien d'adresses de la liste ont une copie
 * sur l'appareil.
 *
 * Les gestes faits hors ligne ne sont pas ici: ils attendent dans IndexedDB (assets/lib/offline.js) et partent des
 * pages (assets/lib/courses_sync.js, assets/controllers/network_controller.js).
 */
const VERSION = 'v2';
const FILES = 'maisonnee-fichiers-' + VERSION;
const PAGES = 'maisonnee-pages-' + VERSION;
const STATE = 'maisonnee-etat-' + VERSION;
const SHARE = 'courses-partage';
const KEEP = [FILES, PAGES, STATE, SHARE];
// Caches de la version precedente (liste de courses seule): repris a la mise a jour, puis retires.
const OLD_FILES = 'courses-statique-v1';
const OLD_PAGES = 'courses-pages-v1';

const SHARE_PATH = '/courses/upload/partage';
const SIGNED = 'X-Maisonnee-Compte';
const OFFLINE_PAGE = '/offline';
const MANIFEST = '/offline/manifest';
// Adresses jamais gardees: le meme motif que App\Service\OfflineManifest::NEVER (un test les compare).
const NEVER = /^\/(login|logout|register|2fa|admin|connect|_wdt|_profiler|_error|email\/|account\/second-step|calendar\/feed\/|bank\/sync(\/|$)|bank\/incoming\/|bank\/export\/|bank\/attachments\/|nanny\/documents\/|monthly-payment\/export\/|reports\/kidcare\/export|care\/calendar\/[^/]+\/download|courses\/receipts\/[^/]+\/(image|attachments)\/|courses\/shop\/|courses\/upload|offline\/(ping|manifest))/;
const STATIC = /^\/(favicon\.png|manifest\.webmanifest|icons\/)/;
// Un fichier compile pour la production porte son empreinte dans son nom (app.1a2b3c4d.js).
const HASHED = /\.[0-9a-f]{8,}(\.[a-z0-9]+)+$/i;
// « Mes courses »: ces deux pages s'ouvrent depuis leur copie quels que soient les parametres de l'adresse.
const LIST_PAGE = /^\/courses(\/shopping-lists\/[0-9A-HJKMNP-TV-Z]{26})?$/;
// Parametres qui ne changent que la mise en avant d'une ligne: sans copie exacte, la page sans eux convient.
const LOOSE = ['focus', 'partage'];

// Au-dela de ce delai sans reponse du serveur (mauvais reseau en magasin), la copie gardee est servie.
const PATIENCE = 4000;
// Le serveur vient de ne pas repondre: inutile d'attendre autant a chaque page.
const IMPATIENCE = 800;
const DOUBT = 10 * 60000;
// Le serveur vient de repondre: une page longue a calculer n'est pas remplacee par sa copie.
const CONFIDENCE = 6000;
const SURE = 2 * 60000;
// Lecture de fond: au plus une complete toutes les 30 minutes, par tranches d'une minute.
const EVERY = 30 * 60000;
const SLICE = 60000;
const LIST_AGE = 20 * 60000;
// Une lecture interrompue (application quittee, ecran eteint) reprend ou elle en etait tant qu'elle a commence depuis
// moins de ce delai: ce qu'elle a deja garde n'est pas relu. Au-dela, une nouvelle lecture commence.
const RESUME_AGE = 2 * 3600000;
// Suivi de la lecture: son etat est enregistre, et les pages sont prevenues, au plus a ces rythmes.
const SAVE_EVERY = 2000;
const TELL_EVERY = 1000;
// Une tranche vient de finir en en annoncant une autre: pendant ce delai, la lecture est dite en cours.
const BETWEEN_SLICES = 5000;
// Groupes d'une liste qui n'en donne pas (liste gardee par une version precedente): un par sorte d'adresse.
const KIND_GROUPS = {
    file: { k: 'files', label: 'Fichiers de l\'application' },
    page: { k: 'pages', label: 'Pages' },
    data: { k: 'data', label: 'Fiches produit et données des écrans' },
    image: { k: 'images', label: 'Photos d\'articles et logos' },
};
// Pages ouvertes avant une nouvelle compilation: relues peu a peu (elles designent d'anciens fichiers).
const STALE_BATCH = 40;
// Application fermee (Periodic Background Sync, Chrome sur Android, application installee): meme etiquette que dans
// assets/controllers/pwa_controller.js, qui l'inscrit. Le navigateur choisit le moment. Un passage enchaine au plus
// quelques tranches: passe ce delai, aucune nouvelle tranche (le passage suivant reprendra).
const PERIODIC_TAG = 'maisonnee-actualisation';
const PERIODIC_BUDGET = 2 * 60000;
// Dit au serveur que la liste d'adresses est demandee par ce passage
// (App\EventSubscriber\PeriodicSyncRememberSubscriber).
const PERIODIC_HEADER = 'X-Maisonnee-Periodique';
const MAX_ENTRIES = 3000;
const OLD_DATA = 45 * 86400000;

let network = null;
// Etat de la lecture de fond arretee faute de place: l'appareil plein ne laisse peut-etre pas l'enregistrer.
let halted = null;
let navigating = 0;
let warming = null;
// Date de la derniere tranche finie en en annoncant une autre.
let paused = 0;
// Etat de la tranche en cours: plus recent que son enregistrement, ecrit toutes les SAVE_EVERY au plus.
let flying = null;
// Le compte des copies gardees, « une connexion est en cours » et « appareil vide par une deconnexion »
// ({ id, doubt, left }, enregistrement « compte »).
let holder = null;
let confirming = Promise.resolve();
// Avance a chaque vidage (deconnexion, autre compte, « Vider cet appareil »): une lecture de fond commencee avant,
// ou une reponse arrivee apres, ne garde plus rien.
let epoch = 0;
// Envoi d'un formulaire de connexion (mot de passe, seconde etape, inscription): qui est connecte peut changer.
const SIGN_IN = /^\/(login|2fa|2fa_check|register)(\/|$)/;

self.addEventListener('install', () => {
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        await migrate().catch(() => null);
        const names = await caches.keys();
        await Promise.all(names.filter((name) => !KEEP.includes(name)).map((name) => caches.delete(name)));
        await self.clients.claim();
    })());
});

// Mise a jour depuis la version qui ne gardait que la liste: ses copies servent tant que les nouvelles ne sont pas la.
async function migrate() {
    const names = await caches.keys();
    for (const [from, to, stamped] of [[OLD_FILES, FILES, false], [OLD_PAGES, PAGES, true]]) {
        if (!names.includes(from)) continue;
        const source = await caches.open(from);
        const target = await caches.open(to);
        for (const request of await source.keys()) {
            const response = await source.match(request);
            if (!response) continue;
            if (!stamped) await target.put(request, response);
            else await keep(target, keyOf(new URL(request.url), 'page'), response, null, 0);
        }
    }
}

// Petits enregistrements (etat du reseau, lecture de fond, liste, renvois).

async function record(name) {
    try {
        const hit = await (await caches.open(STATE)).match('/__etat/' + name);
        return hit ? await hit.json() : null;
    } catch (error) {
        return null;
    }
}

async function saveRecord(name, value) {
    try {
        await (await caches.open(STATE)).put('/__etat/' + name, new Response(JSON.stringify(value), { headers: { 'Content-Type': 'application/json' } }));
    } catch (error) { /* Place manquante: l'etat sera recalcule. */ }
}

// Le navigateur refuse d'ecrire parce que la place manque.
const noRoom = (error) => Boolean(error) && (error.name === 'QuotaExceededError' || error.name === 'NS_ERROR_DOM_QUOTA_REACHED');

// Ou en est la lecture de fond.
const progress = async () => halted || flying || record('rechauffage');

// Compte proprietaire des copies.

async function owner() {
    if (!holder) holder = (await record('compte')) || { id: null, doubt: false, left: false };
    return holder;
}

async function setOwner(id, doubt, left = false) {
    holder = { id, doubt, left };
    await saveRecord('compte', holder);
}

// L'appareil a ete vide par une deconnexion, et aucune connexion n'a abouti depuis.
async function departed() {
    return Boolean((await owner()).left);
}

// Vide tout: pages, donnees, photos, fichiers, fichier partage. Reste le seul constat du depart.
async function purge() {
    epoch += 1;
    network = null;
    halted = null;
    flying = null;
    holder = { id: null, doubt: false, left: true };
    await Promise.all((await caches.keys()).map((name) => caches.delete(name)));
    await saveRecord('compte', holder);
}

// Un autre compte: rien du precedent ne reste (pages, donnees, photos, fichier partage, etat de la lecture de fond).
async function forget() {
    epoch += 1;
    halted = null;
    flying = null;
    await caches.delete(PAGES);
    await caches.delete(SHARE);
    try {
        const state = await caches.open(STATE);
        await Promise.all(['liste', 'renvois', 'couvre', 'rechauffage', 'periodique'].map((name) => state.delete('/__etat/' + name)));
    } catch (error) { /* Rien a retirer. */ }
}

// Les copies rendues pour un autre compte que celui-ci sont retirees une a une (appareil qui gardait deja des pages
// avant que leur compte soit note, ou compte deja confirme par une reponse).
async function sweep(id) {
    try {
        const cache = await caches.open(PAGES);
        for (const request of await cache.keys()) {
            const copy = await cache.match(request);
            const mark = copy ? copy.headers.get(SIGNED) : null;
            if (mark && mark !== id) await cache.delete(request);
        }
    } catch (error) { /* Caches illisibles. */ }
}

// Une reponse rendue pour un utilisateur connecte dit qui est la: un autre compte que celui des copies, et elles sont
// retirees avant qu'aucune ne puisse etre servie. Une a la fois (plusieurs reponses arrivent ensemble).
function confirm(response) {
    // Seulement une vraie reponse de l'application: pas une redirection suivie (vers la connexion ou sa seconde etape).
    const plain = response && response.status === 200 && !response.redirected && response.type === 'basic';
    const id = plain ? response.headers.get(SIGNED) : null;
    if (!id) return Promise.resolve();
    const run = confirming.then(async () => {
        const state = await owner();
        // Apres une deconnexion, une reponse ne dit qui est la que si une connexion vient d'avoir lieu.
        if (state.left && !state.doubt) return;
        if (state.id === id && !state.doubt) return;
        if (state.id && state.id !== id) await forget();
        else if (!state.id) await sweep(id);
        await setOwner(id, false);
    });
    confirming = run.catch(() => null);
    return run;
}

// Connexion en cours: le formulaire est parti, le serveur n'a pas encore rendu de page pour le compte connecte.
async function doubt(on) {
    const state = await owner();
    if (state.doubt !== on) await setOwner(state.id, on, state.left);
}

async function uncertain() {
    return Boolean((await owner()).doubt);
}

// Verifie que la copie appartient au compte des copies. (Une photo n'est liee a aucun compte: elle part avec les
// pages.)
async function ours(copy) {
    const id = copy.headers.get(SIGNED);
    const state = await owner();
    return !id || !state.id || id === state.id;
}

async function tell(message) {
    try {
        (await self.clients.matchAll({ type: 'window', includeUncontrolled: true })).forEach((client) => client.postMessage(message));
    } catch (error) { /* Personne a prevenir. */ }
}

// Etat connu du reseau: deduit des vraies requetes, jamais de navigator.onLine.

async function knownNetwork() {
    if (!network) network = (await record('reseau')) || { online: true, at: 0 };
    return network;
}

async function seen(online) {
    const before = await knownNetwork();
    const changed = before.online !== online;
    const stale = Date.now() - before.at > 60000;
    network = { online, at: Date.now() };
    if (changed || (!online && stale)) await saveRecord('reseau', network);
    if (changed) tell({ type: 'reseau', online });
}

async function patience() {
    const state = await knownNetwork();
    const age = Date.now() - state.at;
    if (!state.online) return age < DOUBT ? IMPATIENCE : PATIENCE;
    return age < SURE ? CONFIDENCE : PATIENCE;
}

const late = (ms) => new Promise((resolve, reject) => setTimeout(() => reject(new Error('lent')), ms));
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

// Copies.

// Sorte de copie d'une requete: 'page' (navigation), 'data' (requete d'un script), 'image'; null: rien a garder.
function kindOf(request) {
    if (request.mode === 'navigate') return 'page';
    if (request.destination === 'image') return 'image';
    if (request.destination === '') return 'data';
    return null;
}

// Cle d'une copie: l'adresse, parametres tries et sans valeurs vides. Une meme adresse peut rendre une page
// entiere ou un fragment selon qui la demande (fiche produit): les requetes de script ont leur propre cle.
function keyOf(url, kind, without) {
    const pairs = [...url.searchParams].filter(([name, value]) => value !== '' && name !== '__copie' && !(without || []).includes(name));
    pairs.sort((a, b) => (a[0] === b[0] ? (a[1] < b[1] ? -1 : 1) : (a[0] < b[0] ? -1 : 1)));
    if (kind === 'data') pairs.push(['__copie', 'data']);
    const query = new URLSearchParams(pairs).toString();
    const path = url.pathname.length > 1 ? url.pathname.replace(/\/+$/, '') : '/';
    return url.origin + path + (query ? '?' + query : '');
}

// Une reponse n'est gardee que si c'est bien ce qui etait demande: pas une redirection (vers la connexion), pas une
// erreur, pas une reponse que le serveur interdit de garder.
function keepable(response, kind) {
    if (!response || response.status !== 200 || response.redirected || response.type !== 'basic') return false;
    return rightContent(response, kind);
}

function rightContent(response, kind) {
    if (/no-store/i.test(response.headers.get('Cache-Control') || '')) return false;
    // Page ou donnee: seulement si elle a ete rendue pour un utilisateur connecte
    // (App\EventSubscriber\OfflineCopySubscriber). Une adresse qui repond aussi sans session (la page publique sur
    // « / ») ne remplace pas la copie de l'utilisateur.
    if (kind !== 'image' && !response.headers.has(SIGNED)) return false;
    const type = (response.headers.get('Content-Type') || '').toLowerCase();
    if (kind === 'page') return type.includes('text/html');
    if (kind === 'data') return type.includes('json') || type.includes('text/html');
    if (kind === 'image') return type.startsWith('image/');
    return false;
}

// La copie porte sa date (X-Garde-Le) et, pour la lecture de fond, le jeton de ce qu'elle contient (X-Garde-V).
async function keep(cache, key, response, version, at) {
    if (await departed()) return;
    const headers = new Headers(response.headers);
    ['Content-Encoding', 'Content-Length', 'Vary', 'Set-Cookie'].forEach((name) => headers.delete(name));
    headers.set('X-Garde-Le', String(at === undefined ? Date.now() : at));
    if (version) headers.set('X-Garde-V', String(version));
    await cache.put(key, new Response(response.body, { status: 200, headers }));
}

const keptAt = (response) => Number(response.headers.get('X-Garde-Le') || 0);

// La copie servie dit qu'elle en est une: <html data-copie="date"> pour une page (lu par assets/lib/network.js),
// l'en-tete X-Copie pour le reste. Les messages d'un seul affichage de la page d'origine ne sont pas rejoues.
async function fromCopy(copy, kind, status, fallback) {
    const headers = new Headers(copy.headers);
    headers.set('X-Copie', String(keptAt(copy)));
    if (kind !== 'page') return new Response(copy.body, { status: status || 200, headers });
    const html = (await copy.text())
        .replace(/data-flashes='[^']*'/, "data-flashes='[]'")
        .replace(/<html /, '<html data-copie="' + keptAt(copy) + '" ' + (fallback ? 'data-repli="1" ' : ''));
    return new Response(html, { status: status || 200, headers });
}

async function looseMatch(cache, url, kind) {
    if (kind !== 'page' || url.search === '') return null;
    const path = url.pathname.length > 1 ? url.pathname.replace(/\/+$/, '') : '/';
    if (LIST_PAGE.test(path)) return (await cache.match(url.origin + path)) || null;
    if (!LOOSE.some((name) => url.searchParams.has(name))) return null;
    return (await cache.match(keyOf(url, kind, LOOSE))) || null;
}

// Requetes des pages.

// Page que le navigateur retrouve (« Précédent », « Suivant », onglet rouvert): il la prendrait telle quelle dans son
// cache.
const isRevisit = (request) => request.mode === 'navigate' && (request.isHistoryNavigation === true || request.cache === 'force-cache' || request.cache === 'only-if-cached');

// Demande une page a afficher. Une page retrouvee ne passe jamais par le cache du navigateur: ce que rend cette
// fonction vient alors du serveur. (Une page ouverte par un lien porte « max-age=0, must-revalidate »: le navigateur la
// redemande.) X-Maisonnee-Page: la requete ainsi refaite n'est plus une navigation aux yeux du navigateur
// (Sec-Fetch-Dest), mais elle l'est pour le serveur, qui y ramene apres une connexion
// (App\Security\SessionExpiredEntryPoint).
function display(request) {
    if (!isRevisit(request)) return fetch(request);
    const headers = new Headers(request.headers);
    headers.set('X-Maisonnee-Page', '1');
    return fetch(request.url, { headers, credentials: 'same-origin', cache: 'no-store', redirect: 'manual', referrer: request.referrer, signal: request.signal });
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
    if (request.method !== 'GET') {
        // Formulaire envoye sans reseau: une explication, pas l'erreur du navigateur. Rien n'est garde ni rejoue.
        if (request.mode === 'navigate') {
            const signing = SIGN_IN.test(url.pathname);
            event.respondWith(fetch(request).then(async (response) => {
                seen(true);
                // Le serveur a recu un formulaire de connexion: tant qu'il n'a pas rendu de page pour le compte
                // connecte, aucune copie n'est servie (elles peuvent appartenir a un autre compte).
                if (signing) await doubt(true).catch(() => null);
                // Compte supprime par un envoi ordinaire du formulaire (script de la page absent): comme a la
                // deconnexion. Le script, lui, attend la reponse du serveur et vide l'appareil
                // (assets/controllers/pwa_controller.js).
                if (response.type === 'opaqueredirect' && /^\/account\/delete\/?$/.test(url.pathname)) await purge().catch(() => null);
                return response;
            }, () => { seen(false); return notSent(); }));
        }
        return;
    }
    // La barre de developpement de Symfony et son profileur ne passent pas par ici.
    if (url.pathname.startsWith('/_wdt') || url.pathname.startsWith('/_profiler')) return;

    if (url.pathname.startsWith('/build/')) {
        event.respondWith(HASHED.test(url.pathname) ? fromCacheThenNetwork(request, url) : networkThenFile(request, url));
        return;
    }
    if (STATIC.test(url.pathname)) {
        event.respondWith(networkThenFile(request, url));
        return;
    }
    const kind = kindOf(request);
    if (NEVER.test(url.pathname)) {
        // Jamais gardee; mais sans reseau, l'ecran « Hors ligne » vaut mieux que l'erreur du navigateur.
        if (kind === 'page') {
            event.respondWith(display(request).then(async (response) => {
                seen(true);
                // Deconnexion recue par le serveur: ce qui a pu etre garde par un autre onglet entre le clic et cette
                // reponse part aussi.
                if (response.type === 'opaqueredirect' && /^\/logout\/?$/.test(url.pathname)) await purge().catch(() => null);
                // La page de connexion s'affiche de nouveau: aucune connexion n'a abouti (mot de passe refuse).
                if (response.status === 200 && /^\/login\/?$/.test(url.pathname)) await doubt(false).catch(() => null);
                return response;
            }, async () => {
                seen(false);
                // Deconnexion sans reseau: l'appareil vient d'etre vide par la page, mais le serveur n'en sait rien.
                if (/^\/logout\/?$/.test(url.pathname)) return bare('Cet appareil a été vidé', 'Sans réseau, la déconnexion n’a pas pu être terminée sur le serveur. Au retour du réseau, ouvrez l’application et choisissez de nouveau « Déconnexion ».');
                return unavailable(await caches.open(PAGES), url, 'page');
            }));
        }
        return;
    }
    if (kind === null || request.headers.has('range')) return;
    event.respondWith(networkThenCopy(event, request, url, kind));
});

// Fichier compile dont le nom porte l'empreinte: la copie gardee est toujours la bonne.
async function fromCacheThenNetwork(request, url) {
    const cache = await caches.open(FILES);
    const hit = await cache.match(url.pathname);
    if (hit) return hit;
    const response = await fetch(request);
    // Pas de place pour le garder: il s'affiche quand meme.
    if (response.ok) await cache.put(url.pathname, response.clone()).catch(() => null);
    return response;
}

// Fichier sans empreinte (compilation de developpement, icones): son nom ne change pas quand il change. Le
// reseau d'abord, donc; la copie ne sert que sans reseau.
async function networkThenFile(request, url) {
    const cache = await caches.open(FILES);
    try {
        const response = await Promise.race([fetch(request), late(await patience())]);
        if (response.ok) cache.put(url.pathname, response.clone()).catch(() => null);
        return response;
    } catch (error) {
        if (error && error.message === 'lent') seen(false);
        const hit = await cache.match(url.pathname);
        if (hit) return hit;
        return error && error.message === 'lent' ? fetch(request) : Response.error();
    }
}

// Page, donnee ou photo: le reseau d'abord, pour que l'ecran soit a jour; sans reponse (ou trop lente), la copie.
async function networkThenCopy(event, request, url, kind) {
    const cache = await caches.open(PAGES);
    const key = keyOf(url, kind);
    let saving = Promise.resolve();
    const began = epoch;
    if (kind === 'page') navigating += 1;
    const attempt = display(request).then((response) => {
        // 502, 503, 504: le serveur web repond mais l'application non (redemarrage): comme sans reseau.
        if (response.status >= 502 && response.status <= 504) {
            seen(false);
            throw new Error('serveur');
        }
        seen(true);
        // Qui est connecte d'abord (un autre compte: ses copies partent), puis la copie, sauf si l'appareil a ete vide
        // pendant que la reponse arrivait.
        const copy = keepable(response, kind) ? response.clone() : null;
        saving = confirm(response).then(() => (copy && began === epoch ? keep(cache, key, copy) : null)).catch(() => null);
        return response;
    }, (error) => {
        seen(false);
        throw error;
    }).finally(() => {
        if (kind === 'page') navigating -= 1;
    });
    // La requete continue apres la reponse: une copie servie parce que le reseau trainait sera mise a jour a son
    // retour.
    event.waitUntil(attempt.then(() => saving, () => null));
    try {
        return await Promise.race([attempt, late(await patience())]);
    } catch (error) {
        // Pas de reponse dans le delai: le serveur est tenu pour injoignable jusqu'a sa prochaine reponse (les pages
        // suivantes n'attendent plus autant), et les pages ouvertes le verifient par elles-memes.
        if (error && error.message === 'lent') seen(false);
        // (Une reponse qui vient de dire qui est connecte finit d'abord d'etre prise en compte.)
        await confirming;
        if (await uncertain()) {
            // Connexion en cours: les copies peuvent appartenir a un autre compte. La reponse du serveur est attendue,
            // sans rien montrer d'elles.
            try { return await Promise.race([attempt, late(PATIENCE)]); } catch (again) { /* Pas de reponse. */ }
            return kind === 'page' ? bare('Connexion en cours', 'Le serveur n’a pas encore répondu depuis votre connexion : rien de ce que cet appareil garde n’est montré tant qu’il n’a pas confirmé votre compte. Réessayez quand le réseau sera meilleur.') : Response.error();
        }
        let copy = (await cache.match(key)) || (await looseMatch(cache, url, kind)) || (kind === 'data' ? await covering(cache, url) : null);
        // Jamais la copie d'un autre compte.
        if (copy && !(await ours(copy))) copy = null;
        if (copy) return fromCopy(copy, kind);
        if (kind === 'page') {
            // Adresse qui renvoie ailleurs (appris pendant la lecture de fond): la copie est sous l'adresse d'arrivee.
            const target = ((await record('renvois')) || {})[key];
            if (target) return Response.redirect(target, 302);
        }
        if (error && error.message === 'lent') {
            // Rien de garde et un reseau lent: sa reponse est attendue.
            try { return await attempt; } catch (again) { /* Pas de reponse non plus. */ }
        }
        return unavailable(cache, url, kind);
    }
}

// Donnee demandee par dates (gardes du planning): la reponse large gardee par la lecture de fond les couvre.
async function covering(cache, url) {
    const wide = ((await record('couvre')) || {})[url.pathname];
    return wide ? (await cache.match(wide)) || null : null;
}

// Rien a montrer: l'ecran « Hors ligne » pour une page, une image grise pour une photo, l'echec pour une donnee
// (le script qui la demandait le traite comme une coupure).
async function unavailable(cache, url, kind) {
    if (kind === 'image') {
        return new Response('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 120 120" role="img" aria-label="Image non gardée sur cet appareil"><rect width="120" height="120" fill="#e2e8f0"/><path d="M38 78l16-20 12 14 8-9 10 15z" fill="#94a3b8"/><circle cx="46" cy="46" r="6" fill="#94a3b8"/><path d="M24 24l72 72" stroke="#64748b" stroke-width="5" stroke-linecap="round"/></svg>', { headers: { 'Content-Type': 'image/svg+xml', 'Cache-Control': 'no-store' } });
    }
    if (kind !== 'page') return Response.error();
    const shell = await cache.match(keyOf(new URL(OFFLINE_PAGE, self.location.origin), 'page'));
    if (shell && !(await uncertain()) && await ours(shell)) return fromCopy(shell, 'page', 503, true);
    return bare('Cette page n’a pas été gardée sur cet appareil', 'Sans réseau, seules les pages déjà gardées s’ouvrent. Revenez en arrière, ou réessayez quand le réseau sera revenu.');
}

function notSent() {
    return bare('Votre envoi n’est pas parti', 'L’appareil est hors ligne : rien n’a été enregistré. Revenez à la page précédente et renvoyez-le quand le réseau sera revenu.');
}

// Ecran de secours, sans aucun fichier: il s'affiche meme quand rien n'a encore ete garde.
function bare(title, text) {
    const html = '<!DOCTYPE html><html lang="fr"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Hors ligne · Maisonnée</title>'
        + '<style>body{margin:0;font-family:system-ui,sans-serif;background:#f8f9fb;color:#0f172a;display:flex;min-height:100vh;align-items:center;justify-content:center}main{max-width:28rem;padding:1.5rem}h1{font-size:1.25rem;margin:0 0 .5rem}p{margin:0 0 1.25rem;color:#475569;line-height:1.5}'
        + '.a{display:inline-flex;align-items:center;min-height:44px;padding:0 1rem;margin:0 .5rem .5rem 0;border-radius:.375rem;border:1px solid #cbd5e1;background:#fff;color:#0f172a;font:inherit;font-weight:600;text-decoration:none;cursor:pointer}.p{background:#4f44c9;border-color:#4f44c9;color:#fff}'
        + '@media(prefers-color-scheme:dark){body{background:#0b1220;color:#e2e8f0}p{color:#94a3b8}.a{background:#111a2e;border-color:#334155;color:#e2e8f0}.p{background:#4f44c9;border-color:#4f44c9;color:#fff}}</style></head>'
        + '<body><main><h1>' + title + '</h1><p>' + text + '</p><button type="button" class="a p" onclick="history.back()">← Retour</button><button type="button" class="a" onclick="location.reload()">Réessayer</button><a class="a" href="/courses">Mes courses</a><a class="a" href="/">Accueil</a></main></body></html>';
    return new Response(html, { status: 503, headers: { 'Content-Type': 'text/html; charset=UTF-8', 'Cache-Control': 'no-store' } });
}

// Le fichier partage est garde sous une cle fixe, puis la page d'envoi des tickets le reprend.
async function takeShared(request) {
    let kept = false;
    try {
        const form = await request.formData();
        const file = form.get('file');
        if (file && typeof file !== 'string') {
            const cache = await caches.open(SHARE);
            await cache.put('/partage/fichier', new Response(file, {
                headers: { 'Content-Type': file.type || 'application/octet-stream', 'X-Nom': encodeURIComponent(file.name || 'ticket') },
            }));
            kept = true;
        }
    } catch (error) { /* Le fichier ne pourra pas etre repris: la page le dit. */ }
    return Response.redirect('/courses/upload?partage=' + (kept ? '1' : 'perdu'), 303);
}

// Application fermee: le navigateur reveille le service worker de temps en temps.

self.addEventListener('periodicsync', (event) => {
    if (event.tag === PERIODIC_TAG) event.waitUntil(periodic().catch(() => null));
});

// La meme lecture de fond que page ouverte (memes delais, meme detection des changements). Une session expiree ou un
// serveur injoignable l'arrete a la premiere reponse: rien n'est remplace, et rien n'est retente avant le passage
// suivant.
async function periodic() {
    const began = Date.now();
    let result;
    do {
        result = await warm(false, true);
    } while (result && result.more && Date.now() - began < PERIODIC_BUDGET);
    await saveRecord('periodique', { at: Date.now(), error: (result && result.error) || null });
}

// Messages des pages (assets/lib/device.js).

self.addEventListener('message', (event) => {
    const message = event.data || {};
    const reply = (value) => { if (event.ports && event.ports[0]) event.ports[0].postMessage(value); };
    event.waitUntil(answer(message).then(reply, () => reply({ error: 'echec' })));
});

async function answer(message) {
    switch (message.type) {
        case 'purge':
            // Deconnexion: plus rien de l'utilisateur ne reste dans l'appareil. Une lecture de fond en cours s'arrete
            // la.
            await purge();
            return { ok: true };
        case 'present':
            // Une page rendue par le serveur pour ce compte s'affiche (assets/lib/account.js): l'appareil peut de
            // nouveau garder.
            if (typeof message.account === 'string' && message.account !== '' && await departed()) await setOwner(message.account, false);
            return { ok: true };
        case 'autre-compte':
            // Un autre compte s'est connecte (assets/lib/account.js): rien du precedent ne reste; les fichiers compiles
            // sont communs a tous les comptes.
            {
                const account = typeof message.account === 'string' && message.account !== '' ? message.account : null;
                await confirming;
                const state = await owner();
                if (account && state.id === account && !state.doubt) {
                    // Deja appris d'une reponse du serveur: les copies de l'autre compte sont parties, celles-ci
                    // restent.
                    await sweep(account);
                } else {
                    await forget();
                    await setOwner(account, false);
                }
            }
            return { ok: true };
        case 'vider': {
            // « Vider cet appareil »: pages, donnees et photos; les fichiers compiles sont communs a tous les comptes.
            const status = (await progress()) || {};
            epoch += 1;
            halted = null;
            flying = null;
            await caches.delete(PAGES);
            await saveRecord('renvois', {});
            await saveRecord('couvre', {});
            await saveRecord('rechauffage', { account: status.account || null, build: status.build || null, buildSince: status.buildSince || 0, run: null, last: { finishedAt: Date.now(), total: 0, done: 0, failed: 0, fetched: 0, ms: 0, emptied: true }, error: null });
            return { ok: true };
        }
        case 'precache':
        case 'garder':
            await keepNow(Array.isArray(message.urls) ? message.urls : []);
            return { ok: true };
        case 'prendre':
            // Une page arrivee pendant la mise en service (assets/controllers/pwa_controller.js).
            await self.clients.claim();
            return { ok: true };
        case 'rechauffer':
            return warm(Boolean(message.force));
        case 'etat': {
            // Lu d'abord: une tranche demandee juste apres cette question ne compte pas.
            const running = reading();
            return { version: VERSION, status: await progress(), running, periodic: await record('periodique'), counts: await counts(), network: await knownNetwork(), every: EVERY };
        }
        case 'inventaire':
            return inventory();
        case 'reseau':
            await seen(Boolean(message.online));
            return { ok: true };
        default:
            return { error: 'inconnu' };
    }
}

// Premiere visite: les fichiers deja arrives ne sont pas passes par le service worker, la page les lui confie,
// avec elle-meme.
async function keepNow(urls) {
    const files = await caches.open(FILES);
    const pages = await caches.open(PAGES);
    const began = epoch;
    for (const raw of urls) {
        if (began !== epoch) return;
        let url;
        try { url = new URL(raw, self.location.origin); } catch (error) { continue; }
        if (url.origin !== self.location.origin) continue;
        let result = null;
        if (url.pathname.startsWith('/build/')) result = await keepFile(files, url.pathname);
        else if (!NEVER.test(url.pathname)) result = await keepEntry(pages, { u: url.pathname + url.search }, 'page', null, began);
        if (result === 'place') return;
    }
}

// Un fichier est frais quand sa copie n'a pas a etre redemandee: son nom change a chaque compilation, ou il est garde
// depuis le debut de cette lecture.
async function freshFile(cache, path, since) {
    const hit = await cache.match(path);
    return Boolean(hit) && (HASHED.test(path) || Boolean(since && keptAt(hit) >= since));
}

// Rend: 'garde', 'frais' (deja la), 'reseau' (le serveur ne repond pas), 'place' (plus assez de place), 'erreur'.
async function keepFile(cache, path, since) {
    if (await freshFile(cache, path, since)) return 'frais';
    try {
        const response = await fetch(path, { credentials: 'same-origin', priority: 'low' });
        if (!response.ok || response.redirected) return 'erreur';
        const headers = new Headers(response.headers);
        headers.set('X-Garde-Le', String(Date.now()));
        await cache.put(path, new Response(response.body, { status: 200, headers }));
        return 'garde';
    } catch (error) {
        return noRoom(error) ? 'place' : 'reseau';
    }
}

// Garde une reponse et dit ce qu'il en est (memes mots que keepFile). Une reponse coupee en route compte comme une
// absence de reponse du serveur.
async function store(cache, key, response, version) {
    try {
        await keep(cache, key, response, version);
        return 'garde';
    } catch (error) {
        return noRoom(error) ? 'place' : 'reseau';
    }
}

// Va chercher une adresse de la liste et la garde. Rend: 'garde', 'parti' (elle n'existe plus), 'session'
// (il faut se reconnecter), 'reseau' (le serveur ne repond pas), 'place' (plus assez de place), 'erreur'.
async function keepEntry(cache, entry, kind, renvois, began) {
    const url = new URL(entry.u, self.location.origin);
    const key = keyOf(url, kind);
    // X-Maisonnee-Copie: la page rendue ne consomme pas les messages destines a la prochaine page de l'utilisateur.
    const headers = { 'X-Maisonnee-Copie': '1', Accept: kind === 'page' ? 'text/html' : (kind === 'image' ? 'image/*' : 'application/json, text/html') };
    if (kind === 'data') headers['X-Requested-With'] = 'XMLHttpRequest';
    let response;
    try {
        response = await fetch(url.pathname + url.search, { credentials: 'same-origin', headers, cache: 'no-store', priority: 'low', signal: typeof AbortSignal !== 'undefined' && AbortSignal.timeout ? AbortSignal.timeout(45000) : undefined });
    } catch (error) {
        await seen(false);
        return 'reseau';
    }
    if (response.status >= 502 && response.status <= 504) {
        await seen(false);
        return 'reseau';
    }
    await seen(true);
    if (response.status === 401) return 'session';
    // L'appareil a ete vide pendant que la reponse arrivait (deconnexion, autre compte): rien n'est garde.
    await confirm(response).catch(() => null);
    if (began !== undefined && began !== epoch) return 'vide';
    if (response.status === 404 || response.status === 410) {
        await cache.delete(key);
        return 'parti';
    }
    if (response.redirected) {
        const final = new URL(response.url);
        if (final.origin !== self.location.origin || /^\/(login|2fa)/.test(final.pathname)) return 'session';
        if (kind !== 'page' || NEVER.test(final.pathname) || response.status !== 200 || response.type !== 'basic' || !rightContent(response, kind)) return 'erreur';
        // Adresse qui renvoie ailleurs dans l'application: la copie est gardee sous l'adresse d'arrivee.
        const result = await store(cache, keyOf(final, kind), response, entry.v);
        if (renvois && result === 'garde') renvois[key] = final.pathname + final.search;
        return result;
    }
    if (!keepable(response, kind)) return 'erreur';
    return store(cache, key, response, entry.v);
}

// Lecture de fond.

function warm(force, background) {
    if (!warming) {
        warming = slice(force, background).catch((error) => ({ error: noRoom(error) ? 'place' : 'echec' })).finally(() => {
            warming = null;
            flying = null;
        });
    }
    return warming;
}

// Une tranche est en cours, ou la precedente vient d'en annoncer une autre.
const reading = () => Boolean(warming) || Date.now() - paused < BETWEEN_SLICES;

// Ce que la liste demande de garder, dans l'ordre de lecture: les fichiers, puis les adresses par groupe, dans l'ordre
// de « groups » (tri stable: a l'interieur d'un groupe, l'ordre de la liste). Une adresse sans groupe connu prend
// celui de sa sorte. Les adresses jamais gardees (NEVER) n'y sont pas. Rend { groups: [{ k, label }], work }.
function plan(list) {
    const groups = [];
    const rank = new Map();
    const add = (group) => {
        if (!rank.has(group.k)) {
            rank.set(group.k, groups.length);
            groups.push({ k: group.k, label: group.label });
        }
        return group.k;
    };
    (Array.isArray(list.groups) ? list.groups : []).forEach((group) => {
        if (group && typeof group.k === 'string' && typeof group.label === 'string') add(group);
    });
    if (!rank.has(KIND_GROUPS.file.k)) {
        groups.unshift({ ...KIND_GROUPS.file });
        groups.forEach((group, index) => rank.set(group.k, index));
    }
    const entries = [];
    for (const [kind, name] of [['page', 'pages'], ['data', 'data'], ['image', 'images']]) {
        for (const entry of Array.isArray(list[name]) ? list[name] : []) {
            if (!entry || typeof entry.u !== 'string') continue;
            let path;
            try { path = new URL(entry.u, self.location.origin).pathname; } catch (error) { continue; }
            if (NEVER.test(path)) continue;
            entries.push({ ...entry, kind, g: typeof entry.g === 'string' && rank.has(entry.g) ? entry.g : add(KIND_GROUPS[kind]) });
        }
    }
    entries.sort((a, b) => rank.get(a.g) - rank.get(b.g));
    const files = (Array.isArray(list.files) ? list.files : []).filter((path) => typeof path === 'string').map((path) => ({ kind: 'file', u: path, g: KIND_GROUPS.file.k }));
    return { groups, work: [...files, ...entries] };
}

// Ce que les pages recoivent de la lecture en cours (sans la liste des adresses que le serveur n'a pas donnees).
function shown(run) {
    if (!run) return null;
    return { startedAt: run.startedAt, total: run.total || 0, done: run.done || 0, failed: run.failed || 0, fetched: run.fetched || 0, ms: run.ms || 0, wall: run.wall || 0, group: run.group || null, groups: run.groups || [], at: run.at || 0 };
}

// Une tranche de lecture: reprend la ou la precedente s'est arretee (ce qui est deja frais est saute).
// Rend { more } (il en reste), { error } ('session', 'reseau', 'serveur', 'place') ou l'etat une fois tout garde.
//
// status.run, pendant la lecture: total (adresses de la liste), done (adresses a jour: deja fraiches, ou gardees par
// cette lecture), failed (adresses que le serveur n'a pas donnees sous une forme a garder, chacune comptee une fois),
// group (groupe en cours) et groups ([{ k, label, done, total }]); fetched, ms et wall comptent les demandes faites,
// le temps de leurs reponses, et ce temps avec les pauses. done + failed ne depasse jamais total.
async function slice(force, background) {
    const began = Date.now();
    if (await departed()) return { error: 'vide' };
    // Vide entre-temps (deconnexion, autre compte): cette lecture s'arrete sans rien garder ni noter.
    let mine = epoch;
    const emptied = { error: 'vide' };
    const status = (await progress()) || { account: null, build: null, buildSince: 0, run: null, last: null, error: null };
    // L'appareil est plein: pas de nouvel essai avant le delai ordinaire, sauf a la demande.
    if (!force && status.error === 'place' && began - (status.stoppedAt || 0) < EVERY) return { error: 'place', status };
    if (!force && !status.run && status.last && began - status.last.finishedAt < EVERY) return { done: true, status };
    flying = status;

    let list = status.run && !force && began - (status.run.listAt || status.run.startedAt) < LIST_AGE ? await record('liste') : null;
    if (!list) {
        let response;
        try {
            const headers = { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' };
            if (background) headers[PERIODIC_HEADER] = '1';
            response = await fetch(MANIFEST, { credentials: 'same-origin', cache: 'no-store', headers });
        } catch (error) {
            await seen(false);
            return stop(status, 'reseau');
        }
        if (mine !== epoch) return emptied;
        if (response.status === 401) return stop(status, 'session');
        if (!response.ok || response.redirected) return stop(status, response.status >= 502 && response.status <= 504 ? 'reseau' : 'serveur');
        await seen(true);
        list = await response.json().catch(() => null);
        if (mine !== epoch) return emptied;
        if (!list || !Array.isArray(list.pages)) return stop(status, 'serveur');
        // La liste dit pour quel compte elle a ete rendue: un autre que celui des copies, et elles partent d'abord.
        await confirm(response).catch(() => null);
        mine = epoch;
        // Un autre compte s'est connecte sur cet appareil: rien du precedent ne reste.
        const other = Boolean(status.account && list.account && status.account !== list.account);
        if (other) await caches.delete(PAGES);
        status.account = list.account || null;
        if (list.build !== status.build) {
            status.build = list.build;
            status.buildSince = began;
        }
        // Une lecture commencee depuis moins de RESUME_AGE continue avec la nouvelle liste: ce qu'elle a deja garde
        // reste frais. Sinon une nouvelle lecture commence.
        const resumed = !other && status.run && began - status.run.startedAt < RESUME_AGE;
        // A la demande (« Synchroniser maintenant »), les adresses que le serveur n'avait pas donnees sont redemandees.
        status.run = resumed ? { ...status.run, listAt: began, ...(force ? { bad: [] } : {}) } : { startedAt: began, listAt: began, total: 0, done: 0, failed: 0, fetched: 0, ms: 0, wall: 0, bad: [], group: null, groups: [] };
        await saveRecord('liste', list);
    }
    // La lecture (re)commence: l'arret precedent n'a plus cours.
    halted = null;
    if (status.error) {
        status.error = null;
        await saveRecord('rechauffage', status);
    }

    const files = await caches.open(FILES);
    const cache = await caches.open(PAGES);
    const renvois = (await record('renvois')) || {};
    let renvoisSaved = JSON.stringify(renvois);
    const run = status.run;
    run.fetched = run.fetched || 0;
    run.ms = run.ms || 0;
    run.wall = run.wall || 0;
    // Adresses que le serveur n'a pas donnees pendant cette lecture: elles ne sont pas redemandees avant la suivante.
    run.bad = Array.isArray(run.bad) ? run.bad : [];
    const { groups, work } = plan(list);
    // Compte de cette tranche, refait depuis le debut de la liste: ce qui est frais est compte sans etre redemande.
    const tally = new Map(groups.map((group) => [group.k, { k: group.k, label: group.label, done: 0, total: 0 }]));
    work.forEach((entry) => { tally.get(entry.g).total += 1; });
    let total = work.length;
    let done = 0;
    let failed = 0;
    let current = run.group || null;
    const note = () => {
        run.total = total;
        run.done = done;
        run.failed = failed;
        run.group = current;
        run.groups = [...tally.values()].filter((group) => group.total > 0).map((group) => ({ ...group }));
        run.at = Date.now();
    };
    const save = async () => {
        const text = JSON.stringify(renvois);
        if (text !== renvoisSaved) {
            await saveRecord('renvois', renvois);
            renvoisSaved = text;
        }
        await saveRecord('rechauffage', status);
    };
    let savedAt = Date.now();
    let toldAt = 0;
    // Apres chaque adresse demandee: l'etat est note, puis enregistre et annonce aux pages a leur rythme.
    const publish = async () => {
        note();
        const now = Date.now();
        if (now - toldAt >= TELL_EVERY) {
            toldAt = now;
            tell({ type: 'rechauffage', state: 'cours', run: shown(run) });
        }
        if (now - savedAt >= SAVE_EVERY) {
            savedAt = now;
            await save();
        }
    };
    let failures = 0;
    for (const entry of work) {
        const group = tally.get(entry.g);
        const mark = entry.kind + ' ' + entry.u;
        if (run.bad.includes(mark)) {
            failed += 1;
            continue;
        }
        // Ce qui est frais est compte avant toute annonce: le compte affiche ne repart pas de zero a chaque tranche.
        if (entry.kind === 'file' ? await freshFile(files, entry.u, run.startedAt) : await fresh(cache, entry, run.startedAt, renvois)) {
            done += 1;
            group.done += 1;
            continue;
        }
        if (mine !== epoch) return emptied;
        if (Date.now() - began > SLICE) {
            note();
            await save();
            return pause(status);
        }
        // Les pages que l'utilisateur ouvre passent d'abord.
        while (navigating > 0) await sleep(150);
        // Un groupe commence: les pages le savent avant sa premiere reponse.
        if (current !== entry.g) {
            current = entry.g;
            note();
            toldAt = Date.now();
            tell({ type: 'rechauffage', state: 'cours', run: shown(run) });
        }
        const before = Date.now();
        const result = entry.kind === 'file' ? await keepFile(files, entry.u, run.startedAt) : await keepEntry(cache, entry, entry.kind, renvois, mine);
        if (mine !== epoch || result === 'vide') return emptied;
        if (result === 'frais') {
            done += 1;
            group.done += 1;
            continue;
        }
        const took = Date.now() - before;
        run.fetched += 1;
        run.ms += took;
        if (result === 'reseau' || result === 'session' || result === 'place') {
            note();
            await saveRecord('renvois', renvois);
            return stop(status, result);
        }
        if (result === 'garde') {
            done += 1;
            group.done += 1;
        } else if (result === 'parti') {
            // Elle n'existe plus: elle sort de la liste gardee, et du total.
            total -= 1;
            group.total -= 1;
            const name = { page: 'pages', data: 'data', image: 'images' }[entry.kind];
            if (name) list[name] = (list[name] || []).filter((one) => !one || one.u !== entry.u);
            await saveRecord('liste', list);
        } else {
            failed += 1;
            run.bad.push(mark);
        }
        failures = result === 'erreur' ? failures + 1 : 0;
        // Un serveur qui echoue en serie n'est pas sollicite davantage.
        if (failures >= 8) {
            note();
            await saveRecord('renvois', renvois);
            return stop(status, 'serveur');
        }
        // Pause egale au temps de la reponse: la lecture de fond n'occupe jamais le serveur plus d'une moitie du temps.
        const rest = Math.min(Math.max(took, 60), 2000);
        run.wall += took + rest;
        await publish();
        await sleep(rest);
    }
    if (mine !== epoch) return emptied;
    // Toute la liste est passee: plus de groupe en cours.
    current = null;
    note();
    tell({ type: 'rechauffage', state: 'cours', run: shown(run) });
    await saveRecord('renvois', renvois);
    const couvre = {};
    (list.data || []).forEach((entry) => { if (entry.c) couvre[entry.c] = keyOf(new URL(entry.u, self.location.origin), 'data'); });
    await saveRecord('couvre', couvre);

    // Pages ouvertes avant la compilation en service: relues peu a peu; tant qu'il en reste, les anciens fichiers
    // restent.
    const wanted = new Set(work.filter((entry) => entry.kind !== 'file').map((entry) => keyOf(new URL(entry.u, self.location.origin), entry.kind)));
    Object.values(renvois).forEach((target) => wanted.add(keyOf(new URL(target, self.location.origin), 'page')));
    const others = [];
    for (const request of await cache.keys()) {
        if (wanted.has(request.url)) continue;
        const hit = await cache.match(request);
        if (hit) others.push({ url: request.url, at: keptAt(hit), type: (hit.headers.get('Content-Type') || '').toLowerCase() });
    }
    const isPage = (one) => !one.url.includes('__copie=data') && one.type.includes('text/html');
    const stale = others.filter((one) => isPage(one) && one.at < status.buildSince).sort((a, b) => b.at - a.at);
    let left = stale.length;
    for (const one of stale.slice(0, STALE_BATCH)) {
        if (Date.now() - began > SLICE) return pause(status);
        while (navigating > 0) await sleep(150);
        const url = new URL(one.url);
        const before = Date.now();
        const result = await keepEntry(cache, { u: url.pathname + url.search }, 'page', null, mine);
        if (mine !== epoch || result === 'vide') return emptied;
        if (result === 'reseau' || result === 'session' || result === 'place') return stop(status, result);
        if (result === 'erreur') await cache.delete(one.url);
        left -= 1;
        await sleep(Math.min(Math.max(Date.now() - before, 60), 2000));
    }
    if (left === 0) {
        const listed = new Set(list.files || []);
        for (const request of await files.keys()) {
            const path = new URL(request.url).pathname;
            if (path.startsWith('/build/') && !listed.has(path)) await files.delete(request);
        }
    }
    // Fiches et photos qui ne sont plus dans la liste (produit retire): oubliees apres 45 jours. Et un plafond.
    const now = Date.now();
    const old = others.filter((one) => !isPage(one) && one.at < now - OLD_DATA);
    for (const one of old) await cache.delete(one.url);
    const extra = (await cache.keys()).length - MAX_ENTRIES;
    if (extra > 0) {
        const oldest = others.filter((one) => !old.includes(one)).sort((a, b) => a.at - b.at).slice(0, extra);
        for (const one of oldest) await cache.delete(one.url);
    }

    if (mine !== epoch) return emptied;
    status.last = { finishedAt: Date.now(), total: run.total, done: run.done, failed: run.failed, fetched: run.fetched, ms: run.ms };
    status.run = null;
    status.error = null;
    await saveRecord('rechauffage', status);
    tell({ type: 'rechauffage', state: 'fin', last: status.last });
    return { done: true, status };
}

// Une adresse de la liste est fraiche quand sa copie n'a pas a etre redemandee. Avec un jeton: tant que le jeton n'a
// pas change. Sans: si elle est gardee depuis le debut de cette lecture (ou dans la minute d'avant: l'utilisateur
// vient de l'ouvrir). Une page qui renvoie ailleurs (« renvois ») est fraiche quand la copie de son adresse d'arrivee
// l'est.
async function fresh(cache, entry, since, renvois) {
    const key = keyOf(new URL(entry.u, self.location.origin), entry.kind);
    const hit = await cache.match(key);
    if (hit) return entry.v ? hit.headers.get('X-Garde-V') === String(entry.v) : keptAt(hit) >= since - 60000;
    const target = entry.kind === 'page' && renvois ? renvois[key] : null;
    const arrival = target ? await cache.match(keyOf(new URL(target, self.location.origin), 'page')) : null;
    if (!arrival) return false;
    // La copie de l'adresse d'arrivee peut porter le jeton d'une autre adresse de la liste: sa date vaut aussi.
    return (Boolean(entry.v) && arrival.headers.get('X-Garde-V') === String(entry.v)) || keptAt(arrival) >= since - 60000;
}

async function pause(status) {
    paused = Date.now();
    await saveRecord('rechauffage', status);
    tell({ type: 'rechauffage', state: 'pause', run: shown(status.run) });
    return { more: true, status };
}

async function stop(status, error) {
    status.error = error;
    if (error === 'place') {
        // Cette lecture ne reprendra pas la ou elle s'est arretee: sa liste d'adresses laisse la place a son etat.
        status.run = null;
        status.stoppedAt = Date.now();
        halted = status;
        try { await (await caches.open(STATE)).delete('/__etat/liste'); } catch (failure) { /* Rien a retirer. */ }
    }
    await saveRecord('rechauffage', status);
    if (error === 'session') tell({ type: 'session', expired: true });
    tell({ type: 'rechauffage', state: 'arret', error, run: shown(status.run) });
    return { error, status };
}

// Ce que l'appareil garde de la liste d'adresses (enregistrement « liste »), groupe par groupe: kept compte les
// adresses qui ont une copie, fraiche ou non (celle d'une page qui renvoie ailleurs est sous son adresse d'arrivee;
// un fichier est dans le cache des fichiers). complete: toutes en ont une. Sans liste gardee: null.
async function inventory() {
    const list = await record('liste');
    if (!list || !Array.isArray(list.pages)) return null;
    const { groups, work } = plan(list);
    const renvois = (await record('renvois')) || {};
    const here = (key) => new URL(key, self.location.origin).href;
    let files = new Set();
    let copies = new Set();
    try {
        files = new Set((await (await caches.open(FILES)).keys()).map((request) => new URL(request.url).pathname));
        copies = new Set((await (await caches.open(PAGES)).keys()).map((request) => request.url));
    } catch (error) { /* Caches illisibles: rien n'est compte. */ }
    const tally = new Map(groups.map((group) => [group.k, { k: group.k, label: group.label, kept: 0, total: 0 }]));
    let kept = 0;
    for (const entry of work) {
        const group = tally.get(entry.g);
        group.total += 1;
        let found = false;
        if (entry.kind === 'file') {
            found = files.has(entry.u);
        } else {
            const key = keyOf(new URL(entry.u, self.location.origin), entry.kind);
            found = copies.has(here(key));
            const target = !found && entry.kind === 'page' ? renvois[key] : null;
            if (target) found = copies.has(here(keyOf(new URL(target, self.location.origin), 'page')));
        }
        if (found) {
            kept += 1;
            group.kept += 1;
        }
    }
    return { at: Date.now(), total: work.length, kept, complete: work.length > 0 && kept === work.length, groups: [...tally.values()].filter((group) => group.total > 0) };
}

async function counts() {
    const result = { pages: 0, data: 0, images: 0, files: 0 };
    try {
        for (const request of await (await caches.open(PAGES)).keys()) {
            if (request.url.includes('__copie=data')) result.data += 1;
            else if (/\/courses\/pictures\/|\.(png|jpe?g|webp|gif|svg)(\?|$)/i.test(request.url)) result.images += 1;
            else result.pages += 1;
        }
        result.files = (await (await caches.open(FILES)).keys()).length;
    } catch (error) { /* Caches illisibles. */ }
    return result;
}
