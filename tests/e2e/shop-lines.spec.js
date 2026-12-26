const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { contrasts } = require('./support/contrast');

// « Mes courses »: ce que dit une ligne courte (calcul, prix d'un autre magasin de l'enseigne, article pris), le choix
// du parcours, l'ajout en magasin au clavier, le lecteur de code-barres lisible, et les prix comptes sans reseau.
const PHONE = { width: 360, height: 740 };
const DESKTOP = { width: 1920, height: 1080 };

test.beforeAll(() => {
    const result = spawnSync('php', [path.join(__dirname, '..', 'Fixtures', 'prepare_shop_lines_e2e.php')], { cwd: path.join(__dirname, '..', '..'), env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error('Preparation impossible:\n' + result.stdout + '\n' + result.stderr);
});

const login = async (page) => {
    await page.goto('/login');
    await page.getByLabel('Identifiant').fill('e2e-parent');
    await page.getByLabel('Mot de passe').fill('e2e-password');
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).toHaveURL('/');
};
const read = (page, code) => page.evaluate((source) => new Function('shop', 'return ' + source)(window.Alpine.$data(document.querySelector('.shop-root'))), code);
const list = (page) => page.locator('aside[aria-label="Ma liste"]');
const inShop = (page) => page.locator('section[aria-label="Ma liste en magasin"]');
const row = (page, name) => list(page).locator('li').filter({ has: page.getByRole('button', { name, exact: true }) }).first();
const fits = (page) => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth);
const dark = async (page, on) => { await page.evaluate((theme) => { document.documentElement.dataset.theme = theme; }, on ? 'dark' : 'light'); await page.waitForTimeout(250); };
// Boutons visibles dont le texte sort du cadre.
const spilled = (page) => page.evaluate(() => [...document.querySelectorAll('.shop-root button, [role="dialog"] button')].filter((button) => button.checkVisibility() && getComputedStyle(button).overflowX === 'visible' && button.scrollWidth > button.clientWidth + 1).map((button) => button.textContent.trim() || button.getAttribute('aria-label')));
const euros = (value) => value.toFixed(2).replace('.', ',');
const tidy = (text) => text.replace(/\s+/g, ' ').trim();
const open = async (page, size) => {
    await page.setViewportSize(size);
    await page.goto('/courses');
    if (size.width < 1024) await page.getByRole('group', { name: 'Affichage' }).getByRole('button', { name: /^Ma liste/ }).click();
    await expect(list(page)).toBeVisible();
};

for (const size of [PHONE, DESKTOP]) {
    test('a short line says how its amount is made, and where a borrowed price was seen (' + size.width + ' px)', async ({ page }) => {
        await login(page);
        await open(page, size);
        await expect(list(page).getByText('Le montant est le total de la ligne.')).toBeVisible();
        const milk = row(page, 'Lait demi-écrémé');
        await expect(milk.locator('[data-price="total"]')).toHaveText(/^4,74\s€$/);
        await expect(milk.locator('[data-line-calc]')).toBeVisible();
        await expect(milk.locator('[data-line-calc]')).toHaveText(/^6 × 0,79\s€ ·$/);
        // Un seul article: le montant est son prix, il n'y a pas de calcul a montrer.
        await expect(row(page, 'Pâté de campagne').locator('[data-line-calc]')).toBeHidden();
        // Chez Lidl Exempleville la farine n'a qu'un prix trop ancien: celui de l'autre Lidl compte, et c'est dit.
        await expect(row(page, 'Farine').locator('[data-line-borrowed]')).toHaveText('prix vu chez Lidl Autreville');
        await expect(row(page, 'Farine').locator('[data-price="total"]')).toHaveText(/^0,72\s€$/);
        await expect(row(page, 'Lait demi-écrémé').locator('[data-line-borrowed]')).toBeHidden();
        expect(await fits(page)).toBe(true);
        expect(await spilled(page)).toEqual([]);
        // Titres de la page, dans l'ordre, sans niveau saute.
        const levels = await page.locator('h1, h2, h3, h4').evaluateAll((titles) => titles.filter((title) => title.checkVisibility()).map((title) => Number(title.tagName[1])));
        levels.forEach((level, index) => expect(level - (index ? levels[index - 1] : 0)).toBeLessThanOrEqual(1));
        await expect(list(page).getByRole('heading', { level: 2 }).first()).toBeVisible();

        // La feuille imprimee le dit aussi.
        await page.emulateMedia({ media: 'print' });
        await expect(page.locator('.shop-print-line').filter({ hasText: 'Farine' })).toContainText('Prix vu chez Lidl Autreville');
        await page.emulateMedia({ media: 'screen' });

        await page.getByRole('button', { name: 'En magasin' }).first().click();
        const shopMilk = inShop(page).locator('li').filter({ hasText: 'Lait demi-écrémé' });
        await expect(shopMilk.locator('[data-line-calc]')).toHaveText(/^= 6 × 0,79\s€$/);
        const flour = inShop(page).locator('li').filter({ hasText: 'Farine' });
        await expect(flour.locator('[data-line-borrowed]')).toHaveText('prix vu chez Lidl Autreville');
        await expect(inShop(page)).toContainText('le montant en gras est le total de la ligne');
        expect(await spilled(page)).toEqual([]);
        expect(await fits(page)).toBe(true);
        await flour.getByRole('link', { name: 'Fiche de Farine' }).click();
        await expect(page.locator('[data-card-line-facts]')).toContainText('Prix vu chez Lidl Autreville');
    });
}

