const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { openGate } = require('./support/gate');

// Courses sans reseau, cas particuliers de la file et des comptes (voir aussi
// tests/Functional/CourseOfflineReviewTest.php):
//  - deux modifications successives du meme article depuis le formulaire d'un produit, puis sa suppression;
//  - un geste fait pendant que les identifiants provisoires sont remplaces (une photo de ticket part encore);
//  - un autre compte se connecte sur le meme appareil alors que des actions attendent;
//  - les pages gardees du premier compte ne sont jamais montrees au second, meme sur un reseau lent.
// Le navigateur passe par une « porte » (support/gate.js). Rien n'appelle Claude.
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
const device = (where = page) => where.evaluate(() => new Promise((resolve) => {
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

// Les deux comptes de la preparation (tests/Fixtures/prepare_offline_review_e2e.php).
const FIRST = ['e2e-parent', 'e2e-password'];
const SECOND = ['e2e-voisin', 'e2e-password-voisin'];

async function fillSignIn(where, [name, password]) {
    await where.getByLabel('Identifiant').fill(name);
    await where.getByLabel('Mot de passe').fill(password);
}

async function signIn(who = FIRST, where = page) {
    await where.goto(gate.url + '/login');
    await fillSignIn(where, who);
    await where.getByRole('button', { name: 'Se connecter' }).click();
    await expect(where).toHaveURL(gate.url + '/');
}

const accountOf = (where = page) => where.evaluate(() => {
    const element = document.querySelector('[data-pwa-account-value]');
    return element ? element.getAttribute('data-pwa-account-value') : null;
});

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
    const made = spawnSync('php', [path.join(__dirname, '..', 'Fixtures', 'prepare_offline_review_e2e.php')], { cwd: project, env: process.env, encoding: 'utf8' });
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
test.beforeEach(async () => { gate.release(); gate.open(); });

const conflicts = async () => (await (await server('/courses/conflicts/count')).json()).count;

test('formulaire d\'un produit: deux modifications successives sans reseau, puis une suppression, sans faux conflit (1920 px)', async () => {
    await page.setViewportSize(DESKTOP);
    const type = await typeOf('Coquillettes');
    const combino = type.articles.find((one) => one.brand === 'Combino');
    const panzani = type.articles.find((one) => one.brand === 'Panzani');
    const flour = await typeOf('Farine');
    const edit = (id) => '/courses/products/' + id + '/edit';
    const brand = page.locator('[name="course_product[brand]"]');
    const precision = page.locator('[name="course_product[precision]"]');
    const status = page.locator('[data-course-product-queue-target="status"]');
    const save = page.getByRole('button', { name: 'Enregistrer', exact: true });
    // Ouverts une fois en ligne: les deux formulaires sont gardes sur l'appareil.
    await page.goto(gate.url + edit(panzani.id));
    await page.goto(gate.url + edit(combino.id));
    await expect(brand).toHaveValue('Combino');

    await offlineAt(edit(combino.id));
    await brand.fill('Combino Deux');
    await save.click();
    await expect(status).toContainText('en attente d\'envoi');
    // La page gardee est rouverte: elle montre ce qui attend, et c'est la valeur « d'avant » du changement suivant.
    await page.goto(gate.url + edit(combino.id));
    await expect.soft(brand).toHaveValue('Combino Deux', { timeout: 5000 });
    await expect.soft(page.locator('[data-pending]').first()).toContainText('en attente d\'envoi', { timeout: 5000 });
    await brand.fill('Combino Trois');
    await save.click();
    // Le texte de l'ecran disait deja « en attente »: l'action elle-meme est attendue avant de quitter la page.
    await expect.poll(async () => (await device()).actions.length).toBe(2);
    await expect(status).toContainText('en attente d\'envoi');

    // Un autre article: corrige, puis supprime depuis le meme formulaire rouvert.
    await page.goto(gate.url + edit(panzani.id));
    await precision.fill('extra-fines');
    await save.click();
    await expect(status).toContainText('en attente d\'envoi');
    await page.goto(gate.url + edit(panzani.id));
    await expect.soft(precision).toHaveValue('extra-fines', { timeout: 5000 });
    await page.getByRole('button', { name: 'Supprimer cet article' }).click();
    await page.locator('.swal2-confirm').click();
    // Meme raison: la correction precedente disait deja « en attente ».
    await expect.poll(async () => (await device()).actions.length).toBe(4);
    await expect(status).toContainText('en attente d\'envoi');

    // Sur la fiche: le type est renomme, puis l'un de ses articles supprime.
    await page.goto(gate.url + '/courses/products');
    const card = await openCard('Farine');
    const settings = card.locator('form[action$="/card/' + flour.key + '/settings"]');
    if (!(await settings.locator('input[name="name"]').isVisible())) await settings.locator('xpath=ancestor::details').locator('summary').first().click();
    await settings.locator('input[name="name"]').fill('Farine de blé hors ligne');
    await settings.getByRole('button', { name: 'Enregistrer', exact: true }).click();
    await expect(settings.locator('[data-pending]').first()).toBeVisible();
    const removal = card.locator('form[action$="/products/' + flour.articles[0].id + '/delete"]');
    await removal.locator('button[type="submit"]').click();
    await page.locator('.swal2-confirm').click();
    await expect(removal.locator('[data-pending]')).toContainText('suppression en attente d\'envoi');
    expect((await device()).actions).toEqual(['product.edit', 'product.edit', 'product.edit', 'product.delete', 'type.edit', 'product.delete']);

    await backOnline();
    // Tout est passe: la derniere marque, les deux suppressions, et aucun conflit a regler.
    expect(await conflicts()).toBe(0);
    const now = await typeOf('Coquillettes');
    expect(now.articles.map((one) => one.brand)).toEqual(['Combino Trois']);
    expect(await typeOf('Farine')).toBeUndefined();
    expect(await typeOf('Farine de blé hors ligne')).toBeUndefined();
});

test('un article ajoute et une quantite changee pendant que les identifiants provisoires sont remplaces ne sont pas perdus (360 px)', async () => {
    await page.setViewportSize(PHONE);
    // Une photo de ticket attend: son envoi laisse le temps d'agir entre le remplacement des identifiants et la fin.
    await offlineAt('/offline');
    const bytes = await page.evaluate(async () => {
        const canvas = document.createElement('canvas');
        canvas.width = 500; canvas.height = 700;
        const pen = canvas.getContext('2d');
        pen.fillStyle = '#fff'; pen.fillRect(0, 0, 500, 700);
        pen.fillStyle = '#000'; pen.font = '26px sans-serif';
        ['MAGASIN ESSAI', 'SEL 0,45', 'TOTAL 0,45'].forEach((text, index) => pen.fillText(text, 40, 80 + index * 60));
        const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.9));
        return [...new Uint8Array(await blob.arrayBuffer())];
    });
    await page.locator('[data-offline-page-target="photoInput"]').setInputFiles({ name: 'ticket-echange.jpg', mimeType: 'image/jpeg', buffer: Buffer.from(bytes) });
    await expect(page.locator('[data-offline-page-target="photoCount"]')).toContainText('1 photo de ticket attend');

    await page.goto(gate.url + '/courses');
    await expect(banner()).toContainText('Hors ligne', { timeout: 45_000 });
    await page.getByRole('button', { name: 'Listes de courses' }).click();
    await page.locator('[data-list-new]').click();
    await expect(page.getByLabel('Nom de la liste')).toHaveValue(/^Courses du /);
    expect(await listId()).toMatch(/^tmp-/);
    await showProducts();
    await search('Coquillettes');
    await tile('Coquillettes').getByRole('button', { name: 'Ajouter', exact: true }).click();
    await showList();
    await expect(list()).toContainText('Coquillettes');
    const kept = await device();
    expect(kept.actions).toEqual(['list.create', 'add']);
    expect(kept.photos).toBe(1);

    // Le reseau revient; la photo reste a la porte: les actions sont deja appliquees, l'envoi n'est pas fini.
    gate.hold((request) => request.method === 'POST' && request.url.startsWith('/courses/offline/receipt'));
    const replayed = page.waitForResponse((response) => response.url().endsWith('/courses/shop/replay'), { timeout: 60_000 });
    gate.open();
    expect((await (await replayed).json()).applied.length).toBe(2);
    await page.locator('#course-free-item').fill('Pendant échange');
    await page.locator('#course-free-item').press('Enter');
    await expect(list()).toContainText('Pendant échange');
    await list().getByRole('button', { name: 'Plus de Coquillettes' }).click();
    await page.waitForTimeout(1500);
    gate.release();
    await expect.poll(waiting, { timeout: 60_000, intervals: [500] }).toBe(0);

    await expect.poll(listId).toMatch(/^[0-9A-HJKMNP-TV-Z]{26}$/);
    const state = await (await server('/courses/shop/lists/' + (await listId()) + '/state')).json();
    const lines = Object.fromEntries(state.items.map((item) => [item.name, item.qty]));
    expect(lines).toEqual({ Coquillettes: 2, 'Pendant échange': 1 });
    await expect(list()).toContainText('Pendant échange');
    expect(await conflicts()).toBe(0);
    expect((await device()).actions).toEqual([]);
});

test('un autre compte se connecte alors que des actions attendent: rien n\'entre dans son compte, l\'appareil est vide (360 px)', async () => {
    await page.setViewportSize(PHONE);
    await page.goto(gate.url + '/courses');
    await offlineAt('/courses');
    await page.getByRole('button', { name: 'Listes de courses' }).click();
    await page.locator('[data-list-new]').click();
    const title = page.getByLabel('Nom de la liste');
    await expect(title).toHaveValue(/^Courses du /);
    await title.fill('Liste du premier compte');
    await title.press('Tab');
    await showProducts();
    await search('Coquillettes');
    await tile('Coquillettes').getByRole('button', { name: 'Ajouter', exact: true }).click();
    await showList();
    await page.locator('#course-free-item').fill('Secret du premier compte');
    await page.locator('#course-free-item').press('Enter');
    await expect(list()).toContainText('Secret du premier compte');
    expect((await device()).actions).toEqual(['list.create', 'list.rename', 'add', 'add']);
    const first = await accountOf();

    // La session du premier compte expire; le reseau revient; un autre compte se connecte sur le meme appareil.
    await context.clearCookies();
    gate.open();
    const other = await context.newPage();
    // Le service worker met du temps a repondre (telephone lent): le vidage ne doit pas en dependre.
    await other.addInitScript(() => {
        const container = navigator.serviceWorker;
        if (!container) return;
        const original = container.getRegistration.bind(container);
        container.getRegistration = (...args) => new Promise((resolve) => { setTimeout(() => resolve(original(...args)), 4000); });
    });
    // Meme onglet que le premier compte: ce qu'il cherchait dans le catalogue y etait encore garde.
    await other.goto(gate.url + '/login');
    await other.evaluate((account) => window.sessionStorage.setItem('retour:catalogue:catalogue', JSON.stringify({ account, value: { q: 'recherche du premier compte' } })), first);
    await signIn(SECOND, other);
    expect(await accountOf(other)).not.toBe(first);
    await expect.poll(async () => (await device(other)).actions, { timeout: 30_000 }).toEqual([]);
    await other.waitForTimeout(6000);
    // Rien du premier compte n'est entre dans le second: ni liste, ni article, ni conflit.
    const lists = await (await other.request.get(SERVER + '/courses/shopping-lists')).text();
    expect(lists).not.toContain('Liste du premier compte');
    const shop = await (await other.request.get(SERVER + '/courses')).text();
    expect(shop).not.toContain('Secret du premier compte');
    expect(JSON.parse(shop.match(/<script[^>]*id="course-shop-config"[^>]*>([\s\S]*?)<\/script>/)[1]).state).toBeNull();
    expect((await (await other.request.get(SERVER + '/courses/conflicts/count', { headers: { 'X-Requested-With': 'XMLHttpRequest' } })).json()).count).toBe(0);
    expect(await other.evaluate(() => [Number(window.localStorage.getItem('courses-gestes-en-attente') || 0), window.localStorage.getItem('courses-shop')])).toEqual([0, null]);
    expect(await other.evaluate(() => window.sessionStorage.getItem('retour:catalogue:catalogue'))).toBeNull();
    await other.close();
});

test('les pages gardees du premier compte ne sont pas montrees au second, meme si le serveur tarde apres la connexion (360 px)', async () => {
    test.setTimeout(120_000);
    await page.setViewportSize(PHONE);
    await context.clearCookies();
    // Une lecture de fond du test precedent, partie sans cookie, peut encore recevoir un cookie de session qui
    // remplacerait celui du formulaire (jeton refuse): sa fin est attendue avant d'ouvrir la connexion. (Elle peut
    // aussi laisser dans la session l'adresse qu'elle demandait: la connexion y ramene, pas a l'accueil.)
    await page.goto(gate.url + '/login');
    await page.waitForTimeout(3000);
    await page.goto(gate.url + '/login');
    await fillSignIn(page, FIRST);
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).not.toHaveURL(/\/login/);
    const first = await accountOf();
    expect(first).not.toBeNull();
    // L'accueil du premier compte est garde sur l'appareil.
    await page.goto(gate.url + '/');
    const keptFor = (id) => page.evaluate(async (account) => {
        const cache = await caches.open('maisonnee-pages-v2');
        let found = 0;
        for (const request of await cache.keys()) {
            const hit = await cache.match(request);
            if (hit && hit.headers.get('X-Maisonnee-Compte') === account) found += 1;
        }
        return found;
    }, id);
    await expect.poll(() => keptFor(first), { timeout: 20_000 }).toBeGreaterThan(0);

    // Sa session expire; un autre compte se connecte; juste apres, le serveur ne repond plus (mauvais reseau).
    await context.clearCookies();
    await page.goto(gate.url + '/login');
    await fillSignIn(page, SECOND);
    gate.hangAfter((request) => request.method === 'POST' && request.url.startsWith('/login'));
    await page.getByRole('button', { name: 'Se connecter' }).click({ noWaitAfter: true });
    // Passe le delai au bout duquel une copie est servie a la place d'une page qui tarde: l'appareil dit qu'il
    // attend le serveur, et ne montre rien de ce qu'il garde.
    await expect(page.locator('h1')).toHaveText('Connexion en cours', { timeout: 30_000 });
    expect(await accountOf()).toBeNull();
    await expect(page.locator('body')).not.toContainText('e2e-parent');

    // Le serveur repond de nouveau: la page est celle du second compte, et plus rien du premier n'est garde.
    gate.open();
    await page.goto(gate.url + '/');
    const second = await accountOf();
    expect(second).not.toBeNull();
    expect(second).not.toBe(first);
    await expect.poll(() => keptFor(first), { timeout: 20_000 }).toBe(0);
});

