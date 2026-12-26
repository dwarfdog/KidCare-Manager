const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { signIn } = require('./support/typing');

// Clic sur un bouton d'envoi avant l'arrivee du script de la page: l'envoi est retenu, puis rejoue une fois le script
// pret. Les scripts sont retenus par le test; le service worker, qui les rendrait depuis sa copie, est coupe. Compte
// e2e-catalogue (tests/Fixtures/prepare_catalogue_e2e.php).
test.use({ serviceWorkers: 'block' });
const root = path.resolve(__dirname, '../..');
const php = (args) => {
    const result = spawnSync(process.env.PHP_BINARY || 'php', args, { cwd: root, env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error(result.stdout + result.stderr);
};
const entry = JSON.parse(fs.readFileSync(path.join(root, 'public/build/entrypoints.json'), 'utf8')).entrypoints.app.js.map((file) => file.split('/').pop());

/** Retient les scripts (tous, ou seulement ceux charges a la demande) jusqu'a l'appel rendu; compte les envois. */
async function hold(page, all) {
    let release;
    const gate = new Promise((resolve) => { release = resolve; });
    const posts = [];
    page.on('request', (request) => { if (request.method() === 'POST') posts.push(new URL(request.url()).pathname); });
    await page.route(/\/build\/.+\.js/, async (route) => {
        if (all || !entry.includes(new URL(route.request().url()).pathname.split('/').pop())) await gate;
        await route.continue();
    });

    return { release, posts };
}

test.beforeEach(async ({ page }) => {
    php(['tests/Fixtures/prepare_catalogue_e2e.php']);
    php(['bin/console', 'dbal:run-sql', "UPDATE course_product SET package_quantity = 15 WHERE package_quantity = 150 AND content_unit = 'g'", '--env=test']);
    php(['bin/console', 'dbal:run-sql', 'UPDATE course_product SET price_checked_at = NULL', '--env=test']);
    await page.setViewportSize({ width: 1920, height: 1080 });
    await signIn(page, 'e2e-catalogue');
});

for (const all of [false, true]) {
    test('« Ce prix est juste » avant ' + (all ? 'tout script' : 'le script de la liste') + ' : rien ne part, la saisie reste', async ({ page }) => {
        const { release, posts } = await hold(page, all);
        await page.goto('/courses/complete/prices', { waitUntil: 'commit' });
        const rows = page.locator('li[data-row-key]');
        await expect(rows).toHaveCount(2);
        const wrong = rows.filter({ hasText: 'MIMO RAP 150' });
        const each = wrong.locator('input[name$="[unitQuantity]"]');
        await each.fill('150');
        await wrong.getByRole('button', { name: /Ce prix est juste/ }).click({ noWaitAfter: true });
        await page.waitForTimeout(700);
        expect(posts).toEqual([]);
        await expect(each).toHaveValue('150');
        release();
        // Le clic retenu est rejoue par le script: une ligne remplie ne se confirme pas.
        await expect(page.getByText('Vous avez saisi un contenu sur cette ligne')).toBeVisible();
        expect(posts).toEqual([]);
        await rows.filter({ hasText: 'MIMOLETTE VIEILLE' }).getByRole('button', { name: /Ce prix est juste/ }).click();
        await expect(rows).toHaveCount(1);
        await expect(each).toHaveValue('150');
    });

    test('bouton a confirmer avant ' + (all ? 'tout script' : 'son script') + ' : la question est posée, rien ne part sans réponse', async ({ page }) => {
        const { release, posts } = await hold(page, all);
        await page.goto('/courses/stores', { waitUntil: 'commit' });
        const form = page.locator('form[data-controller~="confirm"]').first();
        await form.locator('button[type="submit"], button:not([type])').first().click({ noWaitAfter: true });
        await page.waitForTimeout(700);
        expect(posts).toEqual([]);
        release();
        await expect(page.locator('.swal2-popup')).toBeVisible();
        expect(posts).toEqual([]);
        await page.locator('.swal2-cancel').click();
        await expect(page.locator('.swal2-popup')).toBeHidden();
        expect(posts).toEqual([]);
    });
}

test('ligne redessinée par le script pendant l\'attente : le clic retenu pose sa question', async ({ page }) => {
    const { release, posts } = await hold(page, true);
    // Le premier essai de rejouer le clic attend que le script de la liste ait redessine les lignes.
    await page.addInitScript(() => {
        const plain = window.setInterval.bind(window);
        window.setInterval = (act, delay, ...rest) => plain(delay === 50 ? () => { if (window.redrawn) act(); } : act, delay, ...rest);
    });
    await page.goto('/courses/products/detail', { waitUntil: 'commit' });
    const row = page.locator('tr[data-row-key]').nth(1);
    const name = (await row.locator('[data-cell="name"]').innerText()).trim();
    await row.locator('form[action$="/delete"] button').click({ noWaitAfter: true });
    await page.evaluate(() => {
        const old = document.querySelectorAll('tr[data-row-key]')[1];
        const watch = setInterval(() => { if (!old.isConnected) { clearInterval(watch); window.redrawn = true; } }, 20);
    });
    release();
    await expect(page.locator('.swal2-popup')).toBeVisible();
    await expect(page.locator('.swal2-title')).toContainText(name);
    expect(posts).toEqual([]);
    await page.locator('.swal2-cancel').click();
});

test('ligne disparue pendant l\'attente : rien ne part, et la page le dit', async ({ page }) => {
    const { release, posts } = await hold(page, true);
    await page.goto('/courses/stores', { waitUntil: 'commit' });
    const form = page.locator('form[data-controller~="confirm"]').first();
    await form.locator('button[type="submit"], button:not([type])').first().click({ noWaitAfter: true });
    const said = page.waitForEvent('dialog', { timeout: 8_000 });
    await form.evaluate((one) => document.querySelectorAll('form[action="' + one.getAttribute('action') + '"]').forEach((same) => same.remove()));
    const dialog = await said;
    expect(dialog.message()).toBe('La page a changé pendant son chargement : rien n\'a été envoyé ni enregistré. Réessayez.');
    await dialog.dismiss();
    release();
    expect(posts).toEqual([]);
});

for (const url of ['/courses/receipts', '/courses/complete', '/courses/products/classify', '/courses/complete/prices']) {
    for (const enter of [true, false]) {
        test(url + ' : recherche tapée avant le script' + (enter ? ', puis Entrée' : '') + ', elle reste et s\'applique', async ({ page }) => {
            const { release } = await hold(page, false);
            await page.goto(url, { waitUntil: 'commit' });
            const field = page.locator('input[type="search"][data-row-search-target="input"]');
            await field.fill('zzz introuvable');
            const seen = await page.evaluate(() => { window.same = true; return true; });
            expect(seen).toBe(true);
            if (enter) await field.press('Enter');
            await page.waitForTimeout(400);
            release();
            await expect(page).toHaveURL(/q=zzz/);
            await expect(field).toHaveValue('zzz introuvable');
            expect(await page.evaluate(() => window.same === true), 'page non rechargée').toBe(true);
        });
    }
}

test('script jamais arrivé : rien ne part, et la page le dit', async ({ page }) => {
    const { release, posts } = await hold(page, true);
    await page.goto('/courses/complete/prices', { waitUntil: 'commit' });
    const said = page.waitForEvent('dialog', { timeout: 15_000 });
    await page.locator('li[data-row-key]').first().getByRole('button', { name: /Ce prix est juste/ }).click({ noWaitAfter: true });
    const dialog = await said;
    expect(dialog.message()).toBe('La page n\'a pas fini de se charger : rien n\'a été envoyé ni enregistré. Vérifiez la connexion, puis réessayez.');
    await dialog.dismiss();
    expect(posts).toEqual([]);
    release();
});

// Ce que l'appareil garde pour ouvrir l'application sans reseau: copies de pages et contenu d'IndexedDB.
const kept = (page) => page.evaluate(async () => {
    const found = [];
    for (const name of (await caches.keys()).filter((one) => one.startsWith('maisonnee-pages'))) found.push(...(await (await caches.open(name)).keys()).map((one) => one.url));
    if ((await indexedDB.databases()).some((one) => one.name === 'courses-hors-ligne')) {
        const database = await new Promise((resolve, reject) => { const open = indexedDB.open('courses-hors-ligne'); open.onsuccess = () => resolve(open.result); open.onerror = () => reject(open.error); });
        for (const store of database.objectStoreNames) found.push(...await new Promise((resolve) => { const read = database.transaction(store).objectStore(store).getAllKeys(); read.onsuccess = () => resolve(read.result.map((key) => store + ':' + key)); }));
        database.close();
    }
    return found;
});

// Pose sur l'appareil une page gardee et une donnee d'IndexedDB, puis ouvre l'adresse sans attendre ses scripts.
async function openWithCopy(page, url) {
    await page.goto('/courses');
    await expect.poll(() => page.evaluate(async () => (await indexedDB.databases()).some((one) => one.name === 'courses-hors-ligne'))).toBe(true);
    await page.evaluate(async () => {
        await (await caches.open('maisonnee-pages-v2')).put('/courses', new Response('copie', { headers: { 'X-Garde-Le': String(Date.now()) } }));
        const database = await new Promise((resolve, reject) => { const open = indexedDB.open('courses-hors-ligne'); open.onsuccess = () => resolve(open.result); open.onerror = () => reject(open.error); });
        await new Promise((resolve, reject) => { const write = database.transaction('meta', 'readwrite'); write.objectStore('meta').put('copie', 'essai'); write.oncomplete = resolve; write.onerror = () => reject(write.error); });
        database.close();
    });
    const held = await hold(page, true);
    await page.goto(url, { waitUntil: 'commit' });
    expect((await kept(page)).length).toBeGreaterThanOrEqual(2);
    return held;
}

for (const url of ['/login', '/bank']) {
    test('déconnexion demandée avant tout script sur ' + url + ' : retenue, puis la copie de l\'appareil est effacée', async ({ page }) => {
        const { release } = await openWithCopy(page, url);
        const link = page.locator('a[href*="/logout"]').first();
        // Le lien du menu personnel est masque tant que son script n'est pas la.
        await link.evaluate((element) => element.click());
        await page.waitForTimeout(1500);
        await expect(page).toHaveURL(new RegExp(url + '$'));
        await expect(link).toHaveAttribute('aria-busy', 'true');
        expect(await kept(page)).toContain('meta:essai');
        release();
        await expect(page.locator('body')).toHaveClass(/is-visitor/);
        await expect(page).toHaveURL(/:\d+\/$/);
        expect(await kept(page)).toEqual([]);
    });
}

test('déconnexion demandée, script jamais arrivé : elle a lieu au bout de dix secondes', async ({ page }) => {
    const { release } = await openWithCopy(page, '/login');
    await page.getByRole('link', { name: 'Se déconnecter' }).click({ noWaitAfter: true });
    await page.waitForTimeout(7000);
    await expect(page).toHaveURL(/\/login$/);
    await expect(page).toHaveURL(/:\d+\/$/, { timeout: 8000 });
    await expect(page.locator('body')).toHaveClass(/is-visitor/);
    release();
});

test('sans JavaScript, le bouton envoie son formulaire', async ({ browser, page, baseURL }) => {
    const plain = await browser.newContext({ baseURL, javaScriptEnabled: false, storageState: await page.context().storageState() });
    const bare = await plain.newPage();
    await bare.goto('/courses/complete/prices');
    await expect(bare.locator('li[data-row-key]')).toHaveCount(2);
    await bare.locator('li[data-row-key]').first().getByRole('button', { name: /Ce prix est juste/ }).click();
    await expect(bare.locator('li[data-row-key]')).toHaveCount(1);
    await plain.close();
});
