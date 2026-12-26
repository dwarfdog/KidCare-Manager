// L'appareil et ce qu'il garde pour ouvrir l'application sans reseau: dialogue avec le service worker
// (public/sw.js), cle d'une page gardee, vidage. Aucune dependance: utilisable depuis n'importe quel ecran.

// Memes noms que dans public/sw.js.
export const PAGES_CACHE = 'maisonnee-pages-v2';
// Meme nom que dans public/sw.js: ses enregistrements (« renvois »: adresse d'arrivee des pages qui renvoient ailleurs).
const STATE_CACHE = 'maisonnee-etat-v2';
export const FILES_PREFIX = 'maisonnee-fichiers-';
// Nombre de gestes en attente d'envoi, tenu a jour par assets/lib/offline.js (lecture immediate, sans ouvrir
// IndexedDB).
export const PENDING_KEY = 'courses-gestes-en-attente';
// Dont: photos de ticket prises sans reseau, gardees jusqu'a leur envoi (assets/lib/offline.js).
export const PHOTOS_KEY = 'courses-photos-en-attente';

// Dernier inventaire de ce que l'appareil garde ({ kept, total, complete }), note par assets/lib/device_sync.js: le
// bandeau le lit sans attendre le service worker.
export const SYNC_KEY = 'maisonnee-synchronisation';

// Ce que Courses note du compte hors de la file: liste ouverte et sa lecture, dernier magasin d'un prix vu en rayon.
const CHOICES = ['courses-shop', 'courses-shelf-store'];

/**
 * Oublie ces choix et le dernier inventaire de l'appareil; counters: les compteurs de la file aussi, quand elle vient
 * d'etre videe.
 */
export function forgetChoices(counters = true) {
    for (const name of counters ? [...CHOICES, SYNC_KEY, PENDING_KEY, PHOTOS_KEY] : [...CHOICES, SYNC_KEY]) {
        try { window.localStorage.removeItem(name); } catch (error) { /* Stockage indisponible. */ }
    }
}

/** Le service worker en service, ou null (adresse non sure, navigateur sans service worker, pas encore installe). */
export async function worker() {
    if (!window.isSecureContext || !('serviceWorker' in navigator)) return null;
    try {
        const registration = await navigator.serviceWorker.getRegistration();
        return registration ? registration.active : null;
    } catch (error) {
        return null;
    }
}

/** Pose une question au service worker et rend sa reponse; null s'il n'y en a pas ou s'il ne repond pas a temps. */
export async function ask(type, payload = {}, wait = 20000) {
    const target = await worker();
    if (!target) return null;
    return new Promise((resolve) => {
        const channel = new MessageChannel();
        const timer = window.setTimeout(() => resolve(null), wait);
        channel.port1.onmessage = (event) => {
            window.clearTimeout(timer);
            resolve(event.data);
        };
        try {
            target.postMessage({ type, ...payload }, [channel.port2]);
        } catch (error) {
            window.clearTimeout(timer);
            resolve(null);
        }
    });
}

/** Cle d'une page gardee: la meme que keyOf(url, 'page') dans public/sw.js (parametres tries, sans valeurs vides). */
export function pageKey(href) {
    const url = new URL(href, window.location.href);
    const pairs = [...url.searchParams].filter(([name, value]) => value !== '' && name !== '__copie');
    pairs.sort((a, b) => (a[0] === b[0] ? (a[1] < b[1] ? -1 : 1) : (a[0] < b[0] ? -1 : 1)));
    const query = new URLSearchParams(pairs).toString();
    const path = url.pathname.length > 1 ? url.pathname.replace(/\/+$/, '') : '/';
    return url.origin + path + (query ? '?' + query : '');
}

/**
 * Pour chaque adresse: la date (ms) de sa copie sur cet appareil, ou null si elle n'est pas gardee. La copie d'une page
 * qui renvoie ailleurs est sous son adresse d'arrivee.
 */
export async function keptPages(hrefs) {
    const result = new Map();
    let cache = null;
    let renvois = {};
    try {
        cache = window.caches ? await window.caches.open(PAGES_CACHE) : null;
    } catch (error) { /* Caches indisponibles. */ }
    try {
        const record = cache && (await window.caches.has(STATE_CACHE)) ? await (await window.caches.open(STATE_CACHE)).match('/__etat/renvois') : null;
        if (record) renvois = (await record.json()) || {};
    } catch (error) { /* Enregistrement illisible: aucun renvoi connu. */ }
    for (const href of hrefs) {
        let at = null;
        try {
            const key = pageKey(href);
            let hit = cache ? await cache.match(key) : null;
            if (!hit && cache && typeof renvois[key] === 'string') hit = await cache.match(pageKey(renvois[key]));
            if (hit) at = Number(hit.headers.get('X-Garde-Le') || 0);
        } catch (error) { /* Adresse illisible. */ }
        result.set(href, at);
    }
    return result;
}

