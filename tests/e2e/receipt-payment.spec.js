const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { signIn } = require('./support/typing');

// Paiement d'un ticket: le compte choisi a la main, l'operation creee par le ticket qui change de compte, la charge
// anticipee proposee pour une depense a creer; et la reduction d'une image haute avant son envoi.
// Compte a part, invente (tests/Fixtures/prepare_receipt_payment_e2e.php).
const root = path.resolve(__dirname, '../..');
const php = process.env.PHP_BINARY || 'php';
let data = {};

test.describe.configure({ mode: 'serial' });
test.use({ serviceWorkers: 'block', viewport: { width: 360, height: 740 } });

test.beforeAll(() => {
    const result = spawnSync(php, ['tests/Fixtures/prepare_receipt_payment_e2e.php'], { cwd: root, env: process.env, encoding: 'utf8' });
    if (result.error || result.status !== 0) throw new Error(result.error ? result.error.message : result.stdout + result.stderr);
    data = JSON.parse(result.stdout.slice(result.stdout.lastIndexOf('{')));
});

const parts = (page) => ({
    account: page.locator('[data-payment-account]').first(),
    operation: page.locator('[data-payment-operation]').first(),
    hint: page.locator('[data-payment-hint]').first(),
    charge: page.locator('[data-payment-charge-block]').first(),
});
const picked = (select) => select.evaluate((element) => element.selectedOptions[0]?.textContent.trim() || '');
const fits = (page) => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth);

test('the account chosen by hand stays, and an operation of another account is not selected in its place', async ({ page }) => {
    await signIn(page, data.account);
    await page.goto('/courses/receipts/' + data.elsewhere + '/review');
    const { account, operation, hint } = parts(page);
    await expect(hint).toContainText('elle est sélectionnée, sur le compte « Compte joint »');
    expect(await picked(account)).toBe('Compte joint');

    await account.selectOption({ label: 'Compte courant' });
    await expect(hint).toContainText('mais sur un autre compte (Compte joint');
    expect(await picked(account)).toBe('Compte courant');
    await expect(operation).toHaveValue('');
    expect(await fits(page)).toBe(true);

    // L'operation choisie ensuite a la main apporte son compte.
    await operation.selectOption(await operation.locator('option', { hasText: 'MARCHE EXEMPLE' }).getAttribute('value'));
    expect(await picked(account)).toBe('Compte joint');

    // Compte choisi a l'envoi du ticket: garde des l'ouverture.
    await page.goto('/courses/receipts/' + data.chosen + '/review');
    await expect(hint).toContainText('mais sur un autre compte (Compte joint');
    expect(await picked(account)).toBe('Compte courant');
    await expect(operation).toHaveValue('');
});

test('the operation created by the receipt stays selected and moves to the chosen account', async ({ page }) => {
    await signIn(page, data.account);
    await page.goto('/courses/receipts/' + data.own + '/edit');
    const { account, operation, hint } = parts(page);
    await expect(hint).toContainText('Opération créée par ce ticket');
    const own = await operation.inputValue();
    await account.selectOption({ label: 'Compte joint' });
    await expect(hint).toContainText('Elle passera du compte « Compte courant » au compte « Compte joint » à l\'enregistrement.');
    await expect(operation).toHaveValue(own);
    expect(await picked(account)).toBe('Compte joint');
    await page.getByRole('button', { name: /^Enregistrer/ }).first().click();
    await page.waitForURL('**/courses/receipts/' + data.own);
    await page.goto('/courses/receipts/' + data.own + '/edit');
    await expect(hint).toContainText('Opération créée par ce ticket');
    await expect(operation).toHaveValue(own);
    expect(await picked(account)).toBe('Compte joint');
    await expect(hint).not.toContainText('Elle passera');
});

