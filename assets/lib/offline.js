import { openDB } from 'idb';
import { currentAccount, noteLost, settleAccount } from './account';
import { departed } from './device';

// File d'attente locale de tout ce qui est fait sans reseau dans Courses: une file, dans l'ordre des actions.
// Une action = une ligne dans IndexedDB, avec un identifiant fabrique ici (le serveur s'en sert pour ne jamais
// appliquer deux fois la meme action: rejeu apres une coupure en plein envoi) et l'heure ou elle a ete faite.
//
// Gestes d'une liste: { id, at, list, op, item?, tempId?, key?, label?, name?, quantity?, unit?, article?, store?, with?, delta?, own? }
//   op: 'add' | 'check' | 'uncheck' | 'qty' | 'step' | 'unit' | 'article' | 'type' (« type »: cle choisie d'un type reparti) |
//   'remove'.
// Autres actions (rejouees par App\Service\Course\Offline\CourseOfflineReplay):
//   list.create { tempId, name, first? (identifiant de l'ajout en ligne dont la reponse s'est perdue) } · list.rename {
//   list, name, base } · list.archive { list, base }
//   product.create { tempId, fields } · product.edit { target, fields, base } · product.delete { target, base }
//   type.edit { target (cle de fiche), fields, base } · shelf.price { product, store, price, unit, promo, until }
//   « fields »: seulement ce qui a change; « base »: ce que l'ecran montrait avant; « label »: nom a montrer en
//   attendant.
// Photos de ticket prises sans reseau: a part (magasin « photos »), envoyees une par une puis retirees.
// Etiquettes de rayon photographiees sans reseau: a part aussi (magasin « etiquettes »), lues a l'arrivee.
// Chaque action et chaque photo porte « account »: le compte qui l'a gardee (assets/lib/account.js). Elle ne part
// que pour lui.
// « meta » garde aussi « ids »: identifiant provisoire => identifiant reel de ce qui a ete cree sans reseau (liste,
// ligne, produit). Un ecran qui montre encore le provisoire (envoi en cours, second onglet) garde ainsi ses nouvelles
// actions sous le vrai identifiant.

const NAME = 'courses-hors-ligne';
// Nombre de gestes en attente, recopie hors d'IndexedDB: le bandeau de chaque page le lit sans ouvrir la base
// (meme cle que PENDING_KEY dans assets/lib/device.js).
const PENDING_KEY = 'courses-gestes-en-attente';
// Dont: photos de ticket en attente (meme cle que PHOTOS_KEY dans assets/lib/device.js).
const PHOTOS_KEY = 'courses-photos-en-attente';
// Correspondances gardees: assez pour les ecrans restes ouverts, sans grossir sans fin.
const IDS_KEPT = 400;
// Au-dela, le serveur refuse le fichier (App\Form\CourseReceiptUploadType: 20 Mo).
export const PHOTO_MAX_BYTES = 20 * 1024 * 1024;
let opened = null;

/** Les gestes d'une liste (les autres actions ont un op en deux mots: « list.create », « product.edit »...). */
export const GESTURES = ['add', 'check', 'uncheck', 'qty', 'step', 'unit', 'article', 'type', 'remove'];

/** Recompte les gestes en attente et le fait savoir au bandeau (evenement « reseau:attente »). */
export async function publishCount() {
    let total = 0;
    try {
        const database = await db();
        // Une photo que le serveur a refusee n'attend plus d'envoi: elle reste montree sur « Hors ligne ».
        const photos = (await database.getAll('photos')).filter((photo) => !photo.refused).length;
        total = (await database.count('gestes')) + photos + (await waitingLabels(database));
        window.localStorage.setItem(PENDING_KEY, String(total));
        window.localStorage.setItem(PHOTOS_KEY, String(photos));
    } catch (error) { /* Stockage indisponible: le bandeau recomptera. */ }
    window.dispatchEvent(new CustomEvent('reseau:attente', { detail: { count: total } }));
    return total;
}

function db() {
    if (!opened) {
        opened = openDB(NAME, 3, {
            // Une autre page ouvre une version plus recente de la base: celle-ci lui laisse la place.
            blocking() {
                const mine = opened;
                opened = null;
                if (mine) mine.then((database) => database.close(), () => null);
            },
            upgrade(database, oldVersion) {
                if (oldVersion < 1) {
                    const gestures = database.createObjectStore('gestes', { keyPath: 'seq', autoIncrement: true });
                    gestures.createIndex('list', 'list');
                    database.createObjectStore('meta');
                }
                // Version 2: les photos de ticket prises sans reseau ({ id, at, name, type, blob }).
                if (oldVersion < 2) database.createObjectStore('photos', { keyPath: 'id' });
                // Version 3: les etiquettes de rayon photographiees sans reseau.
                if (oldVersion < 3) database.createObjectStore('etiquettes', { keyPath: 'id' });
            },
        });
    }
    return opened;
}

