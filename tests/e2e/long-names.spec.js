const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { signIn } = require('./support/typing');
const { covered, enlarge, flaws, small } = require('./support/touch');

// Noms longs et grands montants sur un telephone, texte ordinaire puis agrandi: rien ne deborde, rien n'est coupe sans
// « … », les cibles gardent 44 px. Compte invente e2e-longs (tests/Fixtures/prepare_long_names_e2e.php).
const root = path.resolve(__dirname, '../..');
const PAGES = ['/bank/recurring', '/bank/calendar', '/bank/alerts', '/bank/forecast', '/bank/accounts', '/bank/transactions/categorize', '/bank/anticipated-charges', '/bank/simulations', '/bank/category-rules', '/bank/budget-split', '/bank/reconciliation', '/bank/transactions?range=all', '/bank/transactions?range=all&list_type=expense', '/courses/shopping-lists', '/courses/receipts'];

test.use({ viewport: { width: 360, height: 740 }, hasTouch: true, isMobile: true, serviceWorkers: 'block' });
test.beforeAll(() => {
    const result = spawnSync(process.env.PHP_BINARY || 'php', ['tests/Fixtures/prepare_long_names_e2e.php'], { cwd: root, env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error(result.stdout + result.stderr);
});

test('tablette couchée : l\'aide des totaux garde 44 px sous la barre du haut', async ({ page }) => {
    await page.setViewportSize({ width: 1024, height: 768 });
    await signIn(page, 'e2e-longs');
    await page.goto('/bank/transactions?range=all');
    expect(await small(page)).toEqual([]);
});

for (const percent of [100, 150]) {
    for (const url of PAGES) {
        test(url + ' à ' + percent + ' % : noms longs et grands montants tiennent dans l\'écran', async ({ page }) => {
            if (percent !== 100) await enlarge(page, percent);
            await signIn(page, 'e2e-longs');
            await page.goto(url);
            await page.waitForTimeout(300);
            const wide = await page.evaluate(() => {
                const width = document.documentElement.clientWidth;
                const scrolled = (one) => { for (let up = one.parentElement; up; up = up.parentElement) if (['auto', 'scroll', 'hidden', 'clip'].includes(getComputedStyle(up).overflowX)) return true; return false; };
                return [...document.querySelectorAll('main *')].filter((one) => one.checkVisibility() && one.getBoundingClientRect().right > width + 1 && !scrolled(one)).map((one) => one.tagName + ' ' + String(one.className).slice(0, 60) + ' ' + Math.round(one.getBoundingClientRect().right));
            });
            expect.soft(wide, 'éléments plus larges que l\'écran').toEqual([]);
            expect.soft(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth), 'débordement en px').toBeLessThanOrEqual(0);
            expect.soft(await flaws(page)).toEqual([]);
            expect.soft(await small(page)).toEqual([]);
            expect.soft(await covered(page)).toEqual([]);
            if (url === '/courses/shopping-lists') {
                const badge = page.locator('main .badge', { hasText: 'Terminée' });
                await expect(badge).toBeVisible();
                expect(await badge.evaluate((one) => { const box = one.getBoundingClientRect(); return document.elementFromPoint(box.right - 3, box.top + box.height / 2) === one; }), '« Terminée » se lit en entier').toBe(true);
            }
        });
    }
}
