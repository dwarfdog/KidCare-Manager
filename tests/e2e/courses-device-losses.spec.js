const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { openGate } = require('./support/gate');

// Ce que l'appareil est seul a garder (actions, photos de ticket et d'etiquette, refusees comprises) et les moments ou
// il peut disparaitre: deconnexion, changement de compte, suppression du compte, « Vider cet appareil », place
// manquante, onglet reste ouvert. Aussi: la liste relue au retour au premier plan, et la prise en main de la page par
// le service worker. Le navigateur passe par une « porte » (support/gate.js). Rien n'appelle Claude.
const PORT = Number(process.env.E2E_PORT || 8091);
const SERVER = 'http://127.0.0.1:' + PORT;
const PHONE = { width: 360, height: 800 };
const project = path.join(__dirname, '..', '..');
// Les deux comptes de la preparation (tests/Fixtures/prepare_offline_review_e2e.php).
const FIRST = ['e2e-parent', 'e2e-password'];
const SECOND = ['e2e-voisin', 'e2e-password-voisin'];
let gate;
let context;
let page;

test.describe.configure({ timeout: 120_000 });
test.use({ actionTimeout: 15_000 });

test.beforeAll(async () => {
    test.setTimeout(240_000);
    const made = spawnSync('php', [path.join(__dirname, '..', 'Fixtures', 'prepare_offline_review_e2e.php')], { cwd: project, env: process.env, encoding: 'utf8' });
    if (made.status !== 0) throw new Error('Preparation impossible:\n' + made.stdout + '\n' + made.stderr);
    gate = await openGate(PORT + 100, PORT);
});
test.afterAll(async () => { await gate.stop(); });
test.beforeEach(async ({ browser }) => {
    gate.release();
    gate.open();
    context = await browser.newContext({ viewport: PHONE });
    page = await context.newPage();
});
test.afterEach(async () => { await context.close(); });

async function signIn(who = FIRST, where = page) {
    await where.goto(gate.url + '/login');
    await where.getByLabel('Identifiant').fill(who[0]);
    await where.getByLabel('Mot de passe').fill(who[1]);
    await where.getByRole('button', { name: 'Se connecter' }).click();
    await expect(where).not.toHaveURL(/\/login/);
}

const controlled = (where = page) => where.waitForFunction(() => navigator.serviceWorker.controller !== null, null, { timeout: 30_000 });
const list = (where = page) => where.locator('aside[aria-label="Ma liste"]');
const config = async (where = page) => JSON.parse(await where.locator('#course-shop-config').textContent());

// Ce que l'appareil garde: nombre de lignes de chaque magasin de la base locale.
const device = (where = page) => where.evaluate(() => new Promise((resolve) => {
    const open = window.indexedDB.open('courses-hors-ligne');
    open.onsuccess = () => {
        const db = open.result;
        const out = {};
        const tx = db.transaction(['gestes', 'photos', 'etiquettes']);
        for (const name of ['gestes', 'photos', 'etiquettes']) tx.objectStore(name).count().onsuccess = (event) => { out[name] = event.target.result; };
        tx.oncomplete = () => { db.close(); resolve(out); };
    };
}));
const NOTHING = { gestes: 0, photos: 0, etiquettes: 0 };
const REFUSED = { gestes: 0, photos: 1, etiquettes: 1 };

// Le dernier magasin d'un prix vu en rayon, note hors de la base locale.
const shelfStore = (id = null) => page.evaluate((value) => {
    if (value) window.localStorage.setItem('courses-shelf-store', value);
    return window.localStorage.getItem('courses-shelf-store');
}, id);

