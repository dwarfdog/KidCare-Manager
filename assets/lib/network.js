// Etat du reseau pour toute l'application.
//
// navigator.onLine ne suffit pas: sur le reseau mobile, le telephone se dit « en ligne » alors que le serveur local est
// injoignable, et aucun evenement n'arrive quand il redevient joignable. L'etat vient donc de vraies requetes:
//  - la page elle-meme: servie depuis sa copie (<html data-copie>, pose par public/sw.js), le serveur ne repondait pas;
//  - chaque requete que la page fait au serveur (fetch est observe ici): une reponse dit « en ligne », un echec fait
//    verifier;
//  - la verification: GET /offline/ping (204: en ligne; 401: en ligne mais session expiree; le reste: hors ligne),
//    au retour au premier plan, puis tant que l'ecran est visible: toutes les 15 secondes hors ligne, toutes les
//    30 secondes en ligne quand aucune autre requete n'a donne de nouvelles entre-temps (une coupure se voit ainsi
//    sans attendre qu'un geste echoue).
//
// La verification ne doit pas prolonger la session (une session sans activite expire): elle n'envoie le cookie de
// session que si l'utilisateur vient d'agir sur la page (ACTIVE); sinon elle part sans cookie, et dit seulement si le
// serveur repond.
//
// A chaque verification, l'evenement « reseau:etat » part sur window (detail: { online, session, copy, fallback }); il
// peut repeter le meme etat: ceux qui l'ecoutent doivent le supporter.
//
// Point d'extension pour les files d'actions faites sans reseau: registerOutbox({ name, count(), flush() }). Le bandeau
// (assets/controllers/network_controller.js) additionne les count() et appelle les flush() au retour du reseau.

const RETRY = 15000;
const WATCH = 30000;
// Un geste de l'utilisateur (ou l'ouverture de la page) dans ce delai: la verification peut porter la session.
const ACTIVE = 10 * 60000;
const state = {
    // true: le serveur vient de repondre; false: il ne repond pas; null: pas encore su.
    online: null,
    // false: le serveur repond, mais il faut se reconnecter.
    session: true,
    // Date (ms) de la copie affichee, quand la page vient de l'appareil et non du serveur; sinon null.
    copy: null,
    // La page demandee n'etait pas gardee: c'est l'ecran « Hors ligne » qui est affiche a sa place.
    fallback: false,
};
const outboxes = [];
let pingUrl = '/offline/ping';
let nativeFetch = null;
let checking = null;
let timer = null;
let started = false;
let lastProof = 0;
let lastActivity = 0;

/** Indique si l'utilisateur a agi sur cette page (ou l'a ouverte) depuis moins de « ms ». */
export function activeWithin(ms) {
    return Date.now() - lastActivity < ms;
}

export function current() {
    return { ...state };
}

export function isOffline() {
    return state.online === false;
}

/** Files d'actions en attente (gestes de la liste de courses, et celles que d'autres ecrans ajouteront). */
export function registerOutbox(outbox) {
    if (!outboxes.some((one) => one.name === outbox.name)) outboxes.push(outbox);
    window.dispatchEvent(new CustomEvent('reseau:attente'));
}

export function allOutboxes() {
    return [...outboxes];
}

function publish() {
    document.documentElement.dataset.reseau = state.online === false ? 'hors-ligne' : (state.online ? 'en-ligne' : 'inconnu');
    window.dispatchEvent(new CustomEvent('reseau:etat', { detail: current() }));
}

function settle(online, session) {
    state.online = online;
    if (online) {
        lastProof = Date.now();
        if (session !== undefined) state.session = session;
    }
    schedule();
    publish();
}

// Prochaine verification, tant que l'ecran est visible.
function schedule() {
    window.clearTimeout(timer);
    if (document.visibilityState !== 'visible') return;
    timer = window.setTimeout(() => {
        // En ligne, et une requete de la page vient de le prouver: inutile de le redemander au serveur.
        if (state.online === true && Date.now() - lastProof < WATCH) schedule();
        else check();
    }, state.online === false ? RETRY : WATCH);
}

async function ping() {
    // Sans geste recent, pas de cookie: le serveur repond 401 a tout le monde, ce qui suffit a le savoir joignable.
    const withSession = activeWithin(ACTIVE);
    try {
        const response = await nativeFetch(pingUrl, {
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            cache: 'no-store',
            credentials: withSession ? 'same-origin' : 'omit',
            signal: typeof AbortSignal !== 'undefined' && AbortSignal.timeout ? AbortSignal.timeout(6000) : undefined,
        });
        if (response.status === 204) return { online: true, session: true };
        if (response.status === 401) return withSession ? { online: true, session: false } : { online: true };
        // Autre chose (erreur du serveur, page d'un portail de reseau public): la reponse ne vient pas de
        // l'application.
        return { online: false };
    } catch (error) {
        return { online: false };
    }
}