test('each choice of shops shows its total, and its gain in full words', async ({ page }) => {
    await login(page);
    await open(page, PHONE);
    await page.locator('[aria-controls="course-where"]').click();
    const choices = page.getByRole('radiogroup', { name: 'Nombre de magasins' }).getByRole('radio');
    const routes = await read(page, 'shop.plan.routes.map((route) => ({ total: route.total, gain: route.gain }))');
    expect(routes.length).toBeGreaterThan(1);
    for (const [index, route] of routes.entries()) {
        const text = tidy(await choices.nth(index).textContent());
        expect(text).toContain(euros(route.total) + ' €');
        expect(text).not.toContain('−');
        if (index > 0) expect(text).toContain(euros(route.gain) + ' € de moins qu\'en ' + index + ' magasin');
    }
    expect(await fits(page)).toBe(true);
});

test('a ticked line and the barcode reader can be read in both themes', async ({ page }) => {
    await login(page);
    await open(page, PHONE);
    await read(page, 'shop.toggle(shop.listItems.find((line) => line.name === "Œufs"))');
    await expect(row(page, 'Œufs').getByRole('button', { name: 'Œufs', exact: true })).toHaveClass(/line-through/);
    await expect(row(page, 'Œufs')).toHaveCSS('opacity', '1');
    for (const on of [false, true]) {
        await dark(page, on);
        expect.soft(await contrasts(page, 'aside[aria-label="Ma liste"] ul'), 'lignes, sombre: ' + on).toEqual([]);
    }
    await dark(page, false);
    await page.getByRole('button', { name: 'En magasin' }).first().click();
    await page.route('**/barcode/**', (route) => route.fulfill({ json: { found: false, certainty: 'none', candidates: [], off: { name: 'Biscuits inventés', brand: 'Marque Test', quantity: '200 g' } } }));
    await page.locator('[data-shop-bar]').getByRole('button', { name: 'Scanner' }).click();
    const reader = page.getByRole('dialog', { name: 'Lire un code-barres' });
    await expect(reader).toBeVisible();
    expect(await spilled(page)).toEqual([]);
    for (const step of ['ouvert', 'refuse', 'inconnu']) {
        if (step === 'refuse') {
            await reader.getByRole('textbox').fill('123');
            await reader.getByRole('button', { name: 'Chercher' }).click();
            await expect(reader.getByRole('status')).toContainText('pas valide');
        }
        if (step === 'inconnu') {
            await reader.getByRole('textbox').fill('3017620422003');
            await reader.getByRole('button', { name: 'Chercher' }).click();
            await expect(reader).toContainText('Ce code ne correspond à aucun de vos articles.');
        }
        for (const on of [false, true]) {
            await dark(page, on);
            expect.soft(await contrasts(page, '[role="dialog"][aria-label="Lire un code-barres"]'), step + ', sombre: ' + on).toEqual([]);
        }
        await dark(page, false);
    }
});

test('adding in the shop: the keyboard stays in the window, then goes back where it was', async ({ page }) => {
    await login(page);
    await open(page, DESKTOP);
    await page.getByRole('button', { name: 'En magasin' }).first().click();
    const opener = page.locator('[data-shop-bar]').getByRole('button', { name: 'Ajouter un article hors catalogue' });
    await opener.focus();
    await page.keyboard.press('Enter');
    const dialog = page.getByRole('dialog', { name: 'Ajouter un article' });
    await expect(dialog.getByRole('textbox')).toBeFocused();
    for (let step = 0; step < 6; step += 1) {
        await page.keyboard.press('Tab');
        expect(await dialog.evaluate((element) => element.contains(document.activeElement))).toBe(true);
    }
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(opener).toBeFocused();
});

