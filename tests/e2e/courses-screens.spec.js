const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { signIn } = require('./support/typing');
const { check } = require('./support/touch');

// Ecrans des Courses: comparaison de plusieurs types, choix d'un magasin, refus d'une relecture, fiche et fenetres
// (Echap, retour du navigateur), graphique redessine, clavier.
const root = path.resolve(__dirname, '../..');
const PHONE = { width: 360, height: 740 };
const DESKTOP = { width: 1440, height: 900 };
let review = '';

test.beforeAll(() => {
    for (const fixture of ['catalogue', 'panels', 'day_prices', 'review']) {
        const result = spawnSync(process.env.PHP_BINARY || 'php', ['tests/Fixtures/prepare_' + fixture + '_e2e.php'], { cwd: root, env: process.env, encoding: 'utf8' });
        if (result.status !== 0) throw new Error(result.stdout + result.stderr);
        if (fixture === 'review') review = '/courses/receipts/' + JSON.parse(result.stdout.slice(result.stdout.lastIndexOf('{'))).pending + '/review';
    }
});

const choices = (page) => page.locator('#compare-choices button[aria-pressed]');
const columns = (page) => page.locator('[x-ref="result"] thead th a[data-card-url]');
const card = (page) => page.getByRole('dialog', { name: 'Fiche du catalogue' });
const openCard = async (page) => {
    await page.goto('/courses/products');
    const link = page.locator('main [data-card-url]').filter({ visible: true }).first();
    await link.click();
    await expect(card(page).locator('[data-card-close]')).toBeFocused();
    return link;
};