// Une photo de ticket et une photo d'etiquette que le serveur a refusees: elles ne partiront plus, l'appareil est seul
// a les avoir.
async function keepRefused(where = page) {
    await where.goto(gate.url + '/courses');
    await where.waitForFunction(() => window.courseShopSync !== undefined);
    await expect.poll(() => where.evaluate(async () => (await window.indexedDB.databases()).some((one) => one.name === 'courses-hors-ligne'))).toBe(true);
    await where.evaluate(() => new Promise((resolve, reject) => {
        const account = document.querySelector('[data-pwa-account-value]').dataset.pwaAccountValue;
        const open = window.indexedDB.open('courses-hors-ligne');
        open.onsuccess = () => {
            const db = open.result;
            const tx = db.transaction(['photos', 'etiquettes'], 'readwrite');
            const row = { at: new Date().toISOString(), account, size: 4, blob: new Blob(['test']) };
            tx.objectStore('photos').add({ ...row, id: 'photo-refusee', name: 'ticket.jpg', type: 'image/jpeg', refused: 'Trop lourde pour le serveur.' });
            tx.objectStore('etiquettes').add({ ...row, id: 'etiquette-refusee', product: 'x', store: 'y', label: 'Farine', refused: 'Langue absente.' });
            tx.oncomplete = () => { db.close(); resolve(); };
            tx.onerror = () => reject(tx.error);
        };
    }));
    expect(await device(where)).toEqual(REFUSED);
}

// Une photo de ticket et une photo d'etiquette pas encore envoyees, que le serveur ne pourra pas prendre: une image
// illisible, et un article qui n'existe pas. Rend la raison gardee avec chacune.
const kept = (fill) => page.evaluate((write) => new Promise((resolve, reject) => {
    const account = document.querySelector('[data-pwa-account-value]').dataset.pwaAccountValue;
    const open = window.indexedDB.open('courses-hors-ligne');
    open.onsuccess = () => {
        const db = open.result;
        const tx = db.transaction(['photos', 'etiquettes'], 'readwrite');
        const out = {};
        if (write) {
            const row = { at: new Date().toISOString(), account, size: 4, blob: new Blob(['test']) };
            tx.objectStore('photos').add({ ...row, id: 'photo-illisible', name: 'ticket.zip', type: 'application/zip', blob: new Blob([new Uint8Array([80, 75, 3, 4, 0, 0, 0, 0])]) });
            tx.objectStore('etiquettes').add({ ...row, id: 'etiquette-sans-article', product: '01ARZ3NDEKTSV4RRFFQ69G5FAV', store: '01ARZ3NDEKTSV4RRFFQ69G5FAV', label: 'Farine' });
        }
        for (const name of ['photos', 'etiquettes']) tx.objectStore(name).getAll().onsuccess = (event) => { out[name] = event.target.result.map((one) => one.refused || ''); };
        tx.oncomplete = () => { db.close(); resolve(out); };
        tx.onerror = () => reject(tx.error);
    };
}), fill);

// Un changement fait par un autre appareil: droit sur le serveur, sans passer par la page.
async function addElsewhere(label) {
    const { token, urls } = await config();
    const made = await page.request.post(SERVER + urls.add, { headers: { 'X-CSRF-Token': token, 'X-Requested-With': 'XMLHttpRequest' }, data: { label } });
    expect(made.ok()).toBeTruthy();
}

async function openList() {
    await page.goto(gate.url + '/courses');
    if (await page.locator('#course-free-item').count() === 0) {
        await addElsewhere('Base');
        await page.goto(gate.url + '/courses');
    }
    await expect(page.locator('#course-free-item')).toBeAttached();
}

