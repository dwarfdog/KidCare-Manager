const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { pathToFileURL } = require('node:url');
const { contrasts } = require('./support/contrast');
const { signIn } = require('./support/typing');

// Ecrans longs ou etroits: un ticket de 300 lignes se corrige en entier, une question posee avant l'enregistrement est a
// l'ecran, les colonnes de texte gardent une largeur lisible, les cibles d'une tablette font 44 px, et les phrases
// s'accordent. Comptes a part, inventes.
const root = path.resolve(__dirname, '../..');
const lib = (...parts) => import(pathToFileURL(path.join(root, 'assets', ...parts)).href);
let data = {};
const prepare = (name) => {
    const result = spawnSync(process.env.PHP_BINARY || 'php', ['tests/Fixtures/' + name + '.php'], { cwd: root, env: process.env, encoding: 'utf8' });
    if (result.error || result.status !== 0) throw new Error(result.error ? result.error.message : result.stdout + result.stderr);
    return result.stdout;
};
const fits = (page) => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth);

test.use({ serviceWorkers: 'block' });
test.beforeAll(() => {
    const out = prepare('prepare_receipt_safety_e2e');
    data = JSON.parse(out.slice(out.lastIndexOf('{')));
    ['prepare_catalogue_e2e', 'prepare_panels_e2e', 'prepare_spaces_e2e'].forEach(prepare);
});

test('un ticket de 300 lignes se corrige sans qu\'un champ soit perdu', async ({ page }) => {
    await signIn(page, data.account);
    const address = '/courses/receipts/' + data.long + '/edit';
    const form = page.locator('form[data-controller~="course-receipt-review"]');
    // Jetons et cles tirees a chaque affichage mis a part.
    const values = () => form.evaluate((one) => [...one.elements].filter((field) => field.name && !field.disabled && !/token|Key\]?$/i.test(field.name) && (!/checkbox|radio/.test(field.type) || field.checked)).map((field) => field.name + '=' + field.value));
    await page.goto(address);
    await expect(page.locator('[data-review-row]')).toHaveCount(301);
    const before = await values();
    expect(before.length).toBeGreaterThan(4000);
    const posted = page.waitForRequest((request) => request.method() === 'POST' && request.url().endsWith('/edit'));
    await page.getByRole('button', { name: /^Enregistrer/ }).click();
    expect((await posted).postData()).toContain('_packed');
    await expect(page).toHaveURL(new RegExp('/courses/receipts/' + data.long + '$'));
    await page.goto(address);
    await expect(page.locator('[data-review-row]')).toHaveCount(301);
    expect(await values()).toEqual(before);
});

test('téléphone : « Classer les articles » amène à la question sur les opérations vérifiées', async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 740 });
    await signIn(page, data.account);
    await page.goto('/courses/products/classify');
    const row = page.locator('[data-row-search-target="row"]').filter({ hasText: 'BOUGIE' });
    await row.locator('select').first().selectOption({ label: 'Jeux' });
    await page.getByRole('button', { name: /^Enregistrer/ }).filter({ visible: true }).first().click();
    const question = page.locator('[data-family-question]');
    await expect(question).toBeInViewport();
    await expect(question).toBeFocused();
    await expect(page.locator('.just-touched')).toHaveCount(0);
    await expect(question).toContainText('1 opération vérifiée de la Banque aurait alors');
});

