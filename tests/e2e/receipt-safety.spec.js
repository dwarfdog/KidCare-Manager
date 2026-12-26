const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { signIn } = require('./support/typing');

// Relecture d'un ticket: la question « ce code-barres est déjà sur l'article X », une demande a Claude qui ne part
// qu'une fois, le lien d'un article depuis un ticket confirme, et la page Tickets sans erreur dans la console.
// Compte a part, invente (tests/Fixtures/prepare_receipt_safety_e2e.php).
const root = path.resolve(__dirname, '../..');
let data = {};

test.describe.configure({ mode: 'serial' });
// Sans le service de la page: c'est lui, sinon, qui enverrait la demande que l'essai retient.
test.use({ serviceWorkers: 'block' });

test.beforeAll(() => {
    const result = spawnSync(process.env.PHP_BINARY || 'php', ['tests/Fixtures/prepare_receipt_safety_e2e.php'], { cwd: root, env: process.env, encoding: 'utf8' });
    if (result.error || result.status !== 0) throw new Error(result.error ? result.error.message : result.stdout + result.stderr);
    data = JSON.parse(result.stdout.slice(result.stdout.lastIndexOf('{')));
});

const row = (page, index) => page.locator('[data-course-receipt-review-target="rows"] > [data-review-row]').nth(index);

for (const [name, size] of Object.entries({ phone: { width: 360, height: 740 }, desktop: { width: 1920, height: 1080 } })) {
    test(name + ': a barcode already on another article is asked, and follows the article of the line', async ({ page }, info) => {
        await page.setViewportSize(size);
        await signIn(page, data.account);
        await page.goto('/courses/receipts/' + data.pending + '/review');
        const line = row(page, 0);
        const question = line.locator('[data-review-barcode]');
        await expect(line).toHaveAttribute('data-review-todo', '');
        await expect(line.locator('[data-review-todo-reasons]')).toContainText('code-barres déjà sur un autre article');
        await expect(question).toBeVisible();
        await expect(question).toContainText('Ce code-barres (3017620422003) est déjà sur l\'article « PATE GRAND POT ».');
        await expect(question.locator('input:checked')).toHaveCount(0);
        for (const label of await question.locator('label').all()) {
            expect((await label.boundingBox()).height).toBeGreaterThanOrEqual(name === 'phone' ? 44 : 32);
        }
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
        await question.scrollIntoViewIfNeeded();
        await page.screenshot({ path: info.outputPath('code-barres-' + name + '.png') });

        // Repondu: plus rien a traiter sur ce point.
        await question.getByRole('radio', { name: /^Le laisser sur/ }).check();
        await expect(line.locator('[data-review-todo-reasons]')).not.toContainText('code-barres');
        await question.getByRole('radio', { name: /^Le déplacer/ }).check();
        await expect(line.locator('[data-review-todo-reasons]')).not.toContainText('code-barres');

        // L'article de la ligne devient celui qui porte le code: la question disparait, et sa reponse n'est pas
        // envoyee.
        const sent = () => page.evaluate(() => new FormData(document.querySelector('form[data-controller~="course-receipt-review"]')).getAll('lines[0][barcodeChoice]'));
        expect(await sent()).toEqual(['move']);
        const choose = (id) => line.locator('[data-article-input]').evaluate((input, value) => { input.value = value; input.dispatchEvent(new Event('change', { bubbles: true })); }, id);
        await choose(data.holder);
        await expect(question).toBeHidden();
        expect(await sent()).toEqual([]);
        await choose(data.other);
        await expect(question).toBeVisible();
        expect(await sent()).toEqual(['move']);
    });
}

