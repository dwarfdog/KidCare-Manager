const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { openGate } = require('./support/gate');

// Courses utilisable sans reseau: une file d'attente sur l'appareil (assets/lib/offline.js), un envoi
// (assets/lib/courses_sync.js vers POST /courses/shop/replay), fusion champ par champ et ecran « Conflits ». Le
// navigateur passe par une « porte » (support/gate.js) fermee par les tests: le telephone se croit en ligne, le serveur
// local est injoignable. Les changements « faits ailleurs pendant ce temps » vont droit au serveur. Parcours a 360 px
// (telephone) et a 1920 px (ordinateur). Rien n'appelle Claude.
const PORT = Number(process.env.E2E_PORT || 8091);
const SERVER = 'http://127.0.0.1:' + PORT;
const PHONE = { width: 360, height: 800 };
const DESKTOP = { width: 1920, height: 1080 };
const project = path.join(__dirname, '..', '..');
let gate;
let context;
let page;
let token;

test.describe.configure({ mode: 'serial', timeout: 150_000 });
test.use({ actionTimeout: 15_000 });

const banner = () => page.locator('.app-network');
const list = () => page.locator('aside[aria-label="Ma liste"]');
const listId = () => page.evaluate(() => (window.courseShopSync ? window.courseShopSync.list : null));
const waiting = () => page.evaluate(() => Number(window.localStorage.getItem('courses-gestes-en-attente') || 0));
const noSideScroll = () => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth);
const ask = (type) => page.evaluate((kind) => new Promise((resolve) => {
    const channel = new MessageChannel();
    channel.port1.onmessage = (event) => resolve(event.data);
    navigator.serviceWorker.controller.postMessage({ type: kind }, [channel.port2]);
    setTimeout(() => resolve(null), 15000);
}), type);
// Ce que l'appareil garde dans sa file (actions) et dans son magasin de photos.
const device = () => page.evaluate(() => new Promise((resolve) => {
    const open = window.indexedDB.open('courses-hors-ligne');
    open.onerror = () => resolve({ actions: [], photos: 0, meta: 0 });
    open.onsuccess = () => {
        const db = open.result;
        if (!db.objectStoreNames.contains('gestes')) { db.close(); resolve({ actions: [], photos: 0, meta: 0 }); return; }
        const tx = db.transaction(['gestes', 'photos', 'meta']);
        const out = { actions: [], photos: 0, meta: 0 };
        tx.objectStore('gestes').getAll().onsuccess = (event) => { out.actions = event.target.result.map((row) => row.op); };
        tx.objectStore('photos').count().onsuccess = (event) => { out.photos = event.target.result; };
        tx.objectStore('meta').count().onsuccess = (event) => { out.meta = event.target.result; };
        tx.oncomplete = () => { db.close(); resolve(out); };
    };
}));
const config = async () => JSON.parse(await page.locator('#course-shop-config').textContent());
// Etat lu droit sur le serveur (sans passer par la porte).
const server = (url) => page.request.get(SERVER + url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
const elsewhere = (url, form) => page.request.post(SERVER + url, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, form: { _token: token, ...form } });
const catalogue = async () => {
    const html = await (await server('/courses/products')).text();
    const json = html.match(/<script[^>]*id="course-shop-config"[^>]*>([\s\S]*?)<\/script>/)[1];
    return JSON.parse(json).catalog.items;
};
const typeOf = async (name) => (await catalogue()).find((item) => item.name === name);

async function signIn() {
    await page.goto(gate.url + '/login');
    await page.getByLabel('Identifiant').fill('e2e-parent');
    await page.getByLabel('Mot de passe').fill('e2e-password');
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).toHaveURL(gate.url + '/');
}

// Lecture de fond terminee: les pages, les fiches et le formulaire « Nouvel article » sont sur l'appareil.
async function warmed() {
    await page.evaluate(async () => { await navigator.serviceWorker.ready; });
    await page.waitForFunction(() => navigator.serviceWorker.controller !== null);
    await expect.poll(async () => {
        const answer = await ask('etat');
        return Boolean(answer && answer.status && answer.status.last && !answer.status.run);
    }, { timeout: 140_000, intervals: [1000] }).toBe(true);
}