test.describe('au téléphone', () => {
    test.use({ viewport: PHONE, hasTouch: true, isMobile: true, serviceWorkers: 'block' });

    test('comparer trois puis quatre types : la page garde la largeur de l\'écran', async ({ page }) => {
        await signIn(page, 'e2e-catalogue');
        await page.goto('/courses/analytics');
        for (let index = 0; index < 4; index += 1) {
            await choices(page).nth(index).click();
            await expect(columns(page)).toHaveCount(index + 1);
        }
        // Le texte lu par les lecteurs d'ecran suit la zone qui defile, jusqu'a la derniere colonne.
        await page.locator('[x-ref="result"] tbody tr td:last-child').first().evaluate((cell) => { cell.insertAdjacentHTML('beforeend', '<span><span class="sr-only">(le moins cher)</span></span>'); });
        await check(page, 'quatre types');
        const menu = await page.locator('.app-bottom-bar').evaluate((one) => one.getBoundingClientRect().right);
        expect(menu).toBeLessThanOrEqual(PHONE.width);
    });

    test('comparer des types d\'unités différentes : un graphique par unité, clair et sombre', async ({ page }) => {
        // Les textes peints sur les graphiques: reperes et titre des axes.
        await page.addInitScript(() => {
            window.painted = [];
            const paint = CanvasRenderingContext2D.prototype.fillText;
            CanvasRenderingContext2D.prototype.fillText = function (text, ...rest) { window.painted.push(String(text)); return paint.call(this, text, ...rest); };
        });
        await signIn(page, 'e2e-catalogue');
        await page.goto('/courses/analytics');
        await expect(choices(page).first()).toBeVisible();
        const units = () => page.locator('[x-ref="result"] thead th a[data-card-url] + span').allInnerTexts();
        // Les premiers types du choix, jusqu'a en avoir de deux unites differentes.
        const total = await choices(page).count();
        for (let index = 0, kept = 0; index < total && new Set(await units()).size < 2; index += 1) {
            const choice = choices(page).nth(index);
            await choice.click();
            kept += 1;
            await expect(columns(page)).toHaveCount(kept);
            if (kept > 1 && new Set(await units()).size < 2) {
                await choice.click();
                kept -= 1;
                await expect(columns(page)).toHaveCount(kept);
            }
        }
        expect(new Set(await units()).size).toBe(2);
        const charts = page.locator('[x-ref="result"] [data-compare-chart]');
        await expect(charts).toHaveCount(2);
        const titles = await charts.locator('h2').allInnerTexts();
        expect(new Set(titles).size).toBe(2);
        for (const title of titles) expect(title).toMatch(/^Évolution du prix par .+ : .+/);
        await expect(page.locator('[x-ref="result"]')).not.toContainText('Hors du graphique');
        for (const theme of ['light', 'dark']) {
            await page.evaluate((one) => { document.documentElement.setAttribute('data-theme', one); window.dispatchEvent(new CustomEvent('theme:change')); }, theme);
            for (const canvas of await charts.locator('canvas').all()) {
                // Le graphique est peint: des points de couleur, pas une zone vide.
                await expect.poll(() => canvas.evaluate((one) => one.getContext('2d').getImageData(0, 0, one.width, one.height).data.some((value) => value > 0))).toBe(true);
            }
            await check(page, 'un graphique par unité, ' + theme);
        }
        const painted = await page.evaluate(() => window.painted);
        const axes = painted.filter((text) => text.startsWith('Prix par '));
        expect(axes.length).toBeGreaterThan(0);
        expect(axes.filter((text) => ['Prix par l', 'Prix par kg'].includes(text))).toEqual([]);
        // L'axe s'arrete au dernier achat: aucune date a venir.
        const days = painted.map((text) => text.match(/^(\d\d)\/(\d\d)\/(\d\d)$/)).filter(Boolean).map(([, day, month, year]) => new Date(2000 + Number(year), Number(month) - 1, Number(day)).getTime());
        expect(days.length).toBeGreaterThan(0);
        expect(Math.max(...days)).toBeLessThanOrEqual(Date.now());
    });

    test('tout prendre dans un autre magasin : le nom entier de chaque magasin se lit', async ({ page }) => {
        await signIn(page, 'e2e-parent');
        await page.goto('/courses');
        await page.getByRole('button', { name: /^\s*Ma liste/ }).filter({ visible: true }).first().click();
        const where = page.locator('[aria-controls="course-where"]');
        if (await where.getAttribute('aria-expanded') === 'false') await where.click();
        await page.locator('#course-where').getByRole('button', { name: /^Tout prendre dans un autre magasin/ }).click();
        // Deux magasins d'une meme enseigne, que seule la fin du nom distingue.
        const names = await page.locator('[x-data="courseShop"], [x-data^="courseShop"]').first().evaluate((one) => {
            const shop = window.Alpine.$data(one);
            const plan = shop.plan.single;
            plan.forEach((row, index) => { row.name = 'Kaufland Marché couvert ' + ['Rastatt', 'Kehl', 'Schweighouse-sur-Moder'][index % 3]; });
            return shop.singles.map((row) => row.name);
        });
        expect(names.length).toBeGreaterThan(0);
        for (const name of names) {
            const shown = page.locator('#course-where label').getByText(name).first();
            await expect(shown).toBeVisible();
            expect(await shown.evaluate((one) => [one.scrollWidth - one.clientWidth, getComputedStyle(one).textOverflow])).toEqual([expect.any(Number), 'clip']);
            expect(await shown.evaluate((one) => one.scrollWidth - one.clientWidth)).toBeLessThanOrEqual(1);
        }
        await page.locator('#course-where label').first().click();
        const title = where.locator('span span').nth(1);
        expect(await title.evaluate((one) => one.scrollWidth - one.clientWidth)).toBeLessThanOrEqual(1);
        await check(page, 'choix du magasin');
    });

    test('fiche : « Fermer » reste à portée en défilant, le retour du navigateur ferme la fiche', async ({ page }) => {
        await signIn(page, 'e2e-catalogue');
        await openCard(page);
        const url = page.url();
        await card(page).evaluate((one) => { one.scrollTop = one.scrollHeight; });
        expect(await card(page).evaluate((one) => one.scrollTop)).toBeGreaterThan(200);
        await expect(card(page).locator('[data-card-close]')).toBeInViewport({ ratio: 1 });
        await page.goBack();
        await expect(card(page)).toBeHidden();
        expect(page.url()).toBe(url);
        // Fermee par son bouton, la fiche ne laisse pas d'etape: le retour suivant quitte la page.
        await page.locator('main [data-card-url]').filter({ visible: true }).first().click();
        await card(page).locator('[data-card-close]').click();
        await expect(card(page)).toBeHidden();
        await expect.poll(() => page.evaluate(() => Boolean(window.history.state && window.history.state.dialog))).toBe(false);
        await page.goBack();
        await expect(page).not.toHaveURL(url);
    });

    test('relecture : le choix de l\'article se ferme au retour du navigateur, les saisies restent', async ({ page }) => {
        await signIn(page, 'e2e-relecture');
        await page.goto(review);
        const date = page.locator('#review-purchase-date');
        await date.fill('2026-11-02');
        await page.locator('[data-review-row][data-review-todo] [data-action="course-article-picker#open"]').first().click();
        const picker = page.getByRole('dialog', { name: 'Quel article pour cette ligne ?' });
        await expect(picker).toBeVisible();
        await page.goBack();
        await expect(picker).toBeHidden();
        await expect(date).toHaveValue('2026-11-02');
    });

    // Refus du serveur: la verification du navigateur est retiree pour les atteindre tous.
    for (const [what, spoil, field] of [
        ['famille d\'une ligne repliée', (form) => { form.querySelector('[name="lines[40][category]"]').value = ''; }, 'lines[40][category]'],
        ['quantité négative', (form) => { form.querySelector('[name="lines[12][quantity]"]').value = '-1'; }, 'lines[12][quantity]'],
        ['magasin', (form) => { form.querySelector('[name="store"]').value = ''; form.querySelector('[name="newStoreName"]').value = ''; }, 'store'],
        ['date', (form) => { form.querySelector('[name="purchaseDate"]').value = ''; }, 'purchaseDate'],
        ['total', (form) => { form.querySelector('[name="totalToPay"]').value = '1.00'; form.querySelector('[name="payments[0][account]"]').value = 'outside'; }, 'totalToPay'],
        ['contenu d\'une ligne repliée', (form) => { form.querySelector('[name="lines[20][contentQuantity]"]').value = 'lourd'; }, 'lines[20][contentQuantity]'],
        ['opération de la Banque', (form) => { form.querySelector('[name="payments[0][account]"]').selectedIndex = 1; form.querySelector('[name="payments[0][operation]"]').innerHTML = '<option value=""></option>'; }, 'payments[0][operation]'],
        ['compte du paiement', (form) => { form.querySelector('[name="payments[0][account]"]').value = ''; }, 'payments[0][account]'],
    ]) {
        test('relecture refusée (' + what + ') : la page revient sur le champ à corriger', async ({ page }) => {
            await signIn(page, 'e2e-relecture');
            await page.goto(review);
            await expect(page.locator('[data-review-row]')).toHaveCount(60);
            await page.locator('[data-controller~="course-receipt-review"]').evaluate((form, code) => {
                form.noValidate = true;
                (0, eval)('(' + code + ')')(form);
                form.submit();
            }, spoil.toString());
            const target = page.locator('[name="' + field + '"]');
            await expect(target).toBeFocused();
            await expect(target).toBeInViewport({ ratio: 1 });
            await expect(target).toHaveAttribute('aria-invalid', 'true');
            const message = page.locator('#review-refusal-1');
            await expect(message).toBeInViewport();
            await expect(message).not.toBeEmpty();
            await expect(target).toHaveAttribute('aria-describedby', /review-refusal/);
            expect(await target.evaluate((one) => { const box = one.getBoundingClientRect(); const hit = document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2); return hit === one; })).toBe(true);
        });
    }

    test('ticket saisi à la main : rien n\'est dit non lu, le magasin n\'est pas couvert', async ({ page }) => {
        await signIn(page, 'e2e-relecture');
        await page.goto('/courses/receipts');
        await page.locator('form[action$="/receipts/new"]').evaluate((form) => form.submit());
        await expect(page).toHaveURL(/\/review$/);
        await expect(page.locator('main')).not.toContainText('non lu');
        await expect(page.locator('[data-review-totals-toggle]')).toHaveAttribute('aria-expanded', 'false');
        await page.locator('#review-store').scrollIntoViewIfNeeded();
        expect(await page.locator('#review-store').evaluate((one) => { const box = one.getBoundingClientRect(); return document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2) === one; })).toBe(true);
    });
});

