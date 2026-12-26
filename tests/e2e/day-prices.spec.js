const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// Prix du jour: fenetre du choix des magasins, puis resultat avec l'avant / apres et la reponse. Rien ne part chez
// Claude: le resultat est ecrit par la fixture, et l'envoi est intercepte.
const output = (info, name) => {
    const directory = process.env.SHOP_LIST_OUTPUT;
    if (!directory) return info.outputPath(name);
    fs.mkdirSync(directory, { recursive: true });
    return path.join(directory, name);
};
const SIZES = [{ width: 1920, height: 1080, name: 'ordinateur' }, { width: 360, height: 800, name: 'telephone' }];
const noSideScroll = (page) => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth);
const shop = (page, read) => page.evaluate((code) => new Function('shop', 'return ' + code)(window.Alpine.$data(document.querySelector('.shop-root'))), read);

test.beforeAll(() => {
    const result = spawnSync('php', [path.join(__dirname, '..', 'Fixtures', 'prepare_day_prices_e2e.php')], { cwd: path.join(__dirname, '..', '..'), env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error(`Preparation impossible:\n${result.stdout}\n${result.stderr}`);
});

test.beforeEach(async ({ page }) => {
    await page.goto('/login');
    await page.getByLabel('Identifiant').fill('e2e-parent');
    await page.getByLabel('Mot de passe').fill('e2e-password');
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).toHaveURL('/');
});

const open = async (page, size) => {
    await page.setViewportSize(size);
    await page.goto('/courses');
    if (size.width < 1024) {
        await page.getByRole('button', { name: /Ma liste/ }).click();
        await page.locator('[aria-controls="course-where"]').click();
    }
};

test('the dialog names what each shop would be asked, its maximum cost, and what is left out', async ({ page, context }, info) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    let sent = null;
    await page.route('**/prices', async (route) => {
        if (route.request().method() !== 'POST') return route.continue();
        sent = route.request().postDataJSON();
        return route.fulfill({ status: 422, json: { error: 'Recherche arrêtée par le test.' } });
    });
    for (const size of SIZES) {
        await open(page, size);
        await page.getByRole('button', { name: 'Prix du jour', exact: true }).click();
        const dialog = page.getByRole('dialog', { name: 'Chercher les prix du jour' });
        await expect(dialog.locator('[data-price-shop]')).toHaveCount(2);
        await expect(dialog.locator('[data-price-shop]').first()).toContainText(/Lidl Exempleville\s*9 articles demandés\s*estimation haute \d+,\d\d\s\$/);
        await expect(dialog).toContainText('1 article hors catalogue, non demandé (Bougies d\'anniversaire).');
        await expect(dialog).toContainText('2 prix trouvés pour 9 recherches');
        await expect(dialog).toContainText('Estimation haute du coût');
        // Au depart, seuls les magasins du parcours conseille sont coches (ici: tout chez Lidl); le cout maximal est le
        // leur.
        expect(await shop(page, 'shop.plan.routes[shop.plan.advised - 1].stores.map((store) => store.name)')).toEqual(['Lidl Exempleville']);
        await expect(dialog.getByRole('checkbox', { name: /Lidl/ })).toBeChecked();
        await expect(dialog.getByRole('checkbox', { name: /Auchan/ })).not.toBeChecked();
        expect(await shop(page, 'shop.priceMax')).toBeCloseTo(await shop(page, 'shop.priceOffer.shops.find((one) => one.name === "Lidl Exempleville").max'), 6);
        await expect(dialog).toContainText('1 article n\'est connu dans aucune de ces enseignes : il n\'est pas demandé (Café moulu).');
        expect(await noSideScroll(page)).toBe(true);
        await page.screenshot({ path: output(info, 'prix-du-jour-choix-' + size.name + '.png') });
        await dialog.getByRole('button', { name: 'Chercher dans 1 magasin' }).click();
        await expect(dialog).toBeHidden();
        await expect.poll(() => sent && sent.stores.length).toBe(1);
        sent = null;
    }
    await context.setOffline(true);
    await page.getByRole('button', { name: 'Prix du jour', exact: true }).click();
    await expect(page.getByText(/les prix du jour demandent le réseau/)).toBeVisible();
    await context.setOffline(false);
    expect(errors).toEqual([]);
});

