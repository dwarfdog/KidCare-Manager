const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { openGate } = require('./support/gate');

// « Mes courses » sur telephone: lignes courtes, rangee des trois vues, barre du bas en magasin, menus entiers a
// l'ecran, et aucune erreur de page, en ligne comme sur la copie de l'appareil.
const PORT = Number(process.env.E2E_PORT || 8099);
const PHONE = { width: 360, height: 740 };
const output = (info, name) => {
    const directory = process.env.SHOP_LIST_OUTPUT;
    if (!directory) return info.outputPath(name);
    fs.mkdirSync(directory, { recursive: true });
    return path.join(directory, name);
};
const noSideScroll = (page) => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth);
const heights = (locator) => locator.evaluateAll((cells) => cells.filter((cell) => cell.getClientRects().length).map((cell) => Math.round(cell.getBoundingClientRect().height)));
// L'element qui recoit vraiment un toucher au centre de la cible.
const reachable = (locator) => locator.evaluate((element) => {
    const box = element.getBoundingClientRect();
    const hit = document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2);
    return element === hit || element.contains(hit);
});
const views = (page) => page.getByRole('group', { name: 'Affichage' });
const both = async (page, info, name) => {
    await page.waitForTimeout(400);
    await page.screenshot({ path: output(info, name + '-clair.png') });
    await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
    await page.waitForTimeout(400);
    await page.screenshot({ path: output(info, name + '-sombre.png') });
    await page.evaluate(() => document.documentElement.removeAttribute('data-theme'));
};
const login = async (page, base = '') => {
    await page.goto(base + '/login');
    await page.getByLabel('Identifiant').fill('e2e-parent');
    await page.getByLabel('Mot de passe').fill('e2e-password');
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).toHaveURL(base + '/');
};

const shopOf = (page, read) => page.evaluate((code) => new Function('shop', 'return ' + code)(window.Alpine.$data(document.querySelector('.shop-root'))), read);

