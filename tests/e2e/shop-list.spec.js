const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// La liste de courses: deux prix par ligne (article, unite de mesure), et la feuille imprimee, sans reseau compris.
// Captures et PDF dans SHOP_LIST_OUTPUT (sinon dans les resultats de Playwright).
const output = (info, name) => {
    const directory = process.env.SHOP_LIST_OUTPUT;
    if (!directory) return info.outputPath(name);
    fs.mkdirSync(directory, { recursive: true });
    return path.join(directory, name);
};

test.beforeAll(() => {
    const result = spawnSync('php', [path.join(__dirname, '..', 'Fixtures', 'prepare_shop_e2e.php')], { cwd: path.join(__dirname, '..', '..'), env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error(`Preparation de la liste impossible:\n${result.stdout}\n${result.stderr}`);
});

test.beforeEach(async ({ page }) => {
    await page.goto('/login');
    await page.getByLabel('Identifiant').fill('e2e-parent');
    await page.getByLabel('Mot de passe').fill('e2e-password');
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).toHaveURL('/');
});

const line = (page, name) => page.locator('aside[aria-label="Ma liste"] li').filter({ has: page.getByRole('button', { name, exact: true }) });
const unfold = (page, item, name) => item.getByRole('button', { name, exact: true }).click();
const noSideScroll = (page) => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth);

test('every line shows the article price and the measure price, on a phone and on a desktop', async ({ page }, info) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.setViewportSize({ width: 1920, height: 1080 });
    await page.goto('/courses');
    const pasta = line(page, 'Coquillettes').first();
    await expect(pasta).toContainText('Combino · 500 g');
    await unfold(page, pasta, 'Coquillettes');
    await expect(pasta).toContainText('Article le moins cher : Combino · 500 g');
    await expect(pasta.locator('[data-price="article"]').first()).toHaveText('0,89 € l\'article');
    await expect(pasta.locator('[data-price="measure"]').first()).toHaveText('1,78 € / kg');
    await expect(pasta).toContainText('2 × 0,89 €');
    await unfold(page, line(page, 'Coquillettes').nth(1), 'Coquillettes');
    await expect(line(page, 'Coquillettes').nth(1)).toContainText('Article choisi : Panzani · 1 kg');
    await expect(line(page, 'Pâté de campagne')).toContainText('Prix / kg inconnu');
    await expect(line(page, 'Farine')).toContainText('Prix ancien');
    await unfold(page, line(page, 'Lait demi-écrémé'), 'Lait demi-écrémé');
    // Un seul article a un prix dans ce magasin: il n'est pas dit le moins cher.
    await expect(line(page, 'Lait demi-écrémé')).toContainText('Article connu : Milbona · 1 l');
    await expect(line(page, 'Lait demi-écrémé')).toContainText('Promotion jusqu\'au');
    await expect(pasta).toContainText('Prix dans 1 autre magasin');
    await expect(pasta).toContainText('Auchan Exempleville');
    await expect(pasta).toContainText('2,10 € l\'article');
    await page.screenshot({ path: output(info, 'preparation-ordinateur.png') });

    await page.setViewportSize({ width: 360, height: 800 });
    await page.getByRole('button', { name: /Ma liste/ }).click();
    expect(await noSideScroll(page)).toBe(true);
    await line(page, 'Coquillettes').first().scrollIntoViewIfNeeded();
    await page.screenshot({ path: output(info, 'preparation-telephone.png') });
    await page.getByRole('button', { name: 'En magasin' }).click();
    await expect(page.locator('section[aria-label="Ma liste en magasin"] [data-price="measure"]').filter({ hasText: '1,78 € / kg' })).toBeVisible();
    expect(await noSideScroll(page)).toBe(true);
    await page.screenshot({ path: output(info, 'magasin-telephone.png') });
    await page.setViewportSize({ width: 1920, height: 1080 });
    await page.screenshot({ path: output(info, 'magasin-ordinateur.png') });
    expect(errors).toEqual([]);
});

