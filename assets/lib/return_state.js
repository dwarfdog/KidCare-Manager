// Retour a une liste dans l'etat ou elle a ete quittee, sur le dernier element touche.
//
// Les filtres d'une liste sont dans son adresse (vue detaillee, articles a completer...) ou gardes pour la duree de
// l'onglet (catalogue). L'adresse de retour d'un formulaire porte en plus « focus » (App\Service\Course\CourseReturn):
// l'element touche, en « article.fiche ». La page le remet a l'ecran, le surligne un instant et lui donne le clavier.

import { pageAccount } from './account';

/**
 * L'element touche, lu dans l'adresse puis retire d'elle (recharger la page ne le rejoue pas): ses identifiants, ou [].
 */
export function takeTouched() {
    const url = new URL(window.location.href);
    const focus = url.searchParams.get('focus');
    if (focus === null) return [];
    url.searchParams.delete('focus');
    window.history.replaceState(window.history.state, '', url.pathname + url.search + url.hash);
    return focus.split('.').filter((id) => /^[gp]?[0-9A-HJKMNP-TV-Z]{26}$/.test(id));
}

/** Vrai quand la page est retrouvee (rechargee, ou par « Précédent ») et non ouverte a neuf par un lien. */
export function cameBack() {
    const [entry] = window.performance.getEntriesByType('navigation');
    return Boolean(entry) && (entry.type === 'reload' || entry.type === 'back_forward');
}

/**
 * Garde un etat pour la duree de l'onglet, au nom du compte de la page: un autre compte ouvert ensuite dans cet onglet
 * ne le voit pas.
 */
export function keep(name, value) {
    if (document.documentElement.dataset.quitte) return;
    try {
        window.sessionStorage.setItem('retour:' + name, JSON.stringify({ account: pageAccount(), value }));
    } catch (error) { /* Stockage plein ou refuse: la page repartira de ses reglages par defaut. */ }
}

/** L'etat garde, ou null. */
export function kept(name) {
    try {
        const saved = JSON.parse(window.sessionStorage.getItem('retour:' + name) || 'null');
        return saved && saved.account === pageAccount() && saved.value !== undefined ? saved.value : null;
    } catch (error) {
        return null;
    }
}

/**
 * L'element a montrer: le premier des touches encore dans la liste; sinon (supprime, complete, classe...) celui qui
 * a pris sa place, c'est-a-dire le premier qui le suivait et qui y est encore, ou a defaut le dernier qui le precedait.
 *
 * @param {string[]} touched identifiants du dernier element touche
 * @param {string[]} before  la liste telle qu'elle etait affichee avant
 * @param {string[]} now     la liste telle qu'elle est
 */
export function landing(touched, before, now) {
    const present = new Set(now);
    const same = touched.find((id) => present.has(id));
    if (same) return same;
    const place = before.findIndex((id) => touched.includes(id));
    if (place === -1) return null;
    return before.slice(place + 1).find((id) => present.has(id)) || before.slice(0, place).reverse().find((id) => present.has(id)) || null;
}

/**
 * Met l'element a l'ecran, le surligne un instant, et donne le clavier a `target` (par defaut l'element, ou son premier
 * lien).
 */
export function showTouched(element, target) {
    if (!element) return false;
    const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    element.scrollIntoView({ block: 'center', behavior: still ? 'auto' : 'instant' });
    const focusable = target || element.querySelector('a[href], button:not([disabled]), input:not([type="hidden"]), select') || element;
    if (focusable === element && !element.hasAttribute('tabindex')) element.tabIndex = -1;
    focusable.focus({ preventScroll: true });
    element.classList.add('just-touched');
    window.setTimeout(() => element.classList.remove('just-touched'), 3500);
    return true;
}

/** Vrai pendant une saisie: une page ne se recharge pas et ne se redessine pas pendant la frappe. */
export function isTyping() {
    const active = document.activeElement;
    return Boolean(active) && active !== document.body
        && (active.isContentEditable || active.matches('textarea, input:not([type="checkbox"]):not([type="radio"]):not([type="button"]):not([type="submit"]):not([type="hidden"])'));
}