test('phone: the receipts list and a receipt page explain their amounts without side scroll', async ({ page }, info) => {
    await page.setViewportSize({ width: 360, height: 740 });
    await signIn(page, data.account);
    for (const [name, address, block] of [['liste', '/courses/receipts', '[data-detected-payments]'], ['ticket', '/courses/receipts/' + data.confirmed, '[data-bank-difference]']]) {
        await page.goto(address);
        await expect(page.locator(block)).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
        await page.screenshot({ path: info.outputPath(name + '.png'), fullPage: true });
    }
    await expect(page.locator('[data-file-lost="accepted"]')).toContainText('vous avez accepté sa perte le 23/12/2026');
});

test('desktop: the request to Claude is sent once, and a cancelled confirmation leaves its button usable', async ({ page }) => {
    await page.setViewportSize({ width: 1920, height: 1080 });
    await signIn(page, data.account);
    await page.goto('/courses/receipts/' + data.pending + '/review');
    let requests = 0;
    await page.route('**/recognize-lines', async (route) => {
        requests += 1;
        await new Promise((resolve) => { setTimeout(resolve, 1500); });
        await route.fulfill({ status: 204, body: '' });
    });
    // Le serveur d'essai n'a pas de Claude configure: le formulaire est pose ici tel que review.html.twig l'ecrit
    // (ses attributs sont verifies par CourseFeaturesTest).
    await page.evaluate(() => {
        const form = document.createElement('form');
        form.method = 'post';
        form.action = '/courses/receipts/essai/recognize-lines';
        form.dataset.controller = 'confirm busy';
        form.dataset.confirmTitleValue = 'Demander à Claude ce que sont ces lignes ?';
        form.dataset.confirmConfirmTextValue = 'Demander à Claude';
        form.dataset.action = 'confirm#submit submit->busy#show';
        form.dataset.reviewAskClaude = '';
        form.innerHTML = '<button class="btn btn-secondary">Demander à Claude pour les lignes non reconnues</button>';
        document.querySelector('main h1').after(form);
    });
    const button = page.locator('form[data-review-ask-claude] button');
    await button.click();
    await page.locator('.swal2-cancel').click();
    await expect(page.locator('.swal2-container')).toHaveCount(0);
    await expect(button).toBeEnabled();
    expect(requests).toBe(0);
    await button.click();
    await page.locator('.swal2-confirm').click();
    await expect(button).toBeDisabled();
    await button.click({ force: true }).catch(() => {});
    await page.waitForTimeout(2000);
    expect(requests).toBe(1);
});

test('desktop: the article of a confirmed receipt opens its card', async ({ page }) => {
    await page.setViewportSize({ width: 1920, height: 1080 });
    await signIn(page, data.account);
    await page.goto('/courses/receipts/' + data.confirmed);
    const link = page.locator('tbody a[data-card-url]').first();
    const card = page.waitForResponse((response) => response.url().includes('/courses/card/'));
    await link.click();
    expect((await card).status()).toBe(200);
    await expect(page.getByRole('dialog')).toContainText('Pâte à tartiner');
});

test('desktop: the slower answer of a card closed since never replaces the card opened after it', async ({ page }) => {
    await page.setViewportSize({ width: 1920, height: 1080 });
    await signIn(page, data.account);
    await page.goto('/courses/receipts/' + data.confirmed);
    let asked = 0;
    let answered = 0;
    await page.route('**/courses/card/**', async (route) => {
        asked += 1;
        const first = asked === 1;
        if (first) await new Promise((resolve) => { setTimeout(resolve, 1500); });
        await route.fulfill({ contentType: 'text/html', body: '<p>' + (first ? 'Fiche lente' : 'Fiche demandée') + '</p>' });
        answered += 1;
    });
    const link = page.locator('tbody a[data-card-url]').first();
    await link.click();
    await expect.poll(() => asked).toBe(1);
    await page.keyboard.press('Escape');
    await link.click();
    await expect(page.getByRole('dialog')).toContainText('Fiche demandée');
    await expect.poll(() => answered).toBe(2);
    await page.waitForTimeout(300);
    await expect(page.getByRole('dialog')).toContainText('Fiche demandée');
});