test('the printed sheet holds every line, by shop then by aisle, and follows gestures made offline', async ({ page, context }, info) => {
    await page.goto('/courses');
    const state = await page.evaluate(() => JSON.parse(document.getElementById('course-shop-config').textContent).state);
    await expect(page.locator('.shop-print')).toBeHidden();
    await page.emulateMedia({ media: 'print' });
    const sheet = page.locator('.shop-print');
    await expect(sheet).toBeVisible();
    await expect(page.locator('aside[aria-label="Ma liste"]')).toBeHidden();
    await expect(sheet).toContainText('Courses du samedi');
    await expect(sheet).toContainText(state.items.length + ' article' + (state.items.length > 1 ? 's' : ''));
    await expect(sheet).toContainText('Imprimé le ' + new Date().toLocaleDateString('fr-FR'));

    // Chaque ligne de la liste, une fois et une seule, dans le bloc de son magasin.
    await expect(sheet.locator('.shop-print-line')).toHaveCount(state.items.length);
    const printed = await sheet.locator('table').evaluateAll((tables) => tables.map((table) => ({
        store: table.querySelector('.shop-print-store').textContent,
        lines: [...table.querySelectorAll('.shop-print-line strong')].map((cell) => cell.textContent),
    })));
    const route = state.routes[state.advised - 1];
    for (const store of route.stores) {
        const names = state.items.filter((item) => route.assign[item.id] === store.id).map((item) => item.name).sort();
        expect([...printed.find((block) => block.store === store.name).lines].sort()).toEqual(names);
    }
    // Un prix connu mais pas compte (autre magasin, prix ancien, pieces pour un vendu au poids), puis aucun prix nulle
    // part.
    expect(printed.find((block) => block.store === 'Sans prix compté dans les magasins choisis').lines.sort()).toEqual(['Café moulu', 'Farine', 'Pommes']);
    expect(printed.find((block) => block.store === 'Sans magasin connu').lines).toEqual(['Bougies d\'anniversaire']);
    // Les rayons d'un magasin dans l'ordre du mode « En magasin ».
    const aisles = (selector) => page.locator(selector).evaluateAll((titles) => titles.map((title) => title.textContent));
    expect(await aisles('.shop-print table:first-of-type .shop-print-aisle')).toEqual(await aisles('section[aria-label="Ma liste en magasin"] h2:has-text("Lidl") >> xpath=../.. >> h3'));
    const pasta = sheet.locator('.shop-print-line').filter({ hasText: 'Combino · 500 g' });
    await expect(pasta).toContainText('0,89 €');
    await expect(pasta).toContainText('1,78 € / kg');
    // La consigne: 6 paquets de lait, 2 plaquettes de beurre pour 0,5 kg; jamais dans le total.
    await expect(sheet.locator('.shop-print-line').filter({ hasText: 'Lait demi-écrémé' })).toContainText(/\+ 1,50\s€ de consigne, hors du total/);
    await expect(sheet.locator('.shop-print-line').filter({ hasText: 'Beurre doux' })).toContainText(/\+ 0,20\s€ de consigne/);
    await page.pdf({ path: output(info, 'liste-imprimee.pdf'), preferCSSPageSize: true });

    // Repartition en deux magasins choisie a l'ecran: un bloc et un total par magasin.
    await page.emulateMedia({ media: 'screen' });
    await page.getByRole('radio', { name: /^2 magasins/ }).click();
    await page.emulateMedia({ media: 'print' });
    for (const store of state.routes[1].stores) {
        const block = sheet.locator('table').filter({ has: page.locator('.shop-print-store', { hasText: store.name }) });
        await expect(block.locator('.shop-print-line')).toHaveCount(store.items.length);
        await expect(block.locator('.shop-print-total td')).toHaveText(new RegExp('^' + store.total.toFixed(2).replace('.', ',') + '\\s€$'));
    }
    await expect(sheet.locator('.shop-print-line')).toHaveCount(state.items.length);
    // La feuille suit l'ordre du mode « En magasin », aussi apres un changement de repartition.
    const order = (selector) => page.locator(selector).evaluateAll((cells) => cells.map((cell) => cell.textContent.trim()));
    for (const store of state.routes[1].stores) {
        expect(await order(`.shop-print table:has(.shop-print-store:text-is("${store.name}")) .shop-print-line strong`))
            .toEqual(await order(`section[aria-label="Ma liste en magasin"] h2:has-text("${store.name}") >> xpath=../.. >> li span[x-text^="line.unit === 'piece' ? line.name"]`).then((names) => names.map((name) => name.replace(/^(?:de |d')/, ''))));
    }
    await page.pdf({ path: output(info, 'liste-imprimee-deux-magasins.pdf'), preferCSSPageSize: true });
    // Theme sombre: encre noire.
    await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
    await expect(sheet.locator('strong').first()).toHaveCSS('color', 'rgb(0, 0, 0)');
    await page.evaluate(() => document.documentElement.removeAttribute('data-theme'));

    // Sans reseau: une quantite changee est deja sur la feuille, avec son total.
    await page.emulateMedia({ media: 'screen' });
    await context.setOffline(true);
    await line(page, 'Coquillettes').first().getByRole('button', { name: 'Plus de Coquillettes' }).click();
    // (Le nombre de gestes en attente est dit par le bandeau de l'application, en haut de chaque page.)
    await expect(page.locator('.app-network')).toContainText('1 action en attente d\'envoi');
    await page.evaluate(() => { window.printed = 0; window.print = () => { window.printed += 1; }; });
    // Dans le menu de la liste, au clavier; plus aucun bouton autour de la liste. Echap referme et rend le focus.
    await expect(page.getByRole('button', { name: /^Imprimer/ }).filter({ visible: true })).toHaveCount(0);
    const menu = page.getByRole('button', { name: 'Listes de courses' });
    await menu.focus();
    await page.keyboard.press('Enter');
    const printing = page.getByRole('button', { name: 'Imprimer cette liste' });
    await expect(printing).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(printing).toBeHidden();
    await expect(menu).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(printing).toBeVisible();
    for (let step = 0; step < 4 && !(await printing.evaluate((button) => button === document.activeElement)); step += 1) await page.keyboard.press('Tab');
    await expect(printing).toBeFocused();
    await page.screenshot({ path: output(info, 'menu-liste-imprimer.png') });
    await page.keyboard.press('Enter');
    await expect.poll(() => page.evaluate(() => window.printed)).toBe(1);
    await page.emulateMedia({ media: 'print' });
    await expect(pasta.locator('td').nth(1)).toHaveText('3');
    await expect(pasta).toContainText('2,67 €');
    await context.setOffline(false);
});

test('a weight wanted counts whole packs, and the shops offered are recomputed without network as the server would', async ({ page, context }, info) => {
    await page.goto('/courses');
    const plan = () => page.evaluate(() => {
        const shop = window.Alpine.$data(document.querySelector('.shop-root'));
        const source = shop.offlinePlan || shop.state;
        return JSON.parse(JSON.stringify({ local: Boolean(shop.offlinePlan), single: source.single, routes: source.routes, advised: source.advised }));
    });
    const act = (gesture) => page.evaluate(async ({ name, method, args, unit }) => {
        const shop = window.Alpine.$data(document.querySelector('.shop-root'));
        const row = shop.listItems.find((one) => one.name === name && !one.article && (!unit || one.unit === unit));
        await shop[method](row, ...args);
    }, { args: [], ...gesture });
    const buttons = () => page.locator('[role="radiogroup"][aria-label="Nombre de magasins"] [role="radio"]').evaluateAll((cells) => cells.map((cell) => cell.textContent.replace(/\s+/g, ' ').trim()));
    const before = await plan();
    const buttonsBefore = await buttons();
    expect(before.local).toBe(false);

    await context.setOffline(true);
    const butter = line(page, 'Beurre doux');
    await butter.getByRole('button', { name: 'Beurre doux', exact: true }).click();
    await butter.getByLabel('Quantité en').selectOption('g');
    for (const quantity of ['450 g', '400 g', '350 g', '300 g']) {
        await butter.getByRole('button', { name: 'Moins de Beurre doux' }).click();
        await expect(butter).toContainText(quantity);
    }
    const why = '2 paquets de 250 g comptés pour 300 g : vendu en paquets entiers, soit 500 g';
    await expect(butter).toContainText(why);
    await expect(butter).toContainText('2 × 2,40 €');
    await expect(butter.locator('[data-price="measure"]').first()).toHaveText('9,60 € / kg');
    await expect(butter.locator('[data-price="total"]')).toHaveText(/^4,80\s€$/);
    // Une quantite, une unite qui ne se chiffre plus, une ligne retiree, une ligne vendue moins cher ailleurs.
    await act({ name: 'Coquillettes', method: 'bump', args: [1] });
    await act({ name: 'Pommes', method: 'setUnit', args: ['piece'], unit: 'kg' });
    await act({ name: 'Lait demi-écrémé', method: 'remove' });
    await act({ name: 'Café moulu', method: 'bump', args: [1] });
    await expect(page.locator('.app-network')).toContainText('en attente d\'envoi');
    const offline = await plan();
    const buttonsOffline = await buttons();
    expect(offline.local).toBe(true);
    expect(offline.routes[0].total).not.toBe(before.routes[0].total);
    expect(buttonsOffline).not.toEqual(buttonsBefore);

    // Le meme avertissement en magasin et sur la feuille, toujours sans reseau.
    await page.screenshot({ path: output(info, 'paquets-preparation.png') });
    await page.emulateMedia({ media: 'print' });
    await expect(page.locator('.shop-print-line').filter({ hasText: 'Beurre doux' })).toContainText(why);
    await page.pdf({ path: output(info, 'paquets-imprimes.pdf'), preferCSSPageSize: true });
    await page.emulateMedia({ media: 'screen' });
    await page.setViewportSize({ width: 360, height: 800 });
    await page.getByRole('button', { name: /Ma liste/ }).click();
    await butter.scrollIntoViewIfNeeded();
    expect(await noSideScroll(page)).toBe(true);
    await page.screenshot({ path: output(info, 'paquets-preparation-telephone.png') });
    await page.getByRole('button', { name: 'En magasin' }).click();
    const inShop = page.locator('section[aria-label="Ma liste en magasin"] li').filter({ hasText: 'Beurre doux' });
    await expect(inShop).not.toContainText(why);
    await inShop.getByRole('link', { name: 'Fiche de Beurre doux' }).click();
    // Sans reseau aussi: ce bloc vient de la liste, pas du serveur.
    await expect(page.locator('[data-card-line-facts]')).toContainText(why);
    await page.keyboard.press('Escape');
    await inShop.scrollIntoViewIfNeeded();
    expect(await noSideScroll(page)).toBe(true);
    await page.screenshot({ path: output(info, 'paquets-magasin-telephone.png') });

    // Au retour du reseau, le serveur trouve les memes parcours, magasins et montants que l'appareil.
    await context.setOffline(false);
    await expect.poll(async () => (await plan()).local, { timeout: 20000 }).toBe(false);
    const server = await plan();
    expect({ single: offline.single, routes: offline.routes, advised: offline.advised }).toEqual({ single: server.single, routes: server.routes, advised: server.advised });

    // Le pied dit la vraie raison quand elle est commune, et renvoie aux lignes quand elles different.
    await page.setViewportSize({ width: 1920, height: 1080 });
    await page.goto('/courses');
    const list = page.locator('aside[aria-label="Ma liste"]');
    expect(await buttons()).toEqual(buttonsOffline);
    await expect(list).toContainText(/\d articles non comptés : la raison est indiquée sur chaque ligne/);
    await expect(list).not.toContainText('sans prix récent');
    for (const name of ['Farine', 'Pommes', 'Pommes', 'Bougies d\'anniversaire']) await act({ name, method: 'remove' });
    await expect(list).toContainText('1 article non compté : prix connu seulement dans un autre magasin');
});
