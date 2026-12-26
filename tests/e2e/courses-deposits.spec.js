const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { signIn } = require('./support/typing');

// « Consignes à valider » et les deux prix de la fiche, au telephone et sur grand ecran. Compte e2e-consignes
// (tests/Fixtures/prepare_deposits_e2e.php).
const root = path.resolve(__dirname, '../..');
const fits = (page) => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth);

test.beforeEach(() => {
    const result = spawnSync(process.env.PHP_BINARY || 'php', ['tests/Fixtures/prepare_deposits_e2e.php'], { cwd: root, env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error(result.stdout + result.stderr);
});

for (const [width, height] of [[360, 760], [1920, 1080]]) {
    test('consignes à ' + width + ' px : proposées à côté, reprises une par une, puis les deux prix sur la fiche', async ({ page }) => {
        // Aucune attente fixe ici: la duree est celle de la base preparee avant chaque test et de sept pages que le serveur
        // de test affiche pour la premiere fois (son cache est vide), plus lentes sur un poste charge.
        test.setTimeout(120_000);
        const errors = [];
        page.on('pageerror', (error) => errors.push(error.message));
        await page.setViewportSize({ width, height });
        await signIn(page, 'e2e-consignes');
        await page.goto('/courses/complete');
        await page.getByRole('link', { name: 'Consignes à valider 2' }).click();
        await expect(page).toHaveURL('/courses/complete/deposits');
        const rows = page.locator('[data-deposit-row]');
        await expect(rows).toHaveCount(2);
        expect(await fits(page)).toBe(true);
        const bottle = rows.filter({ hasText: 'COLA 1L' });
        const pack = rows.filter({ hasText: 'COLA PACK' });
        const field = (row) => row.locator('input[type="text"]');
        await expect(field(bottle)).toHaveValue('');
        await expect(bottle).toContainText('Consigne possible : 0,25 €');
        if (width === 360) {
            for (const button of await rows.locator('button').all()) expect((await button.boundingBox()).height).toBeGreaterThanOrEqual(44);
        }
        if (process.env.SHOTS) await page.screenshot({ path: process.env.SHOTS + '/consignes-' + width + '.png', fullPage: true });
        await bottle.getByRole('button', { name: /^Reprendre/ }).click();
        await expect(field(bottle)).toHaveValue('0,25');
        await expect(field(pack)).toHaveValue('');
        await pack.getByRole('button', { name: /^Pas de consigne/ }).click();
        await expect(field(pack)).toHaveValue('0');
        await page.getByRole('button', { name: 'Enregistrer les consignes' }).click();
        await expect(page.getByText('2 consignes enregistrées.').first()).toBeVisible();
        await expect(page.getByText('Aucune consigne à valider')).toBeVisible();

        // La fiche: hors consigne et consigne comprise.
        await page.goto('/courses/products/detail?q=COLA');
        const key = await page.evaluate(() => [...document.querySelectorAll('[data-card-url]')].map((link) => link.dataset.cardUrl).find((url) => /\/card\/g/.test(url)));
        await page.goto(key);
        const both = page.locator('[data-with-deposit]');
        await expect(both).toHaveText('1,25 € / l consigne comprise');
        await expect(both.locator('xpath=..')).toContainText('1,00 € / l');
        await expect(both.locator('xpath=..')).toContainText('hors consigne');
        await expect(page.locator('[data-deposit]', { hasText: 'Pas de consigne' })).toHaveCount(1);
        expect(await fits(page)).toBe(true);
        if (process.env.SHOTS) await page.screenshot({ path: process.env.SHOTS + '/fiche-' + width + '.png', fullPage: true });

        // Le formulaire de l'article montre ce qui est enregistre, sans proposition.
        await page.goto(await page.locator('a[href*="/edit"]').first().getAttribute('href'));
        await expect(page.getByRole('heading', { name: 'Consigne', exact: true })).toBeVisible();
        await expect(page.getByText('Consigne possible')).toHaveCount(0);
        expect(await fits(page)).toBe(true);
        expect(errors).toEqual([]);
    });
}