test('the search counts types of product, or articles in detail', async ({ page }) => {
    await login(page);
    await open(page, DESKTOP);
    await read(page, 'shop.q = "zzzzqqq"');
    await expect(page.getByText('0 type de produit pour « zzzzqqq »')).toBeVisible();
});

test('without a network an ended offer no longer counts, and the device finds the totals of the server', async ({ page, context }) => {
    await page.clock.install();
    await login(page);
    await open(page, DESKTOP);
    await expect.poll(() => read(page, 'shop.queueReady && shop.priceBook !== null')).toBe(true);
    const plan = 'JSON.parse(JSON.stringify({ single: shop.plan.single, routes: shop.plan.routes, advised: shop.plan.advised }))';
    const server = await read(page, plan);
    // Prix empruntes a l'autre Lidl compris: l'appareil, seul, trouve les memes magasins et les memes totaux.
    await context.setOffline(true);
    await expect.poll(() => read(page, 'shop.offline')).toBe(true);
    const local = await read(page, '(() => { shop.pendingCount += 1; shop.refreshPlan(); const plan = ' + plan + '; shop.pendingCount -= 1; shop.refreshPlan(); return plan; })()');
    expect(local).toEqual(server);

    const milk = row(page, 'Lait demi-écrémé');
    await expect(milk.locator('[data-price="total"]')).toHaveText(/^4,74\s€$/);
    const before = await read(page, 'shop.readingTotal');
    // Quatre jours plus tard, la page toujours ouverte: 6 × 0,95 €, le prix du ticket.
    await page.clock.setSystemTime(Date.now() + 4 * 86400000);
    await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
    await expect(milk.locator('[data-price="total"]')).toHaveText(/^5,70\s€$/);
    expect(await read(page, 'shop.readingTotal')).toBeCloseTo(before + 0.96, 2);
    await expect(milk).not.toContainText('Promotion');
    // Une ligne ajoutee ce jour-la, chiffree par le releve garde sur l'appareil, aussi.
    const key = await read(page, 'shop.listItems.find((line) => line.name === "Lait demi-écrémé").key');
    expect(await read(page, 'Object.values(shop.bookPrices("' + key + '", null).prices).map((price) => price.total)')).not.toContain(0.79);
});

test('the application restarting behind the web server: the gesture is kept, then sent with the time of the device', async ({ page }) => {
    await login(page);
    await open(page, DESKTOP);
    await expect.poll(() => read(page, 'shop.queueReady')).toBe(true);
    const eggs = 'shop.listItems.find((line) => line.name === "Beurre doux")';
    const quantity = await read(page, eggs + '.qty');
    let sent = null;
    await page.route('**/items/*', (route) => route.fulfill({ status: 502, contentType: 'text/html', body: '<h1>502 Bad Gateway</h1>' }));
    await page.route('**/shop/replay', (route) => { sent = route.request().postDataJSON(); return route.continue(); });
    await read(page, 'shop.bump(' + eggs + ', 1)');
    // Le geste n'est pas perdu: garde sur l'appareil, il part des que l'application repond.
    await expect.poll(() => sent && sent.actions.map((action) => action.op), { timeout: 30000 }).toEqual(['step']);
    expect(Math.abs(Date.parse(sent.now) - Date.now())).toBeLessThan(30000);
    await expect.poll(() => read(page, 'shop.pendingCount')).toBe(0);
    await page.unroute('**/items/*');
    await page.goto('/courses');
    expect(await read(page, eggs + '.qty')).toBeGreaterThan(quantity);
});

test('archiving a list sends it as it was shown', async ({ page }) => {
    await login(page);
    await open(page, DESKTOP);
    await expect.poll(() => read(page, 'shop.queueReady')).toBe(true);
    const shown = await read(page, 'JSON.parse(JSON.stringify(shop.listItems.map((line) => [line.id, line.qty])))');
    let action = null;
    await page.route('**/shop/replay', (route) => { action = route.request().postDataJSON().actions.find((one) => one.op === 'list.archive') || action; return route.abort(); });
    read(page, 'void shop.archiveList()');
    await page.getByRole('button', { name: 'Archiver', exact: true }).click();
    await expect.poll(() => action !== null).toBe(true);
    expect(action.base.name).toBe('Courses du samedi');
    expect(action.base.lines.map((line) => [line.id, line.qty])).toEqual(shown);
});
