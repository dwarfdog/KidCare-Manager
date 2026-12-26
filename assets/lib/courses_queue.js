import * as offlineQueue from './offline';
import { flushAll } from './courses_sync';
import { current as networkState } from './network';

// Ce que les ecrans de Courses (fiche d'un produit, formulaire d'un produit, prix vu en rayon, photo d'un ticket)
// ont en commun pour travailler sans reseau: garder une action dans la file de l'appareil (assets/lib/offline.js),
// dire ce qui attend pour une fiche, et lancer l'envoi (assets/lib/courses_sync.js). Aucun appel payant ici.

// L'adresse du jeton vient du bandeau de l'application (templates/_shell/_topbar.html.twig), pose sur chaque page.
const tokenUrl = () => {
    const banner = document.querySelector('[data-network-token-url-value]');
    return (banner && banner.dataset.networkTokenUrlValue) || '/courses/shop/token';
};

/** Sans reseau, d'apres les vraies requetes (assets/lib/network.js) et, a defaut, d'apres le navigateur. */
export function isOffline() {
    return networkState().online === false || window.navigator.onLine === false;
}

/** Un echec de fetch qui dit « pas de reseau » (et non une erreur du serveur). */
export function isNetworkError(error) {
    return error instanceof TypeError || (error && (error.name === 'TimeoutError' || error.name === 'AbortError'));
}

/** Indique si l'appareil peut garder des actions. */
export function canQueue() {
    return offlineQueue.available();
}

/** Ce qu'il faut dire quand une action n'a pas pu etre gardee, avec sa raison (assets/lib/offline.js). */
export const notKept = offlineQueue.notKept;

/** Garde une action pour l'envoi; le bandeau de l'application recompte. Rend l'action gardee ({ id, at, ... }). */
export async function queueAction(action) {
    const entry = await offlineQueue.enqueue(action);
    window.dispatchEvent(new CustomEvent('courses:en-attente', { detail: { action: entry } }));
    return entry;
}

// Les enregistrements partis d'ici sans reponse (ou refuses par une erreur du serveur): meme adresse, meme saisie.
const unanswered = new Map();
const contentOf = (url, body) => url + '\n' + JSON.stringify(body instanceof FormData ? [...body].map(([name, value]) => [name, typeof value === 'string' ? value : value.name + ' ' + value.size]) : body);

/**
 * Identifiant d'un enregistrement que l'appareil saura garder: joint a l'envoi en ligne (en-tete ACTION_HEADER,
 * App\Service\Course\Offline\CourseReceivedActions), puis a l'action gardee si la reponse se perd. Le serveur ne le
 * fait qu'une fois. La meme saisie envoyee a nouveau garde le sien, tant que le serveur n'a pas repondu: answered().
 */
export function actionId(url, body) {
    const content = contentOf(url, body);
    if (!unanswered.has(content)) unanswered.set(content, offlineQueue.newId());
    return unanswered.get(content);
}

export const ACTION_HEADER = 'X-Maisonnee-Action';

/**
 * Le serveur a repondu (enregistre, ou refuse avec sa raison), ou l'action est dans la file: la meme saisie, refaite
 * plus tard, en est une autre.
 */
export function answered(url, body) {
    unanswered.delete(contentOf(url, body));
}

/** Lance l'envoi de tout ce qui attend (par l'ecran de la liste s'il est affiche: il suit l'envoi). */
export function sendNow() {
    const screen = window.courseShopSync;
    return screen && screen.flushAll ? screen.flushAll() : flushAll({ tokenUrl: tokenUrl() });
}

/**
 * Ce qui a change dans un formulaire depuis son affichage: { fields, base } pour les champs nommes dans « names »
 * (nom du champ => nom dans l'action). « base » porte ce que l'ecran montrait: le serveur n'ecrase rien qui ait
 * change entre-temps. Un groupe (famille + sous-categorie, contenu) part entier des qu'un de ses champs a change.
 */
export function formChanges(form, names, groups = []) {
    const read = (name, initial) => {
        const controls = [...form.elements].filter((control) => control.name === name);
        if (controls.length === 0) return undefined;
        const first = controls[0];
        if (first.type === 'radio') {
            const chosen = controls.find((control) => (initial ? control.defaultChecked : control.checked));
            return chosen ? chosen.value : '';
        }
        if (first.type === 'checkbox') return (initial ? first.defaultChecked : first.checked) ? (first.value || '1') : '';
        if (first.tagName === 'SELECT') {
            if (!initial) return first.value;
            const chosen = [...first.options].find((option) => option.defaultSelected);
            // Sans option marquee, le navigateur montre la premiere.
            return chosen ? chosen.value : (first.options[0] ? first.options[0].value : '');
        }
        return initial ? first.defaultValue : first.value;
    };
    const fields = {};
    const base = {};
    const changed = new Set();
    for (const [name, key] of Object.entries(names)) {
        const now = read(name, false);
        if (now === undefined) continue;
        const before = read(name, true);
        if (String(now).trim() !== String(before).trim()) changed.add(key);
    }
    for (const group of groups) {
        if (group.some((key) => changed.has(key))) group.forEach((key) => changed.add(key));
    }
    for (const [name, key] of Object.entries(names)) {
        if (!changed.has(key)) continue;
        const now = read(name, false);
        if (now === undefined) continue;
        fields[key] = String(now).trim();
        base[key] = String(read(name, true)).trim();
    }
    return { fields, base };
}

/** Les actions en attente qui touchent une fiche ou l'un de ses articles (cle de fiche, identifiants d'articles). */
export async function pendingFor(key, articles = []) {
    if (!(await offlineQueue.available())) return [];
    const all = await offlineQueue.pendingOf('type.edit', 'product.edit', 'product.delete', 'product.create', 'shelf.price');
    return all.filter((action) => action.target === key || articles.includes(action.target) || articles.includes(action.product));
}

/** Toutes les actions du catalogue en attente (pour marquer « en attente d'envoi » dans le catalogue). */
export async function pendingCatalogue() {
    if (!(await offlineQueue.available())) return [];
    return offlineQueue.pendingOf('type.edit', 'product.edit', 'product.delete', 'product.create');
}

/** Texte commun: l'action est gardee, elle partira seule. */
export const KEPT = 'Gardé sur cet appareil : en attente d\'envoi, ce sera envoyé au retour du réseau.';

/** Pastille « en attente d'envoi » a poser pres d'une valeur gardee sur l'appareil. */
export function pendingBadge(text = 'en attente d\'envoi') {
    const badge = document.createElement('span');
    badge.dataset.pending = '';
    badge.className = 'ml-1 inline-flex items-center gap-1 rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-900';
    badge.innerHTML = '<i class="fa-solid fa-cloud-arrow-up" aria-hidden="true"></i> ';
    badge.append(text);
    return badge;
}
