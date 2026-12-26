const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { signIn } = require('./support/typing');
const { check } = require('./support/touch');
const { PAGES, LINKED, linked } = require('./support/pages');

// Au telephone (360 x 740), sur chaque ecran des Courses et dans les fenetres ouvertes d'un geste: tout ce qui se
// touche repond sur au moins 44 x 44 px et la page ne deborde pas en largeur. Les regles sont dans
// assets/styles/app.css (.btn, .field, .tap, .tap-box) et space-courses.css. Un nouvel ecran s'ajoute a PAGES
// (support/pages.js) ou a LINKED (meme fichier).
const root = path.resolve(__dirname, '../..');

const visible = (page, role, name) => page.getByRole(role, { name }).filter({ visible: true }).first();

test.use({ viewport: { width: 360, height: 740 }, hasTouch: true, isMobile: true });
// Trois comptes: un catalogue avec ses magasins et tickets, un ticket a relire, une liste avec les blocs de « Mes
// courses » (deux passages de « panels »: une seconde liste, dont le lien apparait dans le menu des listes).
let review = '';
test.beforeAll(() => {
    for (const fixture of ['catalogue', 'review', 'panels', 'panels', 'day_prices']) {
        const result = spawnSync(process.env.PHP_BINARY || 'php', ['tests/Fixtures/prepare_' + fixture + '_e2e.php'], { cwd: root, env: process.env, encoding: 'utf8' });
        if (result.status !== 0) throw new Error(result.stdout + result.stderr);
        if (fixture === 'review') review = '/courses/receipts/' + JSON.parse(result.stdout.slice(result.stdout.lastIndexOf('{'))).pending;
    }
});

test('chaque écran des Courses : cibles de 44 px, aucun débordement', async ({ page }) => {
    test.setTimeout(180_000);
    await signIn(page, 'e2e-catalogue');
    for (const url of PAGES) {
        const response = await page.goto(url);
        expect.soft(response.status(), url).toBe(200);
        await check(page, url);
    }
});

test('écrans d\'un ticket, d\'un magasin, d\'une famille, d\'un article : cibles de 44 px, aucun débordement', async ({ page }) => {
    test.setTimeout(120_000);
    await signIn(page, 'e2e-catalogue');
    for (const one of LINKED) {
        const url = await linked(page, one);
        const response = await page.goto(url);
        expect.soft(response.status(), url).toBe(200);
        await check(page, url);
    }
});

test('Mes courses : blocs, ma liste, menu des listes, en magasin et ses fenêtres', async ({ page }) => {
    test.setTimeout(90_000);
    await signIn(page, 'e2e-parent');
    await page.goto('/courses');
    for (const name of [/À racheter bientôt/, /Bonnes affaires/]) await visible(page, 'button', name).click();
    await check(page, 'blocs dépliés');
    await visible(page, 'button', /^Ma liste/).click();
    await check(page, 'ma liste');
    await page.locator('[aria-controls="course-where"]').click();
    await check(page, 'où faire ces courses');
    await page.locator('aside li button[aria-expanded]').filter({ visible: true }).nth(1).click();
    await check(page, 'ligne ouverte');
    await visible(page, 'button', 'Prix du jour').click();
    await check(page, 'prix du jour');
    await page.keyboard.press('Escape');
    await visible(page, 'button', 'Voir le résultat').click();
    await check(page, 'résultat des prix du jour');
    await page.keyboard.press('Escape');
    await visible(page, 'button', 'Listes de courses').click();
    await check(page, 'menu des listes');
    await page.keyboard.press('Escape');
    await visible(page, 'button', /^\s*En magasin/).click();
    await check(page, 'en magasin');
    await visible(page, 'button', 'Réglages du mode en magasin').click();
    await check(page, 'réglages du mode en magasin');
    await page.keyboard.press('Escape');
    await visible(page, 'button', 'Ajouter un article hors catalogue').click();
    await check(page, 'article hors catalogue');
    await page.keyboard.press('Escape');
    await page.locator('button[aria-label^="Saisir le prix vu"]').filter({ visible: true }).first().click();
    await check(page, 'prix vu en rayon');
    await page.keyboard.press('Escape');
    await visible(page, 'button', /Scanner/).click();
    await check(page, 'scanner');
});