test('the result shows before and after, and only the answer changes the list; the next day it is gone, even offline', async ({ page, context }, info) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    const dialog = page.getByRole('dialog', { name: 'Prix du jour trouvés' });
    let before = null;
    for (const size of SIZES) {
        await open(page, size);
        before = await shop(page, 'shop.readingTotal');
        await expect(page.getByText('2 prix trouvés aujourd\'hui sur le web, pas encore comptés : à vous de décider avant ce soir.')).toBeVisible();
        await page.getByRole('button', { name: 'Voir le résultat' }).click();
        const change = dialog.locator('[data-price-change]').filter({ hasText: 'Combino' });
        await expect(change).toContainText('Change de magasin');
        await expect(change).toContainText(/1,60\s€ économisés/);
        await expect(change).toContainText('Lidl Exempleville · Combino · 500 g · 0,89 €');
        await expect(change).toContainText('Auchan Exempleville');
        await expect(dialog.locator('[data-price-totals]')).toContainText('Mêmes magasins et mêmes articles, avec ces prix');
        await expect(dialog.getByRole('link', { name: 'Voir la page : lidl.example' })).toHaveAttribute('href', /^https:\/\/www\.lidl\.example/);
        await expect(dialog).toContainText('L\'enseigne ne montre ses prix qu\'une fois un magasin choisi.');
        await expect(dialog).toContainText('Moins sûr : page de l\'enseigne pour une autre commune');
        await expect(dialog.locator('[data-price-note]:visible')).toHaveText(['Remarque de Claude : Prix du magasin de Villeneuve, le vôtre n\'est pas en ligne.']);
        expect(await noSideScroll(page)).toBe(true);
        await page.screenshot({ path: output(info, 'prix-du-jour-resultat-' + size.name + '.png') });
        await dialog.locator('[data-price-result-shop]').last().scrollIntoViewIfNeeded();
        await page.screenshot({ path: output(info, 'prix-du-jour-resultat-bas-' + size.name + '.png') });
        await dialog.getByRole('button', { name: 'Fermer' }).click();
        await expect(dialog).toBeHidden();
        expect(await shop(page, 'shop.readingTotal')).toBe(before);
    }
    // Fermee sans reponse, puis rouverte et acceptee.
    await page.getByRole('button', { name: 'Voir le résultat' }).click();
    // Prix par prix: tous coches au depart; l'avant / apres suit les cases.
    const boxes = dialog.locator('[data-price-found]').getByRole('checkbox');
    await expect(boxes).toHaveCount(2);
    for (const box of await boxes.all()) await expect(box).toBeChecked();
    const accept = dialog.getByRole('button', { name: 'Tenir compte des prix cochés' });
    const change = dialog.locator('[data-price-change]').filter({ hasText: /1,60\s€ économisés/ });
    await expect(change).toHaveCount(1);
    await boxes.last().uncheck();
    await expect(dialog).toContainText('1 prix coché sur 2.');
    await expect(change).toHaveCount(0);
    expect(await noSideScroll(page)).toBe(true);
    await boxes.last().scrollIntoViewIfNeeded();
    await page.waitForTimeout(400);
    await page.screenshot({ path: output(info, 'prix-du-jour-coches-telephone.png') });
    await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
    await page.waitForTimeout(400);
    await page.screenshot({ path: output(info, 'prix-du-jour-coches-telephone-sombre.png') });
    await page.evaluate(() => document.documentElement.removeAttribute('data-theme'));
    await boxes.first().uncheck();
    await expect(dialog).toContainText('Aucun prix coché : votre liste garde vos propres prix.');
    await expect(accept).toBeDisabled();
    await boxes.first().check();
    await boxes.last().check();
    await expect(change).toHaveCount(1);
    await accept.click();
    await expect(dialog).toBeHidden();
    await expect(page.getByText('2 prix du jour retenus sur 2 : comptés aujourd\'hui seulement.')).toBeVisible();
    // La reponse se change le jour meme: aucun, puis de nouveau les deux.
    const again = page.getByRole('button', { name: 'Changer ma réponse' });
    await again.click();
    await expect(dialog).toContainText('Votre réponse actuelle : 2 retenus.');
    await expect(accept).toBeDisabled();
    await page.screenshot({ path: output(info, 'prix-du-jour-changer-telephone.png') });
    await dialog.getByRole('button', { name: 'N\'en retenir aucun' }).click();
    await expect(dialog).toBeHidden();
    expect(await shop(page, 'shop.readingTotal')).toBe(before);
    await again.click();
    await expect(boxes).toHaveCount(2);
    for (const box of await boxes.all()) { await expect(box).not.toBeChecked(); await box.check(); }
    await expect(change).toHaveCount(1);
    await accept.click();
    await expect(dialog).toBeHidden();
    const pasta = page.locator('aside[aria-label="Ma liste"] li').filter({ has: page.getByRole('button', { name: 'Coquillettes', exact: true }) }).first();
    await pasta.getByRole('button', { name: 'Coquillettes', exact: true }).click();
    await expect(pasta).toContainText('compté ce jour-là seulement');
    await expect(pasta).toContainText('Auchan Exempleville');

    // Le lendemain, sur la copie de l'appareil: les prix releves reviennent, et le total d'avant avec eux. Sans reseau:
    // la date du serveur, elle, n'a pas change, et une relecture de la liste (retour du reseau) remettrait ici ses prix
    // du jour.
    await context.setOffline(true);
    await expect.poll(() => shop(page, 'shop.offline && shop.waiting === 0')).toBe(true);
    await page.evaluate(() => {
        const root = window.Alpine.$data(document.querySelector('.shop-root'));
        root.state.day = '2020-01-01';
        root.fixReading();
        root.reading = root.advisedReading();
    });
    await expect(pasta).not.toContainText('trouvé sur le web');
    expect(await shop(page, 'shop.readingTotal')).toBeCloseTo(before, 2);
    await context.setOffline(false);
    expect(errors).toEqual([]);
});