test('deconnexion: les photos de ticket et d\'etiquette refusees par le serveur sont annoncees avant d\'etre perdues', async () => {
    await signIn();
    await keepRefused();
    await shelfStore('01ARZ3NDEKTSV4RRFFQ69G5FAV');
    const messages = [];
    page.once('dialog', (dialog) => { messages.push(dialog.message()); return dialog.dismiss(); });
    const leave = () => page.locator('a[href*="/logout"]').first().evaluate((element) => element.click());
    await leave();
    await expect.poll(() => messages.length).toBe(1);
    expect(messages[0]).toContain('1 photo de ticket et 1 photo d\'étiquette');
    expect(messages[0]).toContain('dont 2 photos refusées par le serveur');
    // Renoncer ne perd rien et laisse la session ouverte.
    expect(await device()).toEqual(REFUSED);
    await page.goto(gate.url + '/account');
    await expect(page).toHaveURL(/\/account$/);
    page.once('dialog', (dialog) => dialog.accept());
    await leave();
    await expect(page.getByRole('link', { name: 'Se connecter' }).or(page.getByRole('button', { name: 'Se connecter' })).first()).toBeVisible();
    expect(await device()).toEqual(NOTHING);
    // Des reglages d'affichage, au plus: aucune cle qui porte une donnee du compte.
    expect(await page.evaluate(() => Object.keys(window.localStorage).filter((name) => !['app-theme', 'courses-keep-screen', 'courses-blocs', 'courses-catalogue-au-detail', 'courses.rapprochements.aide', 'pwa-install-later', 'pwa-account', 'maisonnee-depart'].includes(name)))).toEqual([]);
});

test('photos que le serveur refuse a l\'envoi: elles restent sur l\'appareil, avec la raison', async () => {
    await signIn();
    await page.goto(gate.url + '/courses');
    await page.waitForFunction(() => window.courseShopSync !== undefined);
    await expect.poll(() => page.evaluate(async () => (await window.indexedDB.databases()).some((one) => one.name === 'courses-hors-ligne'))).toBe(true);
    await kept(true);
    await page.reload();
    await expect.poll(async () => Object.values(await kept(false)).flat().filter((reason) => reason !== '').length, { timeout: 30_000 }).toBe(2);
    const reasons = await kept(false);
    expect(reasons.photos[0]).toContain('Refusée par le serveur : ');
    expect(reasons.etiquettes[0]).toContain('Cet article n\'existe plus');
    await page.goto(gate.url + '/offline');
    await expect(page.locator('main')).toContainText('Cet article n\'existe plus');
});

test('autre compte sur le meme appareil: ce qui est efface du compte precedent est dit, jusqu\'a ce que ce soit lu', async () => {
    await signIn();
    await keepRefused();
    await shelfStore('01ARZ3NDEKTSV4RRFFQ69G5FAV');
    await context.clearCookies();
    await signIn(SECOND);
    const notice = page.locator('.swal2-popup');
    await expect(notice).toContainText('1 photo de ticket et 1 photo d\'étiquette', { timeout: 20_000 });
    await expect(notice).toContainText('compte connecté avant');
    expect(await shelfStore()).toBeNull();
    expect(await device()).toEqual(NOTHING);
    // Page rechargee sans l'avoir lu: le message revient.
    await page.reload();
    await expect(notice).toContainText('1 photo de ticket');
    await notice.getByRole('button', { name: 'J\'ai compris' }).click();
    await expect(notice).toBeHidden();
    await page.reload();
    await page.waitForTimeout(3000);
    await expect(notice).toHaveCount(0);
});

test('« Vider cet appareil » garde les refus pas encore lus et les identifiants que l\'envoi attend', async () => {
    await signIn();
    await keepRefused();
    const meta = (write) => page.evaluate((fill) => new Promise((resolve) => {
        const open = window.indexedDB.open('courses-hors-ligne');
        open.onsuccess = () => {
            const db = open.result;
            const tx = db.transaction('meta', 'readwrite');
            const store = tx.objectStore('meta');
            if (fill) {
                store.put({ 'tmp-a': 'vrai-a' }, 'ids');
                store.put([{ reason: 'x', message: 'Refus pas encore lu' }], 'notes:une-liste');
                store.put({ version: 1, state: {} }, 'state:une-liste');
            }
            let keys = [];
            store.getAllKeys().onsuccess = (event) => { keys = event.target.result; };
            tx.oncomplete = () => { db.close(); resolve(keys); };
        };
    }), write);
    await page.goto(gate.url + '/offline');
    await controlled();
    await meta(true);
    await shelfStore('01ARZ3NDEKTSV4RRFFQ69G5FAV');
    page.once('dialog', (dialog) => dialog.accept());
    await page.getByRole('button', { name: 'Vider cet appareil' }).click();
    await expect(page.locator('[data-offline-page-target="note"]')).toContainText('Appareil vidé', { timeout: 20_000 });
    expect(await shelfStore()).toBeNull();
    const keys = await meta(false);
    expect(keys).toContain('ids');
    expect(keys).toContain('notes:une-liste');
    expect(keys).not.toContain('state:une-liste');
    expect(await device()).toEqual(REFUSED);
});