test('desktop: the receipts page calls no controller that is not loaded yet', async ({ page }) => {
    const errors = [];
    page.on('console', (message) => { if (message.type() === 'error') errors.push(message.text()); });
    page.on('pageerror', (error) => errors.push(error.message));
    await signIn(page, data.account);
    // Un controleur charge a part arriverait apres la recherche de la liste: son fichier est retarde.
    await page.route(/build\/.*\.js/, async (route) => {
        if (/receipt_periods|receipt-periods/.test(route.request().url())) await new Promise((resolve) => { setTimeout(resolve, 1000); });
        await route.continue();
    });
    for (let visit = 0; visit < 3; visit += 1) {
        await page.goto('/courses/receipts', { waitUntil: 'networkidle' });
    }
    expect(errors.filter((text) => /receipt-periods|undefined method/.test(text))).toEqual([]);
});

test('desktop: a payment without operation proposes the free one, and never creates another by itself', async ({ page }) => {
    await page.setViewportSize({ width: 1920, height: 1080 });
    await signIn(page, data.account);
    await page.goto('/courses/receipts/' + data.detached + '/edit');
    const operation = page.locator('[data-payment-operation]');
    await expect(page.locator('[data-payment-hint]')).not.toHaveText('');
    await expect(operation).not.toHaveValue('new');
    await expect(operation.locator('option:checked')).toContainText('6,00 €');
});

test('desktop: the part of a larger operation is not announced as a difference to correct', async ({ page }) => {
    await page.setViewportSize({ width: 1920, height: 1080 });
    await signIn(page, data.account);
    await page.goto('/courses/receipts/' + data.part + '/edit');
    await expect(page.locator('[data-payment-hint]')).toContainText('L\'opération actuelle du ticket est de 50,00 €, dont 30,00 € payés pour ce ticket.');
    await expect(page.locator('[data-payment-operation] option:checked')).not.toContainText('écart');
});

test('phone: changing the Bank category of a family asks about the confirmed receipts, without side scroll', async ({ page }, info) => {
    await page.setViewportSize({ width: 360, height: 740 });
    await signIn(page, data.account);
    await page.goto('/courses/categories/' + data.family + '/edit');
    await page.locator('select[name$="[parentCategory]"]').selectOption({ label: 'Loisirs et sorties' });
    await page.getByRole('button', { name: 'Enregistrer', exact: true }).click();
    const question = page.locator('[data-family-question]');
    await expect(question).toContainText('La famille n\'est pas encore enregistrée.');
    await expect(question.getByRole('radio', { checked: true })).toHaveCount(0);
    await expect(question).toBeInViewport();
    await expect(page.locator('select[name$="[parentCategory]"] option:checked')).toHaveText('Loisirs et sorties');
    for (const control of [...await question.locator('label').all(), ...await question.getByRole('link').all()]) {
        expect((await control.boundingBox()).height).toBeGreaterThanOrEqual(44);
    }
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    await page.screenshot({ path: info.outputPath('famille.png'), fullPage: true });
});

test('desktop: a late answer of the Bank never replaces the answer to the last typed amount', async ({ page }) => {
    await page.setViewportSize({ width: 1920, height: 1080 });
    await signIn(page, data.account);
    await page.goto('/courses/receipts/' + data.joining + '/review');
    const operation = page.locator('[data-payment-operation]');
    await expect(operation.locator('option:checked')).toContainText('11,00 €');
    await page.route('**/bank-candidates*', async (route) => {
        if (/amount=7\.77/.test(route.request().url())) await new Promise((resolve) => { setTimeout(resolve, 2500); });
        await route.continue();
    });
    const amount = page.locator('[data-payment-amount]');
    const late = page.waitForResponse((response) => /amount=7\.77/.test(response.url()));
    const asked = page.waitForRequest((request) => /amount=7\.77/.test(request.url()));
    await amount.fill('7.77');
    await asked;
    const last = page.waitForResponse((response) => /amount=8(\.00)?(&|$)/.test(response.url()));
    await amount.fill('8.00');
    await last;
    await expect(operation.locator('option:checked')).toContainText('11,00 €');
    await late;
    await page.waitForTimeout(300);
    await expect(operation.locator('option:checked')).toContainText('11,00 €');
});

