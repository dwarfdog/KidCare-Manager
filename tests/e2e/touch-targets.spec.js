const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { signIn } = require('./support/typing');
const { check } = require('./support/touch');
const { SPACES } = require('./support/pages');

// Accueil, Banque, Nounou, compte, connexion et menus au telephone (360 x 740): tout ce qui se touche repond sur au
// moins 44 x 44 px et la page ne deborde pas en largeur (assets/styles/app.css). Les Courses:
// courses-touch-targets.spec.js. Un nouvel ecran s'ajoute a SPACES (support/pages.js) ou a LINKED.
const root = path.resolve(__dirname, '../..');

// Ecrans d'un element: [page qui porte le lien, forme du lien].
const LINKED = [
    ['/bank/transactions?range=all', /^\/bank\/transactions\/\w{26}\/edit/],
    ['/bank/accounts', /^\/bank\/accounts\/\w{26}$/],
    ['/bank/accounts', /^\/bank\/accounts\/\w{26}\/edit/],
    ['/bank/loans', /^\/bank\/loans\/\w{26}$/],
    ['/bank/recurring', /^\/bank\/recurring\/\w{26}\/edit/],
    ['/bank/categories', /^\/bank\/categories\/\w{26}\/edit/],
    ['/monthly-payment', /^\/monthly-payment\/show\/\w{26}/],
    ['/nanny?liste=1', /^\/nanny\/\w{26}$/],
    ['/nanny', /^\/nanny\/\w{26}\/edit/],
    ['/nanny', /^\/nanny\/\w{26}\/documents/],
    ['/care-template', /^\/care-template\/\w{26}\/edit/],
];
const openDetails = (page) => page.evaluate(() => document.querySelectorAll('main details').forEach((one) => { one.open = true; }));
const visible = (page, role, name) => page.getByRole(role, { name }).filter({ visible: true }).first();

// Contraste du texte sur son fond, dans les deux themes: 4,5 au moins (WCAG 1.4.3).
const readable = async (note, name) => {
    for (const theme of ['light', 'dark']) {
        const ratio = await note.evaluate((element, name) => {
            document.documentElement.dataset.theme = name;
            const parse = (color) => { const n = color.match(/[\d.]+/g).map(Number); return n.length < 4 ? [...n, 1] : n; };
            const over = (top, under) => [0, 1, 2].map((i) => top[i] * top[3] + under[i] * (1 - top[3]));
            const layers = [];
            let opacity = 1;
            for (let up = element; up; up = up.parentElement) { layers.push(parse(getComputedStyle(up).backgroundColor)); opacity *= getComputedStyle(up).opacity; }
            const ground = layers.slice(0, layers.findIndex((layer) => layer[3] === 1) + 1).reverse().reduce((under, layer) => over(layer, under), [255, 255, 255]);
            const ink = parse(getComputedStyle(element).color);
            const light = (color) => color.map((v) => v / 255).map((v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4)).reduce((sum, v, i) => sum + v * [0.2126, 0.7152, 0.0722][i], 0);
            const [a, b] = [light(over([ink[0], ink[1], ink[2], ink[3] * opacity], ground)), light(ground)];
            return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
        }, theme);
        expect.soft(ratio, name + ', ' + theme).toBeGreaterThanOrEqual(4.5);
    }
};

