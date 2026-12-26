const { test, expect } = require('@playwright/test');
const { openGate } = require('./support/gate');

// Application utilisable sans reseau (public/sw.js, assets/lib/network.js, assets/controllers/network_controller.js) et
// fleche « Retour » sur telephone. Le navigateur passe par une « porte » (support/gate.js) fermee par les tests pour
// simuler le cas reel: en magasin le telephone a du reseau (navigator.onLine reste vrai), mais le serveur local est
// injoignable.
const PORT = Number(process.env.E2E_PORT || 8091);
const PHONE = { width: 390, height: 844 };
let gate;

test.describe.configure({ mode: 'serial', timeout: 120_000 });
test.beforeAll(async () => { gate = await openGate(PORT + 100, PORT); });
test.afterAll(async () => { await gate.stop(); });
test.beforeEach(async () => { gate.open(); });

async function signIn(page) {
    await page.goto(gate.url + '/login');
    await page.getByLabel('Identifiant').fill('e2e-parent');
    await page.getByLabel('Mot de passe').fill('e2e-password');
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).toHaveURL(gate.url + '/');
}

// Le service worker est en service et tient la page.
async function controlled(page) {
    await page.evaluate(async () => { await navigator.serviceWorker.ready; });
    await page.waitForFunction(() => navigator.serviceWorker.controller !== null);
}

// Question posee au service worker (meme dialogue que assets/lib/device.js).
const ask = (page, type, payload = {}) => page.evaluate(([kind, extra]) => new Promise((resolve) => {
    const channel = new MessageChannel();
    channel.port1.onmessage = (event) => resolve(event.data);
    navigator.serviceWorker.controller.postMessage({ type: kind, ...extra }, [channel.port2]);
    setTimeout(() => resolve(null), 15000);
}), [type, payload]);

// Attend la fin de la lecture de fond (toutes les adresses de /offline/manifest gardees).
async function warmed(page) {
    await controlled(page);
    await expect.poll(async () => {
        const answer = await ask(page, 'etat');
        return Boolean(answer && answer.status && answer.status.last && !answer.status.run);
    }, { timeout: 100_000, intervals: [1000] }).toBe(true);
    return (await ask(page, 'etat'));
}

const keptUrls = (page) => page.evaluate(async () => (await (await caches.open('maisonnee-pages-v2')).keys()).map((request) => new URL(request.url).pathname + new URL(request.url).search));

async function openList(page) {
    await page.goto(gate.url + '/courses');
    // Sans liste en cours, la premiere ligne la cree (par l'adresse d'ajout de la page).
    if (await page.locator('#course-free-item').count() === 0) {
        const config = JSON.parse(await page.locator('#course-shop-config').textContent());
        const made = await page.request.post(gate.url + config.urls.add, { headers: { 'X-CSRF-Token': config.token, 'X-Requested-With': 'XMLHttpRequest' }, data: { label: 'Base' } });
        expect(made.ok()).toBeTruthy();
        await page.goto(gate.url + '/courses');
    }
    await expect(page.locator('#course-free-item')).toBeVisible();
    await controlled(page);
}

async function addFree(page, label) {
    await page.locator('#course-free-item').fill(label);
    await page.locator('#course-free-item').press('Enter');
    await expect(list(page)).toContainText(label);
}

const list = (page) => page.locator('aside[aria-label="Ma liste"]');
const banner = (page) => page.locator('.app-network');
// Le bandeau n'a plus rien a dire du reseau: masque, ou reduit au rappel de la synchronisation de l'appareil (tant
// que la lecture de fond n'a pas tout garde).
const calm = (page, timeout = 10_000) => expect.poll(async () => (await banner(page).isHidden()) || /^Synchronisation( de cet appareil)?( incomplète| complète)? :/.test(((await banner(page).locator('[data-network-target="text"]').textContent()) || '').trim()), { timeout }).toBe(true);
const listId = (page) => page.evaluate(() => window.courseShopSync.list);
const serverItems = async (page, id) => (await (await page.request.get(gate.url + '/courses/shop/lists/' + id + '/state', { headers: { 'X-Requested-With': 'XMLHttpRequest' } })).json()).items.map((item) => item.name);

