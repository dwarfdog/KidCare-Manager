const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { signIn } = require('./support/typing');

// Les declinaisons d'un meme produit (gouts, parfums, tailles) cote a cote sous un titre: fiche du type, catalogue
// « Au détail », vue detaillee (recherche, tri), choix d'un article dans « Mes courses ». Chacune reste un article.
// Compte e2e-catalogue (tests/Fixtures/prepare_catalogue_e2e.php).
const root = path.resolve(__dirname, '../..');
const TITLE = "P'tit Déli · 120 g — 3 déclinaisons : fraise, framboise-cassis, pomme";
const fits = (page) => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth);

test.beforeEach(async ({ page }) => {
    const result = spawnSync(process.env.PHP_BINARY || 'php', ['tests/Fixtures/prepare_catalogue_e2e.php'], { cwd: root, env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error(result.stdout + result.stderr);
    await signIn(page, 'e2e-catalogue');
});

for (const width of [360, 1920]) {
    test('fiche et catalogue au détail, ' + width + ' px', async ({ page }) => {
        const errors = [];
        page.on('pageerror', (error) => errors.push(error.message));
        await page.setViewportSize({ width, height: 900 });
        await page.goto('/courses/products');
        await page.getByRole('button', { name: /Au détail/ }).click();
        const search = page.getByRole('searchbox', { name: 'Chercher un article ou un type de produit' });
        const tiles = page.locator('article[data-row-key]').filter({ visible: true });
        const head = page.locator('p[data-variant-head]');
        await search.fill('gourde');
        await expect(tiles).toHaveCount(4);
        await expect(head).toHaveCount(1);
        await expect(head).toHaveText(TITLE);
        const names = (await tiles.allInnerTexts()).map((text) => text.trim().split('\n')[0]);
        const first = names.findIndex((name) => name.startsWith("P'tit"));
        expect(names.slice(first, first + 3).every((name) => name.startsWith("P'tit"))).toBe(true);
        expect(await fits(page)).toBe(true);
        // Un gout seul: sa tuile, sous son titre.
        await search.fill('cassis');
        await expect(tiles).toHaveCount(1);
        await expect(tiles).toContainText('framboise-cassis');
        await expect(head).toHaveText(TITLE);
        // Sans recherche aussi, et la vue par type n'en dit rien.
        await search.fill('');
        await page.getByRole('button', { name: /Par type/ }).click();
        await expect(head).toHaveCount(0);
        await search.fill('gourde');
        await expect(tiles).toHaveCount(1);

        // La fiche: titre, prix propres a chaque declinaison, promotion visible.
        await page.goto(await tiles.first().getByRole('link').first().getAttribute('href'));
        await expect(page.locator('li[data-variant-head]')).toHaveText(TITLE);
        await expect(page.locator('li[data-variant]')).toHaveCount(3);
        await expect(page.locator('li[data-variant]').first()).toContainText('payé 0,75 € / pièce en promotion');
        expect(await fits(page)).toBe(true);
        expect(errors).toEqual([]);
    });

    test('vue détaillée : titre, recherche par goût, tris, ' + width + ' px', async ({ page }) => {
        await page.setViewportSize({ width, height: 900 });
        await page.goto('/courses/products/detail');
        const lines = async () => page.locator('tbody > tr').evaluateAll((rows) => rows.map((row) => (row.hasAttribute('data-variant-head') ? '#' : row.querySelector('[data-cell="name"]').textContent.trim())));
        const search = page.locator('input[name="q"]');
        await search.fill('gourde');
        await expect(page.locator('tr[data-row-key]')).toHaveCount(4);
        const sort = async (name) => page.getByRole('columnheader', { name }).getByRole('button').click();
        // « Article »: le groupe se place d'apres son titre, entre Andros et la fin; ses lignes sont triees entre
        // elles.
        await sort(/^Article/);
        expect(await lines()).toEqual(['ANDROS GOURDE', '#', 'PTD GOURDE FRAISE', 'PTD GOURDE POMME', 'ZZ GOURDE CASSIS']);
        await sort(/^Article/);
        expect(await lines()).toEqual(['#', 'ZZ GOURDE CASSIS', 'PTD GOURDE POMME', 'PTD GOURDE FRAISE', 'ANDROS GOURDE']);
        // « Achats » du plus au moins: la fraise (2 achats) porte le groupe en tete.
        await sort(/^Achats/);
        if ((await page.getByRole('columnheader', { name: /^Achats/ }).getAttribute('aria-sort')) === 'ascending') await sort(/^Achats/);
        expect((await lines()).slice(0, 2)).toEqual(['#', 'PTD GOURDE FRAISE']);
        await search.fill('cassis');
        await expect(page.locator('tr[data-row-key]')).toHaveCount(1);
        await expect(page.locator('tr[data-variant-head]')).toHaveText(TITLE);
        const box = await page.locator('tr[data-variant-head] span').first().boundingBox();
        expect(box.x + box.width).toBeLessThanOrEqual(width);
        expect(await fits(page)).toBe(true);
    });

    test('mes courses : choisir une déclinaison précise, ' + width + ' px', async ({ page }) => {
        const errors = [];
        page.on('pageerror', (error) => errors.push(error.message));
        await page.setViewportSize({ width, height: 900 });
        await page.goto('/courses');
        await page.getByRole('searchbox', { name: 'Chercher un article ou un type de produit' }).fill('gourde');
        const tile = page.locator('article[data-row-key]').filter({ visible: true });
        await expect(tile).toHaveCount(1);
        const plus = tile.getByRole('button', { name: /^\+$|Ajouter/ }).first();
        await Promise.all([page.waitForResponse((response) => response.request().method() === 'POST'), plus.click()]);
        // Le choix de l'article n'est ecrit que ligne depliee (le nom de la ligne la deplie).
        const unfold = async () => page.locator('button[aria-expanded="false"]').filter({ hasText: /gourde/i }).first().evaluate((button) => button.click()); // Sur telephone, la liste est derriere son onglet.
        await unfold();
        // La liste deroulante de la ligne: les declinaisons sous leur titre, puis l'autre marque.
        const select = page.locator('select:has(optgroup)').first();
        await expect(select).toBeAttached();
        expect(await select.evaluate((element) => [...element.children].filter((child) => child.tagName !== 'TEMPLATE').map((child) => (child.tagName === 'OPTGROUP' ? child.label + ' : ' + child.querySelectorAll('option').length : child.textContent)))).toEqual(['Le moins cher', "P'tit Déli · 120 g — 3 déclinaisons : 3", 'Andros · pomme · 400 g']);
        const value = await select.locator('option', { hasText: 'framboise-cassis' }).getAttribute('value');
        await Promise.all([page.waitForResponse((response) => response.request().method() === 'POST'), select.evaluate((element, chosen) => { element.value = chosen; element.dispatchEvent(new Event('change', { bubbles: true })); }, value)]);
        await page.reload();
        await unfold();
        await expect(page.locator('select:has(optgroup)').first()).toHaveValue(value);
        expect(await fits(page)).toBe(true);
        expect(errors).toEqual([]);
        await page.evaluate(() => window.localStorage.clear());
    });
}