// La page est relue depuis sa copie, serveur injoignable.
async function offlineAt(url) {
    gate.close();
    await page.goto(gate.url + url);
    await expect(banner()).toContainText('Hors ligne', { timeout: 45_000 });
}

// Le serveur redevient joignable: tout part, dans l'ordre.
async function backOnline() {
    gate.open();
    await expect.poll(waiting, { timeout: 60_000, intervals: [500] }).toBe(0);
}

// Tout le catalogue a l'ecran (pas seulement les habituels), filtre par une recherche.
async function search(text) {
    await page.evaluate((q) => {
        const data = [...document.querySelectorAll('[x-data]')].map((element) => element._x_dataStack && element._x_dataStack[0]).find((data) => data && 'pendingCount' in data);
        data.family = 'all';
        data.sub = null;
        data.q = q;
    }, text);
}
const tile = (name) => page.locator('article[data-row-key]').filter({ has: page.locator('p', { hasText: new RegExp('^' + name + '$') }) }).first();
const showList = async () => {
    const toggle = page.getByRole('button', { name: /^Ma liste/ });
    if (await toggle.isVisible().catch(() => false)) await toggle.click();
};
const showProducts = async () => {
    const toggle = page.getByRole('button', { name: /^Catalogue/ });
    if (await toggle.isVisible().catch(() => false)) await toggle.click();
};

async function openCard(name) {
    await search(name);
    await tile(name).locator('a[data-card-url]').click();
    const card = page.locator('[data-course-card-target="body"]');
    await expect(card.getByRole('heading', { name, level: 2 })).toBeVisible();
    return card;
}

test.beforeAll(async ({ browser }) => {
    test.setTimeout(240_000);
    const made = spawnSync('php', [path.join(__dirname, '..', 'Fixtures', 'prepare_shop_e2e.php')], { cwd: project, env: process.env, encoding: 'utf8' });
    if (made.status !== 0) throw new Error('Preparation impossible:\n' + made.stdout + '\n' + made.stderr);
    gate = await openGate(PORT + 100, PORT);
    context = await browser.newContext({ viewport: PHONE });
    page = await context.newPage();
    await signIn();
    await page.goto(gate.url + '/courses');
    token = (await config()).token;
    await warmed();
});
test.afterAll(async () => {
    await context.close();
    await gate.stop();
});
test.beforeEach(async () => { gate.open(); });