test('la liste est relue quand la page revient au premier plan, sans serie de demandes', async () => {
    await signIn();
    await openList();
    await controlled();
    let asked = 0;
    page.on('request', (request) => { if (/\/courses\/shop\/lists\/[^/]+\/state$/.test(request.url())) asked += 1; });
    // Le navigateur de test ne garde pas de page en memoire: son retour est joue par l'evenement qu'il enverrait.
    const back = () => page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true })));
    const front = (state) => page.evaluate((value) => {
        Object.defineProperty(document, 'visibilityState', { value, configurable: true });
        document.dispatchEvent(new Event('visibilitychange'));
    }, state);
    await addElsewhere('Ajouté ailleurs');
    for (let turn = 0; turn < 5; turn += 1) {
        await front('hidden');
        await front('visible');
        await back();
    }
    await expect(list()).toContainText('Ajouté ailleurs', { timeout: 20_000 });
    expect(asked).toBe(1);
    // Juste apres une relecture: la suivante attend la fin du delai, et une seule part.
    await addElsewhere('Ajouté ensuite');
    await back();
    await front('visible');
    await page.waitForTimeout(5000);
    expect(asked).toBe(1);
    await expect(list()).toContainText('Ajouté ensuite', { timeout: 15_000 });
    expect(asked).toBe(2);
    // Page masquee pendant le delai: rien n'est demande.
    await back();
    await front('hidden');
    await page.waitForTimeout(17_000);
    expect(asked).toBe(2);
    // Revenue longtemps apres: tout de suite.
    await addElsewhere('Ajouté enfin');
    await front('visible');
    await expect(list()).toContainText('Ajouté enfin', { timeout: 8000 });
});

test('place manquante: la synchronisation et une photo pas gardee le disent, sans se dire en cours', async () => {
    test.setTimeout(240_000);
    await signIn();
    await page.goto(gate.url + '/offline');
    await controlled();
    const cdp = await context.newCDPSession(page);
    await cdp.send('Storage.overrideQuotaForOrigin', { origin: gate.url, quotaSize: 3 * 1024 * 1024 });
    const title = page.locator('[data-offline-page-target="stateTitle"]');
    const reason = page.locator('[data-offline-page-target="stateText"]');
    await page.getByRole('button', { name: 'Synchroniser maintenant' }).click();
    await expect(reason).toContainText('plus assez de place', { timeout: 120_000 });
    await expect(title).toContainText('Synchronisation arrêtée');
    await page.reload();
    await expect(reason).toContainText('plus assez de place');
    await expect(title).toContainText('Synchronisation arrêtée');
    await expect(title).not.toContainText('en cours');
    await page.locator('[data-offline-page-target="photoInput"]').setInputFiles({ name: 'grande.jpg', mimeType: 'image/jpeg', buffer: Buffer.alloc(8 * 1024 * 1024, 7) });
    await expect(page.locator('[data-offline-page-target="photoStatus"]')).toContainText('plus assez de place');
    // Un fichier de l'application qui ne tient plus sur l'appareil s'affiche quand meme.
    await page.goto(gate.url + '/courses');
    await expect(page.locator('#course-shop-config')).toBeAttached();
    await page.waitForFunction(() => window.courseShopSync !== undefined);
    // La place revient: « Synchroniser maintenant » reprend.
    await cdp.send('Storage.overrideQuotaForOrigin', { origin: gate.url });
    await page.goto(gate.url + '/offline');
    await page.getByRole('button', { name: 'Synchroniser maintenant' }).click();
    await expect(title).toHaveText('Synchronisation complète', { timeout: 150_000 });
});

