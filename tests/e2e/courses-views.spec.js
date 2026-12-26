const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { signIn } = require('./support/typing');

// Ecrans des Courses au telephone (360 px) et a l'ordinateur (1920 px): magasins, page d'un magasin, reglages et leur
// barre « Enregistrer », tickets par periode de paie, fiche d'un type. Compte e2e-catalogue.
const root = path.resolve(__dirname, '../..');
const SHOTS = process.env.E2E_SHOTS;
const fits = (page) => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth);
const shot = async (page, name) => { if (SHOTS) await page.screenshot({ path: path.join(SHOTS, name + '.png') }); };
const dark = (page, on) => page.evaluate((theme) => { document.documentElement.dataset.theme = theme; }, on ? 'dark' : 'light');

// Contraste du texte visible de la zone, fonds transparents superposes.
const contrasts = (page, selector) => page.evaluate((zone) => {
    const parse = (value) => { const n = value.match(/[\d.]+/g).map(Number); return [n[0], n[1], n[2], n[3] === undefined ? 1 : n[3]]; };
    const over = (top, under) => [0, 1, 2].map((i) => top[i] * top[3] + under[i] * (1 - top[3]));
    const light = (rgb) => rgb.map((v) => v / 255).map((v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4)).reduce((sum, v, i) => sum + v * [0.2126, 0.7152, 0.0722][i], 0);
    const seen = new Map();
    document.querySelectorAll(zone + ', ' + zone + ' *').forEach((element) => {
        const text = [...element.childNodes].filter((node) => node.nodeType === 3).map((node) => node.textContent.trim()).join(' ').trim();
        if (!text || !element.checkVisibility() || element.closest('.sr-only, button:disabled')) return;
        const layers = [];
        for (let up = element; up; up = up.parentElement) {
            const style = getComputedStyle(up);
            if (style.backgroundImage !== 'none') return;
            layers.push(parse(style.backgroundColor));
            if (layers[layers.length - 1][3] === 1) break;
        }
        let ground = [255, 255, 255];
        layers.reverse().forEach((layer) => { ground = over(layer, ground); });
        const [a, b] = [light(over(parse(getComputedStyle(element).color), ground)), light(ground)];
        const ratio = (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
        if (ratio < 4.5) seen.set(element.className + '', ratio.toFixed(2) + ' ' + text.slice(0, 40));
    });
    return [...seen.entries()].map(([name, value]) => value + ' [' + name.slice(0, 80) + ']');
}, selector);

const readable = async (page, selector, name) => {
    for (const on of [false, true]) {
        await dark(page, on);
        await page.waitForTimeout(250);
        await shot(page, name + (on ? '-sombre' : '-clair'));
        expect.soft(await contrasts(page, selector), name + (on ? ' sombre' : ' clair')).toEqual([]);
    }
    await dark(page, false);
};

test.beforeAll(() => {
    const result = spawnSync(process.env.PHP_BINARY || 'php', ['tests/Fixtures/prepare_catalogue_e2e.php'], { cwd: root, env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error(result.stdout + result.stderr);
});
test.beforeEach(async ({ page }) => { await signIn(page, 'e2e-catalogue'); });

// Densite: les ecrans des Courses, et eux seuls, ont des marges plus fines en hauteur (postcss.config.js,
// space-courses.css).
test('densité : plus fine en hauteur dans les Courses, inchangée ailleurs et à l\'impression, rien de touchable ne rétrécit', async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 740 });
    // Un bloc et un bouton de meme classes, poses dans la page.
    const probe = () => page.evaluate(() => {
        const read = (tag) => {
            const element = document.createElement(tag);
            element.className = 'px-3 py-3 mt-3 gap-3';
            document.querySelector('.app-main').append(element);
            const style = getComputedStyle(element);
            const seen = [style.paddingLeft, style.paddingTop, style.marginTop, style.rowGap, style.columnGap].map(parseFloat);
            element.remove();
            return seen;
        };
        return { block: read('div'), button: read('button') };
    });
    await page.goto('/');
    const usual = await probe();
    expect(usual.block).toEqual(usual.button);
    await page.goto('/courses/receipts');
    const courses = await probe();
    expect(courses.block).toEqual([8, 5, 5, 5, 8]);
    expect(courses.button).toEqual(usual.button);
    await page.emulateMedia({ media: 'print' });
    const printed = (await probe()).block;
    await page.goto('/');
    expect(printed).toEqual((await probe()).block);
});

