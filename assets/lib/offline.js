import { openDB } from 'idb';

// File d'attente locale des gestes faits sans reseau sur la liste de courses (proposition A).
// Un geste = une ligne dans IndexedDB, avec un identifiant fabrique ici: le serveur s'en sert pour ne jamais
// appliquer deux fois le meme geste (rejeu apres une coupure en plein envoi).
//
// Forme d'un geste: { id, list, at, op, item?, tempId?, key?, label?, quantity?, unit?, article?, checked? }
//   op: 'check' | 'qty' | 'unit' | 'remove' | 'add' | 'article' (voir la demande 003 a l'agent principal).

const NAME = 'courses-hors-ligne';
let opened = null;

function db() {
    if (!opened) {
        opened = openDB(NAME, 1, {
            upgrade(database) {
                const gestures = database.createObjectStore('gestes', { keyPath: 'seq', autoIncrement: true });
                gestures.createIndex('list', 'list');
                database.createObjectStore('meta');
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

/** Ajoute un geste a la fin de la file. Rend le geste, avec son numero d'ordre (seq). */
export async function enqueue(gesture) {
    const entry = { id: newId(), at: new Date().toISOString(), ...gesture };
    const key = await (await db()).add('gestes', entry);
    return { ...entry, seq: key };
}

/** Les gestes en attente, dans l'ordre ou ils ont ete faits (pour une liste, ou pour toutes). */
export async function pending(list = null) {
    const database = await db();
    const all = list === null ? await database.getAll('gestes') : await database.getAllFromIndex('gestes', 'list', list);
    return all.sort((a, b) => a.seq - b.seq);
}

export async function count(list = null) {
    const database = await db();
    return list === null ? database.count('gestes') : database.countFromIndex('gestes', 'list', list);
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
}

/** Remplace un identifiant de ligne fabrique hors ligne (tempId) par celui que le serveur a donne, dans les gestes restants. */
export async function rename(map) {
    const database = await db();
    const transaction = database.transaction('gestes', 'readwrite');
    let cursor = await transaction.store.openCursor();
    while (cursor) {
        const gesture = cursor.value;
        if (gesture.item && map[gesture.item]) {
            gesture.item = map[gesture.item];
            await cursor.update(gesture);
        }
        cursor = await cursor.continue();
    }
    await transaction.done;
}

export async function setMeta(key, value) {
    await (await db()).put('meta', value, key);
}

export async function getMeta(key) {
    return (await db()).get('meta', key);
}

/** Vide tout (deconnexion). */
export async function clear() {
    const database = await db();
    await database.clear('gestes');
    await database.clear('meta');
}