test('desktop: a creation proposed for the former date is not sent while the Bank is searched again', async ({ page }) => {
    await page.setViewportSize({ width: 1920, height: 1080 });
    await signIn(page, data.account);
    await page.goto('/courses/receipts/' + data.fresh + '/review');
    const operation = page.locator('[data-payment-operation]');
    await expect(operation).toHaveValue('new');
    await page.locator('[data-payment-account]').selectOption({ label: 'Compte courant' });
    await expect(operation).toHaveValue('new');
    // Le changement de compte relance la recherche: sa reponse est attendue avant de ralentir la suivante.
    await page.waitForLoadState('networkidle');
    await page.route('**/bank-candidates*', async (route) => {
        await new Promise((resolve) => { setTimeout(resolve, 2500); });
        await route.continue();
    });
    const posted = [];
    page.on('request', (request) => { if (request.method() === 'POST' && request.url().endsWith('/review')) posted.push(request.postData()); });
    await page.locator('#review-purchase-date').fill('2026-07-05');
    await page.locator('#review-purchase-date').blur();
    await expect(operation).toHaveValue('');
    await expect(page.locator('[data-payment-hint]')).toContainText('Recherche des opérations de la Banque');
    await page.getByRole('button', { name: /^Confirmer/ }).first().click();
    // Le choix vide est refuse sur place: rien n'est envoye, et la recherche propose l'operation existante.
    await expect(page.locator('#review-refusal')).toBeVisible();
    expect(posted).toEqual([]);
    await expect(page).toHaveURL(/\/review$/);
    await expect(operation.locator('option:checked')).toContainText('6,00 €');
});

test('phone: a new family asks what becomes of verified operations before saving', async ({ page }, info) => {
    await page.setViewportSize({ width: 360, height: 740 });
    await signIn(page, data.account);
    const address = '/courses/products/' + data.sponge + '/edit';
    const family = page.locator('select[name$="[category]"]');
    await page.goto(address);
    await family.selectOption({ label: 'Jeux' });
    await page.getByRole('button', { name: 'Enregistrer', exact: true }).click();
    const question = page.locator('[data-family-question]');
    await expect(question).toBeVisible();
    await expect(question).toBeInViewport();
    await expect(question).toContainText('1 opération vérifiée');
    await expect(question.locator('input:checked')).toHaveCount(0);
    for (const target of await question.locator('label, a').all()) {
        expect((await target.boundingBox()).height).toBeGreaterThanOrEqual(44);
    }
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    await page.screenshot({ path: info.outputPath('famille-verifiee.png') });
    await question.getByRole('radio', { name: /^Garder/ }).check();
    await page.getByRole('button', { name: 'Enregistrer', exact: true }).click();
    await expect(page).not.toHaveURL(new RegExp(data.sponge + '/edit$'));
    await page.goto('/courses/receipts/' + data.verified);
    await expect(page.locator('[data-bank-difference]')).toContainText('L\'opération est vérifiée : elle garde cette répartition');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
});

