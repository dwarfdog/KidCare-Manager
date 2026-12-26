import { PENDING_KEY } from './device';
import { fromCopy, pageAccount, settleAccount } from './account';
import { during, dated } from './exchanges';

// Envoi de tout ce qui a ete fait sans reseau dans Courses, depuis n'importe quelle page de l'application: une file
// (assets/lib/offline.js), un protocole (POST /courses/shop/replay, App\Service\Course\Offline\CourseOfflineReplay),
// dans l'ordre ou les actions ont ete faites, chacune avec son heure. Les photos de ticket partent ensuite, une par
// une (POST /courses/offline/receipt), et sont retirees de l'appareil des que le serveur les a recues; puis les
// etiquettes de rayon (POST /courses/offline/label), lues par le serveur et retirees de meme.
// Le serveur ne refait jamais une action deja recue (son identifiant): un envoi en double est sans effet.
// Des que les actions sont passees, l'evenement « courses:rejoue » part sur window (detail: { idMap, lists, rejected,
// conflicts }): la page de la liste affichee y prend son etat et ses vrais identifiants (assets/alpine/shop/offline.js)
// sans attendre la fin des photos; un second part apres les photos (detail.phase === 'photos').
// Rien ne part pour un autre compte que celui qui l'a garde (assets/lib/account.js): l'envoi attend que l'appareil
// ait ete vide d'un compte precedent, n'envoie que les actions du compte de la page, et le serveur le verifie.

const BATCH = 400;
const queue = () => import('./offline');

/** Un seul envoi a la fois, toutes pages et tous onglets confondus (quand le navigateur sait le faire). */
export function withQueueLock(run) {
    return navigator.locks && navigator.locks.request ? navigator.locks.request('courses-envoi', run) : run();
}

/** Les adresses de l'envoi, a partir de celle du jeton (/courses/shop/token): les pages gardees avant n'ont qu'elle. */
export function urlsFrom(tokenUrl) {
    return {
        tokenUrl,
        replayUrl: tokenUrl.replace(/token$/, 'replay'),
        receiptUrl: tokenUrl.replace(/shop\/token$/, 'offline/receipt'),
        labelUrl: tokenUrl.replace(/shop\/token$/, 'offline/label'),
        labelsUrl: tokenUrl.replace(/shop\/token$/, 'labels'),
        conflictsUrl: tokenUrl.replace(/shop\/token$/, 'conflicts'),
    };
}

const timeout = (ms) => (typeof AbortSignal !== 'undefined' && AbortSignal.timeout ? AbortSignal.timeout(ms) : undefined);

// Demande sous le verrou de l'envoi: sans reponse, elle est abandonnee, sinon plus rien ne partirait d'aucun onglet.
async function fetchToken(tokenUrl) {
    const response = await fetch(tokenUrl, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, cache: 'no-store', signal: timeout(15000) });
    if (response.status === 401) return { session: false };
    if (!response.ok) return {};
    const data = await response.json().catch(() => ({}));
    return { token: data.token || null };
}

/**
 * Envoie tout ce qui attend. Rend { sent, refused, conflicts, left, session, failed, lists, idMap, states }:
 * actions appliquees, refusees (dites sur l'ecran « Conflits » ou sur la page de la liste), conflits ouverts sur le
 * serveur, ce qui reste sur l'appareil, session encore valable, listes concernees par un refus, identifiants reels
 * de ce qui a ete cree sans reseau, etat des listes touchees.
 *
 * @param want identifiants des listes dont l'ecran attend l'etat (meme sans action en attente)
 */
