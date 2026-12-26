const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { signIn } = require('./support/typing');
const { check, covered, enlarge, flaws, small } = require('./support/touch');
const { contrasts } = require('./support/contrast');
const { PAGES, SPACES } = require('./support/pages');

// Chaque ecran (support/pages.js) au doigt sur un telephone couche et sur une tablette, puis au telephone avec un texte
// agrandi a 130 % et 150 %, sur une tablette et un ordinateur portable a 150 %: cibles de 44 px, rien de coupe, de
// couvert ni hors de l'ecran. Le rappel de synchronisation du bandeau (« Synchronisation : X sur Y ») est affiche
// pendant ces mesures: l'appareil de test n'a pas encore tout garde.
const root = path.resolve(__dirname, '../..');

test.beforeAll(() => {
    for (const fixture of ['catalogue', 'panels', 'day_prices', 'spaces']) {
        const result = spawnSync(process.env.PHP_BINARY || 'php', ['tests/Fixtures/prepare_' + fixture + '_e2e.php'], { cwd: root, env: process.env, encoding: 'utf8' });
        if (result.status !== 0) throw new Error(result.stdout + result.stderr);
    }
});

const ACCOUNTS = [['Courses', 'e2e-catalogue', PAGES], ...Object.entries(SPACES).map(([space, urls]) => [space, 'e2e-espaces', urls])];

for (const [device, viewport] of [['téléphone couché', { width: 740, height: 360 }], ['tablette', { width: 768, height: 1024 }], ['tablette couchée', { width: 1024, height: 768 }]]) {
    test.describe(device, () => {
        test.use({ viewport, hasTouch: true, isMobile: true });
        for (const [space, user, urls] of ACCOUNTS) {
            test(space + ' : cibles de 44 px, rien ne sort de son cadre', async ({ page }) => {
                test.setTimeout(240_000);
                await signIn(page, user);
                for (const url of urls) {
                    await page.goto(url);
                    await check(page, url);
                }
            });
        }
    });
}

for (const [device, options, percents] of [
    ['téléphone', { viewport: { width: 360, height: 740 }, hasTouch: true, isMobile: true }, [130, 150]],
    ['tablette', { viewport: { width: 768, height: 1024 }, hasTouch: true, isMobile: true }, [150]],
    ['téléphone couché', { viewport: { width: 740, height: 360 }, hasTouch: true, isMobile: true }, [150]],
    ['ordinateur portable', { viewport: { width: 1024, height: 768 } }, [150]],
]) test.describe('texte agrandi, ' + device, () => {
    test.use(options);
    for (const percent of percents) {
        for (const [space, user, urls] of ACCOUNTS) {
            test(space + ' à ' + percent + ' % : rien de coupé, de couvert ni hors de l\'écran', async ({ page }) => {
                test.setTimeout(240_000);
                await enlarge(page, percent);
                await signIn(page, user);
                for (const url of urls) {
                    await page.goto(url);
                    await page.waitForTimeout(300);
                    expect(await page.evaluate(() => getComputedStyle(document.documentElement).fontSize), url).toBe(Math.round(16 * percent / 100) + 'px');
                    expect.soft(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth), url + ' : débordement en px').toBeLessThanOrEqual(0);
                    expect.soft(await flaws(page), url + ' : mise en page').toEqual([]);
                    if (options.hasTouch) expect.soft(await small(page), url + ' : cibles sous 44 px').toEqual([]);
                    expect.soft(await covered(page), url + ' : commandes couvertes ou hors de l\'écran').toEqual([]);
                }
            });
        }
    }
});

test('mois de garde à solder : le bandeau se lit en clair et en sombre', async ({ page }) => {
    await signIn(page, 'e2e-espaces');
    await page.goto('/monthly-payment');
    await expect(page.locator('main')).toContainText('à solder');
    for (const theme of ['light', 'dark']) {
        await page.evaluate((one) => { document.documentElement.dataset.theme = one; }, theme);
        await expect.poll(() => contrasts(page, 'main'), theme).toEqual([]);
    }
});