// En dernier: la correction refait la repartition du ticket confirme.
test('phone: saving a correction asks every time whether the split changed in the Bank is kept', async ({ page }, info) => {
    await page.setViewportSize({ width: 360, height: 740 });
    await signIn(page, data.account);
    const show = '/courses/receipts/' + data.confirmed;
    const ask = page.getByRole('dialog', { name: 'Garder la répartition de la Banque ?' });
    const open = async () => {
        await page.goto(show + '/edit');
        // Les operations de la Banque sont lues: celle du ticket est choisie.
        await expect(page.locator('[data-payment-operation]')).not.toHaveValue('');
        await expect(page.locator('[data-payment-hint]')).not.toHaveText('');
        await page.getByRole('button', { name: /^Enregistrer/ }).click();
        await expect(ask).toBeVisible();
    };
    let sent = 0;
    page.on('request', (request) => { if (request.method() === 'POST' && request.url().endsWith('/edit')) sent += 1; });

    // Fermer la fenetre: rien n'est enregistre, et le bouton reste utilisable.
    await open();
    await expect(ask).toContainText('Dans la Banque : Loisirs et sorties 3,00 €');
    await expect(ask.getByRole('radio', { checked: true })).toHaveCount(0);
    for (const control of [...await ask.locator('label').all(), ...await ask.getByRole('button').all()]) {
        expect((await control.boundingBox()).height).toBeGreaterThanOrEqual(44);
    }
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    await page.screenshot({ path: info.outputPath('repartition.png') });
    await ask.getByRole('button', { name: 'Revenir au ticket' }).click();
    await expect(ask).toBeHidden();
    expect(sent).toBe(0);
    await page.getByRole('button', { name: /^Enregistrer/ }).click();
    await expect(ask).toBeVisible();

    // Sans reponse: le ticket est enregistre, la Banque garde sa repartition, la difference reste montree.
    await ask.getByRole('button', { name: 'Enregistrer la correction' }).click();
    await page.waitForURL('**' + show);
    await expect(page.locator('[data-bank-difference]')).toContainText('Loisirs et sorties');
    expect(sent).toBe(1);

    // La question revient a chaque fois; « La refaire » la fait suivre le ticket.
    await open();
    await ask.getByRole('radio', { name: 'La refaire d\'après le ticket corrigé' }).check();
    await ask.getByRole('button', { name: 'Enregistrer la correction' }).click();
    await page.waitForURL('**' + show);
    await expect(page.locator('h1')).toBeVisible();
    await expect(page.locator('[data-bank-difference]')).toHaveCount(0);
});

test('phone: joining, then leaving, an operation of several receipts asks whether its split is kept', async ({ page }, info) => {
    await page.setViewportSize({ width: 360, height: 740 });
    await signIn(page, data.account);
    const show = '/courses/receipts/' + data.joining;
    const big = async (dialog) => {
        for (const control of [...await dialog.locator('fieldset:visible label').all(), ...await dialog.getByRole('button').all()]) {
            expect((await control.boundingBox()).height).toBeGreaterThanOrEqual(44);
        }
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    };

    // Un nouveau ticket prend le reste de l'operation: la question arrive avec l'operation choisie.
    await page.goto(show + '/review');
    await expect(page.locator('[data-payment-operation]')).not.toHaveValue('');
    await expect(page.locator('[data-payment-operation]')).not.toHaveValue('new');
    const confirm = page.getByRole('button', { name: 'Confirmer le ticket' });
    await confirm.first().click();
    const ask = page.getByRole('dialog', { name: 'Garder la répartition de la Banque ?' });
    await expect(ask).toBeVisible();
    await expect(ask).toContainText('l\'opération du 20/10/2026 (11,00 €) a été modifiée dans la Banque');
    await expect(ask).toContainText('Dans la Banque : Loisirs et sorties 11,00 €');
    await expect(ask.getByRole('radio', { name: 'La refaire d\'après tous les tickets de cette opération, celui-ci compris' })).toBeVisible();
    await expect(ask.getByRole('radio', { checked: true })).toHaveCount(0);
    await big(ask);
    await page.screenshot({ path: info.outputPath('rejoindre.png') });
    await ask.getByRole('button', { name: 'Confirmer le ticket' }).click();
    await page.waitForURL('**' + show);
    await expect(page.locator('[data-bank-difference]')).toContainText('Loisirs et sorties 11,00 €');

    // A la correction, retirer l'operation demande aussi: les autres tickets la portent encore.
    await page.goto(show + '/edit');
    await expect(page.locator('[data-payment-hint]')).not.toHaveText('');
    await page.locator('[data-payment-account]').selectOption('outside');
    await expect(page.locator('[data-payment-operation-block]')).toBeHidden();
    await page.getByRole('button', { name: /^Enregistrer/ }).first().click();
    await expect(ask.getByRole('radio', { name: 'La refaire d\'après les autres tickets de cette opération' })).toBeVisible();
    await ask.getByRole('button', { name: 'Revenir au ticket' }).click();

    // Archiver ce ticket: la meme question avec la confirmation; « Revenir au ticket » n'archive rien.
    await page.goto(show);
    const archive = page.getByRole('button', { name: 'Archiver ce ticket' });
    await archive.click();
    const leave = page.getByRole('dialog', { name: 'Archiver ce ticket ?' });
    await expect(leave).toContainText('Garder la répartition de la Banque ?');
    await big(leave);
    await page.screenshot({ path: info.outputPath('archiver.png') });
    await leave.getByRole('button', { name: 'Revenir au ticket' }).click();
    await expect(leave).toBeHidden();
    await archive.click();
    await leave.getByRole('radio', { name: 'La refaire d\'après les autres tickets de cette opération' }).check();
    await leave.getByRole('button', { name: 'Archiver ce ticket' }).click();
    await page.waitForURL('**/courses/receipts');
    await page.goto('/courses/receipts/' + data.sharing);
    await expect(page.locator('h1')).toBeVisible();
    await expect(page.locator('[data-bank-difference]')).toHaveCount(0);
});