test('« À racheter bientôt » et « Articles à compléter » gardent des colonnes lisibles entre 1024 et 1536 px', async ({ page }) => {
    test.setTimeout(90_000);
    await signIn(page, 'e2e-parent');
    for (const width of [1024, 1100, 1280, 1366, 1440, 1536]) {
        await page.setViewportSize({ width, height: 800 });
        await page.goto('/courses');
        const rebuy = page.locator('[data-panel="rebuy"]');
        const title = rebuy.getByRole('button', { name: /À racheter bientôt/ });
        await expect(title).toBeVisible();
        if (await title.getAttribute('aria-expanded') !== 'true') await title.click();
        const text = rebuy.locator('[data-panel-row]').first().locator('.flex-1');
        await expect(text).toBeVisible();
        expect((await text.boundingBox()).width, String(width)).toBeGreaterThan(200);
        expect(await fits(page)).toBe(true);
    }
    await page.context().clearCookies();
    await signIn(page, 'e2e-catalogue');
    for (const width of [768, 1024, 1100, 1280, 1366]) {
        await page.setViewportSize({ width, height: 800 });
        await page.goto('/courses/complete');
        const cells = page.locator('[data-row-search-target="row"]').first().locator('td');
        await expect(page.getByLabel('Trier par').filter({ visible: true })).toHaveCount(width < 1280 ? 1 : 0);
        for (const index of [0, 1]) expect((await cells.nth(index).boundingBox()).width, width + ' colonne ' + index).toBeGreaterThan(130);
        expect(await fits(page)).toBe(true);
    }
});

test('deux graduations voisines d\'un graphique de prix ne s\'écrivent jamais pareil', async () => {
    const { priceDecimals, stepDecimals } = await lib('lib', 'price_axis.js');
    for (const step of [0.0005, 0.001, 0.0025, 0.005, 0.01, 0.025, 0.05, 0.1, 0.5, 1, 20]) {
        const ticks = Array.from({ length: 9 }, (_, index) => ({ value: index * step }));
        const written = ticks.map((tick) => tick.value.toFixed(stepDecimals(ticks)));
        expect(new Set(written).size, String(step)).toBe(9);
    }
    expect([priceDecimals(0.014), priceDecimals(0.01), priceDecimals(1.234)]).toEqual([3, 2, 2]);
});

test('tablette : menus, fil d\'Ariane et liens de pied font 44 px dans tous les espaces', async ({ browser }) => {
    test.setTimeout(90_000);
    const context = await browser.newContext({ baseURL: test.info().project.use.baseURL, viewport: { width: 1180, height: 820 }, hasTouch: true, isMobile: true, serviceWorkers: 'block' });
    const page = await context.newPage();
    await signIn(page, 'e2e-espaces');
    for (const url of ['/', '/courses/stores/new', '/bank/accounts/new', '/nanny/new', '/privacy-policy', '/terms-of-service']) {
        await page.goto(url);
        const small = await page.evaluate(() => [...document.querySelectorAll('aside a, aside button, aside summary, header a, header button, nav[aria-label="Sommaire"] a')].filter((one) => !one.matches('.tap'))
            .map((one) => ({ text: (one.getAttribute('aria-label') || one.textContent).trim().slice(0, 40), box: one.getBoundingClientRect() }))
            .filter(({ box }) => box.width > 0 && box.height > 0 && box.height < 43.5).map(({ text, box }) => text + ' ' + Math.round(box.height)));
        expect(small, url).toEqual([]);
    }
    await context.close();
});

test('téléphone, texte à 150 % : le détail des paiements d\'un ticket ne déborde pas ; écran bas : rien ne reste collé en haut', async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 740 });
    await signIn(page, data.account);
    await page.goto('/courses/receipts');
    await page.addStyleTag({ content: 'html { font-size: 150% !important; }' });
    await expect(page.locator('[data-detected-payments]')).toBeVisible();
    expect(await fits(page)).toBe(true);
    await page.setViewportSize({ width: 740, height: 360 });
    await page.goto('/courses/receipts/' + data.confirmed + '/edit');
    const place = () => page.evaluate(() => {
        const box = document.createElement('div');
        box.className = 'sticky top-0';
        document.querySelector('.app-main').append(box);
        const { position } = getComputedStyle(box);
        box.remove();
        return position;
    });
    expect(await place()).toBe('static');
    await page.setViewportSize({ width: 740, height: 800 });
    expect(await place()).toBe('sticky');
});