test('fichier partage que l\'appareil n\'a pas pu garder: l\'ecran d\'envoi le dit', async () => {
    await signIn();
    await page.goto(gate.url + '/courses/upload?partage=perdu');
    await expect(page.locator('[data-course-receipt-capture-target="status"]')).toContainText('n\'a pas pu être repris', { timeout: 15_000 });
});

test('onglet reste ouvert pendant une deconnexion: le meme compte reconnecte, il garde de nouveau les gestes', async () => {
    await signIn();
    await openList();
    await controlled();
    const other = await context.newPage();
    await other.goto(gate.url + '/account');
    await other.locator('a[href*="/logout"]').first().evaluate((element) => element.click());
    await expect(other.getByRole('link', { name: 'Se connecter' }).or(other.getByRole('button', { name: 'Se connecter' })).first()).toBeVisible();
    await expect.poll(() => page.evaluate(() => document.documentElement.dataset.quitte)).toBe('1');
    // Tant que le compte n'est pas reconnecte, le geste est refuse et la raison dite.
    gate.close();
    await expect(page.locator('.app-network')).toContainText('Hors ligne', { timeout: 60_000 });
    const add = async (label) => {
        const field = page.locator('#course-free-item');
        if (!(await field.isVisible())) await page.getByRole('button', { name: /^Ma liste/ }).click();
        await field.fill(label);
        await field.press('Enter');
    };
    await add('Refusé');
    await expect(page.locator('body')).toContainText('le compte de cette page y a été déconnecté');
    expect((await device()).gestes).toBe(0);
    gate.open();
    await signIn(FIRST, other);
    await expect.poll(() => page.evaluate(() => document.documentElement.dataset.quitte === undefined)).toBe(true);
    await expect(page.locator('.app-network')).not.toContainText('Hors ligne', { timeout: 60_000 });
    gate.close();
    await expect(page.locator('.app-network')).toContainText('Hors ligne', { timeout: 60_000 });
    await add('Gardé après le retour');
    await expect(list()).toContainText('Gardé après le retour');
    expect((await device()).gestes).toBe(1);
    gate.open();
    await expect.poll(async () => (await device()).gestes, { timeout: 60_000 }).toBe(0);
});

test('« Conflits »: un nom d\'un seul mot tres long ne sort pas de l\'ecran (360 px)', async () => {
    await signIn();
    await openList();
    const { token } = await config();
    const word = 'Pate' + 'complete'.repeat(24);
    const sent = await page.request.post(SERVER + '/courses/shop/replay', { headers: { 'X-CSRF-Token': token, 'X-Requested-With': 'XMLHttpRequest' }, data: { actions: [{ id: 'mot-long', at: new Date().toISOString(), op: 'product.edit', target: '01HZZZZZZZZZZZZZZZZZZZZZZZ', fields: { name: word }, base: { name: word }, label: word }] } });
    expect(sent.ok()).toBeTruthy();
    await page.goto(gate.url + '/courses/conflicts');
    await expect(page.locator('[data-conflict]').first()).toContainText(word);
    expect(await page.evaluate(() => [...document.querySelectorAll('[data-conflict] *')].every((element) => element.scrollWidth <= element.clientWidth + 1 || getComputedStyle(element).display === 'inline'))).toBe(true);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
});