let gate;
test.beforeAll(async () => {
    const result = spawnSync('php', [path.join(__dirname, '..', 'Fixtures', 'prepare_shop_e2e.php')], { cwd: path.join(__dirname, '..', '..'), env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error('Preparation impossible:\n' + result.stdout + '\n' + result.stderr);
    gate = await openGate(PORT + 100, PORT);
});
test.afterAll(async () => { await gate.stop(); });

test('on a phone: one row of views, short lines, a line opened, menus fully on screen', async ({ page }, info) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.setViewportSize(PHONE);
    await login(page);
    await page.goto('/courses');
    await expect(views(page).getByRole('button')).toHaveCount(3);
    await both(page, info, 'vues-produits-360');

    // Les deux menus du haut, au-dessus de la rangee des vues et entiers a l'ecran.
    await page.getByRole('button', { name: 'Listes de courses' }).click();
    const all = page.getByRole('link', { name: 'Toutes les listes' });
    await expect(all).toBeVisible();
    await expect.poll(() => reachable(all)).toBe(true);
    await page.waitForTimeout(400);
    await page.screenshot({ path: output(info, 'vues-menu-listes-360.png') });
    await page.keyboard.press('Escape');
    const plus = page.getByRole('button', { name: /^Nouveau/ });
    const menu = page.locator('.app-topbar [role="menu"]').first();
    const whole = async () => {
        await plus.click();
        await expect(menu).toBeVisible();
        const box = await menu.boundingBox();
        expect(box.x).toBeGreaterThanOrEqual(0);
        expect(box.x + box.width).toBeLessThanOrEqual(PHONE.width);
        for (const item of await menu.getByRole('menuitem').all()) await expect.poll(() => reachable(item)).toBe(true);
    };
    await whole();
    await page.screenshot({ path: output(info, 'vues-menu-nouveau-360.png') });
    await page.keyboard.press('Escape');

    await views(page).getByRole('button', { name: /^Ma liste/ }).click();
    const list = page.locator('aside[aria-label="Ma liste"]');
    await expect(list.getByText('J\'y vais')).toHaveCount(0);
    const rows = await heights(list.locator('li:has(> div [data-line-brief])'));
    info.annotations.push({ type: 'preparation', description: rows.join(' ') });
    console.log('hauteurs preparation', rows.join(' '), 'premiere ligne y', (await list.locator('li:has([data-line-brief])').first().boundingBox()).y);
    // La plus haute: les pommes, avec leur raison et « Aussi sur la liste dans une autre unité ».
    expect(Math.max(...rows)).toBeLessThanOrEqual(140);
    await expect(list.locator('li').filter({ has: page.getByRole('button', { name: 'Lait demi-écrémé', exact: true }) }).locator('[data-line-deposit]')).toHaveText(/^\+ 1,50\s€ de consigne$/);
    expect(await noSideScroll(page)).toBe(true);
    await both(page, info, 'vues-liste-360');
    const pasta = list.locator('li').filter({ has: page.getByRole('button', { name: 'Coquillettes', exact: true }) }).first();
    await pasta.getByRole('button', { name: 'Coquillettes', exact: true }).click();
    await expect(pasta.getByRole('link', { name: 'Fiche du catalogue' })).toBeVisible();
    for (const control of await pasta.locator('button:visible, a:visible').all()) expect((await control.boundingBox()).height).toBeGreaterThanOrEqual(44);
    await pasta.scrollIntoViewIfNeeded();
    expect(await noSideScroll(page)).toBe(true);
    await both(page, info, 'vues-ligne-ouverte-360');
    await pasta.getByRole('button', { name: 'Coquillettes', exact: true }).click();
    await expect(pasta.getByRole('link', { name: 'Fiche du catalogue' })).toHaveCount(0);

    // En magasin: la barre du bas ne couvre aucune ligne une fois la page defilee, le menu du haut reste entier.
    await views(page).getByRole('button', { name: 'En magasin' }).click();
    const shop = page.locator('section[aria-label="Ma liste en magasin"]');
    await expect(shop).toBeVisible();
    const lines = await heights(shop.locator('ul li'));
    console.log('hauteurs magasin', lines.join(' '), 'premiere ligne y', (await shop.locator('ul li').first().boundingBox()).y);
    expect(await noSideScroll(page)).toBe(true);
    await both(page, info, 'vues-magasin-360');
    await whole();
    await page.keyboard.press('Escape');
    const bar = page.locator('[data-shop-bar]');
    for (const name of ['Scanner', 'Ajouter un article hors catalogue']) expect((await bar.getByRole('button', { name }).boundingBox()).height).toBeGreaterThanOrEqual(44);
    await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
    const last = await shop.locator('ul li:visible').last().boundingBox();
    expect(last.y + last.height).toBeLessThanOrEqual((await bar.boundingBox()).y);
    await page.screenshot({ path: output(info, 'vues-magasin-bas-360.png') });
    await bar.getByRole('button', { name: 'Ajouter un article hors catalogue' }).click();
    await expect(page.getByRole('dialog', { name: 'Ajouter un article' })).toBeVisible();
    await page.waitForTimeout(400);
    await page.screenshot({ path: output(info, 'vues-magasin-ajout-360.png') });
    await page.keyboard.press('Escape');

    // La fiche dit d'abord d'ou vient le prix de la ligne.
    await shop.getByRole('link', { name: 'Fiche de Coquillettes' }).first().click();
    await expect(page.locator('[data-card-line-facts]')).toContainText(/Dans votre liste : 2 × Coquillettes/);
    await expect(page.locator('[data-card-line-facts]')).toContainText('Total de la ligne : 2 × 0,89 € = 1,78');
    await expect(page.locator('[data-card-line-facts]')).toContainText(/Prix du ticket du \d\d\/\d\d\/\d{4}/);
    await both(page, info, 'vues-fiche-360');
    await page.keyboard.press('Escape');
    await page.getByRole('button', { name: 'Retour à la préparation de la liste' }).click();
    await expect(list).toBeVisible();

    await page.setViewportSize({ width: 1920, height: 1080 });
    await both(page, info, 'vues-liste-1920');
    await pasta.getByRole('button', { name: 'Coquillettes', exact: true }).click();
    await page.screenshot({ path: output(info, 'vues-ligne-ouverte-1920.png') });
    await views(page).getByRole('button', { name: 'En magasin' }).click();
    await both(page, info, 'vues-magasin-1920');
    expect(errors).toEqual([]);
});

test('the page has no error, online and from the copy kept on the device', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('console', (message) => { if (message.type() === 'warning' && /Alpine Expression Error/.test(message.text())) errors.push(message.text()); });
    await page.setViewportSize(PHONE);
    await login(page, gate.url);
    await page.goto(gate.url + '/courses');
    await page.evaluate(async () => { await navigator.serviceWorker.ready; });
    await page.waitForFunction(() => navigator.serviceWorker.controller !== null);
    await page.goto(gate.url + '/courses');
    await expect.poll(() => page.evaluate(async () => Boolean(await caches.match('/courses', { ignoreVary: true }))), { timeout: 20_000 }).toBe(true);
    gate.close();
    await page.goto(gate.url + '/courses');
    await expect(page.locator('.app-network')).toContainText('Hors ligne', { timeout: 20_000 });
    // Sans reseau, les familles filtrent toujours; un produit en paquets s'ajoute a la piece, un produit vendu au poids
    // au kilo.
    await page.getByLabel('Famille :').selectOption('all');
    const added = await page.evaluate(async () => {
        const shop = window.Alpine.$data(document.querySelector('.shop-root'));
        const units = {};
        for (const name of ['Beurre doux', 'Farine', 'Pommes']) {
            const item = shop.items.find((one) => one.name === name);
            for (const line of shop.listItems.filter((one) => one.key === item.key)) await shop.remove(line);
            await shop.add(item);
            const line = shop.lineOf(item.key);
            units[name] = [line.qty, line.unit];
        }
        return units;
    });
    expect(added).toEqual({ 'Beurre doux': [1, 'piece'], Farine: [1, 'piece'], Pommes: [1, 'kg'] });
    for (const name of [/^Ma liste/, 'En magasin', 'Catalogue']) await views(page).getByRole('button', { name }).click();
    expect(errors).toEqual([]);
    gate.open();
});