for (const [label, viewport] of [['telephone 360 px', PHONE], ['ordinateur 1920 px', DESKTOP]]) {
    test('une liste est creee, nommee et remplie sans reseau, chiffree sur l\'appareil, puis envoyee (' + label + ')', async () => {
        await page.setViewportSize(viewport);
        const name = 'Marché ' + viewport.width;
        // La page est ouverte une fois en ligne: le releve des prix arrive sur l'appareil.
        await page.goto(gate.url + '/courses');
        await expect.poll(() => page.evaluate(() => Boolean([...document.querySelectorAll('[x-data]')].map((element) => element._x_dataStack && element._x_dataStack[0]).find((data) => data && 'pendingCount' in data).priceBook))).toBe(true);
        await offlineAt('/courses');

        await page.getByRole('button', { name: 'Listes de courses' }).click();
        await page.locator('[data-list-new]').click();
        const title = page.getByLabel('Nom de la liste');
        await expect(title).toHaveValue(/^Courses du /);
        expect(await listId()).toMatch(/^tmp-/);
        await title.fill(name);
        await title.press('Tab');

        // Un produit du catalogue: son prix vient du releve garde sur l'appareil.
        await showProducts();
        await search('Coquillettes');
        await tile('Coquillettes').getByRole('button', { name: 'Ajouter', exact: true }).click();
        await showList();
        const pasta = list().locator('li').filter({ has: page.getByRole('button', { name: 'Coquillettes', exact: true }) }).first();
        await pasta.getByRole('button', { name: 'Coquillettes', exact: true }).click();
        // (Au second passage, le prix vu en rayon du premier est devenu le moins cher: le releve a suivi.)
        await expect(pasta).toContainText(viewport.width === 360 ? '0,89 € l\'article' : '0,91 € l\'article');
        await expect(pasta).toContainText('Article le moins cher');
        await expect(pasta).not.toContainText('Prix affiché au retour du réseau');
        await page.locator('#course-free-item').fill('Pain ' + viewport.width);
        await page.locator('#course-free-item').press('Enter');
        await expect(list()).toContainText('Pain ' + viewport.width);
        await expect(banner()).toContainText('4 actions en attente d\'envoi');
        await expect(banner()).toContainText('recalculés sur cet appareil');
        expect(await noSideScroll()).toBe(true);

        // En magasin, un prix vu en rayon est garde lui aussi.
        await page.getByRole('button', { name: 'En magasin' }).click();
        await page.getByRole('button', { name: 'Saisir le prix vu en rayon pour Coquillettes' }).first().click();
        const dialog = page.locator('[role="dialog"][aria-labelledby="shelf-dialog-title"]');
        await expect(dialog).toBeVisible();
        // Un type a plusieurs articles: l'article vu est demande.
        const choices = dialog.locator('ul li button');
        if (await choices.count() > 0) await choices.first().click();
        if (await dialog.locator('select').first().isEnabled()) await dialog.locator('select').first().selectOption({ index: 1 });
        await dialog.locator('input[inputmode="decimal"]').fill('0,9' + (viewport.width === 360 ? '1' : '2'));
        await dialog.locator('button[type="submit"]').click();
        await expect(dialog).toBeHidden();
        expect((await device()).actions).toEqual(['list.create', 'list.rename', 'add', 'add', 'shelf.price']);

        // Rouverte sans reseau, la liste creee sur l'appareil est toujours la, avec son nom et ses lignes.
        await page.goto(gate.url + '/courses');
        await expect(page.getByLabel('Nom de la liste')).toHaveValue(name);
        await showList();
        await expect(list()).toContainText('Pain ' + viewport.width);

        await backOnline();
        await expect.poll(listId).toMatch(/^[0-9A-HJKMNP-TV-Z]{26}$/);
        const state = await (await server('/courses/shop/lists/' + (await listId()) + '/state')).json();
        expect(state.list.name).toBe(name);
        expect(state.items.map((item) => item.name).sort()).toEqual(['Coquillettes', 'Pain ' + viewport.width]);
        expect((await device()).actions).toEqual([]);
    });
}

test('un article corrige sans reseau pendant qu\'il change ailleurs: fusion des champs differents, conflit sur le meme champ, choix (1920 px)', async () => {
    await page.setViewportSize(DESKTOP);
    const type = await typeOf('Coquillettes');
    const article = type.articles.find((one) => one.brand === 'Combino');
    await offlineAt('/courses/products');
    const card = await openCard('Coquillettes');
    const form = card.locator('form[action$="/article/' + article.id + '"]');
    await form.locator('xpath=ancestor::details').locator('summary').first().click();
    await form.locator('input[name="brand"]').fill('Combino Bio');
    await form.locator('input[name="precision"]').fill('complètes');
    await form.getByRole('button', { name: 'Enregistrer l\'article' }).click();
    await expect(card.locator('[data-card-notice]')).toContainText('en attente d\'envoi');
    await expect(form.locator('[data-pending]').first()).toBeVisible();
    expect((await device()).actions).toEqual(['product.edit']);
    await card.locator('[data-card-close]').first().click();
    // Le catalogue le montre aussitot, marque.
    await expect(tile('Coquillettes').locator('[data-pending]')).toContainText('en attente d\'envoi');

    // Pendant ce temps, ailleurs: la precision du meme article change sur le serveur.
    expect((await elsewhere('/courses/card/' + type.key + '/article/' + article.id, { precision: 'fines' })).ok()).toBeTruthy();

    await backOnline();
    await expect(banner()).toContainText('attend votre choix', { timeout: 20_000 });
    await expect(banner()).toContainText('rien n\'a été écrasé');
    // La marque, non modifiee ailleurs, est appliquee sans question; la precision n'a pas ete ecrasee.
    let now = (await typeOf('Coquillettes')).articles.find((one) => one.id === article.id);
    expect(now.brand).toBe('Combino Bio');
    expect(now.precision).toBe('fines');

    await banner().getByRole('button', { name: 'Voir les conflits' }).click();
    await expect(page).toHaveURL(/\/courses\/conflicts$/);
    const conflict = page.locator('[data-conflict="field"]');
    await expect(conflict).toHaveCount(1);
    await expect(conflict.locator('[data-conflict-mine]')).toContainText('complètes');
    await expect(conflict.locator('[data-conflict-theirs]')).toContainText('fines');
    // Le compteur du menu de Courses.
    await expect(page.locator('a[href$="/courses/conflicts"]').first()).toContainText('1');
    await conflict.locator('[data-conflict-choose="mine"]').click();
    await expect(page.locator('[data-conflicts-none]')).toBeVisible();
    now = (await typeOf('Coquillettes')).articles.find((one) => one.id === article.id);
    expect(now.precision).toBe('complètes');
});

