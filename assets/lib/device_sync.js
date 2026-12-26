// Synchronisation de l'appareil: la lecture de fond du service worker (public/sw.js) vue des pages. Inventaire de ce
// que l'appareil garde, messages de progression, ecriture des nombres. Sert a l'ecran « Hors ligne »
// (assets/controllers/offline_page_controller.js) et au rappel du bandeau (assets/controllers/network_controller.js).
import { ask, SYNC_KEY } from './device';

export const count = (value) => new Intl.NumberFormat('fr-FR').format(value);

/** Part faite, en pour cent entiers: 100 seulement quand tout y est. */
export function percent(done, total) {
    if (!(total > 0)) return 0;
    return done >= total ? 100 : Math.min(99, Math.floor((done * 100) / total));
}

/** Dernier inventaire note pour cet appareil ({ kept, total, complete, once }), ou null. once: il a deja tout garde. */
export function knownInventory() {
    try {
        const known = JSON.parse(window.localStorage.getItem(SYNC_KEY) || 'null');
        return known && typeof known.total === 'number' && typeof known.kept === 'number' ? known : null;
    } catch (error) {
        return null;
    }
}

/**
 * Demande au service worker ce que l'appareil garde de la liste d'adresses: { total, kept, complete, groups: [{ k,
 * label, kept, total }] }, et le note. null: pas de liste gardee, ou pas de service worker en service.
 */
export async function inventory() {
    const answer = await ask('inventaire', {}, 15000);
    if (!answer || answer.error || typeof answer.total !== 'number') return null;
    try {
        const before = knownInventory();
        const once = answer.complete === true || Boolean(before && (before.once || before.complete));
        window.localStorage.setItem(SYNC_KEY, JSON.stringify({ kept: answer.kept, total: answer.total, complete: answer.complete === true, once }));
    } catch (error) { /* Stockage indisponible. */ }
    return answer;
}

/**
 * Ecoute les messages « rechauffage » du service worker: { state: 'cours' | 'pause' | 'arret' | 'fin', run, error,
 * last }. Rend la fonction qui arrete l'ecoute.
 */
export function listen(callback) {
    if (!window.isSecureContext || !('serviceWorker' in navigator)) return () => {};
    const on = (event) => {
        const message = event.data || {};
        if (message.type === 'rechauffage') callback(message);
    };
    navigator.serviceWorker.addEventListener('message', on);
    return () => navigator.serviceWorker.removeEventListener('message', on);
}