export function flushAll({ tokenUrl, want = [] }) {
    return withQueueLock(async () => {
        const result = { sent: 0, refused: 0, conflicts: 0, left: 0, session: true, failed: false, lists: [], idMap: {}, states: {}, rejected: [], notes: [] };
        const offline = await queue();
        if (!(await offline.available())) return result;
        // Un autre compte vient de se connecter sur cet appareil: rien ne part avant que la file du precedent soit
        // videe.
        await settleAccount();
        const me = pageAccount();
        if (!me) {
            // Page sans utilisateur connecte: rien ne peut partir d'ici.
            result.left = await offline.count().catch(() => 0);
            return result;
        }
        // Ce qu'un autre compte aurait garde ne part pas; une page venue du serveur (elle dit qui est connecte) le
        // retire.
        if (!fromCopy()) await offline.removeForeign(me).catch(() => 0);
        const mine = (entry) => !entry.account || entry.account === me;
        const urls = urlsFrom(tokenUrl);
        let token = null;
        const needToken = async () => {
            const got = await fetchToken(urls.tokenUrl);
            if (got.session === false) result.session = false;
            token = got.token || null;
            return token !== null;
        };
        // Avec un jeton perime (session renouvelee entre-temps), une seconde tentative avec un jeton neuf.
        const send = async (post) => {
            let response = await post();
            if (response.status === 403) {
                const data = await response.clone().json().catch(() => ({}));
                if (data.stale && await needToken()) response = await post();
            }
            return response;
        };
        const photos = { done: 0, refused: 0 };
        // Etiquettes de rayon: lues par le serveur (a valider ensuite), ou restees ici parce qu'il n'a pas pu les lire.
        const labels = { done: 0, refused: 0 };
        let announced = false;
        const announce = async () => {
            if (announced) return;
            announced = true;
            result.left = await offline.count().catch(() => 0);
            window.dispatchEvent(new CustomEvent('courses:rejoue', { detail: { ...result, phase: 'actions' } }));
        };
        try {
            // 1. Les actions, par lots, dans l'ordre. « shift »: l'ecart d'horloge retenu par le serveur pour le lot
            //    precedent.
            let shift = null;
            for (let round = 0; round < 20; round += 1) {
                // Les actions gardees depuis le dernier envoi sous un identifiant provisoire deja remplace suivent.
                await offline.applyIds();
                const pending = (await offline.pending()).filter(mine).slice(0, BATCH);
                if (pending.length === 0) break;
                if (!token && !(await needToken())) {
                    result.failed = result.session;
                    break;
                }
                // « now »: l'heure de l'appareil au depart (de chaque essai); le serveur y ramene a la sienne l'heure
                // des gestes.
                const body = () => JSON.stringify({ actions: pending.map(({ seq, ...action }) => ({ ...action, at: dated(action.at) })), now: new Date().toISOString(), shift, want: want.map((id) => result.idMap[id] || id) });
                const response = await send(() => during(() => fetch(urls.replayUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': token, 'X-Requested-With': 'XMLHttpRequest', 'X-Offline-Queue': '1' },
                    body: body(),
                    signal: timeout(30000),
                })));
                if (response.status === 401) {
                    result.session = false;
                    break;
                }
                const data = response.ok ? await response.json().catch(() => null) : null;
                // Une reponse qui ne vient pas de l'application (erreur du serveur, portail d'un reseau public), ou le
                // serveur dit que ces actions sont celles d'un autre compte (409): tout reste sur l'appareil, rien
                // n'est applique.
                if (!data || !Array.isArray(data.applied)) {
                    result.failed = true;
                    break;
                }
                shift = Number.isInteger(data.shift) ? data.shift : null;
                const rejected = Array.isArray(data.rejected) ? data.rejected : [];
                const conflicted = Array.isArray(data.conflicted) ? data.conflicted : [];
                const done = [...data.applied, ...rejected.map((row) => row.id), ...conflicted.map((row) => row.id)];
                await offline.remove(done);
                await offline.rename(data.idMap || {});
                Object.assign(result.idMap, data.idMap || {});
                result.sent += data.applied.length;
                result.refused += rejected.length;
                result.rejected.push(...rejected);
                result.conflicts = Number(data.conflicts) || 0;
                // Les copies des listes suivent: rouvertes sans reseau, elles montreront ce que le serveur a retenu.
                for (const [id, state] of Object.entries(data.lists || {})) {
                    if (!state || !Array.isArray(state.items)) continue;
                    result.states[id] = state;
                    await offline.setMeta('state:' + id, { version: state.version !== undefined ? state.version : null, state }).catch(() => null);
                }
                // Un geste refuse, ou applique autrement que demande (« notes »), est garde: la page de sa liste le dira a
                // sa prochaine ouverture.
                const noted = Array.isArray(data.notes) ? data.notes : [];
                result.notes.push(...noted);
                for (const row of [...rejected, ...noted].filter((one) => one.list)) {
                    // Sous le vrai identifiant de la liste, meme si le geste portait encore le provisoire.
                    const list = result.idMap[row.list] || row.list;
                    row.list = list;
                    if (!result.lists.includes(list)) result.lists.push(list);
                    const notes = (await offline.getMeta('notes:' + list).catch(() => null)) || [];
                    await offline.setMeta('notes:' + list, [...notes, { reason: row.reason || '', message: row.message || '' }].slice(-20)).catch(() => null);
                }
                // Rien n'a ete retire: le serveur ne connait aucune de ces actions (arret, pour eviter une boucle sans
                // fin).
                if (done.length === 0) {
                    result.failed = true;
                    break;
                }
            }
            // Les ecrans prennent tout de suite l'etat et les vrais identifiants: les photos peuvent durer, et ce qui
            // est fait pendant ce temps ne doit pas partir sous un identifiant provisoire.
            await announce();
            // Une erreur du serveur sur un fichier (500) ne retient pas les autres: il reste sur l'appareil, et sera
            // renvoye.
            const broken = (response) => response.status >= 500 && !(response.status >= 502 && response.status <= 504);
            let skipped = false;
            // 2. Les photos de ticket, une par une; chacune est retiree des que le serveur l'a recue (ou refusee).
            if (result.session && !result.failed) {
                for (const photo of (await offline.photos()).filter((one) => mine(one) && !one.refused)) {
                    if (!token && !(await needToken())) {
                        result.failed = result.session;
                        break;
                    }
                    const post = () => {
                        const form = new FormData();
                        form.append('id', photo.id);
                        form.append('at', photo.at);
                        form.append('now', new Date().toISOString());
                        if (photo.account) form.append('account', photo.account);
                        // Choisis avec le ticket sur « Importer un ticket » (« account » est le compte de
                        // l'application).
                        if (photo.bankAccount) form.append('bankAccount', photo.bankAccount);
                        if (photo.profile) form.append('profile', photo.profile);
                        if (photo.asSent) form.append('asSent', '1');
                        form.append('file', photo.blob, photo.name);
                        return fetch(urls.receiptUrl, { method: 'POST', headers: { 'X-CSRF-Token': token, 'X-Requested-With': 'XMLHttpRequest', 'X-Offline-Queue': '1' }, body: form, signal: timeout(120000) });
                    };
                    const response = await send(post);
                    if (response.status === 401) {
                        result.session = false;
                        break;
                    }
                    if (response.status === 413 || response.status === 400 || response.status === 422) {
                        // Le serveur ne prendra jamais ce fichier (trop lourd pour lui): il ne bloque pas les photos
                        // suivantes. Il reste sur l'appareil, montre avec la raison sur l'ecran « Hors ligne ».
                        const said = (await response.json().catch(() => null)) || {};
                        const size = new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 1 }).format((photo.size || 0) / 1048576);
                        await offline.refusePhoto(photo.id, response.status === 413
                            ? 'Trop lourde pour le serveur (' + size + ' Mo) : elle n\'a pas pu être envoyée. Retirez-la, puis reprenez le ticket en photo.'
                            : 'Refusée par le serveur : ' + (said.error || 'elle n\'a pas pu être envoyée.') + ' Retirez-la, puis reprenez le ticket en photo.');
                        result.refused += 1;
                        photos.refused += 1;
                        continue;
                    }
                    if (broken(response)) {
                        skipped = true;
                        continue;
                    }
                    const data = response.ok ? await response.json().catch(() => null) : null;
                    if (!data || !data.outcome) {
                        result.failed = true;
                        break;
                    }
                    photos.done += 1;
                    await offline.removePhoto(photo.id);
                    if (data.outcome === 'applied') result.sent += 1;
                    else {
                        result.refused += 1;
                        result.conflicts += 1;
                    }
                }
            }
            // 3. Les etiquettes de rayon, une par une: le serveur les lit, puis chacune est retiree d'ici.
            if (result.session && !result.failed) {
                const known = await offline.applyIds();
                for (const label of (await offline.labels()).filter((one) => mine(one) && !one.refused)) {
                    if (!token && !(await needToken())) {
                        result.failed = result.session;
                        break;
                    }
                    const post = () => {
                        const form = new FormData();
                        Object.entries({ id: label.id, at: label.at, now: new Date().toISOString(), account: label.account || '', product: known[label.product] || label.product, store: label.store, label: label.label }).forEach(([name, value]) => form.append(name, value));
                        form.append('file', label.blob, 'etiquette.jpg');
                        return fetch(urls.labelUrl, { method: 'POST', headers: { 'X-CSRF-Token': token, 'X-Requested-With': 'XMLHttpRequest', 'X-Offline-Queue': '1' }, body: form, signal: timeout(120000) });
                    };
                    const response = await send(post);
                    if (response.status === 401) {
                        result.session = false;
                        break;
                    }
                    const data = await response.json().catch(() => null);
                    // Le serveur dit pourquoi il ne peut pas la lire (langue absente...), ou ne prendra jamais ce
                    // fichier: la photo reste sur l'appareil, avec la raison sur l'ecran « Hors ligne », et ne bloque
                    // pas les autres.
                    if ([400, 413, 422].includes(response.status) || (response.status === 503 && data && data.error)) {
                        await offline.refuseLabel(label.id, (data && data.error) || 'Le serveur n\'a pas pris cette photo.');
                        labels.refused += 1;
                        continue;
                    }
                    if (broken(response)) {
                        skipped = true;
                        continue;
                    }
                    if (!response.ok || !data || !data.outcome) {
                        result.failed = true;
                        break;
                    }
                    // Seule une etiquette prise en compte quitte l'appareil: un refus y laisse la photo, avec sa raison.
                    if (data.outcome === 'applied') {
                        await offline.removeLabel(label.id);
                        labels.done += 1;
                    } else {
                        await offline.refuseLabel(label.id, data.message || 'Le serveur n\'a pas pris cette photo.');
                        labels.refused += 1;
                    }
                }
            }
            if (skipped) result.failed = true;
        } catch (error) {
            // Reseau coupe en plein envoi: ce qui n'a pas ete confirme reste sur l'appareil.
            result.failed = true;
        }
        // Envoi interrompu avant la fin des actions: les ecrans prennent quand meme ce qui est passe.
        await announce();
        result.left = await offline.publishCount();
        if (photos.done + photos.refused + labels.done + labels.refused > 0) {
            window.dispatchEvent(new CustomEvent('courses:rejoue', { detail: { phase: 'photos', sent: photos.done, refused: photos.refused, photoRefused: photos.refused, conflicts: result.conflicts, left: result.left, session: result.session, failed: result.failed, lists: [], idMap: {}, states: {}, rejected: [], notes: [] } }));
        }
        result.photoRefused = photos.refused;
        result.labelsRead = labels.done;
        result.labelsKept = labels.refused;
        return result;
    });
}