test.describe('sur ordinateur', () => {
    test.use({ viewport: DESKTOP, serviceWorkers: 'block' });

    test('recherche rapide au-dessus d\'une fenêtre : Échap ne ferme que la recherche', async ({ page }) => {
        await signIn(page, 'e2e-catalogue');
        const link = await openCard(page);
        await page.keyboard.press('Control+k');
        const palette = page.locator('dialog.app-palette');
        await expect(palette).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(palette).toBeHidden();
        await expect(card(page)).toBeVisible();
        expect(await card(page).evaluate((one) => one.contains(document.activeElement))).toBe(true);
        await page.keyboard.press('Escape');
        await expect(card(page)).toBeHidden();
        await expect(link).toBeFocused();
    });

    test('recherche rapide au-dessus du choix de l\'article et du prix vu : Échap ne ferme que la recherche', async ({ page }) => {
        const palette = page.locator('dialog.app-palette');
        const over = async (dialog) => {
            await expect(dialog).toBeVisible();
            await page.waitForTimeout(200);
            await page.keyboard.press('Control+k');
            await expect(palette).toBeVisible();
            await page.keyboard.press('Escape');
            await expect(palette).toBeHidden();
            await expect(dialog).toBeVisible();
            await page.keyboard.press('Escape');
            await expect(dialog).toBeHidden();
        };
        await signIn(page, 'e2e-relecture');
        await page.goto(review);
        await page.locator('[data-review-row][data-review-todo] [data-action="course-article-picker#open"]').first().click();
        await over(page.getByRole('dialog', { name: 'Quel article pour cette ligne ?' }));
        await page.context().clearCookies();
        await signIn(page, 'e2e-parent');
        await page.goto('/courses');
        await page.getByRole('button', { name: /^\s*En magasin/ }).filter({ visible: true }).first().click();
        await page.locator('button[aria-label^="Saisir le prix vu"]').filter({ visible: true }).first().click();
        await over(page.locator('[aria-labelledby="shelf-dialog-title"]'));
    });

    test('comparer : des types ajoutés coup sur coup ne laissent aucune erreur', async ({ page }) => {
        const errors = [];
        page.on('pageerror', (error) => errors.push(error.message));
        await signIn(page, 'e2e-catalogue');
        await page.goto('/courses/analytics');
        await expect(choices(page).first()).toBeVisible();
        // Les scripts demandes ensuite (dont Chart.js) arrivent lentement: plusieurs dessins se suivent pendant
        // l'attente.
        await page.route(/\/build\/.*\.js/, async (route) => { await new Promise((done) => { setTimeout(done, 1200); }); await route.continue(); });
        for (let index = 0; index < 4; index += 1) {
            await choices(page).nth(index).click();
            await expect(columns(page)).toHaveCount(index + 1);
            await page.evaluate(() => window.dispatchEvent(new CustomEvent('theme:change')));
            await page.waitForTimeout(500);
        }
        await page.waitForTimeout(3500);
        expect(errors).toEqual([]);
        // Un graphique par unite de comparaison: chacun est dessine.
        await expect(page.locator('[x-ref="result"] canvas').first()).toBeVisible();
        for (const canvas of await page.locator('[x-ref="result"] canvas').all()) expect(await canvas.evaluate((one) => one.width)).toBeGreaterThan(300);
    });

    test('comparer : un type retiré au clavier laisse le focus dans le choix', async ({ page }) => {
        await signIn(page, 'e2e-catalogue');
        await page.goto('/courses/analytics');
        await choices(page).nth(0).click();
        await choices(page).nth(1).click();
        const crosses = page.getByRole('button', { name: /^Retirer .* de la comparaison$/ });
        await expect(crosses).toHaveCount(2);
        await crosses.first().focus();
        await page.keyboard.press('Enter');
        await expect(crosses).toHaveCount(1);
        await expect(crosses.first()).toBeFocused();
        await page.keyboard.press('Enter');
        await expect(crosses).toHaveCount(0);
        await expect(page.locator('#compare-choices').locator('xpath=ancestor::section[1]').locator('input[type="search"]').first()).toBeFocused();
    });

    test('nombre de magasins : un seul arrêt de tabulation, les flèches choisissent', async ({ page }) => {
        await signIn(page, 'e2e-parent');
        await page.goto('/courses');
        const where = page.locator('[aria-controls="course-where"]');
        await expect(where).toBeVisible();
        if (await where.getAttribute('aria-expanded') === 'false') await where.click();
        const group = page.getByRole('radiogroup', { name: 'Nombre de magasins' });
        await expect(group).toBeVisible();
        await expect(group.locator('[role="radio"][tabindex="0"]')).toHaveCount(1);
        const open = group.locator('[role="radio"][aria-disabled="false"]');
        const count = await open.count();
        await open.first().click();
        await open.first().focus();
        await page.keyboard.press('ArrowRight');
        await expect(open.nth(1 % count)).toBeFocused();
        await expect(open.nth(1 % count)).toHaveAttribute('aria-checked', 'true');
        await page.keyboard.press('End');
        await expect(open.nth(count - 1)).toHaveAttribute('aria-checked', 'true');
        await page.keyboard.press('ArrowRight');
        await expect(open.first()).toBeFocused();
        await expect(open.first()).toHaveAttribute('aria-checked', 'true');
        await expect(group.locator('[role="radio"][tabindex="0"]')).toHaveCount(1);
    });
});