test('a late answer of the server, or a kept copy, never undoes the answer just given', async ({ page }) => {
    await open(page, SIZES[0]);
    await expect.poll(() => shop(page, 'shop.queueReady')).toBe(true);
    const settled = () => expect.poll(() => shop(page, 'shop.waiting === 0 && !shop.busy')).toBe(true);
    // keep: « all » les deux prix trouves, « none » aucun. Rend le total affiche ensuite.
    const decide = async (keep) => {
        await page.evaluate(async (all) => {
            const root = window.Alpine.$data(document.querySelector('.shop-root'));
            await root.openResult();
            await root.decidePrices(all ? root.priceResult.shops.flatMap((one) => one.found.map((row) => row.id)) : []);
        }, keep === 'all');
        await settled();
        return shop(page, 'shop.readingTotal');
    };
    const saved = () => shop(page, 'shop.state.items.filter((line) => line.recorded !== null && line.recorded !== undefined).length');
    // Les relectures de la liste sont retenues ici; chacune est rendue quand le test le decide.
    await page.evaluate(() => {
        const native = window.fetch;
        window.held = [];
        window.copy = null;
        window.fetch = async (input, init) => {
            if (!/\/state$/.test(String(input))) return native(input, init);
            if (window.copy) return new Response(window.copy, { status: 200, headers: { 'Content-Type': 'application/json', 'X-Copie': '1' } });
            const response = await native(input, init);
            await new Promise((release) => { window.held.push(release); });
            return response;
        };
    });
    const release = async () => {
        await page.evaluate(() => { window.held.splice(0).forEach((go) => go()); });
        await page.waitForTimeout(300);
    };
    const reread = async () => {
        await release();
        await page.evaluate(() => { window.Alpine.$data(document.querySelector('.shop-root')).comeBack(); });
        await expect.poll(() => page.evaluate(() => window.held.length)).toBeGreaterThan(0);
    };

    for (const [first, then] of [['all', 'none'], ['none', 'all']]) {
        await decide(first);
        await reread();
        const total = await decide(then);
        const version = await shop(page, 'shop.version');
        const counted = await saved();
        // La relecture demandee avant la reponse arrive apres elle.
        await release();
        expect(await shop(page, 'shop.version')).toBe(version);
        expect(await shop(page, 'shop.readingTotal')).toBe(total);
        expect(await saved()).toBe(counted);
    }

    // Serveur lent: le service worker rend sa copie, d'avant la reponse. Elle n'apprend rien.
    await release();
    const old = await page.evaluate(() => JSON.stringify(window.Alpine.$data(document.querySelector('.shop-root')).state));
    const total = await decide('none');
    await page.evaluate((copy) => { window.copy = copy; return window.Alpine.$data(document.querySelector('.shop-root')).comeBack(); }, old);
    expect(await shop(page, 'shop.readingTotal')).toBe(total);
    const same = await page.evaluate(() => {
        const root = window.Alpine.$data(document.querySelector('.shop-root'));
        const list = JSON.parse(JSON.stringify(root.state));
        list.list.name = 'Copie du même état';
        window.copy = JSON.stringify(list);
        return root.comeBack().then(() => root.state.list.name);
    });
    expect(same).not.toBe('Copie du même état');
});