test('suppression sans reseau: appliquee si rien n\'a change, mise de cote si l\'article a ete modifie ailleurs (360 px)', async () => {
    await page.setViewportSize(PHONE);
    const coffee = await typeOf('Café moulu');
    const flour = await typeOf('Farine');
    await offlineAt('/courses/products');
    for (const [name, type] of [['Café moulu', coffee], ['Farine', flour]]) {
        const card = await openCard(name);
        const form = card.locator('form[action$="/products/' + type.articles[0].id + '/delete"]');
        await form.locator('button[type="submit"]').click();
        await page.locator('.swal2-confirm').click();
        await expect(form.locator('[data-pending]')).toContainText('suppression en attente d\'envoi');
        await card.locator('[data-card-close]').first().click();
    }
    expect((await device()).actions).toEqual(['product.delete', 'product.delete']);
    await expect(tile('Farine').locator('[data-pending]')).toContainText('suppression en attente d\'envoi');
    expect(await noSideScroll()).toBe(true);

    // Ailleurs, la farine change de marque: sa suppression ne doit plus passer sans question.
    expect((await elsewhere('/courses/card/' + flour.key + '/article/' + flour.articles[0].id, { brand: 'Belbake Plus' })).ok()).toBeTruthy();

    await backOnline();
    expect(await typeOf('Café moulu')).toBeUndefined();
    expect(await typeOf('Farine')).toBeDefined();
    await page.goto(gate.url + '/courses/conflicts');
    const conflict = page.locator('[data-conflict="edited"]');
    await expect(conflict).toHaveCount(1);
    await expect(conflict).toContainText('Belbake Plus');
    expect(await noSideScroll()).toBe(true);
    // « Garder » la version du serveur: le produit reste.
    await conflict.locator('[data-conflict-choose="theirs"]').click();
    await expect(page.locator('[data-conflicts-none]')).toBeVisible();
    expect(await typeOf('Farine')).toBeDefined();
});

