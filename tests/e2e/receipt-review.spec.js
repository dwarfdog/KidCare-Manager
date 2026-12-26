const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { typeWatched, signIn } = require('./support/typing');

// Relecture d'un ticket de 60 lignes sur un catalogue de plus de 500 articles, dans un vrai navigateur: le choix de
// l'article est une fenetre de recherche commune a toutes les lignes (clavier, souris, doigt); le champ garde le focus
// pendant la frappe; « ce prix correspond plutôt à… » change l'article d'un clic; un nouvel article se cree depuis la
// fenetre; sur un ticket confirme, le meme choix enregistre tout de suite. Compte a part
// (tests/Fixtures/prepare_review_e2e.php). Captures dans REVIEW_OUTPUT (sinon dans les resultats de Playwright).
const root = path.resolve(__dirname, '../..');
const ACCOUNT = 'e2e-relecture';
const phone = { width: 360, height: 740 };
const desktop = { width: 1920, height: 1080 };
let receipts = { pending: '', confirmed: '' };

const output = (info, name) => {
    const directory = process.env.REVIEW_OUTPUT;
    if (!directory) return info.outputPath(name);
    fs.mkdirSync(directory, { recursive: true });
    return path.join(directory, name);
};

test.describe.configure({ mode: 'serial' });

test.beforeAll(() => {
    const result = spawnSync(process.env.PHP_BINARY || 'php', ['tests/Fixtures/prepare_review_e2e.php'], { cwd: root, env: process.env, encoding: 'utf8' });
    if (result.error || result.status !== 0) throw new Error(result.error ? result.error.message : result.stdout + result.stderr);
    receipts = JSON.parse(result.stdout.slice(result.stdout.lastIndexOf('{')));
});

const openReview = async (page, size) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.setViewportSize(size);
    await signIn(page, ACCOUNT);
    await page.goto('/courses/receipts/' + receipts.pending + '/review');
    await expect(page.locator('[data-review-row]')).toHaveCount(60);
    return errors;
};
const row = (page, index) => page.locator('[data-review-row]').nth(index);
const dialog = (page) => page.getByRole('dialog', { name: 'Quel article pour cette ligne ?' });
const search = (page) => page.getByRole('combobox', { name: 'Chercher dans le catalogue' });
const noSideScroll = (page) => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth);

// L'ecran affiche, en theme clair puis sombre.
const shots = async (page, info, name) => {
    for (const theme of ['', '-sombre']) {
        if (theme) await page.evaluate(() => { document.documentElement.dataset.theme = 'dark'; });
        await page.waitForTimeout(350);
        await page.screenshot({ path: output(info, name + theme + '.png'), animations: 'disabled' });
    }
    await page.evaluate(() => { delete document.documentElement.dataset.theme; });
    await page.waitForTimeout(350);
};

