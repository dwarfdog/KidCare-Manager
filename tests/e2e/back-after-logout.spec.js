const { test, expect, chromium } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { openGate } = require('./support/gate');

// « Précédent » apres une deconnexion: aucune page privee ne revient, ni a l'ecran ni sur l'appareil, dans aucun
// espace. Trois protections, chacune essayee seule: Clear-Site-Data (security.yaml), le service worker (public/sw.js,
// display et « parti ») et le script de templates/_pwa_head.html.twig (sans service worker, ou page gardee en memoire).
// Aussi: session expiree sans deconnexion, autre compte, seconde etape de la connexion.
const PORT = Number(process.env.E2E_PORT || 8091);
const SPACES = ['/', '/bank', '/nanny', '/courses', '/courses/products'];
const FIRST = ['e2e-parent', 'e2e-password'];
const SECOND = ['e2e-voisin', 'e2e-password-voisin'];
let gate;

test.describe.configure({ mode: 'serial', timeout: 240_000 });
test.beforeAll(async () => {
    const result = spawnSync('php', [path.join(__dirname, '..', 'Fixtures', 'prepare_offline_review_e2e.php')], { cwd: path.join(__dirname, '..', '..'), env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error('Preparation impossible:\n' + result.stdout + '\n' + result.stderr);
    gate = await openGate(PORT + 100, PORT);
});
test.afterAll(async () => { await gate.stop(); });
test.beforeEach(() => { gate.open(); gate.drop(null); });

async function signIn(page, [username, password]) {
    await page.getByLabel('Identifiant').fill(username);
    await page.getByLabel('Mot de passe').fill(password);
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).not.toHaveURL(/\/login/);
}

// Ouvre une page de chaque espace, dans le meme onglet.
async function visit(page, controlled = true) {
    await page.goto(gate.url + '/login');
    await signIn(page, FIRST);
    if (controlled) {
        await page.evaluate(() => navigator.serviceWorker.ready.then(() => null));
        await page.waitForFunction(() => navigator.serviceWorker.controller !== null);
    }
    for (const url of SPACES) {
        await page.goto(gate.url + url);
        await expect(page.locator('body')).toHaveClass(/has-shell/);
    }
    if (controlled) await expect.poll(async () => (await kept(page)).pages, { timeout: 20_000 }).toBeGreaterThan(0);
}

// Ce que l'appareil garde: adresses des pages et photos, et contenu d'IndexedDB.
const kept = (page) => page.evaluate(async () => {
    const urls = [];
    for (const name of (await caches.keys()).filter((one) => one.startsWith('maisonnee-pages') || one === 'courses-partage')) urls.push(...(await (await caches.open(name)).keys()).map((one) => one.url));
    const rows = [];
    if ((await indexedDB.databases()).some((one) => one.name === 'courses-hors-ligne')) {
        const database = await new Promise((resolve, reject) => { const open = indexedDB.open('courses-hors-ligne'); open.onsuccess = () => resolve(open.result); open.onerror = () => reject(open.error); });
        for (const store of database.objectStoreNames) {
            rows.push(...await new Promise((resolve) => { const read = database.transaction(store).objectStore(store).getAllKeys(); read.onsuccess = () => resolve(read.result.map((key) => store + ':' + key)); }));
        }
        database.close();
    }
    return { pages: urls.length, urls, rows };
});

async function logOut(page) {
    await page.locator('a[href*="/logout"]').first().evaluate((element) => element.click());
    await expect(page).toHaveURL(gate.url + '/');
    await expect(page.locator('body')).toHaveClass(/is-visitor/);
}

// Revient en arriere sur chacune des pages ouvertes: jamais une page privee.
async function goBackEverywhere(page) {
    for (let step = 0; step < SPACES.length; step += 1) {
        await page.goBack({ waitUntil: 'commit' }).catch(() => null);
        // Une page masquee puis redemandee au serveur se remplace elle-meme.
        await expect(page.locator('body')).toHaveClass(/is-visitor/, { timeout: 15_000 });
        await page.waitForLoadState('load');
    }
    await page.waitForTimeout(1000);
}

async function nothingKept(page) {
    const left = await kept(page);
    expect(left.urls).toEqual([]);
    expect(left.rows).toEqual([]);
}

async function nothingOpensWithoutServer(page) {
    gate.close();
    for (const url of SPACES) {
        await page.goto(gate.url + url);
        await expect(page.locator('h1')).toHaveText('Cette page n’a pas été gardée sur cet appareil');
    }
}

test('apres la deconnexion, « Précédent » mene a la connexion et l\'appareil reste vide; les photos quittent le cache du navigateur', async ({ page }) => {
    await visit(page);
    // Une photo de la fiche d'un type de produit, servie pour trente jours par le cache du navigateur.
    const picture = await page.evaluate(async () => {
        const shop = window.Alpine.$data(document.querySelector('.shop-root'));
        const canvas = document.createElement('canvas');
        canvas.width = canvas.height = 40;
        canvas.getContext('2d').fillRect(5, 5, 20, 20);
        const form = new FormData();
        form.append('picture', await new Promise((resolve) => canvas.toBlob(resolve, 'image/png')), 'photo.png');
        const sent = await fetch('/courses/card/' + shop.items[0].key + '/picture', { method: 'POST', headers: { 'X-CSRF-Token': shop.token, 'X-Requested-With': 'XMLHttpRequest' }, body: form });
        if (!sent.ok) return 'refus ' + sent.status;
        const html = await (await fetch('/courses/card/' + shop.items[0].key)).text();
        return (html.match(/\/courses\/pictures\/[0-9A-Z]{26}/) || [''])[0];
    });
    expect(picture).toMatch(/^\/courses\/pictures\//);
    const inBrowserCache = () => page.evaluate((url) => fetch(url, { cache: 'only-if-cached', mode: 'same-origin' }).then((response) => response.ok, () => false), picture);
    await page.evaluate((url) => new Promise((resolve, reject) => { const image = new Image(); image.onload = resolve; image.onerror = reject; image.src = url; }), picture);
    expect(await inBrowserCache()).toBe(true);
    await page.goto(gate.url + '/courses/products');

    await logOut(page);
    expect(await inBrowserCache()).toBe(false);
    await goBackEverywhere(page);
    await nothingKept(page);
    await nothingOpensWithoutServer(page);
});

test('navigateur qui ignore Clear-Site-Data: le service worker redemande la page au serveur et ne garde rien', async ({ page }) => {
    gate.drop('clear-site-data');
    await visit(page);
    await logOut(page);
    await goBackEverywhere(page);
    await nothingKept(page);
    // Une reponse encore rendue pour le compte (autre onglet, requete partie trop tot) n'est pas gardee apres le
    // depart.
    await page.context().clearCookies();
    await page.goto(gate.url + '/login');
    const reached = await page.evaluate(async ([username, password]) => {
        const form = new FormData(document.querySelector('form'));
        form.set('_username', username);
        form.set('_password', password);
        return (await fetch('/login', { method: 'POST', body: new URLSearchParams(form) })).url;
    }, FIRST);
    expect(reached).not.toContain('/login');
    await page.evaluate(() => fetch('/calendar', { headers: { Accept: 'text/html' } }).then((response) => response.text()));
    await page.waitForTimeout(500);
    await nothingKept(page);
});

test('sans service worker, et Clear-Site-Data ignore: la page est masquee puis redemandee', async ({ browser }) => {
    gate.drop('clear-site-data');
    const context = await browser.newContext({ serviceWorkers: 'block' });
    const page = await context.newPage();
    await visit(page, false);
    await logOut(page);
    await goBackEverywhere(page);
    expect((await kept(page)).rows).toEqual([]);
    await context.close();
});

test('page gardee en memoire par le navigateur: elle ne revient pas apres la deconnexion', async () => {
    const browser = await chromium.launch({ ignoreDefaultArgs: ['--disable-back-forward-cache'] });
    for (const drop of [null, 'clear-site-data']) {
        gate.drop(drop);
        const context = await browser.newContext();
        const page = await context.newPage();
        await visit(page);
        await logOut(page);
        await goBackEverywhere(page);
        await nothingKept(page);
        await context.close();
    }
    await browser.close();
});

test('session expiree sans deconnexion: « Précédent » mene a la connexion, puis a la page demandee', async ({ page, context }) => {
    gate.drop('clear-site-data');
    await visit(page);
    await context.clearCookies();
    await page.goBack();
    await expect(page).toHaveURL(gate.url + '/login');
    await signIn(page, FIRST);
    // La page retrouvee est bien celle a laquelle la connexion ramene.
    await expect(page).toHaveURL(gate.url + SPACES[SPACES.length - 2]);
});

test('session expiree puis autre compte: « Précédent » ne montre rien du premier', async ({ page, context }) => {
    gate.drop('clear-site-data');
    await visit(page);
    await context.clearCookies();
    await page.goto(gate.url + '/login');
    await signIn(page, SECOND);
    await expect(page.locator('body')).toHaveClass(/has-shell/);
    const second = await page.locator('[data-pwa-account-value]').getAttribute('data-pwa-account-value');
    for (let step = 0; step < SPACES.length + 1; step += 1) {
        await page.goBack({ waitUntil: 'commit' }).catch(() => null);
        await page.waitForLoadState('load');
        const shown = await page.evaluate(() => { const element = document.querySelector('[data-pwa-account-value]'); return element ? element.dataset.pwaAccountValue : null; });
        expect([null, second]).toContain(shown);
        await expect(page.locator('body')).not.toContainText('e2e-parent');
    }
    const foreign = await page.evaluate(async (account) => {
        const cache = await caches.open('maisonnee-pages-v2');
        const found = [];
        for (const one of await cache.keys()) {
            const mark = (await cache.match(one)).headers.get('X-Maisonnee-Compte');
            if (mark && mark !== account) found.push(one.url);
        }
        return found;
    }, second);
    expect(foreign).toEqual([]);
});

test('seconde etape: entre le mot de passe et le code, « Précédent » et les pages ne montrent rien', async ({ page }) => {
    await visit(page);
    // Activee depuis le compte, avec le code calcule dans la page.
    await page.goto(gate.url + '/account/second-step/setup').catch(() => null);
    if (!/setup/.test(page.url())) {
        await page.goto(gate.url + '/account');
        await page.locator('#seconde-etape form button').first().click();
    }
    await expect(page).toHaveURL(/second-step\/setup/);
    const secret = (await page.locator('p.font-mono').first().textContent()).replace(/\s/g, '');
    await page.locator('form[action="/account/second-step/enable"] [name="password"]').fill(FIRST[1]);
    await page.locator('form[action="/account/second-step/enable"] [name="code"]').fill(totp(secret));
    await page.locator('form[action="/account/second-step/enable"] [name="code"]').press('Enter');
    await expect(page).toHaveURL(/second-step\/codes/);
    await page.goto(gate.url + '/bank');

    await logOut(page);
    // Les codes de secours, montres une seule fois, ne reviennent pas non plus.
    await goBackEverywhere(page);
    await page.goto(gate.url + '/login');
    await page.getByLabel('Identifiant').fill(FIRST[0]);
    await page.getByLabel('Mot de passe').fill(FIRST[1]);
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).toHaveURL(/\/2fa/);
    for (const url of SPACES) {
        await page.goto(gate.url + url);
        await expect(page).toHaveURL(/\/2fa/);
    }
    for (let step = 0; step < 3; step += 1) {
        await page.goBack({ waitUntil: 'commit' }).catch(() => null);
        await expect(page.locator('body')).toHaveClass(/is-visitor/);
    }
    await page.waitForTimeout(1000);
    await nothingKept(page);
    gate.close();
    await page.goto(gate.url + '/bank');
    await expect(page.locator('body')).not.toHaveClass(/has-shell/);
});

// Code a six chiffres de l'instant (RFC 6238), a partir du secret montre a l'ecran.
function totp(secret) {
    const bits = [...secret].map((letter) => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'.indexOf(letter).toString(2).padStart(5, '0')).join('');
    const key = Buffer.from((bits.match(/.{8}/g) || []).map((byte) => parseInt(byte, 2)));
    const counter = Buffer.alloc(8);
    counter.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000)));
    const hash = require('node:crypto').createHmac('sha1', key).update(counter).digest();
    const at = hash[19] & 15;
    return String((hash.readUInt32BE(at) & 0x7fffffff) % 1000000).padStart(6, '0');
}
