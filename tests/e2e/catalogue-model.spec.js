const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// Catalogue par type de produit, dans un vrai navigateur: une proposition de Claude n'est jamais dans une case
// (« Reprendre » la recopie), le bloc « Prix et unités » de la fiche et son exemple en direct, « Nouvel article de
// ce type », « Supprimer » avec sa confirmation, le contenu propre a une ligne de ticket.
// Captures dans CATALOGUE_OUTPUT (sinon dans les resultats de Playwright).
const project = path.join(__dirname, '..', '..');
const output = (info, name) => {
    const directory = process.env.CATALOGUE_OUTPUT;
    if (!directory) return info.outputPath(name);
    fs.mkdirSync(directory, { recursive: true });
    return path.join(directory, name);
};
const php = (args) => {
    const result = spawnSync('php', args, { cwd: project, env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error(`php ${args.join(' ')}:\n${result.stdout}\n${result.stderr}`);
};

test.describe.configure({ mode: 'serial' });

test.beforeAll(() => {
    php([path.join(__dirname, '..', 'Fixtures', 'prepare_shop_e2e.php')]);
    // Une proposition de Claude en attente pour le seul article sans contenu vendu a la piece (le pate).
    php(['bin/console', 'dbal:run-sql', "UPDATE course_product SET proposed_quantity = 180, proposed_unit = 'g' WHERE package_quantity IS NULL AND unit_count IS NULL AND default_unit = 'piece'", '--env=test']);
});

test.beforeEach(async ({ page }) => {
    await page.setViewportSize({ width: 1920, height: 1080 });
    await page.goto('/login');
    await page.getByLabel('Identifiant').fill('e2e-parent');
    await page.getByLabel('Mot de passe').fill('e2e-password');
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).toHaveURL('/');
});

const noSideScroll = (page) => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth);
const cardOf = async (page, name) => {
    await page.goto('/courses/products/detail?q=' + encodeURIComponent(name));
    const href = await page.locator('a[href^="/courses/card/g"]').first().getAttribute('href');
    await page.goto(href);
    await expect(page.getByRole('heading', { name, level: 2 })).toBeVisible();
    return href;
};

test('a Claude proposal stays beside the empty fields until « Reprendre »', async ({ page }, info) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto('/courses/complete');
    await expect(page.getByRole('heading', { level: 1 })).toContainText('Articles à compléter (1)');
    const row = page.locator('tbody tr').first();
    const count = row.locator('input[name$="[unitCount]"]');
    const each = row.locator('input[name$="[unitQuantity]"]');
    await expect(count).toHaveValue('');
    await expect(each).toHaveValue('');
    await expect(row).toContainText('Proposé par Claude : 180 g');
    await expect(row).toContainText('Dernier achat');
    await page.screenshot({ path: output(info, 'completer-ordinateur.png'), fullPage: true });

    // Telephone: pas de defilement lateral, bouton assez grand pour le doigt.
    await page.setViewportSize({ width: 360, height: 800 });
    expect(await noSideScroll(page)).toBe(true);
    const take = row.getByRole('button', { name: /Reprendre/ });
    const box = await take.boundingBox();
    expect(box.height).toBeGreaterThanOrEqual(44);
    await page.screenshot({ path: output(info, 'completer-telephone.png'), fullPage: true });

    // « Reprendre » recopie la proposition dans les cases; rien n'est enregistre avant « Enregistrer ».
    await take.click();
    await expect(each).toHaveValue('180');
    await expect(row.locator('select[name$="[contentUnit]"]')).toHaveValue('g');
    await expect(count).toHaveValue('');
    await expect(row.locator('[data-course-content-target="summary"]')).toContainText('180 g');
    await page.reload();
    await expect(page.locator('tbody tr').first().locator('input[name$="[unitQuantity]"]')).toHaveValue('');

    await page.setViewportSize({ width: 1920, height: 1080 });
    await page.locator('tbody tr').first().getByRole('button', { name: /Reprendre/ }).click();
    await page.getByRole('button', { name: 'Enregistrer ce que j\'ai rempli' }).first().click();
    await expect(page.getByRole('heading', { level: 1 })).toContainText('Articles à compléter (0)');
    expect(errors).toEqual([]);
});