test('un prix vu en rayon note sans reseau est date du moment ou il a ete note (360 px)', async () => {
    await page.setViewportSize(PHONE);
    const type = await typeOf('Beurre doux');
    await offlineAt('/courses/products');
    const card = await openCard('Beurre doux');
    const form = card.locator('form[action$="/products/' + type.articles[0].id + '/shelf-price"]');
    await form.locator('xpath=ancestor::details').locator('summary').first().click();
    await form.locator('input[name="price"]').fill('2,34');
    await form.locator('button[type="submit"]').click();
    await expect(form.locator('[data-pending]')).toContainText('prix de 2,34 € en attente d\'envoi');
    // Le prix a ete note avant-hier a 10 h 12 (l'heure gardee avec l'action est reculee: l'appareil est reste sans
    // reseau).
    const day = new Date();
    day.setDate(day.getDate() - 2);
    day.setHours(10, 12, 0, 0);
    await page.evaluate((at) => new Promise((resolve) => {
        const open = window.indexedDB.open('courses-hors-ligne');
        open.onsuccess = () => {
            const store = open.result.transaction('gestes', 'readwrite').objectStore('gestes');
            store.openCursor().onsuccess = (event) => {
                const cursor = event.target.result;
                if (!cursor) { open.result.close(); resolve(); return; }
                cursor.update({ ...cursor.value, at });
                cursor.continue();
            };
        };
    }), day.toISOString());
    await backOnline();
    const html = await (await server('/courses/card/' + type.key)).text();
    const shown = day.toLocaleDateString('fr-FR', { day: '2-digit', month: '2-digit', year: 'numeric' });
    expect(html).toContain('2,34');
    expect(html).toContain(shown);
});

test('un produit cree sans reseau figure au catalogue « en attente d\'envoi », puis existe sur le serveur (1920 px)', async () => {
    await page.setViewportSize(DESKTOP);
    await offlineAt('/courses/products/new?back=' + encodeURIComponent('/courses/products'));
    await page.locator('[name="course_product[name]"]').fill('Sirop de menthe hors ligne');
    await page.locator('[name="course_product[brand]"]').fill('Test');
    await page.getByRole('button', { name: 'Enregistrer' }).click();
    await expect(page.locator('[data-course-product-queue-target="status"]')).toContainText('en attente d\'envoi');
    expect((await device()).actions).toEqual(['product.create']);
    await page.goto(gate.url + '/courses/products');
    await search('Sirop de menthe');
    await expect(page.locator('article[data-row-key]').filter({ hasText: 'Sirop de menthe hors ligne' }).locator('[data-pending]')).toContainText('nouveau, en attente d\'envoi');
    await backOnline();
    expect((await catalogue()).some((item) => item.articles.some((one) => one.name.includes('Sirop de menthe hors ligne') || item.name.includes('Sirop de menthe hors ligne')))).toBe(true);
});

test('une photo de ticket prise sans reseau attend sur l\'appareil, part au retour du reseau, puis en est retiree (360 px)', async () => {
    await page.setViewportSize(PHONE);
    await offlineAt('/offline');
    const count = page.locator('[data-offline-page-target="photoCount"]');
    await expect(count).toContainText('Aucune photo de ticket');
    // Une vraie image, fabriquee dans le navigateur.
    const bytes = await page.evaluate(async () => {
        const canvas = document.createElement('canvas');
        canvas.width = 600; canvas.height = 900;
        const pen = canvas.getContext('2d');
        pen.fillStyle = '#fff'; pen.fillRect(0, 0, 600, 900);
        pen.fillStyle = '#000'; pen.font = '28px sans-serif';
        ['MAGASIN TEST', 'PAIN 1,20', 'LAIT 0,99', 'TOTAL 2,19'].forEach((text, index) => pen.fillText(text, 40, 80 + index * 60));
        const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.9));
        return [...new Uint8Array(await blob.arrayBuffer())];
    });
    const photo = { name: 'ticket.jpg', mimeType: 'image/jpeg', buffer: Buffer.from(bytes) };
    await page.locator('[data-offline-page-target="photoInput"]').setInputFiles(photo);
    await expect(count).toContainText('1 photo de ticket attend');
    // Une seconde, retiree a la main: elle ne partira pas.
    await page.locator('[data-offline-page-target="photoInput"]').setInputFiles({ ...photo, name: 'autre.jpg' });
    await expect(count).toContainText('2 photos de ticket attendent');
    await page.locator('[data-offline-page-target="photoList"] button').last().click();
    await page.locator('.swal2-confirm').click();
    await expect(count).toContainText('1 photo de ticket attend');
    await expect(page.locator('[data-offline-page-target="pending"]')).toHaveText('1');
    expect((await device()).photos).toBe(1);
    expect(await noSideScroll()).toBe(true);

    const sent = page.waitForResponse((response) => response.url().endsWith('/courses/offline/receipt'), { timeout: 60_000 });
    await backOnline();
    // Le serveur a enregistre un ticket (la photo retiree a la main n'est pas partie), et l'appareil n'en garde rien.
    const answer = await (await sent).json();
    expect(answer.outcome).toBe('applied');
    expect(answer.receipt).toMatch(/^[0-9A-HJKMNP-TV-Z]{26}$/);
    await expect(count).toContainText('Aucune photo de ticket', { timeout: 20_000 });
    expect((await device()).photos).toBe(0);
    expect((await server('/courses/receipts/' + answer.receipt)).status()).toBeLessThan(400);
});