test('a. serveur injoignable: toute page gardee s\'ouvre, une page non gardee l\'explique en francais', async ({ page }) => {
    await signIn(page);
    await openList(page);
    await page.goto(gate.url + '/courses/products');
    await page.goto(gate.url + '/');
    const status = await warmed(page);
    // Mesure de la lecture de fond.
    console.log('lecture de fond:', JSON.stringify(status.status.last), JSON.stringify(status.counts));

    gate.close();
    // Pages ouvertes avant la coupure, et pages jamais ouvertes mais gardees par la lecture de fond.
    for (const url of ['/courses', '/courses/products', '/', '/bank', '/nanny', '/bank/transactions', '/courses/receipts', '/offline']) {
        const response = await page.goto(gate.url + url);
        expect(response.status(), url).toBe(200);
        await expect(page.locator('html'), url).toHaveAttribute('data-copie', /\d+/);
        await expect(page.locator('html'), url).not.toHaveAttribute('data-repli', '1');
    }
    await expect(banner(page)).toContainText('Hors ligne');
    expect(await page.evaluate(() => navigator.onLine)).toBe(true);

    // Une page qui n'est pas dans l'appareil: un ecran clair, pas l'erreur du navigateur.
    const missing = await page.goto(gate.url + '/bank/transactions?range=all&list_q=jamais-ouverte');
    expect(missing.status()).toBe(503);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Cette page n\'a pas été gardée sur cet appareil');
    await expect(page.getByRole('button', { name: 'Retour' })).toBeVisible();
    await expect(page.locator('[data-offline-page-target="link"]:visible').first()).toBeVisible();
    await page.getByRole('button', { name: 'Retour' }).click();
    await expect(page).toHaveURL(gate.url + '/offline');

    // Rien de ce qui ne doit jamais etre garde ne l'est.
    const kept = await keptUrls(page);
    expect(kept.length).toBeGreaterThan(20);
    expect(kept.filter((url) => /^\/(login|logout|2fa|admin|connect|bank\/sync|_wdt|_profiler|offline\/(ping|manifest)|courses\/shop\/|courses\/upload)|\/(image|attachments)\//.test(url))).toEqual([]);
});

test('a. serveur muet (mauvais reseau): la copie arrive vite apres la premiere attente', async ({ page }) => {
    await signIn(page);
    await openList(page);
    await warmed(page);
    gate.hang();
    let started = Date.now();
    await page.goto(gate.url + '/courses');
    await expect(list(page)).toBeVisible();
    const first = Date.now() - started;
    started = Date.now();
    await page.goto(gate.url + '/bank');
    await expect(page.locator('html')).toHaveAttribute('data-copie', /\d+/);
    const second = Date.now() - started;
    console.log('serveur muet: premiere page', first, 'ms, suivante', second, 'ms');
    expect(first).toBeLessThan(12000);
    expect(second).toBeLessThan(3000);
});

test('b. la liste rouverte sans serveur montre les derniers gestes, pas la page ancienne', async ({ page }) => {
    await signIn(page);
    await openList(page);
    await page.reload();
    await addFree(page, 'Pain b1');
    await addFree(page, 'Lait b2');
    await page.waitForTimeout(800);
    gate.close();
    await page.reload();
    expect(await page.evaluate(() => navigator.onLine)).toBe(true);
    await expect(list(page)).toContainText('Pain b1');
    await expect(list(page)).toContainText('Lait b2');
    await expect(banner(page)).toContainText('Hors ligne');

    // Un geste fait sans reseau reste a l'ecran apres une nouvelle ouverture, et le bandeau le compte.
    await addFree(page, 'Beurre b3');
    await page.reload();
    await expect(list(page)).toContainText('Beurre b3');
    await expect(banner(page)).toContainText('1 action en attente d\'envoi');
});

test('b. page de la liste gardee avant que la liste existe: la liste en cours de l\'appareil est reprise', async ({ page }) => {
    await signIn(page);
    await openList(page);
    await page.reload();
    await addFree(page, 'Pain n1');
    await page.waitForTimeout(800);
    // La copie de la page redevient celle d'avant la creation de la liste (« Votre liste est vide »).
    await page.evaluate(async () => {
        const cache = await caches.open('maisonnee-pages-v2');
        const key = window.location.origin + '/courses';
        const copy = await cache.match(key);
        // Le signe « inferieur » reste ecrit en echappement dans le JSON de la page, comme le fait le serveur.
        const escaped = String.fromCharCode(92) + 'u003C';
        const html = (await copy.text()).replace(/(<script[^>]*id="course-shop-config"[^>]*>)([\s\S]*?)(<\/script>)/, (all, open, json, close) => {
            const config = JSON.parse(json);
            config.state = null;
            return open + JSON.stringify(config).replace(/</g, escaped) + close;
        });
        await cache.put(key, new Response(html, { status: 200, headers: copy.headers }));
    });
    gate.close();
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('data-copie', /\d+/);
    await expect(list(page)).toContainText('Pain n1');
});

test('c. un geste fait sans reseau part au retour du reseau, meme depuis une autre page', async ({ page }) => {
    await signIn(page);
    await openList(page);
    await page.goto(gate.url + '/');
    await page.goto(gate.url + '/courses');
    const id = await listId(page);
    gate.close();
    await addFree(page, 'Hors ligne c1');
    await expect(banner(page)).toContainText('1 action en attente d\'envoi');
    // L'application est quittee sur l'Accueil (copie), puis le serveur redevient joignable.
    await page.goto(gate.url + '/');
    await expect(banner(page)).toContainText('Hors ligne');
    await expect(banner(page)).toContainText('1 action en attente d\'envoi');
    expect(await serverItems(page, id).catch(() => [])).not.toContain('Hors ligne c1');
    gate.open();
    await expect.poll(() => serverItems(page, id), { timeout: 30_000 }).toContain('Hors ligne c1');
    await expect(banner(page)).toContainText('a été envoyée');
    // L'Accueil affiche vient de sa copie: le bandeau propose de le relire, puis s'efface.
    await expect(banner(page)).toContainText('Le réseau est revenu : cette page est une copie', { timeout: 20_000 });
    await banner(page).getByRole('button', { name: 'Actualiser la page' }).click();
    await expect(page.locator('html')).not.toHaveAttribute('data-copie', /\d+/);
    await calm(page);
    // La liste rouverte montre le geste, sans doublon.
    await page.goto(gate.url + '/courses');
    await expect(list(page).getByText('Hors ligne c1')).toHaveCount(1);
});

test('d. le bandeau suit l\'etat reel du serveur, sans geste', async ({ page }) => {
    await signIn(page);
    await openList(page);
    await calm(page);
    gate.close();
    // Aucun geste: la coupure est vue par la verification periodique.
    await expect(banner(page)).toContainText('Hors ligne', { timeout: 45_000 });
    expect(await page.evaluate(() => navigator.onLine)).toBe(true);
    gate.open();
    await calm(page, 30_000);
});

test('lecture seule hors ligne: un formulaire n\'echoue pas en silence', async ({ page }) => {
    await signIn(page);
    await page.goto(gate.url + '/bank/goals');
    await controlled(page);
    const form = page.locator('main form[method="post"]').first();
    await expect(form).toHaveCount(1);
    gate.close();
    await expect(banner(page)).toContainText('Hors ligne', { timeout: 45_000 });
    await expect(banner(page)).toContainText('lecture seule');
    const url = page.url();
    // (Sans la verification des champs obligatoires du navigateur: c'est l'envoi lui-meme qui est observe.)
    await form.evaluate((element) => { element.noValidate = true; element.requestSubmit(); });
    await expect(banner(page)).toContainText('n\'a pas été envoyé');
    await expect(banner(page)).toContainText('lecture seule');
    expect(page.url()).toBe(url);
});

test('session expiree pendant la coupure: les pages restent lisibles, puis reconnexion sans rien perdre', async ({ page, context }) => {
    await signIn(page);
    await openList(page);
    await page.goto(gate.url + '/bank');
    await page.goto(gate.url + '/courses');
    const id = await listId(page);
    gate.close();
    await addFree(page, 'Hors ligne s1');
    await context.clearCookies();
    const bank = await page.goto(gate.url + '/bank');
    expect(bank.status()).toBe(200);
    await expect(page.locator('html')).toHaveAttribute('data-copie', /\d+/);
    gate.open();
    await expect(banner(page)).toContainText('Votre session a expiré', { timeout: 30_000 });
    await expect(banner(page)).toContainText('rien n\'est perdu');
    await banner(page).getByRole('button', { name: 'Se reconnecter' }).click();
    await expect(page).toHaveURL(/\/login/);
    await page.getByLabel('Identifiant').fill('e2e-parent');
    await page.getByLabel('Mot de passe').fill('e2e-password');
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).not.toHaveURL(/\/login/);
    await expect.poll(() => serverItems(page, id), { timeout: 30_000 }).toContain('Hors ligne s1');
});