test('the page title stays announced in the shop on a phone, and the two views fit a touch screen as wide as a desktop', async ({ browser }) => {
    const base = 'http://127.0.0.1:' + PORT;
    const context = await browser.newContext({ viewport: { width: 1180, height: 820 }, hasTouch: true, isMobile: true, serviceWorkers: 'block' });
    const page = await context.newPage();
    await login(page, base);
    await page.goto(base + '/courses');
    const pair = views(page).filter({ visible: true }).getByRole('button');
    await expect(pair).toHaveText([/Préparer/, /En magasin/]);
    expect.soft(await pair.evaluateAll((all) => all.filter((one) => one.scrollWidth > one.clientWidth).map((one) => one.textContent.trim()))).toEqual([]);
    await page.setViewportSize(PHONE);
    await views(page).getByRole('button', { name: 'En magasin' }).click();
    await expect(page.locator('body')).toHaveClass(/course-shopping/);
    await expect(page.getByRole('heading', { level: 1, name: 'Mes courses' })).toHaveCount(1);
    await context.close();
});

test('families: one row of tabs on a desktop, with the keyboard, and a list on a phone', async ({ page }, info) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.setViewportSize({ width: 1920, height: 1080 });
    await login(page);
    await page.goto('/courses');
    const tabs = page.getByRole('tablist', { name: 'Famille' }).getByRole('tab');
    const chosen = page.getByRole('tab', { selected: true });
    await expect(tabs.first()).toHaveText('Tout');
    await expect(tabs.nth(1)).toContainText('Mes habituels');
    await expect(chosen).toContainText('Mes habituels');
    expect(new Set(await tabs.evaluateAll((cells) => cells.map((cell) => cell.offsetTop))).size).toBe(1);
    await tabs.first().click();
    await expect(chosen).toHaveText('Tout');
    const all = await page.locator('#shop-products article').count();
    await tabs.first().press('End');
    await expect(chosen).toHaveText(await tabs.last().textContent());
    await expect.poll(() => page.locator('#shop-products article').count()).toBeLessThan(all);
    await both(page, info, 'familles-1920');
    // Une fenetre moins large: la rangee defile, elle ne passe pas sur deux lignes.
    await page.setViewportSize({ width: 1024, height: 800 });
    expect(new Set(await tabs.evaluateAll((cells) => cells.map((cell) => cell.offsetTop))).size).toBe(1);
    expect(await noSideScroll(page)).toBe(true);
    await both(page, info, 'familles-1024');

    await page.setViewportSize(PHONE);
    await expect(page.getByRole('tablist', { name: 'Famille' })).toBeHidden();
    const select = page.getByLabel('Famille :');
    expect((await select.boundingBox()).height).toBeGreaterThanOrEqual(44);
    const family = await shopOf(page, 'shop.families[0].id');
    await select.selectOption(family);
    expect(await shopOf(page, 'shop.family')).toBe(family);
    expect(await noSideScroll(page)).toBe(true);
    await both(page, info, 'familles-360');
    // Le catalogue a le meme filtre.
    await page.goto('/courses/products');
    await expect(page.getByLabel('Famille :')).toBeVisible();
    await both(page, info, 'familles-catalogue-360');
    expect(errors).toEqual([]);
});