for (const [name, size] of Object.entries({ phone, desktop })) {
    test(name + ': an archived article is refused, and its line asks for another one', async ({ page }) => {
        const errors = await openReview(page, size);
        // Le choix d'une page ouverte avant l'archivage: la fenetre de choix ne propose plus cet article.
        // Une ligne sans autre raison d'etre a traiter: seul l'article archive la fait compter.
        const index = await page.locator('[data-review-row]').evaluateAll((rows) => rows.findIndex((one) => !one.hasAttribute('data-review-todo') && one.querySelector('[data-article-input]')?.value));
        expect(index).toBeGreaterThanOrEqual(0);
        await row(page, index).locator('[data-article-input]').evaluate((input, id) => { input.value = id; }, receipts.archived);
        await Promise.all([page.waitForNavigation(), page.locator('form[data-controller~="course-receipt-review"]').evaluate((form) => form.submit())]);
        await expect(page.locator('#review-refusal')).toContainText('est archivé. Choisissez un autre article');
        const refused = row(page, index);
        await expect(refused).toHaveAttribute('data-review-todo', /.*/);
        await expect(refused).toContainText('est archivé : choisissez un autre article');
        // Le compteur, recalcule par la page, la compte comme le serveur.
        const todo = await page.locator('[data-course-receipt-review-target="rows"] > [data-review-row][data-review-todo]').count();
        await expect(page.locator('[data-review-totals] [data-course-receipt-review-target="todo"]')).toContainText(todo + ' lignes à traiter');
        expect(await noSideScroll(page)).toBe(true);
        expect(errors).toEqual([]);
    });

    test(name + ': recognised lines are folded to one row in receipt order; the counter leads to the next line to handle', async ({ page }, info) => {
        const errors = await openReview(page, size);
        const rows = page.locator('[data-course-receipt-review-target="rows"] > [data-review-row]');
        const todo = page.locator('[data-course-receipt-review-target="rows"] > [data-review-row][data-review-todo]');
        const folded = page.locator('[data-course-receipt-review-target="rows"] > [data-review-row][data-review-folded]');
        const intro = page.locator('[data-course-receipt-review-target="intro"]');
        const counter = page.locator('[data-review-totals] [data-course-receipt-review-target="todo"]');
        // Les quatre cas a examiner (article a verifier, prix d'un pack, libelle inconnu, libelle proche) sont ouverts;
        // les 56 autres repliees.
        await expect(todo).toHaveCount(4);
        await expect(folded).toHaveCount(56);
        await expect(intro).toHaveText('60 lignes, dans l\'ordre du ticket : 4 à traiter, 56 repliées.');
        await expect(counter).toContainText('4 lignes à traiter');
        expect(await rows.evaluateAll((all) => all.map((row, index) => (row.hasAttribute('data-review-todo') ? index : null)).filter((index) => index !== null))).toEqual([1, 2, 3, 4]);
        // Une ligne repliee: une rangee (libelle → article, quantite, paye, « Modifier »), ses champs caches mais
        // toujours dans le formulaire.
        const first = row(page, 0);
        await expect(first.locator('[data-review-summary]')).toContainText('KLC.Tomaten passiert');
        await expect(first.locator('[data-review-summary-article]')).toHaveText('Purée de tomates — K-Classic · 500 g');
        await expect(first.locator('[data-review-summary-quantity]')).toHaveText('Quantité : 1');
        await expect(first.locator('[data-review-summary-paid]')).toHaveText('Payé : 0,69 €');
        await expect(first.locator('select[name$="[category]"]')).toBeHidden();
        await expect(first.locator('input[name$="[rawLabel]"]')).toHaveValue('KLC.Tomaten passiert');
        const height = (await first.boundingBox()).height;
        expect(height).toBeLessThanOrEqual(name === 'phone' ? 120 : 64);
        const pageHeight = await page.evaluate(() => document.scrollingElement.scrollHeight);
        info.annotations.push({ type: 'hauteur', description: name + ' : ligne repliee ' + Math.round(height) + ' px, page de 60 lignes ' + pageHeight + ' px' });
        expect(await noSideScroll(page)).toBe(true);
        // « Mal lu ? »: ce qui relance une lecture tient en une ligne repliee, au-dessus des lignes du ticket.
        const misread = page.locator('details[data-review-misread]');
        await expect(misread.locator('summary')).toHaveText('Mal lu ? Régler la lecture de cette enseigne.');
        await expect(misread.getByRole('link', { name: 'Régler la lecture de cette enseigne' })).toBeHidden();
        info.annotations.push({ type: 'premiere ligne', description: name + ' : la premiere ligne du ticket commence a ' + Math.round((await first.boundingBox()).y) + ' px du haut de la page' });
        await shots(page, info, 'relecture-repliee-' + name);
        await misread.locator('summary').click();
        const format = misread.getByRole('link', { name: 'Régler la lecture de cette enseigne' });
        await expect(format).toBeVisible();
        if (name === 'phone') {
            expect((await misread.locator('summary').boundingBox()).height).toBeGreaterThanOrEqual(44);
            expect((await format.boundingBox()).height).toBeGreaterThanOrEqual(44);
        }
        expect(await noSideScroll(page)).toBe(true);
        await shots(page, info, 'relecture-mal-lu-' + name);
        await misread.locator('summary').click();
        if (name === 'phone') {
            // Au doigt: 44 px pour « Modifier », le compteur et « Ligne vérifiée ».
            for (const button of [first.getByRole('button', { name: /Modifier la ligne/ }), counter, row(page, 1).getByRole('button', { name: 'Ligne vérifiée : replier' }), page.locator('[data-course-receipt-review-target="all"]')]) {
                expect((await button.boundingBox()).height).toBeGreaterThanOrEqual(44);
            }
            // Le compteur est pose au-dessus de la barre du total, sans la grossir.
            const bar = await page.locator('[data-review-totals]').boundingBox();
            const pill = await counter.boundingBox();
            expect(bar.height).toBeLessThanOrEqual(72);
            expect(pill.y + pill.height).toBeLessThanOrEqual(bar.y);
            expect(pill.x).toBeGreaterThanOrEqual(0);
        }

        // Le compteur mene a la ligne a traiter suivante, dans l'ordre du ticket, puis revient a la premiere.
        const shown = async (index) => {
            await expect(row(page, index)).toBeFocused();
            await expect(row(page, index)).toBeInViewport();
        };
        await counter.click();
        await shown(1);
        await counter.click();
        await shown(2);
        await counter.click();
        await counter.click();
        await shown(4);
        await counter.click();
        await shown(1);

        // « Article à vérifier » demande une confirmation explicite: corriger un champ ne la leve pas; « Ligne
        // vérifiée : replier » si.
        await row(page, 1).locator('input[name$="[quantity]"]').fill('2');
        await row(page, 1).locator('select[name$="[category]"]').selectOption({ index: 2 });
        await expect(row(page, 1).locator('[data-review-todo-note]')).toHaveText('À traiter : article à vérifier');
        await expect(counter).toContainText('4 lignes à traiter');
        await row(page, 1).getByRole('button', { name: 'Ligne vérifiée : replier' }).click();
        await expect(row(page, 1).locator('[data-review-summary-article]')).toHaveText('Amandes en poudre — K-Classic · 200 g');
        await expect(row(page, 1).locator('input[data-review-open]')).toHaveValue('0');
        await expect(counter).toContainText('3 lignes à traiter');
        await expect(intro).toHaveText('60 lignes, dans l\'ordre du ticket : 3 à traiter, 57 repliées.');
        await expect(row(page, 1).getByRole('button', { name: /Modifier la ligne/ })).toBeFocused();

        // « Modifier » ouvre une ligne reconnue sans la compter; corrigee puis repliee, sa rangee dit les nouvelles
        // valeurs.
        await first.getByRole('button', { name: /Modifier la ligne/ }).click();
        await expect(first.locator('select[name$="[category]"]')).toBeVisible();
        await expect(first.locator('input[data-review-open]')).toHaveValue('1');
        await expect(counter).toContainText('3 lignes à traiter');
        await first.locator('input[name$="[quantity]"]').fill('2');
        await first.locator('[data-review-amount]').fill('1.38');
        await first.locator('[data-review-discount]').fill('0.20');
        // Un montant vide: la ligne ne se replie pas, le navigateur montre le champ.
        await first.locator('[data-review-amount]').fill('');
        await first.getByRole('button', { name: 'Replier la ligne' }).click();
        await expect(first.locator('select[name$="[category]"]')).toBeVisible();
        await first.locator('[data-review-amount]').fill('1.38');
        await first.getByRole('button', { name: 'Replier la ligne' }).click();
        await expect(first.locator('select[name$="[category]"]')).toBeHidden();
        await expect(first.locator('[data-review-summary-quantity]')).toHaveText('Quantité : 2');
        await expect(first.locator('[data-review-summary-paid]')).toHaveText(/^Payé : 1,18\s€$/);

        // Un champ d'une ligne repliee que le navigateur refuserait: « Confirmer » ouvre la ligne, qui devient a
        // traiter et dit pourquoi.
        await row(page, 6).evaluate((element) => { element.querySelector('[data-review-amount]').value = ''; });
        await page.locator('[data-review-totals]').getByRole('button', { name: 'Confirmer le ticket' }).click();
        await expect(row(page, 6).locator('[data-review-amount]')).toBeVisible();
        await expect(row(page, 6)).toHaveAttribute('data-review-todo', '');
        await expect(row(page, 6).locator('[data-review-todo-note]')).toHaveText('À traiter : montant à saisir');
        await expect(page).toHaveURL(/\/review$/);
        await expect(counter).toContainText('4 lignes à traiter');

        // Le montant saisi, la ligne est complete: elle quitte le compte d'elle-meme, et reste ouverte tant que le
        // focus y est.
        await row(page, 6).locator('[data-review-amount]').fill('1.00');
        await expect(counter).toContainText('3 lignes à traiter');
        await expect(todo).toHaveCount(3);
        await expect(row(page, 6).locator('[data-review-todo-note]')).toBeHidden();
        await expect(row(page, 6).getByRole('button', { name: 'Replier la ligne' })).toBeVisible();
        // Passage a une autre ligne: elle se replie, et l'element touche reste a la meme hauteur d'ecran.
        const next = row(page, 7).getByRole('button', { name: /Modifier la ligne/ });
        await next.scrollIntoViewIfNeeded();
        const place = async () => (await row(page, 7).boundingBox()).y;
        const before = await place();
        await next.click();
        await expect(row(page, 6).locator('[data-review-amount]')).toBeHidden();
        await expect(row(page, 6).locator('[data-review-summary-paid]')).toHaveText(/^Payé : 1,00\s€$/);
        await expect(row(page, 6).locator('input[data-review-open]')).toHaveValue('0');
        await expect(row(page, 7).locator('select[name$="[category]"]')).toBeVisible();
        expect(Math.abs((await place()) - before)).toBeLessThanOrEqual(2);
        await expect(intro).toHaveText('60 lignes, dans l\'ordre du ticket : 3 à traiter, 56 repliées.');

        // Choisir l'article que la mention propose leve « le prix correspond plutôt à un autre article » et « prix
        // inhabituel ».
        const water = row(page, 2);
        await expect(water.locator('[data-review-todo-note]')).toHaveText('À traiter : le prix correspond plutôt à un autre article · prix inhabituel');
        await water.locator('[data-article-pack]').getByRole('button', { name: 'Choisir « Saint-Yorre · pack · 6 × 1,15 l »' }).click();
        await expect(water.locator('[data-article-pack]')).toHaveCount(0);
        await expect(counter).toContainText('2 lignes à traiter');
        await expect(water.locator('[data-review-todo-note]')).toBeHidden();
        // « Pas d'article du catalogue »: une autre nature (consigne) la leve; revenue a « Article », la raison
        // revient.
        const unknown = row(page, 3);
        await unknown.locator('[data-review-kind]').selectOption('deposit');
        await expect(counter).toContainText('1 ligne à traiter');
        await expect(water.locator('[data-review-amount]')).toBeHidden();
        await expect(water.locator('[data-review-summary-article]')).toHaveText('Eau gazeuse — Saint-Yorre · pack · 6 × 1,15 l');
        await unknown.locator('[data-review-kind]').selectOption('product');
        await expect(counter).toContainText('2 lignes à traiter');
        await expect(unknown.locator('[data-review-todo-note]')).toHaveText('À traiter : pas d\'article du catalogue');
        await expect(unknown.getByRole('button', { name: 'Ligne vérifiée : replier' })).toBeVisible();
        // Un article du catalogue choisi (ici celui propose sous la ligne): la ligne quitte le compte.
        const pasta = row(page, 4);
        await pasta.locator('[data-article-suggestions]').getByRole('button', { name: /^Choisir/ }).click();
        await expect(pasta.locator('[data-article-type]')).toHaveText('Coquillettes');
        await expect(counter).toContainText('1 ligne à traiter');
        await expect(todo).toHaveCount(1);
        await expect(pasta.locator('[data-review-amount]')).toBeVisible();

        // « Tout déplier » montre chaque ligne en entier; le meme bouton replie ensuite celles qui n'ont rien a
        // traiter.
        const all = page.locator('[data-course-receipt-review-target="all"]');
        await all.click();
        await expect(folded).toHaveCount(0);
        await expect(all).toHaveText('Replier les lignes sans rien à traiter');
        await expect(counter).toContainText('1 ligne à traiter');
        await all.click();
        await expect(folded).toHaveCount(59);
        await expect(todo).toHaveCount(1);
        expect(await noSideScroll(page)).toBe(true);
        expect(errors).toEqual([]);
    });
}