test('phone: a receipt alone on an operation that existed before asks when it leaves it', async ({ page }, info) => {
    await page.setViewportSize({ width: 360, height: 740 });
    await signIn(page, data.account);
    const show = '/courses/receipts/' + data.alone;
    // A la correction, l'operation retiree du paiement: « La remettre comme avant le ticket ».
    await page.goto(show + '/edit');
    await expect(page.locator('[data-payment-hint]')).not.toHaveText('');
    await page.locator('[data-payment-account]').selectOption('outside');
    await expect(page.locator('[data-payment-operation-block]')).toBeHidden();
    await page.getByRole('button', { name: /^Enregistrer/ }).first().click();
    const ask = page.getByRole('dialog', { name: 'Garder la répartition de la Banque ?' });
    await expect(ask.getByRole('radio', { name: 'La remettre comme avant le ticket' })).toBeVisible();
    await ask.getByRole('button', { name: 'Revenir au ticket' }).click();

    // Sur la page du ticket: la repartition gardee peut etre refaite a la demande, apres une confirmation.
    await page.goto(show);
    const redo = page.locator('[data-bank-difference]').getByRole('button', { name: 'La refaire d\'après ce ticket' });
    expect((await redo.boundingBox()).height).toBeGreaterThanOrEqual(44);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    await page.screenshot({ path: info.outputPath('seul.png') });
    await redo.click();
    await page.locator('.swal2-cancel').click();
    await expect(page.locator('.swal2-container')).toHaveCount(0);

    // Archiver sans repondre: archive, et la Banque n'a pas bouge.
    await page.getByRole('button', { name: 'Archiver ce ticket' }).click();
    const leave = page.getByRole('dialog', { name: 'Archiver ce ticket ?' });
    await expect(leave.getByRole('radio', { name: 'La remettre comme avant le ticket' })).toBeVisible();
    await expect(leave.getByRole('radio', { checked: true })).toHaveCount(0);
    await leave.getByRole('button', { name: 'Archiver ce ticket' }).click();
    await page.waitForURL('**/courses/receipts');
    await expect(page.locator('body')).toContainText('y est gardée telle quelle');
});