test('premiere visite: une page demandee pendant l\'installation du service worker est prise en main quand meme', async () => {
    // Le fichier du service worker attend a la porte; la page suivante est demandee avant qu'il soit en service.
    gate.hold((request) => request.url.startsWith('/sw.js'));
    await signIn();
    let letGo;
    const held = new Promise((resolve) => { letGo = resolve; });
    let asked;
    const requested = new Promise((resolve) => { asked = resolve; });
    await page.route((url) => url.pathname === '/courses', async (route) => {
        asked();
        await held;
        await route.continue();
    });
    const arriving = page.goto(gate.url + '/courses');
    await requested;
    gate.release();
    // Le service worker est en service avant que la page n'arrive.
    const watcher = await context.newPage();
    await watcher.goto(gate.url + '/icons/icon-192.png').catch(() => null);
    await watcher.evaluate(async () => { await navigator.serviceWorker.ready; });
    letGo();
    await arriving;
    await page.waitForFunction(() => navigator.serviceWorker.controller !== null, null, { timeout: 20_000 });
});

test('lecture de fond coupee par un incident d\'un instant: elle reprend d\'elle-meme, sans attendre le passage suivant', async () => {
    test.setTimeout(300_000);
    let cut = false;
    gate.cut((request) => {
        const mine = request.headers['x-maisonnee-copie'] === '1' && !request.url.startsWith('/courses');
        cut = cut || mine;
        return mine;
    });
    await signIn();
    await page.goto(gate.url + '/courses');
    await controlled();
    const state = () => page.evaluate(() => new Promise((resolve) => {
        const channel = new MessageChannel();
        channel.port1.onmessage = (event) => resolve(event.data.status || {});
        navigator.serviceWorker.controller.postMessage({ type: 'etat' }, [channel.port2]);
        setTimeout(() => resolve({}), 10_000);
    }));
    await expect.poll(async () => (await state()).error, { timeout: 90_000 }).toBe('reseau');
    expect(cut).toBe(true);
    // Le delai entre deux passages est de cinq minutes: la reprise vient bien avant.
    await expect.poll(async () => { const now = await state(); return Boolean(now.last && !now.run); }, { timeout: 200_000, intervals: [1000] }).toBe(true);
});

// En dernier: le compte disparait.
test('suppression du compte: l\'appareil n\'est vide qu\'une fois la suppression confirmee par le serveur', async () => {
    await signIn(SECOND);
    await keepRefused();
    await page.goto(gate.url + '/account');
    await controlled();
    const messages = [];
    page.on('dialog', (dialog) => { messages.push(dialog.message()); return dialog.accept(); });
    const form = page.locator('form[data-pwa-purge]');
    const note = form.locator('[data-pwa-purge-message]');
    await page.getByText('Afficher la suppression du compte').click();
    const send = async (password) => {
        await form.locator('input[type="password"]').fill(password);
        await form.getByRole('button', { name: 'Supprimer le compte' }).click();
        await page.locator('.swal2-confirm').click();
    };
    const pages = () => page.evaluate(async () => (await (await caches.open('maisonnee-pages-v2')).keys()).length);
    await expect.poll(pages).toBeGreaterThan(0);
    // Mot de passe refuse: rien n'est efface, et ce qui serait perdu a ete dit.
    await send('pas-le-bon');
    await expect(note).toContainText('Mot de passe actuel incorrect.');
    expect(messages).toHaveLength(1);
    expect(messages[0]).toContain('1 photo de ticket et 1 photo d\'étiquette');
    expect(await device()).toEqual(REFUSED);
    expect(await pages()).toBeGreaterThan(0);
    // Serveur muet: rien n'est efface non plus.
    await page.route('**/account/delete', (route) => route.abort());
    await send(SECOND[1]);
    await expect(note).toContainText('rien n\'a été effacé de cet appareil');
    expect(await device()).toEqual(REFUSED);
    await page.unroute('**/account/delete');
    await send(SECOND[1]);
    await expect(page).toHaveURL(gate.url + '/', { timeout: 30_000 });
    await expect(page.locator('body')).toContainText('Votre compte a été supprimé.');
    expect(await device()).toEqual(NOTHING);
    expect(await pages()).toBe(0);
});