/** Verifie par une vraie requete. Rend l'etat une fois connu. */
export function check() {
    if (!nativeFetch) return Promise.resolve(current());
    if (!checking) {
        checking = ping().then((result) => {
            settle(result.online, result.session);
            // Le service worker attend moins longtemps le serveur quand il est connu injoignable.
            tellWorker(result.online);
            return current();
        }).finally(() => { checking = null; });
    }
    return checking;
}

function tellWorker(online) {
    try {
        const controller = navigator.serviceWorker && navigator.serviceWorker.controller;
        if (controller) controller.postMessage({ type: 'reseau', online });
    } catch (error) { /* Pas de service worker. */ }
}

/** Une requete au serveur vient d'aboutir (true) ou d'echouer faute de reponse (false). */
export function report(ok, session) {
    if (!started) return;
    if (ok) {
        const changed = state.online !== true || (session !== undefined && session !== state.session);
        lastProof = Date.now();
        if (changed) settle(true, session);
    } else {
        check();
    }
}

// Toute requete de la page vers le serveur renseigne l'etat; une ecriture tentee hors ligne est signalee
// (« reseau:refus »), pour qu'aucun bouton n'echoue sans message.
function observeFetch() {
    nativeFetch = window.fetch.bind(window);
    window.fetch = function observedFetch(input, init) {
        let own = false;
        let write = false;
        let quiet = false;
        try {
            const url = new URL(typeof input === 'string' || input instanceof URL ? String(input) : input.url, window.location.href);
            own = url.origin === window.location.origin;
            const method = String((init && init.method) || (typeof input === 'object' && !(input instanceof URL) && input.method) || 'GET').toUpperCase();
            write = method !== 'GET' && method !== 'HEAD';
            const headers = new Headers((init && init.headers) || (typeof input === 'object' && !(input instanceof URL) && input.headers) || {});
            // Une file d'attente qui sait attendre le reseau le dit: son echec n'est pas une action perdue.
            quiet = headers.has('X-Offline-Queue');
        } catch (error) { /* Adresse illisible: la requete suit son cours. */ }
        if (!own) return nativeFetch(input, init);
        if (write && !quiet && state.online === false) window.dispatchEvent(new CustomEvent('reseau:refus'));
        return nativeFetch(input, init).then((response) => {
            // Une copie servie par le service worker ne prouve rien sur le reseau.
            if (!response.headers.has('X-Copie')) {
                if (response.status >= 502 && response.status <= 504) report(false);
                else report(true, response.status === 401 ? false : undefined);
            }
            return response;
        }, (error) => {
            report(false);
            throw error;
        });
    };
}

/** Mise en route, une fois par page (assets/controllers/network_controller.js). */
export function start(options = {}) {
    if (started) return current();
    started = true;
    if (options.pingUrl) pingUrl = options.pingUrl;
    const root = document.documentElement;
    state.copy = root.dataset.copie !== undefined ? Number(root.dataset.copie) : null;
    state.fallback = root.dataset.repli === '1';
    observeFetch();
    lastActivity = Date.now();
    const acted = () => { lastActivity = Date.now(); };
    ['pointerdown', 'keydown', 'touchstart'].forEach((name) => window.addEventListener(name, acted, { capture: true, passive: true }));

    // Page retrouvee dans la memoire du navigateur (« Précédent »): la session a pu expirer depuis, le bandeau le dit.
    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) return;
        lastActivity = Date.now();
        check();
    });
    window.addEventListener('online', () => check());
    window.addEventListener('offline', () => settle(false));
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState !== 'visible') {
            window.clearTimeout(timer);
            return;
        }
        // Retour au premier plan: l'etat precedent n'est plus fiable.
        if (state.online !== true || Date.now() - lastProof > WATCH) check();
        else schedule();
    });
    if (navigator.serviceWorker) {
        navigator.serviceWorker.addEventListener('message', (event) => {
            const message = event.data || {};
            // Le service worker a vu une requete aboutir ou echouer: une coupure annoncee est verifiee avant d'etre
            // prise en compte (une seule page peut avoir echoue).
            if (message.type === 'reseau') message.online ? report(true) : check();
            else if (message.type === 'session' && message.expired) {
                state.session = false;
                publish();
            }
        });
    }

    if (navigator.onLine === false) {
        settle(false);
    } else if (state.copy !== null) {
        // La page vient de sa copie: le serveur ne repondait pas a l'instant. L'etat hors ligne est affiche, puis
        // verifie aussitot.
        settle(false);
        check();
    } else {
        settle(true);
    }
    return current();
}