test('the type card holds the only comparison setting, with a live example, and creates a product of the type', async ({ page }, info) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    const href = await cardOf(page, 'Œufs');
    await page.locator('[data-card-settings] > summary').click();
    const block = page.locator('section').filter({ has: page.getByRole('heading', { name: 'Prix et unités' }) }).first();
    await expect(block).toContainText('Ce réglage n\'existe qu\'ici');
    await expect(block.locator('input[name="compareUnit"]')).toHaveCount(3);
    await expect(block.locator('input[name="compareUnit"][value="unit"]')).toBeChecked();
    await expect(block.locator('input[name="compareLabel"]')).toHaveValue('œuf');
    const example = block.locator('[data-course-compare-target="example"]');
    await expect(example).toContainText('1,80 € les 6 œufs → 0,30 € / œuf');
    // L'exemple suit le nom de l'unite pendant la saisie.
    await block.locator('input[name="compareLabel"]').fill('');
    await expect(example).toContainText('1,80 € les 6 pièces → 0,30 € / pièce');
    await block.locator('input[name="compareLabel"]').fill('œuf');
    await expect(example).toContainText('0,30 € / œuf');
    // Un nombre d'unites decimal s'ecrit sans article.
    await example.evaluate((element) => { element.dataset.count = '2.5'; });
    await block.locator('input[name="compareLabel"]').fill('tranche');
    await expect(example).toContainText('1,80 € pour 2,5 tranches → 0,72 € / tranche');
    // Sous dix centimes: deux decimales, trois quand il le faut.
    await example.evaluate((element) => { element.dataset.count = '36'; });
    await block.locator('input[name="compareLabel"]').fill('feuille');
    await expect(example).toContainText(/→ 0,05\s€ \/ feuille/);
    await example.evaluate((element) => { element.dataset.count = '80'; });
    await block.locator('input[name="compareLabel"]').fill('lavage');
    await expect(example).toContainText(/→ 0,023\s€ \/ lavage/);
    await example.evaluate((element) => { element.dataset.count = '6'; });
    await block.locator('input[name="compareLabel"]').fill('œuf');
    await expect(example).toContainText('1,80 € les 6 œufs → 0,30 € / œuf');
    await page.screenshot({ path: output(info, 'fiche-type-ordinateur.png'), fullPage: true });
    await page.setViewportSize({ width: 360, height: 800 });
    expect(await noSideScroll(page)).toBe(true);
    await page.screenshot({ path: output(info, 'fiche-type-telephone.png'), fullPage: true });
    await page.setViewportSize({ width: 1920, height: 1080 });

    // « Nouvel article de ce type »: le type est pose, la famille est celle du type, et le retour se fait sur la fiche.
    await page.getByRole('link', { name: 'Nouvel article de ce type' }).click();
    await expect(page.locator('#course_product_usualName')).toHaveValue('Œufs');
    await expect(page.locator('#course_product_category')).toHaveCount(0);
    await expect(page.locator('#course_product_compareUnit')).toHaveCount(0);
    await expect(page.locator('main')).toContainText('Les prix du type « Œufs » se comparent à l\'unité (par œuf).');
    await page.locator('#course_product_name').fill('OEUFS PLEIN AIR X12');
    await page.locator('#course_product_brand').fill('Ferme Test');
    await page.locator('#course_product_precision').fill('plein air');
    await page.locator('input[name="course_product[unitCount]"]').fill('12');
    await expect(page.locator('[data-course-content-target="summary"]')).toContainText('12 œufs');
    // Le pluriel suit la meme regle que le serveur, majuscules comprises.
    const content = page.locator('[data-controller~="course-content"]').first();
    await content.evaluate((element) => { element.dataset.courseContentUnitNameValue = 'NOIX'; });
    await page.locator('input[name="course_product[unitCount]"]').fill('13');
    await expect(page.locator('[data-course-content-target="summary"]')).toHaveText('Soit 13 NOIX.');
    await content.evaluate((element) => { element.dataset.courseContentUnitNameValue = 'œuf'; });
    await page.locator('input[name="course_product[unitCount]"]').fill('12');
    await expect(page.locator('[data-course-content-target="summary"]')).toContainText('12 œufs');
    await page.screenshot({ path: output(info, 'formulaire-produit-ordinateur.png'), fullPage: true });
    await page.setViewportSize({ width: 360, height: 800 });
    expect(await noSideScroll(page)).toBe(true);
    await page.screenshot({ path: output(info, 'formulaire-produit-telephone.png'), fullPage: true });
    await page.setViewportSize({ width: 1920, height: 1080 });
    await page.getByRole('button', { name: 'Enregistrer' }).click();
    await expect(page).toHaveURL(href);
    await expect(page.locator('main')).toContainText('Ferme Test · plein air · 12 œufs');

    // « Supprimer » un article jamais achete: la confirmation dit qu'il est efface, puis il disparait de la fiche.
    const article = page.locator('li, tr, article, div').filter({ hasText: 'Ferme Test · plein air · 12 œufs' }).locator('form[action$="/delete"]').last();
    await article.getByRole('button').click();
    const dialog = page.locator('.swal2-popup');
    await expect(dialog).toContainText('Supprimer définitivement');
    await expect(dialog).toContainText('n\'apparaît sur aucun ticket');
    await page.screenshot({ path: output(info, 'supprimer-confirmation.png') });
    await dialog.getByRole('button', { name: 'Supprimer' }).click();
    await expect(page.locator('main')).not.toContainText('Ferme Test · plein air · 12 œufs');
    await expect(page.locator('main')).toContainText('Ferme Test · 6 œufs');
    expect(errors).toEqual([]);
});