test('une lecture de fond qui attendait sa liste d\'adresses quand l\'appareil est vide ne garde plus rien (360 px)', async () => {
    test.setTimeout(300_000);
    await page.setViewportSize(PHONE);
    gate.open();
    await context.clearCookies();
    await page.goto(gate.url + '/login');
    await page.waitForTimeout(3000);
    await page.goto(gate.url + '/login');
    await fillSignIn(page, FIRST);
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).not.toHaveURL(/\/login/);
    await warmed();

    // Une nouvelle lecture de fond demande sa liste d'adresses; la reponse tarde.
    let asked = 0;
    gate.hold((request) => {
        if (!request.url.startsWith('/offline/manifest')) return false;
        asked += 1;
        return true;
    });
    await page.evaluate(() => { navigator.serviceWorker.controller.postMessage({ type: 'rechauffer', force: true }); });
    await expect.poll(() => asked, { timeout: 30_000 }).toBeGreaterThan(0);
    // L'appareil est vide a ce moment-la (clic sur « Déconnexion »: la session vaut encore quelques instants).
    expect((await ask('purge')).ok).toBe(true);
    gate.release();
    await page.waitForTimeout(8000);
    const kept = await page.evaluate(async () => {
        let found = 0;
        for (const name of (await caches.keys()).filter((one) => one.startsWith('maisonnee-pages'))) found += (await (await caches.open(name)).keys()).length;
        return found;
    });
    expect(kept).toBe(0);
});