/** Identifiant unique d'un geste, fabrique sur l'appareil. */
export function newId() {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') return window.crypto.randomUUID();
    const bytes = new Uint8Array(16);
    window.crypto.getRandomValues(bytes);
    return [...bytes].map((byte) => byte.toString(16).padStart(2, '0')).join('');
}

/** Indique si IndexedDB est utilisable (navigation privee de certains navigateurs: non). */
export async function available() {
    try {
        await db();
        return true;
    } catch (error) {
        opened = null;
        return false;
    }
}

/** Une page d'un compte parti (deconnexion, autre compte) n'ecrit plus rien: l'appareil vient d'etre vide. */
function refuseDeparted() {
    if (!departed()) return;
    const error = new Error('Compte parti');
    error.code = 'depart';
    throw error;
}

/**
 * Indique si le navigateur a refuse d'enregistrer parce que la place manque. (Selon les navigateurs, l'ecriture est
 * seulement abandonnee.)
 */
async function noRoom(error) {
    if (!error) return false;
    if (error.name === 'QuotaExceededError' || error.name === 'NS_ERROR_DOM_QUOTA_REACHED') return true;
    if (error.name !== 'AbortError' && error.name !== 'UnknownError') return false;
    try {
        const { usage, quota } = await navigator.storage.estimate();
        return quota - usage < PHOTO_MAX_BYTES;
    } catch (unknown) {
        return false;
    }
}

/**
 * Ce qu'il faut dire quand quelque chose n'a pas pu etre garde sur l'appareil: « what » (une phrase sans point), puis
 * la raison quand elle est connue. « otherwise »: la fin de la phrase quand elle ne l'est pas.
 */
export async function notKept(what, error, otherwise = '.') {
    if (error && error.code === 'depart') return what + ' : le compte de cette page y a été déconnecté. Reconnectez-vous, puis recommencez.';
    if (await noRoom(error)) return what + ' : il n\'y a plus assez de place. Libérez de la place sur l\'appareil, puis recommencez.';
    return what + otherwise;
}

// Ce que l'appareil est seul a avoir: a dire avant de l'effacer, ou apres quand aucun avertissement n'a pu etre donne
// avant.

const plural = (count, one, many) => count + ' ' + (count > 1 ? many : one);

/** Une phrase pour ce qui n'est pas enregistre sur le serveur; vide s'il n'y a rien. */
function stakeText(gestures, receipts, tags) {
    const parts = [];
    if (gestures.length > 0) parts.push(plural(gestures.length, 'action faite sans réseau dans Courses', 'actions faites sans réseau dans Courses'));
    if (receipts.length > 0) parts.push(plural(receipts.length, 'photo de ticket', 'photos de ticket'));
    if (tags.length > 0) parts.push(plural(tags.length, 'photo d\'étiquette', 'photos d\'étiquette'));
    if (parts.length === 0) return '';
    const refused = [...receipts, ...tags].filter((photo) => photo.refused).length;
    const last = parts.pop();
    return (parts.length > 0 ? parts.join(', ') + ' et ' : '') + last + (refused > 0 ? ' (dont ' + plural(refused, 'photo refusée par le serveur', 'photos refusées par le serveur') + ')' : '');
}

/**
 * Tout ce que cet appareil garde et que le serveur n'a pas, photos refusees comprises: une phrase, vide s'il n'y a
 * rien.
 */
export async function atStake() {
    const database = await db();
    return stakeText(await database.getAll('gestes'), await database.getAll('photos'), await database.getAll('etiquettes'));
}

/** Ajoute un geste a la fin de la file. Rend le geste, avec son numero d'ordre (seq). */
export async function enqueue(gesture) {
    // Un autre compte vient de se connecter: l'appareil est d'abord vide de ce qui etait au precedent.
    await settleAccount();
    refuseDeparted();
    const database = await db();
    const entry = { id: newId(), at: new Date().toISOString(), account: currentAccount(), ...gesture };
    // L'ecran peut encore designer par son identifiant provisoire ce que le serveur a deja cree.
    mapAction(entry, (await database.get('meta', 'ids')) || {});
    const key = await database.add('gestes', entry);
    publishCount();
    return { ...entry, seq: key };
}

/** Les gestes en attente, dans l'ordre ou ils ont ete faits (pour une liste, ou pour toutes). */
export async function pending(list = null) {
    const database = await db();
    const all = list === null ? await database.getAll('gestes') : await database.getAllFromIndex('gestes', 'list', list);
    return all.sort((a, b) => a.seq - b.seq);
}

/** Ce qui attend l'envoi: tout (actions et photos de ticket), ou les actions d'une liste. */
export async function count(list = null) {
    const database = await db();
    if (list !== null) return database.countFromIndex('gestes', 'list', list);
    return (await database.count('gestes')) + (await database.getAll('photos')).filter((photo) => !photo.refused).length + (await waitingLabels(database));
}