test('desktop: the picker lists the best candidates, searches 500 articles while typing, and the keyboard picks', async ({ page }, info) => {
    const errors = await openReview(page, desktop);
    // Une seule fenetre et aucune liste deroulante d'articles pour 60 lignes.
    await expect(page.locator('select[name$="[product]"]')).toHaveCount(0);
    await expect(page.locator('[data-course-article-picker-target="dialog"]')).toHaveCount(1);

    // La ligne « à vérifier »: l'article preselectionne, sa raison, et le suivi de prix qu'elle nourrit.
    const almond = row(page, 1);
    await expect(almond.locator('[data-article-type]')).toHaveText('Amandes en poudre');
    await expect(almond.locator('[data-article-trust]')).toContainText('À vérifier : même libellé déjà vu chez Kaufland Rastatt.');
    await page.screenshot({ path: output(info, 'relecture-ordinateur.png') });

    // Le libelle inconnu: la fenetre s'ouvre sur la recherche, le curseur dans le champ.
    const unknown = row(page, 3);
    await unknown.getByRole('button', { name: /Choisir l'article/ }).click();
    await expect(dialog(page)).toBeVisible();
    await expect(dialog(page)).toContainText('Libellé du ticket : « Bio Dinkel Vollkornbrot » · 2,49 €');
    await expect(search(page)).toBeFocused();
    await expect(dialog(page)).toContainText(/Tapez pour chercher parmi les 526 articles du catalogue/);

    // Frappe surveillee, touche par touche: le champ garde le focus, son curseur et chaque lettre.
    const started = Date.now();
    await typeWatched(page, search(page), 'saint yore', { settle: 300 });
    const options = dialog(page).getByRole('option');
    await expect(options.first()).toContainText('Eau gazeuse');
    info.annotations.push({ type: 'frappe', description: '10 touches et la liste a jour en ' + (Date.now() - started) + ' ms (dont 300 ms d\'attente) sur 526 articles' });
    // Une faute de frappe (« yore ») retrouve quand meme la marque; chaque proposition dit le type, l'article,
    // l'enseigne et son dernier prix, puis les libelles des tickets.
    const bottle = options.filter({ hasText: 'Saint-Yorre · bouteille · 1,15 l' });
    await expect(bottle).toContainText('Eau gazeuse');
    await expect(bottle).toContainText(/Acheté chez Kaufland 0,54\s€ \/ pièce \(le \d{2}\/\d{2}\/\d{4}\)/);
    await expect(bottle).toContainText('Sur les tickets : « ST YORRE EAU GAZEU.. »');
    await page.screenshot({ path: output(info, 'choix-ordinateur.png') });

    // La recherche lit aussi les libelles des tickets et le nom allemand.
    await search(page).fill('');
    await typeWatched(page, search(page), 'mandeln', { settle: 300 });
    await expect(options.first()).toContainText('Amandes en poudre');
    await search(page).fill('');
    await typeWatched(page, search(page), 'coquilette', { settle: 300 });
    await expect(options.first()).toContainText('Coquillettes');
    await expect(options.first()).toHaveAttribute('aria-selected', 'true');

    // Au clavier: les fleches parcourent, Entree choisit; la fenetre se ferme et la ligne dit son nouvel article.
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('ArrowUp');
    await expect(search(page)).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(dialog(page)).toBeHidden();
    await expect(unknown.locator('[data-article-type]')).toHaveText('Coquillettes');
    await expect(unknown.locator('[data-article-name]')).toHaveText('Combino · 500 g');
    await expect(unknown.locator('[data-article-tracking]')).toContainText('4,98 € / kg');
    await expect(unknown.locator('input[name$="[product]"]')).not.toHaveValue('');
    await expect(unknown.locator('input[name$="[newProductName]"]')).toHaveValue('');
    // Le focus revient sur le bouton de la ligne.
    await expect(unknown.getByRole('button', { name: /Changer l'article/ })).toBeFocused();

    // Echap ferme sans rien changer.
    await almond.getByRole('button', { name: /Changer l'article/ }).click();
    await expect(dialog(page)).toContainText('Meilleurs candidats pour cette ligne');
    await expect(dialog(page).getByRole('option').first()).toContainText('À vérifier : même libellé déjà vu chez Kaufland Rastatt');
    await page.keyboard.press('Escape');
    await expect(dialog(page)).toBeHidden();
    await expect(almond.locator('[data-article-trust]')).toBeVisible();
    expect(errors).toEqual([]);
});

test('desktop: « ce prix correspond plutôt à… » switches to the pack in one click, never by itself', async ({ page }) => {
    const errors = await openReview(page, desktop);
    const water = row(page, 2);
    await expect(water.locator('[data-article-name]')).toHaveText('Saint-Yorre · bouteille · 1,15 l');
    await expect(water.locator('[data-article-tracking]')).toContainText('2,82 € / l');
    const hint = water.locator('[data-article-pack]');
    await expect(hint).toContainText('3,24 € : ce prix correspond plutôt à « Saint-Yorre · pack · 6 × 1,15 l » (dernier prix 3,19 €) qu\'à « Saint-Yorre · bouteille · 1,15 l » (0,54 €).');
    await hint.getByRole('button', { name: 'Choisir « Saint-Yorre · pack · 6 × 1,15 l »' }).click();
    await expect(water.locator('[data-article-name]')).toHaveText('Saint-Yorre · pack · 6 × 1,15 l');
    // Le suivi de prix est recalcule avec le prix de la ligne et le contenu du pack; la mention disparait.
    await expect(water.locator('[data-article-tracking]')).toHaveText('Suivi du prix de : Saint-Yorre · pack · 6 × 1,15 l — 0,47 € / l');
    await expect(water.locator('[data-article-pack]')).toHaveCount(0);
    await expect(water.locator('[data-article-trust]')).toHaveCount(0);

    // Un prix corrige sur la ligne refait le calcul; revenu au prix d'une bouteille, le serveur le redit.
    // (le releve des prix retient le prix unitaire de la ligne quand il est renseigne: les deux champs sont corriges).
    await water.locator('[data-review-unit-price]').fill('0.55');
    await water.locator('[data-review-amount]').fill('0.55');
    await water.locator('[data-review-amount]').dispatchEvent('change');
    await expect(water.locator('[data-article-tracking]')).toContainText('0,080 € / l');
    await expect(water.locator('[data-article-pack]')).toContainText('ce prix correspond plutôt à « Saint-Yorre · bouteille · 1,15 l »');
    expect(errors).toEqual([]);
});

test('desktop: a content typed on a line goes with the price check of that line', async ({ page }) => {
    const errors = await openReview(page, desktop);
    const water = row(page, 2);
    if (await water.getAttribute('data-review-folded') !== null) await water.locator('[data-review-summary] button').click();
    await water.getByText('Poids, volume ou nombre de pièces de cet achat').click();
    await water.locator('select[name$="[contentUnit]"]').selectOption('l');
    const asked = page.waitForRequest((request) => request.url().includes('/price-check?') && request.url().includes('contentQuantity=6%2C9'));
    await water.locator('input[name$="[contentQuantity]"]').fill('6,9');
    await water.locator('input[name$="[contentQuantity]"]').blur();
    expect(new URL((await asked).url()).searchParams.get('contentUnit')).toBe('l');
    expect(errors).toEqual([]);
});

test('phone: typing keeps the focus, nothing scrolls sideways, and a new article is created under an existing type', async ({ page }, info) => {
    const errors = await openReview(page, phone);
    expect(await noSideScroll(page)).toBe(true);
    const unknown = row(page, 3);
    const open = unknown.getByRole('button', { name: /Choisir l'article/ });
    expect((await open.boundingBox()).height).toBeGreaterThanOrEqual(44);
    await open.click();
    await expect(dialog(page)).toBeVisible();
    await typeWatched(page, search(page), 'yaourt nature', { settle: 300 });
    const options = dialog(page).getByRole('option');
    await expect(options.first()).toContainText('Yaourt nature');
    expect((await options.first().boundingBox()).height).toBeGreaterThanOrEqual(44);
    expect(await noSideScroll(page)).toBe(true);
    await page.screenshot({ path: output(info, 'choix-telephone.png') });

    // Rien ne convient: un nouvel article, sous un type existant trouve par la meme recherche.
    const create = dialog(page).getByRole('button', { name: 'Créer un nouvel article pour cette ligne' });
    await create.scrollIntoViewIfNeeded();
    expect((await create.boundingBox()).height).toBeGreaterThanOrEqual(44);
    await create.click();
    const type = dialog(page).getByRole('combobox', { name: /Type de produit/ });
    await expect(type).toBeFocused();
    await typeWatched(page, type, 'eau gaz', { settle: 200 });
    const found = dialog(page).getByRole('listbox', { name: 'Types de produit existants' }).getByRole('option');
    await expect(found.first()).toContainText('Eau gazeuse');
    await found.first().click();
    await expect(type).toHaveValue('Eau gazeuse');
    await expect(dialog(page)).toContainText('Type existant : « Eau gazeuse »');
    // Marque, precision, contenu: saisis a la main, jamais pre-remplis.
    const brand = dialog(page).getByRole('textbox', { name: 'Marque' });
    await expect(brand).toHaveValue('');
    await brand.fill('K-Bio');
    await dialog(page).getByLabel(/Précision/).fill('épeautre');
    await expect(dialog(page).getByLabel('Contenu d\'une unité de ce nouvel article')).toHaveValue('');
    await dialog(page).getByLabel('Contenu d\'une unité de ce nouvel article').fill('500');
    await page.screenshot({ path: output(info, 'nouvel-article-telephone.png') });
    await dialog(page).getByRole('button', { name: 'Créer cet article pour la ligne' }).click();
    await expect(dialog(page)).toBeHidden();
    await expect(unknown.locator('[data-article-type]')).toHaveText('Eau gazeuse');
    await expect(unknown.locator('[data-article-name]')).toHaveText('Nouvel article : K-Bio · épeautre · 500 g');
    // Ce que le formulaire enverra pour cette ligne.
    const sent = await unknown.evaluate((element) => Object.fromEntries([...element.querySelectorAll('input[type="hidden"][name*="[new"], input[type="hidden"][name$="[product]"]')].map((input) => [input.name.replace(/^lines\[\d+\]/, ''), input.value])));
    expect(sent).toMatchObject({ '[product]': '', '[newProductName]': 'Bio Dinkel Vollkornbrot', '[newCreate]': '1', '[newTypeLabel]': 'Eau gazeuse', '[newBrand]': 'K-Bio', '[newPrecision]': 'épeautre', '[newEach]': '500', '[newContentUnit]': 'g' });
    expect(sent['[newType]']).toMatch(/^[0-9A-Z]{26}$/);
    // Le nouvel article suit le libelle s'il est corrige ensuite.
    await unknown.locator('input[name$="[rawLabel]"]').fill('Bio Dinkel Vollkornbrot 500g');
    await expect(unknown.locator('input[name$="[newProductName]"]')).toHaveValue('Bio Dinkel Vollkornbrot 500g');
    expect(await noSideScroll(page)).toBe(true);
    expect(errors).toEqual([]);
});

test('phone: a line recognised for sure loads its candidates when its picker opens; a proposal is taken with « Reprendre »', async ({ page }) => {
    const errors = await openReview(page, phone);
    const water = row(page, 2);
    await water.getByRole('button', { name: /Changer l'article/ }).click();
    const options = dialog(page).getByRole('option');
    await expect(options.first()).toContainText('Reconnu : même libellé déjà associé à cet article dans ce magasin');
    await expect(options.first()).toContainText('article actuel de la ligne');
    await expect(options.filter({ hasText: 'Saint-Yorre · pack · 6 × 1,15 l' })).toContainText('Proposé : libellé proche de « ST YORRE 6X1,15L »');
    // Nouvel article: le type et la marque de l'article le plus proche sont proposes a cote, pas dans les champs.
    await dialog(page).getByRole('button', { name: 'Créer un nouvel article pour cette ligne' }).click();
    await expect(dialog(page)).toContainText('Un article du catalogue porte déjà ce libellé : « Eau gazeuse — Saint-Yorre · bouteille · 1,15 l ».');
    const type = dialog(page).getByRole('combobox', { name: /Type de produit/ });
    await expect(type).toHaveValue('');
    await expect(dialog(page).getByRole('textbox', { name: 'Marque' })).toHaveValue('');
    const take = dialog(page).getByRole('button', { name: 'Reprendre la proposition : type « Eau gazeuse »' });
    expect((await take.boundingBox()).height).toBeGreaterThanOrEqual(44);
    await take.click();
    await expect(type).toHaveValue('Eau gazeuse');
    await dialog(page).getByRole('button', { name: 'Reprendre la proposition : marque « Saint-Yorre »' }).click();
    await expect(dialog(page).getByRole('textbox', { name: 'Marque' })).toHaveValue('Saint-Yorre');
    // Echap revient a la recherche, puis ferme: la ligne n'a pas change.
    await page.keyboard.press('Escape');
    await expect(search(page)).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(dialog(page)).toBeHidden();
    await expect(water.locator('[data-article-name]')).toHaveText('Saint-Yorre · bouteille · 1,15 l');
    expect(errors).toEqual([]);
});

test('phone: the totals bar leaves the screen to the lines, and what Claude proposed for an unknown line is taken with « Reprendre »', async ({ page }, info) => {
    const errors = await openReview(page, phone);
    // La barre des totaux: une ligne (l'ecart, « Détails », confirmer) au-dessus de la barre du bas, pas la moitie de
    // l'ecran.
    const bar = page.locator('[data-review-totals]');
    const toggle = bar.getByRole('button', { name: /Détails du total du ticket/ });
    await expect(bar.locator('[data-course-receipt-review-target="gap"]')).toHaveText('Aucun');
    await page.screenshot({ path: output(info, 'relecture-telephone-barre-reduite.png') });
    let box = await bar.boundingBox();
    expect(box.height).toBeLessThanOrEqual(72);
    expect(box.y + box.height).toBeLessThanOrEqual(phone.height);
    expect((await toggle.boundingBox()).height).toBeGreaterThanOrEqual(44);
    expect((await bar.getByRole('button', { name: 'Confirmer le ticket' }).boundingBox()).height).toBeGreaterThanOrEqual(44);
    await expect(bar.getByLabel('Total à payer du ticket (€)')).toBeHidden();
    info.annotations.push({ type: 'barre', description: 'barre des totaux reduite: ' + Math.round(box.height) + ' px de haut sur un ecran de ' + phone.height + ' px' });
    // Un appui deplie le total a payer, la somme des lignes et les explications; un autre les replie.
    await toggle.click();
    await expect(bar.getByLabel('Total à payer du ticket (€)')).toBeVisible();
    await expect(bar).toContainText('Somme payée des lignes (remises déduites)');
    await expect(bar).toContainText('Total lu sur le ticket');
    await page.screenshot({ path: output(info, 'relecture-telephone-barre-depliee.png') });
    // Un ecart se voit dans la barre reduite, en rouge.
    await bar.getByLabel('Total à payer du ticket (€)').fill('1');
    await bar.getByRole('button', { name: /Réduire du total du ticket/ }).click();
    await expect(bar.getByLabel('Total à payer du ticket (€)')).toBeHidden();
    await expect(bar.locator('[data-course-receipt-review-target="gap"]')).toHaveClass(/text-rose-700/);
    box = await bar.boundingBox();
    expect(box.height).toBeLessThanOrEqual(96);
    // Total vide et barre repliee: « Confirmer » deplie la barre sur le champ a remplir au lieu de ne rien faire.
    await toggle.click();
    await bar.getByLabel('Total à payer du ticket (€)').fill('');
    await bar.getByRole('button', { name: /Réduire du total du ticket/ }).click();
    await expect(bar.locator('[data-course-receipt-review-target="gap"]')).toHaveText('Total à payer non saisi');
    await bar.getByRole('button', { name: 'Confirmer le ticket' }).click();
    await expect(bar.getByLabel('Total à payer du ticket (€)')).toBeVisible();
    await expect(page).toHaveURL(/\/review$/);
    await bar.getByLabel('Total à payer du ticket (€)').fill('1');
    await bar.getByRole('button', { name: /Réduire du total du ticket/ }).click();
    expect(await noSideScroll(page)).toBe(true);

    // La ligne inconnue: la proposition de Claude est ecrite dessous, rien n'est pose dans la ligne.
    const unknown = row(page, 3);
    const hint = unknown.locator('[data-article-hint]');
    await expect(hint).toContainText('Proposé par Claude d\'après le libellé : Pain complet (nouveau type) — K-Bio · à l\'épeautre · 500 g · famille « Épicerie sucrée »');
    await expect(unknown.locator('[data-article-type]')).toContainText('aucun pour l\'instant');
    const sentBy = () => unknown.evaluate((element) => Object.fromEntries([...element.querySelectorAll('input[type="hidden"][name*="[new"], input[type="hidden"][name$="[product]"]')].map((input) => [input.name.replace(/^lines\[\d+\]/, ''), input.value])));
    expect(Object.entries(await sentBy()).filter(([name, value]) => value !== '' && name !== '[newProductName]')).toEqual([]);
    const family = unknown.locator('select[name$="[category]"]');
    await expect(family.locator('option:checked')).not.toHaveText('Épicerie sucrée');
    // Dans la fenetre « Nouvel article », chaque partie se reprend une a une; les champs restent vides sans cela.
    await unknown.getByRole('button', { name: /Choisir l'article/ }).click();
    await dialog(page).getByRole('button', { name: 'Créer un nouvel article pour cette ligne' }).click();
    await expect(dialog(page)).toContainText('proposé par Claude d\'après le libellé');
    await expect(dialog(page).getByRole('combobox', { name: /Type de produit/ })).toHaveValue('');
    await expect(dialog(page).getByRole('textbox', { name: 'Marque' })).toHaveValue('');
    await dialog(page).getByRole('button', { name: 'Reprendre la proposition : marque « K-Bio »' }).click();
    await expect(dialog(page).getByRole('textbox', { name: 'Marque' })).toHaveValue('K-Bio');
    await expect(dialog(page).getByRole('button', { name: 'Reprendre la proposition : famille « Épicerie sucrée »' })).toBeVisible();
    await page.screenshot({ path: output(info, 'proposition-claude-fenetre-telephone.png') });
    await page.keyboard.press('Escape');
    await page.keyboard.press('Escape');
    await expect(dialog(page)).toBeHidden();
    expect(Object.entries(await sentBy()).filter(([name, value]) => value !== '' && name !== '[newProductName]')).toEqual([]);

    // « Reprendre » sous la ligne: toute la proposition decrit le nouvel article, et la famille range la ligne.
    const take = hint.getByRole('button', { name: 'Reprendre la proposition de Claude pour la ligne « Bio Dinkel Vollkornbrot »' });
    expect((await take.boundingBox()).height).toBeGreaterThanOrEqual(44);
    await page.screenshot({ path: output(info, 'proposition-claude-telephone.png') });
    await take.click();
    await expect(unknown.locator('[data-article-type]')).toHaveText('Pain complet (nouveau type)');
    await expect(unknown.locator('[data-article-name]')).toHaveText('Nouvel article : K-Bio · à l\'épeautre · 500 g');
    expect(await sentBy()).toMatchObject({ '[product]': '', '[newProductName]': 'Bio Dinkel Vollkornbrot', '[newCreate]': '1', '[newTypeName]': 'Pain complet', '[newBrand]': 'K-Bio', '[newPrecision]': 'à l\'épeautre', '[newEach]': '500', '[newContentUnit]': 'g' });
    expect((await sentBy())['[newType]'] || '').toBe('');
    await expect(family.locator('option:checked')).toHaveText('Épicerie sucrée');
    await expect(hint).toHaveCount(0);
    expect(await noSideScroll(page)).toBe(true);
    expect(errors).toEqual([]);
});

test('desktop: « Redemander à Claude » sends the label of its own line through the page form, after a confirmation', async ({ page }) => {
    const errors = await openReview(page, desktop);
    // Le serveur d'essai n'a pas de Claude configure: la mention de la ligne et le formulaire de la page sont poses ici
    // tels que le serveur les ecrit (templates/courses/_article_summary.html.twig et review.html.twig).
    await page.evaluate(() => {
        const form = document.createElement('form');
        form.id = 'review-reask-claude';
        form.method = 'post';
        form.action = '/courses/receipts/essai/recognize-line';
        form.className = 'hidden';
        form.dataset.controller = 'confirm';
        form.dataset.confirmTitleValue = 'Redemander ce libellé à Claude ?';
        form.dataset.confirmTextValue = 'Le libellé et le prix de cette ligne partent chez Anthropic.';
        form.dataset.confirmConfirmTextValue = 'Redemander à Claude';
        form.dataset.action = 'confirm#submit';
        form.innerHTML = '<input type="hidden" name="_token" value="jeton"><input type="hidden" name="label" value="">';
        document.querySelector('main h1').after(form);
        const field = document.querySelectorAll('[data-review-row]')[4].querySelector('[data-article-field]');
        const note = document.createElement('p');
        note.dataset.articleUnknown = '';
        note.innerHTML = '<span>Claude n\'avait pas reconnu ce libellé le 02/11/2026.</span> <button type="button" class="btn btn-secondary btn-sm" data-action="course-article-picker#reask" data-label="COQUILLETTE 500G" aria-label="Redemander à Claude le libellé « COQUILLETTE 500G »">Redemander à Claude</button>';
        field.append(note);
    });
    const again = row(page, 4).getByRole('button', { name: 'Redemander à Claude le libellé « COQUILLETTE 500G »' });
    const popup = page.locator('.swal2-popup');
    // Annuler: rien ne part.
    let sent = 0;
    page.on('request', (request) => { if (request.url().endsWith('/recognize-line')) sent += 1; });
    await again.click();
    await expect(popup).toContainText('Redemander ce libellé à Claude ?');
    await popup.getByRole('button', { name: 'Annuler' }).click();
    await expect(popup).toBeHidden();
    expect(sent).toBe(0);
    // Confirmer: le libelle de cette ligne part avec le jeton de la page, par le formulaire hors du ticket.
    await again.click();
    const [request] = await Promise.all([
        page.waitForRequest('**/recognize-line'),
        popup.getByRole('button', { name: 'Redemander à Claude' }).click(),
    ]);
    expect(request.method()).toBe('POST');
    expect(new URLSearchParams(request.postData()).get('label')).toBe('COQUILLETTE 500G');
    expect(new URLSearchParams(request.postData()).get('_token')).toBe('jeton');
    await expect.poll(() => sent).toBe(1);
    expect(errors).toEqual([]);
});

test('a confirmed receipt: each line says its article and price tracking; the same picker saves the choice at once', async ({ page }, info) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.setViewportSize(desktop);
    await signIn(page, ACCOUNT);
    await page.goto('/courses/receipts/' + receipts.confirmed);
    const water = page.locator('tbody tr').nth(1);
    await expect(water.locator('[data-article-type]')).toHaveText('Eau gazeuse');
    await expect(water.locator('[data-article-tracking]')).toHaveText('Suivi du prix de : Saint-Yorre · bouteille · 1,15 l — 0,48 € / l');
    await page.screenshot({ path: output(info, 'ticket-confirme-ordinateur.png') });
    await shots(page, info, 'ticket-confirme-desktop');
    await water.getByRole('button', { name: /Changer l'article/ }).click();
    await expect(dialog(page)).toBeVisible();
    await typeWatched(page, search(page), 'yorre pack', { settle: 300 });
    await dialog(page).getByRole('option').filter({ hasText: 'Saint-Yorre · pack · 6 × 1,15 l' }).click();
    // Le choix part tout de suite: la page revient avec la ligne corrigee.
    await expect(page.locator('#flash-messages')).toHaveAttribute('data-flashes', /article de cette ligne a /);
    await expect(page.locator('tbody tr').nth(1).locator('[data-article-name]')).toHaveText('Saint-Yorre · pack · 6 × 1,15 l');
    expect(errors).toEqual([]);

    // Sur telephone, la page ne defile pas de cote hors de son tableau et le bouton est assez grand.
    await page.setViewportSize(phone);
    await page.reload();
    expect(await noSideScroll(page)).toBe(true);
    await page.screenshot({ path: output(info, 'ticket-confirme-telephone.png'), fullPage: true });
    await shots(page, info, 'ticket-confirme-phone');
    // Le contenu de chaque ligne (poids, volume, pieces) se lit et se saisit sans faire defiler le tableau de cote.
    const content = page.locator('tbody tr').nth(1).locator('input[name="contentQuantity"]');
    const place = await content.boundingBox();
    info.annotations.push({ type: 'contenu', description: 'champ du contenu de la ligne a 360 px: de ' + Math.round(place.x) + ' a ' + Math.round(place.x + place.width) + ' px' });
    expect(place.x).toBeGreaterThanOrEqual(0);
    expect(place.x + place.width).toBeLessThanOrEqual(phone.width);
});
