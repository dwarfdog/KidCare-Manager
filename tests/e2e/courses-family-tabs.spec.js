const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { signIn } = require('./support/typing');

// Filtre par famille: onglets a l'ordinateur (clavier, debordement), liste deroulante au telephone. Compte
// e2e-catalogue.
const root = path.resolve(__dirname, '../..');
const SHOTS = process.env.E2E_SHOTS;
const shot = async (page, name) => { if (SHOTS) for (const theme of ['dark', 'light']) { await page.evaluate((one) => { document.documentElement.dataset.theme = one; }, theme); await page.waitForTimeout(200); await page.screenshot({ path: path.join(SHOTS, 'onglets-' + name + '-' + theme + '.png') }); } };
const SCREENS = {
    detail: { url: '/courses/products/detail', rows: 'tbody tr[data-row-key]' },
    comparer: { url: '/courses/analytics', rows: '#compare-choices li' },
    completer: { url: '/courses/complete', rows: 'tbody tr[data-row-key]' },
    magasin: { url: null, rows: '#store-articles tr[data-row-key]' },
};
const open = async (page, screen) => {
    await page.goto(screen.url || '/courses/stores');
    if (!screen.url) await page.locator('tr[data-row-key]').filter({ hasText: 'Auchan' }).locator('a[href*="/courses/stores/"]').first().click();
    await expect(page.locator('.family-tabs.is-ready')).toBeAttached();
};

test.beforeAll(() => {
    const result = spawnSync(process.env.PHP_BINARY || 'php', ['tests/Fixtures/prepare_catalogue_e2e.php'], { cwd: root, env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error(result.stdout + result.stderr);
});
test.beforeEach(async ({ page }) => { await signIn(page, 'e2e-catalogue'); });

for (const [name, screen] of Object.entries(SCREENS)) {
    test(name + ' : onglets sur une rangée, au clavier, à l\'ordinateur', async ({ page }) => {
        await page.setViewportSize({ width: 1920, height: 1080 });
        await open(page, screen);
        const tabs = page.getByRole('tab');
        const rows = page.locator(screen.rows).filter({ visible: true });
        await expect(page.locator('.family-select')).toBeHidden();
        expect(new Set(await tabs.evaluateAll((all) => all.map((one) => one.offsetTop))).size).toBe(1);
        const names = await tabs.evaluateAll((all) => all.map((one) => one.textContent.trim()));
        const families = names.map((one) => one.replace(/ \d+$/, '')).filter((one) => !['Tout', 'Autres', 'Divers', 'Sans famille'].includes(one));
        expect(families).toEqual([...families].sort((a, b) => a.localeCompare(b, 'fr', { sensitivity: 'base' })));
        expect(names[0]).toMatch(/^Tout( \d+)?$/);
        await expect(tabs.first()).toHaveAttribute('aria-selected', 'true');
        const seen = async () => (await rows.allTextContents()).join('|');
        const before = await seen();
        const drinks = page.getByRole('tab', { name: 'Boissons' });
        await drinks.click();
        await expect(drinks).toHaveAttribute('aria-selected', 'true');
        await expect(page.getByRole('tab', { selected: true })).toHaveCount(1);
        await expect.poll(seen).not.toBe(before);
        await expect(page.getByRole('tabpanel')).toHaveAttribute('aria-labelledby', await drinks.getAttribute('id'));
        await shot(page, name + '-1920');
        await page.keyboard.press('ArrowRight');
        const next = page.getByRole('tab').nth(names.findIndex((one) => one.startsWith('Boissons')) + 1);
        await expect(next).toBeFocused();
        await expect(next).toHaveAttribute('aria-selected', 'true');
        await page.keyboard.press('Home');
        await expect(tabs.first()).toHaveAttribute('aria-selected', 'true');
        if (name === 'detail') {
            await drinks.click();
            await expect(page).toHaveURL(/cat=Boissons/);
            await page.reload();
            await expect(drinks).toHaveAttribute('aria-selected', 'true');
            await page.getByRole('link', { name: 'Tout afficher' }).click();
            await expect(tabs.first()).toHaveAttribute('aria-selected', 'true');
        }
        if (name === 'comparer') {
            // « Tout » a l'arrivee: douze produits, puis la suite a la demande.
            await expect(rows).toHaveCount(12);
            await page.getByRole('button', { name: /^Voir la suite/ }).click();
            await expect(rows).toHaveCount(72);
        }
        if (name === 'completer') {
            // Le nombre d'un onglet est celui des articles a completer de la famille, toutes pages confondues.
            const counts = names.map((one) => Number(one.match(/\d+$/)[0]));
            expect(counts[0]).toBe(counts.slice(1).reduce((sum, one) => sum + one, 0));
            await drinks.click();
            await expect(page).toHaveURL(/famille=/);
            const wanted = counts[names.findIndex((one) => one.startsWith('Boissons'))];
            await expect(rows).toHaveCount(Math.min(40, wanted));
            await expect(page.locator('[data-row-search-target="count"]')).toContainText('dans « Boissons »');
            // Dernier achat le plus recent d'abord, aussi pour les lignes venues des autres pages.
            const days = (await rows.locator('td:nth-child(3)').allTextContents()).map((one) => (one.match(/(\d\d)\/(\d\d)\/(\d{4})/) || []).slice(1).reverse().join(''));
            expect(days).toEqual([...days].sort().reverse());
            await page.reload();
            await expect(drinks).toHaveAttribute('aria-selected', 'true');
            await expect(rows).toHaveCount(Math.min(40, wanted));
            await tabs.first().click();
            await expect(rows).toHaveCount(40);
            await expect(page).not.toHaveURL(/famille=/);
        }
        if (name === 'completer') return; // Trop peu de familles dans la preparation pour deborder.
        // Rangee trop longue: elle defile, sans elargir la page, et le chevron le montre.
        await page.setViewportSize({ width: 700, height: 900 });
        const more = page.locator('.family-tabs-more.is-after');
        await expect(more).toBeVisible();
        await tabs.last().focus();
        await page.keyboard.press('End');
        await expect(more).toBeHidden();
        await expect(page.locator('.family-tabs-more.is-before')).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
        await shot(page, name + '-700');
    });

    test(name + ' : liste déroulante de 44 px au téléphone', async ({ page }) => {
        await page.setViewportSize({ width: 360, height: 740 });
        await open(page, screen);
        await expect(page.getByRole('tablist')).toBeHidden();
        const select = page.getByLabel('Famille :');
        expect((await select.boundingBox()).height).toBeGreaterThanOrEqual(44);
        const rows = page.locator(screen.rows).filter({ visible: true });
        const seen = async () => (await rows.allTextContents()).join('|');
        const before = await seen();
        await select.selectOption(await select.locator('option', { hasText: 'Boissons' }).getAttribute('value'));
        await expect.poll(seen).not.toBe(before);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
        await shot(page, name + '-360');
        // Le choix suit d'une taille d'ecran a l'autre (telephone pliant, rotation).
        await page.setViewportSize({ width: 800, height: 740 });
        await expect(page.getByRole('tab', { name: 'Boissons' })).toHaveAttribute('aria-selected', 'true');
    });
}