test.use({ viewport: { width: 360, height: 740 }, hasTouch: true, isMobile: true });
test.beforeAll(() => {
    const result = spawnSync(process.env.PHP_BINARY || 'php', ['tests/Fixtures/prepare_spaces_e2e.php'], { cwd: root, env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error(result.stdout + result.stderr);
});

for (const [space, pages] of Object.entries(SPACES)) {
    test(space + ' : cibles de 44 px, aucun débordement', async ({ page }) => {
        test.setTimeout(120_000);
        await signIn(page, 'e2e-espaces');
        for (const url of pages) {
            const response = await page.goto(url);
            expect.soft(response.status(), url).toBe(200);
            await openDetails(page);
            await check(page, url);
        }
    });
}

test('écrans d\'une opération, d\'un compte, d\'un prêt, d\'une nounou, d\'un paiement', async ({ page }) => {
    test.setTimeout(120_000);
    await signIn(page, 'e2e-espaces');
    for (const [from, form] of LINKED) {
        await page.goto(from);
        const links = await page.locator('main a[href]').evaluateAll((all) => all.map((one) => one.getAttribute('href')));
        const url = links.find((one) => form.test(one));
        expect.soft(url, 'aucun lien ' + form + ' dans ' + from).toBeTruthy();
        if (!url) continue;
        await page.goto(url);
        await openDetails(page);
        await check(page, url);
    }
});

test('retrait d\'un versement dont l\'opération porte une pièce jointe : page de confirmation', async ({ page }, info) => {
    await signIn(page, 'e2e-espaces');
    await page.goto('/monthly-payment');
    const month = await page.locator('main a[href*="/monthly-payment/show/"]').first().getAttribute('href');
    await page.goto(month);
    const form = page.locator('form[action$="/installments"]');
    await form.locator('[name="amount"]').fill('3');
    await form.locator('[name="bank_category"]').selectOption({ label: 'Loisirs' });
    await form.locator('[name="settle"]').uncheck();
    await form.getByRole('button', { name: 'Enregistrer le versement' }).click();
    await page.getByRole('link', { name: 'Opération de banque' }).click();
    const upload = page.locator('form[action$="/attachments"], form[action*="attachment"]').filter({ has: page.locator('input[type="file"]') });
    await upload.locator('input[type="file"]').setInputFiles({ name: 'releve_compte_courant_2026_12_22_operations_completes.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\n%%EOF\n') });
    await Promise.all([page.waitForNavigation(), upload.evaluate((one) => one.requestSubmit())]);
    await page.goto(month);
    await page.getByRole('link', { name: /Retirer le versement/ }).click();
    await expect(page.locator('main')).toContainText('« releve_compte_courant_2026_12_22_operations_completes.pdf »');
    await expect(page.locator('main')).toContainText('Cette suppression ne peut pas être annulée.');
    await check(page, 'retrait d\'un versement');
    await page.screenshot({ path: info.outputPath('retrait.png'), fullPage: true });

    // Operation verifiee: la meme page donne le motif du refus et mene a l'operation.
    const removal = page.url();
    const pill = page.locator('main form[action$="/verification"] button');
    await page.goto(month);
    await page.getByRole('link', { name: 'Opération de banque' }).click();
    if (!await pill.evaluate((one) => one.classList.contains('is-verified'))) {
        await pill.click();
        await page.getByRole('button', { name: 'Marquer vérifiée', exact: true }).click();
        await expect(pill).toHaveClass(/is-verified/);
    }
    await page.goto(removal);
    await expect(page.locator('main')).toContainText('retirez d\'abord la vérification');
    await expect(page.locator('main form[action$="/delete"]')).toHaveCount(0);
    await check(page, 'refus du retrait d\'un versement');
    await page.screenshot({ path: info.outputPath('refus.png'), fullPage: true });
    await page.getByRole('link', { name: 'Ouvrir l\'opération' }).click();
    await pill.click();
    await page.getByRole('button', { name: 'Retirer la vérification', exact: true }).click();
    await expect(pill).not.toHaveClass(/is-verified/);
    await page.goto(removal);
    await page.getByRole('button', { name: 'Supprimer le versement et son opération' }).click();
    await expect(page.locator('main')).toContainText('Aucun versement pour l\'instant.');
});

// L'historique cite le nom d'un fichier ou une reference sans espace: il se coupe au lieu d'elargir la page.
test('modification d\'une opération : un mot long de l\'historique ne fait pas déborder la page', async ({ page }) => {
    await signIn(page, 'e2e-espaces');
    await page.goto('/bank/transactions?range=all');
    await page.goto(await page.locator('main a[href*="/edit"]').first().getAttribute('href'));
    await page.evaluate(() => {
        const list = [...document.querySelectorAll('details')].find((one) => one.querySelector('summary').textContent.includes('Historique'));
        list.open = true;
        list.querySelector('li span').textContent = 'Import releve_compte_courant_2026_12_22_operations.csv';
    });
    expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
});

test('menus, recherche rapide et volets ouverts d\'un geste', async ({ page }) => {
    test.setTimeout(90_000);
    await signIn(page, 'e2e-espaces');
    await page.goto('/bank');
    await page.locator('[aria-controls="app-menu-sheet"]').click();
    await check(page, 'menu');
    await page.keyboard.press('Escape');
    for (const name of [/^Nouveau/, /^Menu personnel/]) {
        await visible(page, 'button', name).click();
        await check(page, String(name), 'header .app-popover:not([style*="none"])');
        await page.keyboard.press('Escape');
    }
    await visible(page, 'button', /^Rechercher/).click();
    await check(page, 'recherche rapide');
    await page.keyboard.type('compte');
    await check(page, 'recherche rapide, résultats');
    for (const [url, name] of [['/bank/transactions', /^Filtres/], ['/bank/transactions', /Exporter/], ['/bank/transactions/new', /Plus d'options/], ['/care/planning', /Nouvelle garde/]]) {
        await page.goto(url);
        await visible(page, 'button', name).click();
        await check(page, url + ' ' + name);
    }
});

test('connexion et seconde étape', async ({ page }) => {
    await page.goto('/login');
    await check(page, 'connexion');
    await page.getByLabel('Identifiant').fill('e2e-double');
    await page.getByLabel('Mot de passe').fill('e2e-password');
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).toHaveURL(/\/2fa$/);
    await check(page, 'seconde étape');
});

// Ces liens s'ouvrent quand le reseau est la: leur mention se lit, elle n'est pas grisee.
test('hors ligne : « pas encore gardée » se lit, en clair et en sombre', async ({ page }) => {
    await signIn(page, 'e2e-espaces');
    await page.goto('/offline');
    const note = page.locator('[data-note]').filter({ hasText: 'pas encore gardée' }).first();
    await expect(note).toBeVisible();
    await readable(note, 'pas encore gardée');
});

test.describe('sur ordinateur', () => {
    test.use({ viewport: { width: 1280, height: 900 }, hasTouch: false, isMobile: false });

    test('signes « / » et « — », opération mise en évidence, résultat sélectionné : se lisent en clair et en sombre', async ({ page }) => {
        await signIn(page, 'e2e-espaces');
        const still = () => page.addStyleTag({ content: '*, *::before, *::after { transition: none !important; animation: none !important; }' });

        await page.goto('/bank');
        await still();
        await readable(page.locator('main td span').filter({ hasText: /^\/$/, visible: true }).first(), '« / »');
        await page.keyboard.press('Control+k');
        const hint = page.locator('.palette-option.is-active span').nth(1);
        await expect(hint).toBeVisible();
        await readable(hint, 'recherche rapide, ligne sélectionnée');

        await page.goto('/bank/anticipated-charges');
        await still();
        await readable(page.locator('main td span').filter({ hasText: /^—$/, visible: true }).first(), '« — »');

        await page.goto('/bank/accounts');
        const links = await page.locator('main a[href]').evaluateAll((all) => all.map((one) => one.getAttribute('href')));
        await page.goto(links.find((one) => /^\/bank\/accounts\/\w{26}$/.test(one)));
        await still();
        // L'ecran retire la mise en evidence au bout de 4 s: posee ici a la main, elle tient le temps de la mesure.
        const row = page.locator('.bank-transaction-row').filter({ hasText: 'Loisirs' }).first();
        await row.evaluate((element) => element.classList.add('is-focused'));
        await readable(row.locator('span').filter({ hasText: 'Loisirs' }).first(), 'catégorie, ligne mise en évidence');
        await readable(row.locator('div').first(), 'date, ligne mise en évidence');
    });
});