test('les paiements sont numérotés, dans la page et dans le refus, et un paiement à compléter est compté', async ({ page }) => {
    await signIn(page, data.account);
    await page.goto('/courses/receipts/' + data.pending + '/review');
    await expect(page.locator('[data-payment-legend]')).toHaveText(['Paiement 1', 'Paiement 2']);
    const second = page.locator('[data-payment-row]').nth(1);
    await second.locator('[data-payment-account]').evaluate((field) => { field.value = ''; field.dispatchEvent(new Event('change', { bubbles: true })); });
    await expect(page.locator('[data-course-receipt-review-target="summary"]')).toContainText('1 paiement à compléter');
    await page.getByRole('button', { name: /^Confirmer/ }).first().click();
    await expect(page.locator('#review-refusal')).toContainText('Paiement 2');
});

test('gris des précisions : lisible sur le fond teinté d\'un choix coché', async ({ page }) => {
    await signIn(page, 'e2e-catalogue');
    await page.goto('/courses/products');
    await page.locator('#shop-products a[data-card-url]').filter({ visible: true }).first().click();
    const unit = page.getByRole('dialog').locator('input[name="compareUnit"][value="unit"]').first();
    await unit.evaluate((one) => { for (let up = one; up; up = up.parentElement) { if (up.tagName === 'DETAILS') up.open = true; } });
    await unit.check();
    await unit.evaluate((one) => one.closest('div').setAttribute('data-choice', ''));
    expect(await contrasts(page, '[data-choice]')).toEqual([]);
});

test('un montant copié d\'une page se lit dans un champ, comme sur le serveur', async () => {
    const { numberText } = await lib('lib', 'money-text.js');
    const [wide, thin, minus] = [String.fromCharCode(160), String.fromCharCode(8239), String.fromCharCode(8722)];
    expect(['1' + wide + '234,56' + thin + '€', '1 234,56 €', '1.234,56', '1,234.56', minus + '5,00 €', '12.5', '', null, 'douze'].map((typed) => numberText(typed)))
        .toEqual(['1234.56', '1234.56', '1234.56', '1234.56', '-5.00', '12.5', '', '', '']);
});

test('un montant écrit par la page a les mêmes espaces insécables que ceux du serveur', async () => {
    const { COMPACT_EUROS, euros, unitPriceText, WHOLE_EUROS } = await lib('lib', 'money-text.js');
    const [wide, thin] = [String.fromCharCode(160), String.fromCharCode(8239)];
    expect([euros(1234567.5), WHOLE_EUROS.format(-1500), unitPriceText(12.95, 'kg'), COMPACT_EUROS.format(12500)])
        .toEqual(['1' + wide + '234' + wide + '567,50' + thin + '€', '-1' + wide + '500' + thin + '€', '12,95' + thin + '€ / kg', '12,5' + wide + 'k' + thin + '€']);
});

test('« d\' » devant une voyelle ou un h muet, « de » ailleurs', async () => {
    const { de } = await lib('alpine', 'shop', 'shared.js');
    const words = ['Huile', 'Lait', 'Œufs', 'eau', 'Haricots', 'Yaourt', 'Houmous', 'Huîtres', 'Épinards', 'Hamburger'];
    expect(words.map(de)).toEqual(['d\'Huile', 'de Lait', 'd\'Œufs', 'd\'eau', 'de Haricots', 'de Yaourt', 'de Houmous', 'd\'Huîtres', 'd\'Épinards', 'de Hamburger']);
});

test('confidentialité : aucun bloc de texte de plus de 480 caractères', async ({ page }) => {
    await page.goto('/privacy-policy');
    const long = await page.locator('main p, main li').evaluateAll((all) => all.map((one) => {
        const own = one.cloneNode(true);
        own.querySelectorAll('ul, p').forEach((inner) => inner.remove());
        return own.textContent.replace(/\s+/g, ' ').trim();
    }).filter((text) => text.length > 480).map((text) => text.slice(0, 60)));
    expect(long).toEqual([]);
});