test('phone: an amount no family files asks its Bank category, and the families page asks the default one', async ({ page }, info) => {
    const fits = () => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth);
    await page.setViewportSize({ width: 360, height: 740 });
    await signIn(page, data.account);
    await page.goto('/courses/receipts/' + data.unfiled + '/review');
    await expect(page.locator('[data-bank-fallback-notice]')).toHaveCount(0);
    // Archivage de la categorie par defaut dans la Banque.
    await page.goto('/bank/categories');
    const archive = page.locator('form[action$="/archive"]').filter({ has: page.locator('[aria-label*="Alimentation"], [title*="Alimentation"]') }).first();
    await Promise.all([page.waitForNavigation(), archive.evaluate((form) => form.submit())]);
    await page.goto('/courses/receipts/' + data.unfiled + '/review');
    await expect(page.locator('[data-bank-fallback-notice]')).toContainText('« Alimentation » de la Banque, prise par défaut par les Courses, est archivée');
    await expect(page.locator('[data-bank-fallback-notice]')).toContainText('Rien n\'est pris à sa place sans votre choix');
    await expect(page.locator('[data-review-unfiled]')).toHaveCount(0);
    const payment = page.locator('[data-course-receipt-review-target="payments"]');
    const account = payment.locator('[data-payment-account]').first();
    await account.selectOption({ label: 'Compte courant' });
    await expect.poll(() => payment.locator('[data-payment-operation]').first().inputValue()).toBe('new');
    const save = page.getByRole('button', { name: 'Confirmer le ticket' }).first();
    await save.click();
    const question = page.locator('[data-review-unfiled]');
    await expect(question).toContainText('4,00 €');
    await expect(question.locator('select')).toHaveValue('');
    // La page revient sur la question, message a cote et marque d'erreur.
    await expect(question.locator('select')).toBeFocused();
    await expect(question.locator('select')).toHaveAttribute('aria-invalid', 'true');
    await expect(question.locator('select')).toBeInViewport();
    await expect(page.locator('#review-refusal-1')).toBeInViewport();
    await expect.poll(async () => (await question.locator('select').boundingBox()).height).toBeGreaterThanOrEqual(44);
    expect(await fits()).toBe(true);
    await question.scrollIntoViewIfNeeded();
    await page.screenshot({ path: info.outputPath('sans-famille.png') });
    await question.locator('select').selectOption({ label: 'Loisirs et sorties' });
    await page.getByRole('button', { name: 'Confirmer le ticket' }).first().click();
    await expect(page).toHaveURL(new RegExp('/courses/receipts/' + data.unfiled + '$'));

    await page.goto('/courses/categories');
    const choice = page.locator('#categorie-par-defaut');
    await expect(choice).toContainText('Famille encore rattachée à cette catégorie archivée : Épicerie');
    expect(await fits()).toBe(true);
    for (const target of await choice.locator('select, button').all()) expect((await target.boundingBox()).height).toBeGreaterThanOrEqual(44);
    await choice.screenshot({ path: info.outputPath('par-defaut.png') });
    await choice.locator('select').selectOption({ label: 'Loisirs et sorties' });
    await choice.getByRole('button', { name: 'La prendre par défaut et y rattacher cette famille' }).click();
    await expect(page.locator('#categorie-par-defaut')).toHaveCount(0);

    // Familles fournies dont la categorie de la Banque n'existe pas sous son nom.
    const families = page.locator('#familles-a-rattacher');
    const stationery = families.locator('li').filter({ hasText: '« Papeterie », famille à ajouter' });
    await expect(stationery).toContainText('aucune catégorie en service ne porte le nom « Papeterie » dans la Banque');
    await expect(stationery.locator('select')).toHaveValue('');
    expect(await fits()).toBe(true);
    for (const target of await families.locator('select, button').all()) expect((await target.boundingBox()).height).toBeGreaterThanOrEqual(44);
    await families.screenshot({ path: info.outputPath('familles.png') });
    await stationery.locator('select').selectOption({ label: 'Loisirs et sorties' });
    await stationery.getByRole('button', { name: 'Ajouter cette famille' }).click();
    await expect(stationery).toHaveCount(0);
    await expect(page.locator('main')).toContainText('Papeterie');
});