test('un ticket envoye sans reseau depuis « Importer un ticket » part avec le compte choisi (360 px)', async () => {
    await page.setViewportSize(PHONE);
    // Cette page ne se garde pas sur l'appareil: elle est ouverte avec le reseau, qui se coupe avant l'envoi.
    await page.goto(gate.url + '/courses/upload');
    gate.close();
    await expect(banner()).toContainText('Hors ligne', { timeout: 60_000 });
    const account = page.locator('select[name$="[account]"]');
    const chosen = await account.locator('option').nth(1).getAttribute('value');
    expect(chosen).toMatch(/^[0-9A-HJKMNP-TV-Z]{26}$/);
    await account.selectOption(chosen);
    await page.locator('[data-course-receipt-capture-target="input"]').setInputFiles({ name: 'ticket.txt', mimeType: 'text/plain', buffer: Buffer.from('MAGASIN CHOISI\nPAIN   1,35\nTOTAL   1,35\n') });
    await page.getByRole('button', { name: 'Analyser le ticket' }).click();
    await expect(page.locator('[data-course-receipt-capture-target="status"]')).toContainText('gardé sur cet appareil, avec le compte choisi');
    expect((await device()).photos).toBe(1);
    expect(await noSideScroll()).toBe(true);
    const sent = page.waitForRequest((request) => request.url().endsWith('/courses/offline/receipt'), { timeout: 60_000 });
    await backOnline();
    const request = await sent;
    const answer = await (await request.response()).json();
    expect(answer.outcome).toBe('applied');
    await expect.poll(async () => (await device()).photos, { timeout: 20_000 }).toBe(0);
    // La relecture propose ce compte, pas « À choisir ».
    const review = await (await server('/courses/receipts/' + answer.receipt + '/review')).text();
    expect(review).toMatch(new RegExp('value="' + chosen + '"[^>]*selected'));
});

test('un ticket sur lequel le serveur echoue ne retient pas les suivants, et part a l\'envoi suivant (360 px)', async () => {
    await page.setViewportSize(PHONE);
    await offlineAt('/offline');
    const ticket = (name, total) => ({ name, mimeType: 'text/plain', buffer: Buffer.from('MAGASIN ' + name + '\nPAIN   ' + total + '\nTOTAL   ' + total + '\n') });
    const input = page.locator('[data-offline-page-target="photoInput"]');
    const count = page.locator('[data-offline-page-target="photoCount"]');
    await input.setInputFiles(ticket('premier.txt', '1,41'));
    await expect(count).toContainText('1 photo de ticket attend');
    await input.setInputFiles(ticket('second.txt', '1,42'));
    await expect(count).toContainText('2 photos de ticket attendent');
    // Le serveur echoue sur un seul des deux, toujours le meme.
    await page.evaluate(() => {
        const send = window.fetch;
        window.essais = { failing: null, sent: [] };
        window.fetch = async (url, options) => {
            if (!String(url).endsWith('/courses/offline/receipt')) return send(url, options);
            const id = options.body.get('id');
            window.essais.failing = window.essais.failing || id;
            if (id === window.essais.failing) return new Response('', { status: 500 });
            window.essais.sent.push(id);
            return send(url, options);
        };
    });
    gate.open();
    await expect(count).toContainText('1 photo de ticket attend', { timeout: 60_000 });
    expect(await page.evaluate(() => window.essais.sent.length)).toBe(1);
    expect((await device()).photos).toBe(1);
    await page.reload();
    await expect(count).toContainText('Aucune photo de ticket', { timeout: 60_000 });
    expect((await device()).photos).toBe(0);
});