test('ecran « Hors ligne »: etat de la synchronisation, vider, synchroniser; la deconnexion efface tout', async ({ page }) => {
    // Deux lectures de fond completes dans ce test.
    test.setTimeout(300_000);
    await signIn(page);
    await openList(page);
    await warmed(page);
    await page.goto(gate.url + '/offline');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Hors ligne');
    const title = page.locator('[data-offline-page-target="stateTitle"]');
    const text = page.locator('[data-offline-page-target="stateText"]');
    const note = page.locator('[data-offline-page-target="note"]');
    await expect(title).toHaveText('Synchronisation complète');
    await expect(text).toContainText('Tout s\'ouvre sans réseau sur cet appareil');
    await expect(text).toContainText('Dernière synchronisation complète : aujourd\'hui à');
    expect((await keptUrls(page)).length).toBeGreaterThan(20);

    page.once('dialog', (dialog) => dialog.accept());
    await page.getByRole('button', { name: 'Vider cet appareil' }).click();
    await expect(note).toContainText('Appareil vidé');
    await expect(title).toContainText('Synchronisation incomplète');
    await expect(text).toContainText('Cet appareil a été vidé aujourd\'hui à');
    expect((await keptUrls(page)).length).toBe(0);

    await page.getByRole('button', { name: 'Synchroniser maintenant' }).click();
    await expect(title).toHaveText('Synchronisation complète', { timeout: 100_000 });

    // Un arret dit sa vraie cause: le serveur n'est pas accuse quand c'est l'appareil qui s'est arrete, ou qui a ete
    // vide.
    for (const [error, said, server] of [['echec', 'arrêtée sur cet appareil', false], ['vide', 'L\'appareil a été vidé pendant ce temps', false], ['serveur', 'Le serveur a répondu par des erreurs', true]]) {
        await page.evaluate((detail) => window.dispatchEvent(new CustomEvent('pwa:rechauffe', { detail })), { error });
        await expect(title).toContainText('Synchronisation arrêtée');
        await expect(text).toContainText(said);
        if (!server) await expect(text).not.toContainText('serveur');
    }
    expect((await keptUrls(page)).length).toBeGreaterThan(20);

    // Deconnexion: plus rien de l'utilisateur dans l'appareil, ni ce qu'il cherchait dans le catalogue (garde pour
    // l'onglet).
    await page.goto(gate.url + '/courses/products');
    await page.evaluate(() => { window.Alpine.$data(document.querySelector('.shop-root')).q = 'recherche du premier compte'; });
    await page.goto(gate.url + '/offline');
    const places = () => page.evaluate(() => Object.entries(window.sessionStorage).filter(([name]) => name.startsWith('retour:')).map(([, value]) => value).join(' '));
    expect(await places()).toContain('recherche du premier compte');
    await page.goto(gate.url + '/courses/products');
    await page.locator('a[href*="/logout"]').first().evaluate((element) => element.click());
    // (La deconnexion ramene a la page publique d'accueil.)
    await expect(page.getByRole('link', { name: 'Se connecter' }).or(page.getByRole('button', { name: 'Se connecter' })).first()).toBeVisible();
    await page.waitForTimeout(1500);
    // Ni page, ni donnee, ni file d'attente: la page publique elle-meme n'est pas gardee (elle n'est liee a aucun
    // compte).
    expect(await page.evaluate(async () => (await caches.has('maisonnee-pages-v2')) ? (await (await caches.open('maisonnee-pages-v2')).keys()).length : 0)).toBe(0);
    expect(await page.evaluate(() => Number(window.localStorage.getItem('courses-gestes-en-attente') || 0))).toBe(0);
    expect(await places()).toBe('');
});