test('an expense to create is offered the link to its anticipated charge', async ({ page }, info) => {
    await signIn(page, data.account);
    await page.goto('/courses/receipts/' + data.charge + '/review');
    const { account, operation, charge } = parts(page);
    await expect(operation).toHaveValue('new');
    await expect(charge).toBeHidden();
    await account.selectOption({ label: 'Compte courant' });
    await expect(charge).toContainText('Rattacher à la charge anticipée « Marché du mois » (60,00 € prévus');
    await expect(charge.getByRole('checkbox')).toBeChecked();
    expect(await fits(page)).toBe(true);
    await page.screenshot({ path: info.outputPath('charge.png') });
    // Un livret ne porte pas de charge.
    await account.selectOption({ label: 'Livret' });
    await expect(charge).toBeHidden();
    await account.selectOption({ label: 'Compte courant' });
    await expect(charge).toBeVisible();
    // La case decochee le reste quand la liste se recharge.
    await charge.getByRole('checkbox').uncheck();
    await account.selectOption({ label: 'Compte joint' });
    await expect(operation).toHaveValue('new');
    await account.selectOption({ label: 'Compte courant' });
    await expect(charge).toBeVisible();
    await expect(charge.getByRole('checkbox')).not.toBeChecked();
    await charge.getByRole('checkbox').check();
    await page.getByRole('button', { name: 'Confirmer le ticket' }).first().click();
    await page.waitForURL('**/courses/receipts/' + data.charge);
    await expect(page.locator('body')).toContainText('rattachée à la charge anticipée « Marché du mois »');
});

// Une image de cette taille, avec du grain (un aplat ne pese rien et n'eprouve rien).
function picture(file, width, height) {
    const code = '$i=imagecreatetruecolor((int)$argv[2],(int)$argv[3]);imagefilledrectangle($i,0,0,(int)$argv[2],(int)$argv[3],0xffffff);for($y=0;$y<$argv[3];$y+=40){imagestring($i,5,20,$y,"ARTICLE $y 1,00",0);}imagepng($i,$argv[1]);';
    const made = spawnSync(php, ['-d', 'memory_limit=1G', '-r', code, file, String(width), String(height)], { encoding: 'utf8' });
    if (made.status !== 0) throw new Error(made.stdout + made.stderr);
    return file;
}

test('a tall receipt keeps its width when the browser prepares it, and stays untouched on demand', async ({ page }, info) => {
    test.setTimeout(120_000);
    await signIn(page, data.account);
    await page.goto('/courses/upload');
    const input = page.locator('[data-course-receipt-capture-target="input"]');
    const size = () => input.evaluate(async (field) => {
        const image = await createImageBitmap(field.files[0]);
        return [image.width, image.height, field.files[0].type];
    });
    const asSent = page.locator('[name$="[asSent]"]');
    const tall = picture(info.outputPath('haut.png'), 1080, 9150);
    await input.setInputFiles(tall);
    const dialog = page.getByRole('dialog', { name: 'Recadrer la photo du ticket' });
    await expect(dialog).toBeVisible();
    await dialog.getByRole('button', { name: 'Valider' }).click();
    await expect(dialog).toBeHidden({ timeout: 30_000 });
    const [width, height] = await size();
    expect(width).toBeGreaterThanOrEqual(1050);
    expect(height).toBeGreaterThanOrEqual(8900);
    await expect(asSent).not.toHaveValue('1');

    await input.setInputFiles([]);
    await input.setInputFiles(tall);
    await expect(dialog).toBeVisible();
    await dialog.getByRole('button', { name: 'Sans retouche' }).click();
    await expect(dialog).toBeHidden({ timeout: 30_000 });
    expect(await size()).toEqual([1080, 9150, 'image/png']);
    await expect(asSent).toHaveValue('1');

    // Trop haute pour etre reduite sans perdre sa largeur: envoyee telle quelle, et la page le dit.
    await input.setInputFiles([]);
    await input.setInputFiles(picture(info.outputPath('tres-haut.png'), 1080, 24000));
    await expect(page.locator('body')).toContainText('Elle sera envoyée telle quelle, sans réduction ni recadrage.', { timeout: 30_000 });
    expect(await input.evaluate((field) => field.files[0].name)).toBe('tres-haut.png');
});