test('une demande de jeton restee sans reponse ne bloque pas l\'envoi (360 px)', async () => {
    await page.setViewportSize(PHONE);
    await offlineAt('/offline');
    const count = page.locator('[data-offline-page-target="photoCount"]');
    await page.locator('[data-offline-page-target="photoInput"]').setInputFiles({ name: 'muet.txt', mimeType: 'text/plain', buffer: Buffer.from('MAGASIN muet\nPAIN   1,43\nTOTAL   1,43\n') });
    await expect(count).toContainText('1 photo de ticket attend');
    // La premiere demande de jeton n'a jamais de reponse; les suivantes passent.
    let silent = 0;
    gate.hold((request) => request.url.endsWith('/courses/shop/token') && (silent += 1) === 1);
    gate.open();
    await expect(count).toContainText('Aucune photo de ticket', { timeout: 90_000 });
    expect(silent).toBeGreaterThan(1);
    gate.hold(null);
});

test('session expiree pendant la coupure: l\'application reste utilisable, puis reconnexion et tout part (1920 px)', async () => {
    await page.setViewportSize(DESKTOP);
    await offlineAt('/courses');
    const title = page.getByLabel('Nom de la liste');
    await title.fill('Liste après reconnexion');
    await title.press('Tab');
    await page.locator('#course-free-item').fill('Sel hors session');
    await page.locator('#course-free-item').press('Enter');
    await expect(list()).toContainText('Sel hors session');
    const id = await listId();
    await context.clearCookies();
    gate.open();
    // L'ecran de la liste annonce la session expiree; le bandeau dit ce qui attend.
    await expect(banner()).toContainText('2 actions en attente partiront après la reconnexion', { timeout: 40_000 });
    await expect(banner()).toContainText('rien n\'est perdu');
    expect((await device()).actions).toEqual(['list.rename', 'add']);
    await page.getByRole('button', { name: 'Se reconnecter' }).or(page.getByRole('link', { name: 'Se reconnecter' })).first().click();
    await expect(page).toHaveURL(/\/login/);
    await page.getByLabel('Identifiant').fill('e2e-parent');
    await page.getByLabel('Mot de passe').fill('e2e-password');
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).not.toHaveURL(/\/login/);
    await expect.poll(waiting, { timeout: 60_000, intervals: [500] }).toBe(0);
    const state = await (await server('/courses/shop/lists/' + id + '/state')).json();
    expect(state.list.name).toBe('Liste après reconnexion');
    expect(state.items.map((item) => item.name)).toContain('Sel hors session');
});

test('deconnexion: actions, photos, copies des listes et releve des prix quittent l\'appareil (360 px)', async () => {
    await page.setViewportSize(PHONE);
    await page.goto(gate.url + '/courses');
    await offlineAt('/courses');
    await showList();
    await page.locator('#course-free-item').fill('Jamais envoyé');
    await page.locator('#course-free-item').press('Enter');
    await expect(list()).toContainText('Jamais envoyé');
    const kept = await device();
    expect(kept.actions).toEqual(['add']);
    expect(kept.meta).toBeGreaterThan(0);
    // La deconnexion previent de ce qui sera perdu, puis vide tout.
    page.once('dialog', (dialog) => dialog.accept());
    await page.locator('a[href*="/logout"]').first().evaluate((element) => element.click());
    await expect.poll(async () => (await device().catch(() => null)), { timeout: 20_000 }).toEqual({ actions: [], photos: 0, meta: 0 });
    expect(await page.evaluate(() => [window.localStorage.getItem('courses-gestes-en-attente'), window.localStorage.getItem('courses-photos-en-attente'), window.localStorage.getItem('courses-shop')])).toEqual([null, null, null]);
});