test('fleche « Retour »: telephone seulement, ecran precedent, sinon ecran parent ou accueil de l\'espace, aussi sans reseau', async ({ page, context }) => {
    await page.setViewportSize(PHONE);
    await signIn(page);
    const arrow = page.locator('a.app-back');
    // Accueil sans ecran precedent dans l'application: nulle part ou revenir.
    const fresh = await context.newPage();
    await fresh.setViewportSize(PHONE);
    await fresh.goto(gate.url + '/');
    await expect(fresh.locator('a.app-back')).toHaveClass(/invisible/);
    // Entree directe sur un ecran de la Banque: accueil de l'espace.
    await fresh.goto(gate.url + '/bank/loans');
    await fresh.close();

    const deep = await context.newPage();
    await deep.setViewportSize(PHONE);
    await deep.goto(gate.url + '/bank/loans');
    await expect(deep.locator('a.app-back')).toBeVisible();
    const box = await deep.locator('a.app-back').boundingBox();
    expect(box.width).toBeGreaterThanOrEqual(44);
    expect(box.height).toBeGreaterThanOrEqual(44);
    await deep.locator('a.app-back').click();
    await expect(deep).toHaveURL(gate.url + '/bank');
    await deep.close();

    // Ecran precedent, par l'historique, y compris sans reseau (copie).
    await page.goto(gate.url + '/bank');
    await page.goto(gate.url + '/bank/loans');
    await controlled(page);
    await page.goto(gate.url + '/bank/recurring');
    gate.close();
    await arrow.click();
    await expect(page).toHaveURL(gate.url + '/bank/loans');
    await arrow.click();
    await expect(page).toHaveURL(gate.url + '/bank');
    gate.open();

    // Pas sur un ecran large.
    await page.setViewportSize({ width: 1920, height: 1080 });
    await page.goto(gate.url + '/bank/loans');
    await expect(arrow).toBeHidden();
});