test('une photo trop lourde n\'est pas gardee, et une photo que le serveur refuse ne bloque pas les suivantes (360 px)', async () => {
    test.setTimeout(300_000);
    await page.setViewportSize(PHONE);
    gate.open();
    await page.goto(gate.url + '/');
    if (/\/login/.test(page.url())) {
        await fillSignIn(page, FIRST);
        await page.getByRole('button', { name: 'Se connecter' }).click();
        await expect(page).not.toHaveURL(/\/login/);
    }
    await warmed();
    await offlineAt('/offline');
    const input = page.locator('[data-offline-page-target="photoInput"]');
    const count = page.locator('[data-offline-page-target="photoCount"]');
    await expect(count).toContainText('Aucune photo de ticket');

    // Au-dela de ce que le serveur accepte (20 Mo): dit tout de suite, rien n'est garde.
    await input.setInputFiles({ name: 'enorme.jpg', mimeType: 'image/jpeg', buffer: Buffer.alloc(21 * 1024 * 1024, 1) });
    await expect(page.locator('[data-offline-page-target="photoStatus"]')).toContainText('dépasse 20 Mo');
    expect((await device()).photos).toBe(0);

    const bytes = await page.evaluate(async () => {
        const canvas = document.createElement('canvas');
        canvas.width = 600; canvas.height = 900;
        const pen = canvas.getContext('2d');
        pen.fillStyle = '#fff'; pen.fillRect(0, 0, 600, 900);
        pen.fillStyle = '#000'; pen.font = '28px sans-serif';
        ['MAGASIN TEST', 'PAIN 1,20', 'TOTAL 1,20'].forEach((text, index) => pen.fillText(text, 40, 80 + index * 60));
        const blob = await new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.9));
        return [...new Uint8Array(await blob.arrayBuffer())];
    });
    const photo = { name: 'premier.jpg', mimeType: 'image/jpeg', buffer: Buffer.from(bytes) };
    await input.setInputFiles(photo);
    await expect(count).toContainText('1 photo de ticket attend');
    await input.setInputFiles({ ...photo, name: 'second.jpg' });
    await expect(count).toContainText('2 photos de ticket attendent');

    // Le serveur refuse la premiere (trop lourde pour lui): la seconde part quand meme.
    let posts = 0;
    const pattern = '**/courses/offline/receipt';
    await page.route(pattern, (route) => {
        posts += 1;
        return posts === 1 ? route.fulfill({ status: 413, contentType: 'text/html', body: 'Request Entity Too Large' }) : route.continue();
    });
    gate.open();
    await expect(count).toContainText('1 photo n\'a pas pu être envoyée', { timeout: 60_000 });
    await expect(count).toContainText('Aucune photo de ticket n\'attend');
    await expect(page.locator('[data-photo-refused]')).toHaveCount(1);
    await expect(page.locator('[data-photo-refused]')).toContainText('Trop lourde pour le serveur');
    expect(posts).toBe(2);
    expect((await device()).photos).toBe(1);
    await expect.poll(waiting).toBe(0);
    await page.unroute(pattern);
});