for (const width of [360, 1920]) {
    const phone = width === 360;
    const size = { width, height: phone ? 740 : 1080 };

    test('magasins : une ligne par magasin, actions dans un menu, ' + width + ' px', async ({ page }) => {
        await page.setViewportSize(size);
        await page.goto('/courses/stores');
        const row = page.locator('tr[data-row-key]').filter({ hasText: 'Auchan' }).first();
        const edit = row.getByRole('link', { name: /^Modifier / });
        if (phone) {
            expect((await row.boundingBox()).height).toBeLessThan(70);
            await expect(edit).toBeHidden();
            await row.getByRole('button', { name: /^Actions pour/ }).click();
            expect((await edit.boundingBox()).height).toBeGreaterThanOrEqual(44);
            await shot(page, 'magasins-360-menu');
            await page.keyboard.press('Escape');
            await expect(edit).toBeHidden();
            await row.getByRole('button', { name: /^Actions pour/ }).click();
        }
        await expect(edit).toBeVisible();
        expect(await fits(page)).toBe(true);
        await readable(page, 'main', 'magasins-' + width);
    });

    test('page d\'un magasin : prix ici, prix à l\'unité et ailleurs, ' + width + ' px', async ({ page }) => {
        await page.setViewportSize(size);
        await page.goto('/courses/stores');
        await page.locator('tr[data-row-key]').filter({ hasText: 'Auchan' }).locator('a[href*="/courses/stores/"]').first().click();
        const row = page.locator('tr[data-row-key]').filter({ hasText: 'Mimolette' }).or(page.locator('tr[data-row-key]')).first();
        await expect(row).toContainText('€');
        for (const text of ['Dernier prix ici', 'Au kilo / litre', 'Ailleurs']) {
            const label = row.getByText(text, { exact: true });
            if (phone) await expect(label).toBeVisible(); else await expect(label).toBeHidden();
        }
        if (phone) expect((await row.boundingBox()).x + (await row.boundingBox()).width).toBeLessThanOrEqual(360);
        expect(await fits(page)).toBe(true);
        await readable(page, 'main', 'magasin-' + width);
        await page.getByLabel('Seulement les articles moins chers ailleurs').check();
        await page.getByLabel('Chercher un article').fill('zzzz');
        await expect(page.locator('tr[data-row-key]').filter({ visible: true })).toHaveCount(0);
    });

    test('réglages : la barre « Enregistrer » suit les deux formulaires, ' + width + ' px', async ({ page }) => {
        await page.setViewportSize(size);
        await page.goto('/courses/settings');
        const bar = page.locator('[data-unsaved-bar-target="bar"]');
        await expect(bar).toBeHidden();
        const age = page.getByLabel('Un prix est signalé comme ancien après (jours)');
        const before = await age.inputValue();
        await age.fill('77');
        await expect(bar).toContainText('Modifié, pas encore enregistré : Prix relevés.');
        await expect(bar).toBeInViewport();
        await age.fill(before);
        await expect(bar).toBeHidden();
        const wanted = String(80 + (phone ? 1 : 2));
        await age.fill(wanted);
        const goal = page.getByLabel('Objectif global par période (€)');
        await goal.fill(phone ? '401' : '402');
        await expect(bar).toContainText('Budget courses, Prix relevés.');
        expect(await fits(page)).toBe(true);
        await readable(page, 'main', 'reglages-' + width);
        await bar.getByRole('button', { name: 'Enregistrer' }).click();
        await page.waitForLoadState('load');
        await expect(bar).toBeHidden();
        await expect(age).toHaveValue(wanted);
        await expect(goal).toHaveValue(phone ? '401,00' : '402,00');
        // Un budget refuse: les autres reglages sont enregistres, la saisie revient et reste signalee.
        await goal.fill('abc');
        await age.fill('90');
        await bar.getByRole('button', { name: 'Enregistrer' }).click();
        await expect(bar).toContainText('Modifié, pas encore enregistré : Budget courses.');
        await expect(goal).toHaveValue('abc');
        await expect(age).toHaveValue('90');
    });

    test('tickets : en-têtes de période, à plat pendant une recherche ou un autre tri, ' + width + ' px', async ({ page }) => {
        await page.setViewportSize(size);
        await page.goto('/courses/receipts');
        const heads = page.locator('tr[data-receipt-periods-target="head"]').filter({ visible: true });
        const count = await heads.count();
        expect(count).toBeGreaterThan(0);
        await expect(heads.first()).toContainText(/(Paie du|Du) .* · \d+ tickets? confirmés? · total payé .*\s€/);
        expect(await fits(page)).toBe(true);
        await readable(page, 'main', 'tickets-' + width);
        await page.getByRole('button', { name: 'Montant', exact: true }).click();
        await expect(heads).toHaveCount(0);
        await page.getByRole('button', { name: 'Date', exact: true }).click();
        await expect(heads).toHaveCount(count);
        // Tri par date croissant: l'en-tete precede toujours les tickets de sa periode.
        expect(await page.locator('#receipts-history').locator('xpath=ancestor::section').locator('tbody tr').evaluateAll((rows) => rows.every((row, index) => !row.dataset.rowKey || rows[index - 1].dataset.period === row.dataset.period))).toBe(true);
        await page.getByLabel('Chercher un ticket').fill('auchan');
        await expect(heads).toHaveCount(0);
        await page.getByLabel('Chercher un ticket').fill('');
        await expect(heads).toHaveCount(count);
    });

    test('tuiles : chaque prix dit d\'où il vient et, sur un type, de quel article, ' + width + ' px', async ({ page }) => {
        await page.setViewportSize(size);
        await page.goto('/courses/products');
        await page.getByRole('searchbox', { name: 'Chercher un article ou un type de produit' }).fill('mimolette');
        const origins = page.locator('article[data-row-key] [data-price-origin]').filter({ visible: true });
        await expect(origins.first()).toHaveText(/^(Offre jusqu'au|Ticket du|Vu en rayon le|Trouvé sur le web le) \d{2}\/\d{2}\/\d{4} · .+/);
        await readable(page, '#shop-products', 'tuiles-' + width);
        await page.getByRole('button', { name: 'Au détail' }).click();
        await expect(origins.first()).toHaveText(/^(Offre jusqu'au|Ticket du|Vu en rayon le|Trouvé sur le web le) \d{2}\/\d{2}\/\d{4}$/);
        await readable(page, '#shop-products', 'tuiles-detail-' + width);
        expect(await fits(page)).toBe(true);
    });

    test('fiche : prix, articles, achats, puis les réglages repliés, ' + width + ' px', async ({ page }) => {
        await page.setViewportSize(size);
        await page.goto('/courses/products');
        await page.getByRole('searchbox', { name: 'Chercher un article ou un type de produit' }).fill('mimolette');
        await page.locator('article[data-row-key]').first().locator('[data-card-url]').first().click();
        const card = page.getByRole('dialog').filter({ has: page.locator('[data-card-settings]') });
        const settings = card.locator('[data-card-settings]');
        await expect(settings).not.toHaveAttribute('open');
        const order = await card.evaluate((element) => [...element.querySelectorAll('h3, summary')].map((one) => one.textContent.replace(/\s+/g, ' ').trim()).filter((text) => /^(Prix le plus bas|Évolution|Les \d+ articles|Les \d+ achats?|Réglages)/.test(text)).map((text) => text.split(' ')[0] + (/articles/.test(text) ? ' articles' : '')));
        expect(order.filter((one) => one !== 'Évolution')).toEqual(['Prix', 'Les articles', 'Les', 'Réglages']);
        await readable(page, '[data-course-card-target="body"]', 'fiche-' + width);
        await settings.locator('summary').first().click();
        await settings.getByRole('radio', { name: /Au kilo/ }).check();
        await settings.scrollIntoViewIfNeeded();
        await readable(page, '[data-course-card-target="body"]', 'fiche-reglages-' + width);
        await settings.getByRole('button', { name: 'Enregistrer la comparaison' }).click();
        // Relue apres l'enregistrement, la fiche garde ses reglages ouverts.
        await expect(card.locator('[data-card-settings]')).toHaveAttribute('open', '');
        expect(await fits(page)).toBe(true);
    });

    test('titres et introductions, ' + width + ' px', async ({ page }) => {
        await page.setViewportSize(size);
        for (const [name, url] of [['comparer', '/courses/analytics'], ['depenses', '/courses/dashboard'], ['famille', '/courses/categories/new'], ['liste', '/courses/shopping-lists/new'], ['completer', '/courses/complete'], ['prix-a-verifier', '/courses/complete/prices'], ['importer', '/courses/upload'], ['classer', '/courses/products/classify'], ['detail', '/courses/products/detail']]) {
            const response = await page.goto(url);
            expect(response.status(), url).toBe(200);
            const title = page.locator('main h1');
            await expect(title).toHaveCount(1);
            expect(await title.evaluate((element) => getComputedStyle(element).fontSize), url).toBe('24px');
            expect((await title.boundingBox()).width, url).toBeGreaterThan(20);
            expect.soft(await fits(page), url).toBe(true);
            await readable(page, 'main', name + '-' + width);
        }
    });
}