// Dernier depart (deconnexion, suppression du compte, autre compte): « date compte », le compte etant celui qui arrive
// (vide apres une deconnexion). L'ecrire previent les autres onglets. Lu aussi par templates/_pwa_head.html.twig.
const LEFT_KEY = 'maisonnee-depart';
const lastLeft = () => {
    try { return window.localStorage.getItem(LEFT_KEY); } catch (error) { return null; }
};
let left = lastLeft();

/**
 * Oublie la position dans les listes (assets/lib/return_state.js: recherche, filtres, dernier element touche), ici et
 * dans les autres onglets. leaving: la page, en se fermant, ne regarde plus rien. account: le compte qui arrive, dont
 * les autres onglets n'ont rien a oublier.
 */
export function forgetReturn(leaving = false, account = '') {
    try { window.localStorage.setItem(LEFT_KEY, Date.now() + ' ' + account); } catch (error) { /* Stockage indisponible. */ }
    left = lastLeft();
    forgetHere(leaving);
}

/**
 * Indique si la page affichee est celle d'un compte parti depuis (deconnexion ou autre compte, ici ou dans un autre
 * onglet). Elle n'ecrit alors plus rien sur l'appareil.
 */
export function departed() {
    const stamp = lastLeft();
    return document.documentElement.dataset.quitte !== undefined || (stamp !== left && stamp !== null && !isFor(stamp));
}

/** Le compte de cette page, rendue par le serveur, est bien connecte: le dernier depart ne le concerne plus. */
export function arrived(account) {
    if (departed()) return;
    const stamp = lastLeft();
    if (stamp !== null && !isFor(stamp)) {
        try { window.localStorage.setItem(LEFT_KEY, Date.now() + ' ' + account); } catch (error) { /* Stockage indisponible. */ }
        left = lastLeft();
    }
    ask('present', { account });
}

function forgetHere(leaving) {
    if (leaving) document.documentElement.dataset.quitte = '1';
    try {
        Object.keys(window.sessionStorage).filter((name) => name.startsWith('retour:')).forEach((name) => window.sessionStorage.removeItem(name));
    } catch (error) { /* Stockage indisponible. */ }
}

/** Indique si cet onglet montre deja le compte qui arrive. */
function isFor(stamp) {
    const arriving = String(stamp).split(' ')[1] || '';
    const element = document.querySelector('[data-pwa-account-value]');
    return arriving !== '' && Boolean(element) && element.dataset.pwaAccountValue === arriving;
}

// Depart dans un autre onglet: celui-ci, reste sur une page du compte parti, oublie aussi. Le meme compte reconnecte:
// la page est de nouveau la sienne, sans etre rechargee (une saisie en cours y resterait perdue), et l'appareil garde
// de nouveau ce qui y est fait. Au retour de la memoire du navigateur (« Précédent »), l'evenement n'a pas ete recu: la
// page compare.
function follow(stamp) {
    if (stamp === null) return;
    if (!isFor(stamp)) {
        forgetHere(true);
        return;
    }
    delete document.documentElement.dataset.quitte;
    left = stamp;
}
window.addEventListener('storage', (event) => {
    if (event.key === LEFT_KEY) follow(event.newValue);
});
window.addEventListener('pageshow', (event) => {
    if (event.persisted && lastLeft() !== left) follow(lastLeft());
});

/**
 * Vide ce que l'appareil garde. everything: tout (deconnexion, suppression du compte); sinon les pages, les donnees
 * et les photos du compte, pas les fichiers compiles, communs a tous les comptes.
 */
export async function empty(everything = true) {
    if (everything) forgetReturn(true);
    try {
        // Le service worker vide d'abord (apres « purge », il ne garde plus rien jusqu'a la prochaine connexion). Sans
        // reponse de lui, tout est retire d'ici; sinon son seul constat du depart reste (« maisonnee-etat- »).
        const answer = await ask(everything ? 'purge' : 'vider', {}, 3000);
        const mark = everything && answer && answer.ok;
        if (window.caches) {
            const names = await window.caches.keys();
            await Promise.all(names.filter((name) => (everything && !(mark && name.startsWith('maisonnee-etat-'))) || (!name.startsWith(FILES_PREFIX) && !name.startsWith('maisonnee-etat-'))).map((name) => window.caches.delete(name)));
        }
    } catch (error) { /* Rien. */ }
}

/** « 23/12 à 09:41 » (ou « aujourd'hui à 09:41 ») pour une date en millisecondes; chaine vide si elle est inconnue. */
export function when(ms) {
    if (!ms) return '';
    const date = new Date(ms);
    const time = date.toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' });
    const today = new Date();
    if (date.toDateString() === today.toDateString()) return 'aujourd\'hui à ' + time;
    const sameYear = date.getFullYear() === today.getFullYear();
    return 'le ' + date.toLocaleDateString('fr-FR', sameYear ? { day: '2-digit', month: '2-digit' } : { day: '2-digit', month: '2-digit', year: 'numeric' }) + ' à ' + time;
}
