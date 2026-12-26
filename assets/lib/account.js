import { arrived, FILES_PREFIX, forgetChoices, forgetReturn } from './device';

// Compte proprietaire des donnees gardees sur l'appareil. Un seul compte a la fois: pages gardees, actions en attente,
// photos de ticket. Quand un autre compte se connecte sans que le precedent soit passe par « Déconnexion » (session
// expiree, puis autre connexion sur le meme telephone), tout ce qui etait au precedent est retire avant que quoi que ce
// soit ne parte ou ne soit garde: l'envoi (assets/lib/courses_sync.js) et la file (assets/lib/offline.js) attendent
// settleAccount(). Chaque action et chaque photo porte en plus le compte qui l'a gardee: l'envoi ne part que pour ce
// compte, et le serveur le verifie aussi (CourseOfflineReplay::ownedBy).

// Compte dont les donnees sont gardees dans cet appareil.
export const ACCOUNT_KEY = 'pwa-account';
// Ce qui a ete efface d'un compte precedent sans avertissement prealable possible (nombres seuls): montre jusqu'a ce
// que ce soit lu (assets/controllers/pwa_controller.js).
const LOST_KEY = 'appareil-efface';
let settled = null;

/**
 * Le compte pour lequel la page affichee a ete rendue (templates/_pwa_body.html.twig); '' sans utilisateur connecte.
 */
export function pageAccount() {
    const element = document.querySelector('[data-pwa-account-value]');
    return (element && element.dataset.pwaAccountValue) || '';
}

/**
 * Indique si la page affichee vient de sa copie sur l'appareil (public/sw.js). Elle ne dit alors pas qui est connecte.
 */
export function fromCopy() {
    return document.documentElement.dataset.copie !== undefined;
}

/** Le compte a inscrire sur ce qui est garde maintenant: celui de la page, a defaut celui de l'appareil. */
export function currentAccount() {
    const account = pageAccount();
    if (account) return account;
    try {
        return window.localStorage.getItem(ACCOUNT_KEY) || '';
    } catch (error) {
        return '';
    }
}

/**
 * Note ce qui vient d'etre efface d'un autre compte (une phrase de assets/lib/offline.js), et le fait savoir a la page.
 */
export function noteLost(text) {
    if (!text) return;
    try {
        const before = window.localStorage.getItem(LOST_KEY);
        window.localStorage.setItem(LOST_KEY, before && before !== text ? before + ' ; ' + text : text);
    } catch (error) { /* Stockage indisponible. */ }
    window.dispatchEvent(new CustomEvent('appareil:efface'));
}

/** La phrase notee par noteLost(), pas encore lue; vide s'il n'y en a pas. */
export function lostNote() {
    try { return window.localStorage.getItem(LOST_KEY) || ''; } catch (error) { return ''; }
}

export function forgetLost() {
    try { window.localStorage.removeItem(LOST_KEY); } catch (error) { /* Stockage indisponible. */ }
}

/**
 * Une fois par page: si la page vient du serveur pour un autre compte que celui dont l'appareil garde les donnees,
 * tout est retire (file d'abord, puis pages gardees). Rend { changed, account }. Le compte n'est note qu'une fois
 * le vidage termine: interrompu (page fermee), il recommence a la page suivante.
 */
export function settleAccount() {
    if (!settled) settled = settle().catch(() => ({ changed: false, account: pageAccount() }));
    return settled;
}

async function settle() {
    const account = pageAccount();
    // Une copie montre le compte du jour ou elle a ete gardee: elle ne decide de rien.
    if (!account || fromCopy()) return { changed: false, account };
    let previous = null;
    try {
        previous = window.localStorage.getItem(ACCOUNT_KEY);
    } catch (error) {
        return { changed: false, account };
    }
    if (previous === account) {
        if (confirmed()) arrived(account);
        return { changed: false, account };
    }
    if (previous !== null) {
        forgetReturn(false, account);
        // D'abord ce qui pourrait partir: les actions et les photos en attente.
        try {
            const offline = await import('./offline');
            noteLost(await offline.atStake().catch(() => ''));
            await offline.clear();
        } catch (error) { /* File illisible. */ }
        forgetChoices();
        try {
            // Le service worker oublie aussi (une lecture de fond en cours ne regarde plus rien du compte precedent).
            const registration = window.isSecureContext && 'serviceWorker' in navigator ? navigator.serviceWorker.controller : null;
            if (registration) registration.postMessage({ type: 'autre-compte', account });
            // Les fichiers compiles sont communs a tous les comptes: les pages, les donnees, leur etat et le fichier
            // partage sont retires.
            if (window.caches) await Promise.all((await window.caches.keys()).filter((name) => !name.startsWith(FILES_PREFIX)).map((name) => window.caches.delete(name)));
        } catch (error) { /* Rien. */ }
    }
    try { window.localStorage.setItem(ACCOUNT_KEY, account); } catch (error) { /* Rien. */ }
    if (confirmed()) arrived(account);
    return { changed: previous !== null, account };
}

// Une page ouverte ou rechargee vient d'etre rendue par le serveur; retrouvee par « Précédent », elle peut venir du
// cache du navigateur. A la seconde etape de la connexion (page de visiteur), le compte est connu mais pas encore
// connecte.
function confirmed() {
    const [entry] = window.performance.getEntriesByType('navigation');
    return !document.body.classList.contains('is-visitor') && !(entry && entry.type === 'back_forward');
}