test('a confirmed receipt line takes its own content, and the detailed list says what « Supprimer » does', async ({ page }, info) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto('/courses/receipts');
    await page.locator('a[href^="/courses/receipts/"]').filter({ hasNotText: /Importer|Ajouter/ }).first().click();
    await expect(page.locator('main')).toContainText('Contenu de cet achat');
    const form = page.locator('form[action$="/content"]').first();
    await expect(form.locator('input[name="contentQuantity"]')).toHaveValue('');
    await form.locator('input[name="contentQuantity"]').fill('385');
    await form.locator('select[name="contentUnit"]').selectOption('g');
    await form.getByRole('button').click();
    await expect(page.locator('form[action$="/content"]').first().locator('input[name="contentQuantity"]')).toHaveValue('385');
    await expect(page.locator('main')).toContainText(/soit \d+,\d\d\s€ \/ kg/);
    await page.screenshot({ path: output(info, 'ticket-contenu-ordinateur.png'), fullPage: true });
    await page.setViewportSize({ width: 360, height: 800 });
    await page.screenshot({ path: output(info, 'ticket-contenu-telephone.png'), fullPage: true });
    await page.setViewportSize({ width: 1920, height: 1080 });

    await page.goto('/courses/products/detail?q=Coquillettes');
    await expect(page.locator('thead')).toContainText('Dernier achat');
    await page.screenshot({ path: output(info, 'liste-detaillee-ordinateur.png') });
    await page.locator('form[action$="/delete"]').first().getByRole('button').click();
    const dialog = page.locator('.swal2-popup');
    await expect(dialog).toContainText('il est archivé, pas effacé');
    await dialog.getByRole('button', { name: 'Annuler' }).click();
    await expect(dialog).toBeHidden();
    expect(errors).toEqual([]);
});
