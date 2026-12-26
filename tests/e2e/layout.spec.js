const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { signIn } = require('./support/typing');
const { check, flaws } = require('./support/touch');

// Mise en page avec des textes longs, que les comptes de test n'ont pas: noms coupes par « … », comptes detaches de
// leur libelle, rubrique courante a l'ecran, listes dans leur cadre; comparaison dont un type de produit est retire;
// jours feries du planning. Les memes defauts sont cherches sur tous les ecrans par « check » (support/touch.js).
const root = path.resolve(__dirname, '../..');
const PHONE = { width: 360, height: 740 };
const DESKTOP = { width: 1920, height: 1080 };
const LONG = 'Échéance du prêt de la voiture électrique et de ses accessoires pour l\'hiver';

test.beforeAll(() => {
    for (const fixture of ['spaces', 'catalogue', 'panels', 'day_prices', 'journal']) {
        const result = spawnSync(process.env.PHP_BINARY || 'php', ['tests/Fixtures/prepare_' + fixture + '_e2e.php'], { cwd: root, env: process.env, encoding: 'utf8' });
        if (result.status !== 0) throw new Error(result.stdout + result.stderr);
    }
});

for (const [device, viewport] of [['téléphone', PHONE], ['ordinateur', DESKTOP]]) {
    test('comparer : un type retiré par sa croix quitte le tableau (' + device + ')', async ({ page }) => {
        const errors = [];
        page.on('pageerror', (error) => errors.push(error.message));
        page.on('console', (message) => { if (message.type() === 'error') errors.push(message.text()); });
        await page.setViewportSize(viewport);
        await signIn(page, 'e2e-catalogue');
        await page.goto('/courses/analytics');
        const choices = page.locator('#compare-choices button[aria-pressed]');
        await choices.nth(0).click();
        await choices.nth(1).click();
        const crosses = page.getByRole('button', { name: /^Retirer .* de la comparaison$/ });
        const columns = page.locator('[x-ref="result"] thead th a[data-card-url]');
        await expect(crosses).toHaveCount(2);
        await expect(columns).toHaveCount(2);
        const [gone, kept] = await columns.allTextContents();
        await page.getByRole('button', { name: 'Retirer ' + gone.trim() + ' de la comparaison', exact: true }).click();
        await expect(columns).toHaveText([kept.trim()]);
        await expect(crosses).toHaveCount(1);
        await expect(crosses).toHaveAccessibleName('Retirer ' + kept.trim() + ' de la comparaison');
        await expect(page.locator('[x-ref="result"]')).toHaveCSS('opacity', '1');
        await crosses.click();
        await expect(columns).toHaveCount(0);
        await expect(page.locator('[x-ref="result"]')).toHaveCSS('opacity', '1');
        expect(errors).toEqual([]);
    });
}