/**
 * File des actions de Courses, pour le bandeau (registerOutbox dans assets/lib/network.js).
 * flush() rend ce que rend flushAll().
 */
export function coursesOutbox({ tokenUrl }) {
    return {
        name: 'courses-gestes',
        conflictsUrl: urlsFrom(tokenUrl).conflictsUrl,
        labelsUrl: urlsFrom(tokenUrl).labelsUrl,

        // Lecture immediate du compteur tenu par assets/lib/offline.js; la base n'est ouverte que s'il y a de quoi.
        async count() {
            let known = null;
            try {
                known = window.localStorage.getItem(PENDING_KEY);
            } catch (error) { /* Stockage indisponible. */ }
            if (known !== null) return Number(known) || 0;
            // Compteur jamais ecrit sur cet appareil: la file n'est chargee que si sa base existe deja.
            try {
                if (!window.indexedDB || !window.indexedDB.databases) return 0;
                if (!(await window.indexedDB.databases()).some((one) => one.name === 'courses-hors-ligne')) return 0;
                return await (await queue()).publishCount();
            } catch (error) {
                return 0;
            }
        },

        flush() {
            // La liste affichee envoie elle-meme (son ecran suit l'envoi); sinon l'envoi part d'ici.
            const screen = window.courseShopSync;
            return screen && screen.flushAll ? screen.flushAll() : flushAll({ tokenUrl });
        },
    };
}