/** Retire les gestes que le serveur a appliques (ou refuses): leurs identifiants. */
export async function remove(ids) {
    const wanted = new Set(ids);
    const database = await db();
    const transaction = database.transaction('gestes', 'readwrite');
    let cursor = await transaction.store.openCursor();
    while (cursor) {
        if (wanted.has(cursor.value.id)) await cursor.delete();
        cursor = await cursor.continue();
    }
    await transaction.done;
    publishCount();
}

/** Les listes qui ont des actions en attente (identifiants). */
export async function lists() {
    return [...new Set((await (await db()).getAll('gestes')).map((gesture) => gesture.list).filter(Boolean))];
}

/**
 * Remplace les identifiants fabriques hors ligne (ligne, liste, produit) par ceux que le serveur a donnes, dans les
 * actions restantes et dans les copies des listes gardees ici.
 */
export async function rename(map) {
    if (!map || Object.keys(map).length === 0 || departed()) return;
    const database = await db();
    // Gardees: une action faite ensuite depuis un ecran qui montre encore le provisoire suivra (enqueue, applyIds).
    const known = { ...((await database.get('meta', 'ids')) || {}), ...map };
    const names = Object.keys(known);
    await database.put('meta', Object.fromEntries(names.slice(Math.max(0, names.length - IDS_KEPT)).map((name) => [name, known[name]])), 'ids');
    await mapQueue(database, map);
    // Une liste creee sans reseau: sa copie et « la liste en cours » passent sous son vrai identifiant.
    const current = await database.get('meta', 'courante');
    for (const [from, to] of Object.entries(map)) {
        for (const prefix of ['state:', 'notes:']) {
            const kept = await database.get('meta', prefix + from);
            if (kept === undefined) continue;
            if (prefix === 'state:' && kept && kept.state && kept.state.list) kept.state.list.id = to;
            await database.put('meta', kept, prefix + to);
            await database.delete('meta', prefix + from);
        }
        if (current === from) await database.put('meta', to, 'courante');
    }
}

/** Identifiants provisoires connus => identifiants reels. */
export async function knownIds() {
    return (await (await db()).get('meta', 'ids')) || {};
}

/** Remplace dans une action les identifiants provisoires connus. Vrai si elle a change. */
function mapAction(action, map) {
    let changed = false;
    for (const name of ['item', 'list', 'target', 'product', 'article', 'with']) {
        if (action[name] && map[action[name]]) {
            action[name] = map[action[name]];
            changed = true;
        }
    }
    // La fiche d'un article cree sans reseau: « p » + identifiant provisoire.
    for (const name of ['key', 'target']) {
        const value = action[name];
        if (typeof value === 'string' && value[0] === 'p' && map[value.slice(1)]) {
            action[name] = 'p' + map[value.slice(1)];
            changed = true;
        }
    }
    return changed;
}

async function mapQueue(database, map) {
    const transaction = database.transaction('gestes', 'readwrite');
    let cursor = await transaction.store.openCursor();
    while (cursor) {
        const action = cursor.value;
        if (mapAction(action, map)) await cursor.update(action);
        cursor = await cursor.continue();
    }
    await transaction.done;
}

/**
 * Avant chaque envoi: les actions gardees depuis le dernier remplacement (autre onglet, ecran pas encore au courant)
 * passent sous les vrais identifiants. Rend les correspondances connues.
 */
export async function applyIds() {
    const database = await db();
    const known = (await database.get('meta', 'ids')) || {};
    if (Object.keys(known).length > 0) await mapQueue(database, known);
    return known;
}

/** Retire de la file ce qu'un autre compte y a garde (identifiants d'actions et de photos). */
export async function removeForeign(account) {
    if (!account) return 0;
    const database = await db();
    const gone = { gestes: [], photos: [], etiquettes: [] };
    for (const store of Object.keys(gone)) {
        const transaction = database.transaction(store, 'readwrite');
        let cursor = await transaction.store.openCursor();
        while (cursor) {
            if (cursor.value.account && cursor.value.account !== account) {
                gone[store].push(cursor.value);
                await cursor.delete();
            }
            cursor = await cursor.continue();
        }
        await transaction.done;
    }
    const removed = gone.gestes.length + gone.photos.length + gone.etiquettes.length;
    if (removed > 0) {
        noteLost(stakeText(gone.gestes, gone.photos, gone.etiquettes));
        await publishCount();
    }
    return removed;
}

/** Toutes les actions en attente d'un genre (op), dans l'ordre: pour montrer « en attente d'envoi » sur un ecran. */
export async function pendingOf(...ops) {
    return (await pending()).filter((action) => ops.includes(action.op));
}