test.describe('au téléphone', () => {
    test.use({ viewport: PHONE, hasTouch: true, isMobile: true });

    test('échéances et prêts : un long libellé finit par « … », le compte reste lisible', async ({ page }) => {
        await signIn(page, 'e2e-espaces');
        await page.goto('/bank/calendar');
        const row = page.locator('main section li').filter({ has: page.locator('a[href*="/edit"]'), visible: true }).first();
        await row.locator('a').evaluate((link, text) => { link.textContent = text; }, LONG);
        await check(page, 'échéances');
        const account = await row.locator('[data-account]').evaluate((one) => [one.scrollWidth - one.clientWidth, one.clientWidth]);
        expect(account[0]).toBeLessThanOrEqual(1);
        expect(account[1]).toBeGreaterThan(20);

        await page.goto('/bank/loans');
        await page.locator('article h3 a').first().evaluate((link, text) => { link.textContent = text; }, LONG);
        await check(page, 'prêts');
    });

    test('journal de Claude : le compte est détaché du nom du filtre', async ({ page }) => {
        await signIn(page, 'e2e-parent');
        await page.goto('/courses/journal');
        await expect(page.getByRole('navigation', { name: 'Nature des changements' }).getByRole('link', { name: /Types renommés ou réunis \d/ })).toBeVisible();
        await check(page, 'journal');
    });

    test('la rubrique courante est à l\'écran, sans que la page bouge', async ({ page }) => {
        for (const [user, urls] of [['e2e-espaces', ['/bank/loans', '/bank/categories', '/bank/report', '/reports/kidcare', '/nanny']], ['e2e-catalogue', ['/courses', '/courses/receipts', '/courses/stores', '/courses/settings', '/courses/journal']]]) {
            await page.context().clearCookies();
            await signIn(page, user);
            for (const url of urls) {
                await page.goto(url);
                const seen = await page.locator('.app-chips [aria-current="page"]').evaluate((one) => {
                    const box = one.getBoundingClientRect();
                    return { inside: box.left >= 0 && box.right <= window.innerWidth, page: window.scrollY };
                });
                expect.soft(seen, url).toEqual({ inside: true, page: 0 });
            }
        }
    });

    test('comparer et prix vu en rayon : un long nom reste dans son cadre', async ({ page }) => {
        await signIn(page, 'e2e-catalogue');
        await page.goto('/courses/analytics');
        const first = page.locator('#compare-choices button').first();
        await first.locator('span.truncate').last().evaluate((one, text) => { one.textContent = text; }, LONG);
        await check(page, 'comparer');

        await page.context().clearCookies();
        await signIn(page, 'e2e-parent');
        await page.goto('/courses');
        await page.getByRole('button', { name: /^\s*En magasin/ }).filter({ visible: true }).first().click();
        // Un type qui a plusieurs articles: la fenetre demande l'article.
        const seen = page.locator('button[aria-label^="Saisir le prix vu"]').filter({ visible: true });
        const choice = page.locator('[aria-labelledby="shelf-dialog-title"] ul button');
        for (let index = 0; index < await seen.count(); index += 1) {
            await seen.nth(index).click();
            await expect(page.locator('[aria-labelledby="shelf-dialog-title"]')).toBeVisible();
            if (await choice.count() > 0) break;
            await page.keyboard.press('Escape');
        }
        await choice.first().evaluate((one, text) => { one.textContent = text; }, LONG);
        await check(page, 'prix vu en rayon');
    });

    test('relevé de prix : les cases des familles se touchent sans déplier la ligne', async ({ page }) => {
        await signIn(page, 'e2e-catalogue');
        await page.goto('/courses/price-survey');
        await page.getByRole('radio', { name: /Des familles/ }).check();
        await check(page, 'familles repliées');
        const branch = page.locator('[data-course-price-survey-target="choicePanel"] > details').first();
        const box = branch.locator('input[data-survey-parent]').first();
        // Au bord de la zone de 44 px, a cote de la case dessinee.
        const place = await box.boundingBox();
        await page.touchscreen.tap(place.x + place.width / 2, place.y + place.height / 2 - 18);
        await expect(box).toBeChecked();
        await expect(branch).not.toHaveAttribute('open', '');
        await box.click();
        await expect(box).not.toBeChecked();
        await expect(branch).not.toHaveAttribute('open', '');
        await branch.locator('summary').first().click({ position: { x: 5, y: 10 } });
        await expect(branch).toHaveAttribute('open', '');
        await page.evaluate(() => document.querySelectorAll('main details').forEach((one) => { one.open = true; }));
        await check(page, 'familles dépliées');
    });

    test('rapport de garde : aucune colonne n\'en couvre une autre', async ({ page }) => {
        await signIn(page, 'e2e-espaces');
        await page.goto('/reports/kidcare');
        await page.evaluate(() => document.querySelectorAll('main details').forEach((one) => { one.open = true; }));
        await check(page, 'rapport');
        await page.setViewportSize({ width: 800, height: 1000 });
        expect(await flaws(page)).toEqual([]);
    });
});

// Amener la rubrique courante a l'ecran ne depend ni du script principal, ni de l'arrivee de la police, ni d'un
// affichage differe de la rangee. Sans service worker: il repondrait lui-meme aux demandes interceptees ici.
test.describe('rangée de rubriques, téléphone', () => {
    test.use({ viewport: PHONE, hasTouch: true, isMobile: true, serviceWorkers: 'block' });
    const place = (page) => page.locator('.app-chips [aria-current="page"]').evaluate((one) => {
        const [box, row] = [one.getBoundingClientRect(), one.closest('ul').getBoundingClientRect()];
        return { visible: box.width > 0 && box.left >= row.left - 1 && box.right <= row.right + 1, page: window.scrollY };
    });
    const seen = { visible: true, page: 0 };

    test('script principal non chargé', async ({ page }) => {
        await signIn(page, 'e2e-espaces');
        await page.route(/\/build\/app\.[^/]*js/, (route) => route.abort());
        await page.goto('/reports/kidcare');
        expect(await page.evaluate(() => typeof window.Alpine)).toBe('undefined');
        expect(await place(page)).toEqual(seen);
    });

    test('la rangée change de taille ou réapparaît', async ({ page }) => {
        await signIn(page, 'e2e-espaces');
        await page.goto('/reports/kidcare');
        // Libelles plus larges, comme a l'arrivee de la police.
        await page.addStyleTag({ content: '.app-chip { letter-spacing: .2em; }' });
        await expect.poll(() => place(page)).toEqual(seen);
        const strip = page.locator('.app-chips');
        await strip.evaluate((one) => { one.style.display = 'none'; });
        await page.evaluate(() => new Promise((done) => { requestAnimationFrame(() => requestAnimationFrame(done)); }));
        await strip.evaluate((one) => { one.style.display = ''; });
        await expect.poll(() => place(page)).toEqual(seen);
    });

    test('un défilement manuel est conservé quand seule la hauteur de l\'écran change', async ({ page }) => {
        await signIn(page, 'e2e-espaces');
        await page.goto('/reports/kidcare');
        const row = page.locator('.app-chips ul');
        await row.evaluate((one) => { one.scrollLeft = 0; });
        await page.setViewportSize({ width: PHONE.width, height: PHONE.height - 60 });
        await page.evaluate(() => new Promise((done) => { requestAnimationFrame(() => requestAnimationFrame(done)); }));
        expect(await row.evaluate((one) => one.scrollLeft)).toBe(0);
    });

    test('sur chaque écran de chaque espace', async ({ page }) => {
        test.setTimeout(240_000);
        for (const [user, starts] of [['e2e-espaces', ['/nanny', '/bank']], ['e2e-catalogue', ['/courses']]]) {
            await page.context().clearCookies();
            await signIn(page, user);
            for (const start of starts) {
                await page.goto(start);
                const urls = await page.locator('#app-menu-sheet section:not(:last-child) a[href], .app-chips a[href]').evaluateAll((all) => [...new Set(all.map((one) => one.getAttribute('href')))]);
                expect(urls.length, start).toBeGreaterThan(4);
                for (const url of urls) {
                    await page.goto(url);
                    if (await page.locator('.app-chips [aria-current="page"]').count() === 0) continue;
                    expect.soft(await place(page), url).toEqual(seen);
                }
            }
        }
    });
});

