// Prix vu en rayon (ecran « Mes courses » et lecteur de code-barres): petites aides communes, sans appel reseau.
// Route serveur: POST /courses/products/{identifiant public de l'article}/shelf-price.

import { departed } from './device';

// Retiree avec les donnees du compte (assets/lib/device.js, forgetChoices()).
const STORE_KEY = 'courses-shelf-store';

function pad(value) {
    return String(value).padStart(2, '0');
}

/** Un jour au format AAAA-MM-JJ, a l'heure de l'appareil. */
export function isoDay(date) {
    return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate());
}

export function today() {
    return isoDay(new Date());
}

/** Date de fin proposee pour une promotion: aujourd'hui + 7 jours. */
export function defaultUntil(days = 7) {
    const date = new Date();
    date.setDate(date.getDate() + days);
    return isoDay(date);
}

/** Dernier magasin ou un prix a ete saisi sur cet appareil (propose d'emblee), ou ''. */
export function lastStore() {
    try { return window.localStorage.getItem(STORE_KEY) || ''; } catch (error) { return ''; }
}

export function rememberStore(id) {
    if (departed()) return;
    try { window.localStorage.setItem(STORE_KEY, id); } catch (error) { /* Stockage indisponible. */ }
}

/**
 * Corps JSON envoye au serveur; l'unite est omise quand celle de la fiche est gardee, la date quand ce n'est pas une
 * promotion.
 */
export function shelfBody({ store, price, unit, promo, until, content }) {
    const body = { store, price: String(price).trim(), promo: Boolean(promo) };
    // « Pour ce prix seulement »: le contenu du paquet vu, quand il differe de celui de l'article.
    if (content && content.each) Object.assign(body, { contentCount: content.count, contentEach: content.each, contentUnit: content.unit });
    if (unit) body.unit = unit;
    if (promo && until) body.until = until;
    return body;
}

/** Controle fait avant l'envoi: le texte de l'erreur, ou '' si tout est lisible (le serveur a le dernier mot). */
export function shelfProblem({ store, price, promo, until }) {
    if (!store) return 'Choisissez le magasin où vous avez vu ce prix.';
    if (!/^\s*\d+([.,]\d{1,2})?\s*€?\s*$/.test(String(price))) return 'Indiquez le prix vu en rayon (un nombre, par exemple 1,89).';
    if (promo && (!until || until < today())) return 'Indiquez la fin de la promotion : aujourd\'hui ou plus tard.';
    return '';
}