// Photos de ticket prises sans reseau: gardees ici jusqu'a leur envoi, puis retirees. Jamais de copie apres.

/**
 * Garde une photo. Rend sa fiche (sans le fichier). Un fichier que le serveur refuserait pour son poids n'est pas
 * garde: l'erreur porte code « trop-lourd » (il bloquerait l'envoi des photos suivantes).
 *
 * @param choices identifiants choisis sur « Importer un ticket »: { bankAccount (compte qui a paye), profile (profil
 * d'import), asSent (image a garder telle quelle) }
 */
export async function addPhoto(file, choices = {}) {
    if ((file.size || 0) > PHOTO_MAX_BYTES) {
        const error = new Error('Fichier trop lourd');
        error.code = 'trop-lourd';
        throw error;
    }
    await settleAccount();
    refuseDeparted();
    const entry = { id: newId(), at: new Date().toISOString(), account: currentAccount(), name: file.name || 'ticket.jpg', type: file.type || 'image/jpeg', size: file.size || 0, bankAccount: choices.bankAccount || '', profile: choices.profile || '', asSent: Boolean(choices.asSent), blob: file };
    await (await db()).add('photos', entry);
    publishCount();
    return { id: entry.id, at: entry.at, name: entry.name, size: entry.size };
}

/** Les photos en attente, la plus ancienne d'abord (avec leur fichier). */
export async function photos() {
    return (await (await db()).getAll('photos')).sort((a, b) => (a.at < b.at ? -1 : 1));
}

export async function removePhoto(id) {
    await (await db()).delete('photos', id);
    publishCount();
}

/**
 * Le serveur ne veut pas de cette photo (trop lourde pour lui, illisible): elle n'est plus envoyee, mais elle reste
 * sur l'appareil, montree avec la raison sur l'ecran « Hors ligne », jusqu'a ce que l'utilisateur la retire.
 */
export async function refusePhoto(id, message) {
    const database = await db();
    const photo = await database.get('photos', id);
    if (!photo) return;
    await database.put('photos', { ...photo, refused: message || 'Le serveur a refusé cette photo.' });
    await publishCount();
}

// Etiquettes de rayon photographiees sans reseau: gardees ici jusqu'a leur lecture par le serveur, puis retirees.

const waitingLabels = async (database) => (await database.getAll('etiquettes')).filter((label) => !label.refused).length;

/**
 * Garde la photo d'une etiquette, avec l'article, le magasin et l'heure de la prise de vue: { at, product, store,
 * label, storeName }.
 */
export async function addLabel(blob, { at, product, store, label, storeName }) {
    await settleAccount();
    refuseDeparted();
    const database = await db();
    // L'ecran peut encore designer par son identifiant provisoire un article que le serveur a deja cree.
    const known = (await database.get('meta', 'ids')) || {};
    const entry = { id: newId(), at, account: currentAccount(), product: known[product] || product, store, label: label || '', storeName: storeName || '', size: blob.size || 0, blob };
    await database.add('etiquettes', entry);
    publishCount();
    return entry.id;
}

/** Les etiquettes en attente, la plus ancienne d'abord (avec leur photo). */
export async function labels() {
    return (await (await db()).getAll('etiquettes')).sort((a, b) => (a.at < b.at ? -1 : 1));
}

export async function removeLabel(id) {
    await (await db()).delete('etiquettes', id);
    publishCount();
}

/**
 * Le serveur n'a pas pu lire cette etiquette: elle reste ici avec la raison (message vide: elle attend de nouveau
 * l'envoi).
 */
export async function refuseLabel(id, message) {
    const database = await db();
    const label = await database.get('etiquettes', id);
    if (!label) return;
    await database.put('etiquettes', { ...label, refused: message || '' });
    await publishCount();
}

export async function setMeta(key, value) {
    if (departed()) return;
    await (await db()).put('meta', value, key);
}

export async function getMeta(key) {
    return (await db()).get('meta', key);
}

/**
 * Retire les copies des listes (« Vider cet appareil »). Les gestes en attente restent jusqu'a leur envoi, avec les
 * vrais identifiants de ce qu'ils visent (« ids »), et les refus que l'ecran de leur liste n'a pas encore dits
 * (« notes: »).
 */
export async function clearCopies() {
    const transaction = (await db()).transaction('meta', 'readwrite');
    for (const key of await transaction.store.getAllKeys()) {
        if (key !== 'ids' && !String(key).startsWith('notes:')) await transaction.store.delete(key);
    }
    await transaction.done;
}

/** Vide tout (deconnexion). */
export async function clear() {
    const database = await db();
    await database.clear('gestes');
    await database.clear('meta');
    await database.clear('photos');
    await database.clear('etiquettes');
    // Attendu: qui vide l'appareil retire ensuite les compteurs, sans qu'ils soient reecrits apres coup.
    await publishCount();
}