// Entre le telephone et le grand ecran (tablette, petite fenetre), les memes defauts: colonnes trop etroites, boutons
// serres.
test('tablette et petite fenêtre : rien ne sort de son cadre', async ({ page }) => {
    test.setTimeout(120_000);
    const screens = { 'e2e-espaces': ['/bank/calendar', '/bank/net-worth', '/reports/kidcare', '/monthly-payment'], 'e2e-catalogue': ['/courses/offers', '/courses/stores', '/courses/analytics'], 'e2e-parent': ['/courses', '/courses/products/suggestions'] };
    for (const [user, urls] of Object.entries(screens)) {
        await page.context().clearCookies();
        await signIn(page, user);
        if (user === 'e2e-espaces') {
            await page.goto('/care-template');
            urls.push(await page.locator('main a[href$="/edit"]').first().getAttribute('href'));
            await page.goto('/bank/transactions?range=all');
            urls.push((await page.locator('main a[href*="/edit"]').first().getAttribute('href')).replace(/\/edit.*/, '/split'));
        }
        for (const url of urls) {
            for (const width of [768, 1024, 1280]) {
                await page.setViewportSize({ width, height: 900 });
                await page.goto(url);
                await page.waitForTimeout(300);
                expect.soft(await flaws(page), url + ' ' + width).toEqual([]);
                expect.soft(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth), url + ' ' + width + ' : débordement en px').toBeLessThanOrEqual(0);
            }
        }
    }
});

// Un jour ferie pendant les vacances: les deux noms ne s'ecrivent pas l'un sur l'autre, en semaine comme au mois.
test.describe('planning', () => {
    // Le service worker ferait lui-meme la demande des evenements, que le test remplace.
    test.use({ viewport: DESKTOP, serviceWorkers: 'block' });

    test('planning : jour férié et vacances ne se couvrent pas', async ({ page }) => {
        await signIn(page, 'e2e-espaces');
        await page.route('**/care/events/**', async (route) => {
            const start = new URL(route.request().url()).searchParams.get('start').slice(0, 10);
            const day = (shift) => { const date = new Date(start + 'T12:00:00Z'); date.setUTCDate(date.getUTCDate() + shift); return date.toISOString().slice(0, 10); };
            const both = (id, title, kind, from, to) => [
                { id, title, start: from, end: to, allDay: true, display: 'background', kind },
                { id: id + '-time', title, start: from + 'T00:00:00', end: to + 'T00:00:00', display: 'background', kind, timed: true },
            ];
            await route.fulfill({ json: [...both('ferie-1', 'Noël', 'holiday', day(0), day(1)), ...both('ferie-2', 'Saint-Étienne', 'holiday', day(1), day(2)), ...both('ecole', 'Vacances de Noël', 'school', day(0), day(35))] });
        });
        await page.goto('/care/planning');
        for (const view of ['Semaine', 'Mois', 'Jour']) {
            await page.getByRole('button', { name: view, exact: true }).click();
            await page.waitForTimeout(300);
            await page.locator('main .fc').screenshot({ path: test.info().outputPath('planning-' + view + '.png') });
            const titles = page.locator('.fc-bg-event .fc-event-title').filter({ visible: true });
            await expect(titles.filter({ hasText: 'Vacances de Noël' }).first()).toBeVisible();
            if (view !== 'Jour') await expect(titles.filter({ hasText: /^Noël$/ }).first()).toBeVisible();
            const covered = await titles.evaluateAll((all) => {
                const boxes = all.flatMap((one) => { const range = document.createRange(); range.selectNodeContents(one); return [...range.getClientRects()].map((box) => ({ box, text: one.textContent })); });
                return boxes.flatMap((a, index) => boxes.slice(index + 1).filter((b) => Math.min(a.box.right, b.box.right) - Math.max(a.box.left, b.box.left) > 2 && Math.min(a.box.bottom, b.box.bottom) - Math.max(a.box.top, b.box.top) > 2).map((b) => a.text + ' / ' + b.text));
            });
            expect(covered, view).toEqual([]);
        }
    });
});