test('catalogue, fiche en fenêtre, sous-catégorie', async ({ page }) => {
    test.setTimeout(90_000);
    await signIn(page, 'e2e-catalogue');
    await page.goto('/courses/products');
    await visible(page, 'button', /Au détail/).click();
    await check(page, 'catalogue au détail');
    await page.locator('#shop-products a[data-card-url]').filter({ visible: true }).first().click();
    await expect(page.getByRole('dialog').getByRole('button', { name: 'Fermer' }).first()).toBeVisible();
    await page.evaluate(() => document.querySelectorAll('[role="dialog"] details').forEach((one) => { one.open = true; }));
    await check(page, 'fiche en fenêtre');
    await page.goto('/courses/categories');
    await page.getByRole('button', { name: /^Renommer ou retirer/ }).first().click();
    await check(page, 'sous-catégorie à renommer');
});

test('relecture d\'un ticket et réglage de sa lecture : cibles, numéros de ligne lisibles en clair et en sombre', async ({ page }) => {
    test.setTimeout(120_000);
    await signIn(page, 'e2e-relecture');
    await page.goto(review + '/review');
    await check(page, 'relecture');
    await page.evaluate(() => document.querySelectorAll('main details').forEach((one) => { one.open = true; }));
    await page.getByRole('button', { name: /Tout déplier/ }).click();
    await check(page, 'relecture dépliée');
    await page.locator('[data-action="course-article-picker#open"]').filter({ visible: true }).first().click();
    await check(page, 'choix de l\'article');
    await page.goto(review + '/format');
    await check(page, 'réglage de la lecture');
    // Une ligne que le format ne lit pas a un fond ambre: son numero garde 4,5 de contraste.
    for (const theme of ['light', 'dark']) {
        const ratio = await page.evaluate((name) => {
            document.documentElement.dataset.theme = name;
            const number = document.querySelector('[data-line] > span');
            number.parentElement.classList.add('bg-amber-100');
            const parse = (color) => { const n = color.match(/[\d.]+/g).map(Number); return n.length < 4 ? [...n, 1] : n; };
            const over = (top, under) => [0, 1, 2].map((i) => top[i] * top[3] + under[i] * (1 - top[3]));
            const layers = [];
            for (let up = number; up; up = up.parentElement) layers.push(parse(getComputedStyle(up).backgroundColor));
            const ground = layers.slice(0, layers.findIndex((layer) => layer[3] === 1) + 1).reverse().reduce((under, layer) => over(layer, under), [255, 255, 255]);
            const light = (color) => color.slice(0, 3).map((v) => v / 255).map((v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4)).reduce((sum, v, i) => sum + v * [0.2126, 0.7152, 0.0722][i], 0);
            const [a, b] = [light(parse(getComputedStyle(number).color)), light(ground)];
            return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
        }, theme);
        expect.soft(ratio, 'numéro de ligne, ' + theme).toBeGreaterThanOrEqual(4.5);
    }
});

test('profil d\'import : « unité » avec son accent', async ({ page }) => {
    await signIn(page, 'e2e-catalogue');
    await page.goto('/courses/import-profiles/new');
    await expect(page.getByLabel('Colonne : unité (kg/g/l/ml)')).toBeVisible();
});

// L'article d'un prix se lit en entier dans la fiche, et les initiales d'une enseigne sans logo restent lisibles.
test('fiche : article du prix lu en entier, initiales d\'au moins 12 px', async ({ page }) => {
    await signIn(page, 'e2e-catalogue');
    await page.goto(await linked(page, LINKED[LINKED.length - 1]));
    const articles = page.locator('[data-card-article]');
    expect(await articles.count()).toBeGreaterThan(0);
    await articles.first().evaluate((one) => { one.append(' un libellé d\'article assez long pour ne pas tenir sur une seule ligne'); });
    expect(await articles.evaluateAll((all) => all.filter((one) => one.scrollWidth > one.clientWidth || getComputedStyle(one).whiteSpace === 'nowrap').length)).toBe(0);
    const initials = await page.locator('[data-card-article]').evaluateAll((all) => all.map((one) => one.closest('li').querySelector('span[aria-hidden="true"]')).filter(Boolean).map((one) => parseFloat(getComputedStyle(one).fontSize)));
    expect(initials.length).toBeGreaterThan(0);
    expect(Math.min(...initials)).toBeGreaterThanOrEqual(12);
});
