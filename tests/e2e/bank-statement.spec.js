const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { signIn } = require('./support/typing');
const { small } = require('./support/touch');

// Apercu d'un releve: toutes les operations possibles de chaque ligne, et les autres propositions refaites d'apres un
// choix fait a la main. Compte a part, invente (tests/Fixtures/prepare_receipt_payment_e2e.php).
const root = path.resolve(__dirname, '../..');
let data = {};

test.use({ serviceWorkers: 'block', viewport: { width: 360, height: 740 } });

test.beforeAll(() => {
    const result = spawnSync(process.env.PHP_BINARY || 'php', ['tests/Fixtures/prepare_receipt_payment_e2e.php'], { cwd: root, env: process.env, encoding: 'utf8' });
    if (result.error || result.status !== 0) throw new Error(result.error ? result.error.message : result.stdout + result.stderr);
    data = JSON.parse(result.stdout.slice(result.stdout.lastIndexOf('{')));
});

const picked = (select) => select.evaluate((element) => element.selectedOptions[0]?.textContent.trim() || '');

test('a choice made by hand gives the other lines a new proposal, and no operation goes to two lines', async ({ page }, info) => {
    await signIn(page, data.account);
    await page.goto('/bank/import');
    const form = page.locator('form[enctype="multipart/form-data"]');
    await form.locator('select[name="account"]').selectOption({ label: 'Livret' });
    await form.locator('input[type="file"]').setInputFiles({ name: 'releve.csv', mimeType: 'text/csv', buffer: Buffer.from('Date;Libelle;Montant\n06/06/2026;CB A;-20,00\n07/06/2026;CB B;-20,00\n') });
    await form.locator('button:not([type="button"])').click();
    await page.waitForURL('**/bank/incoming/*');
    const operation = (index) => page.locator(`select[name="operation[${index}]"]`);
    const action = (index) => page.locator(`select[name="action[${index}]"]`);
    const status = page.locator('[data-bank-incoming-target="status"]');
    expect(await picked(operation(0))).toContain('Achat un, du 06/06/2026 (réalisée)');
    expect(await picked(operation(1))).toContain('Achat deux');
    await expect(operation(0).locator('option')).toHaveCount(2);
    expect(await small(page), 'cibles sous 44 px').toEqual([]);

    await operation(0).selectOption({ index: 1 });
    await expect(status).toContainText('La proposition d\'une autre ligne a changé');
    expect(await picked(operation(0))).toContain('Achat deux');
    expect(await picked(operation(1))).toContain('Achat un');

    // La meme operation choisie ensuite pour l'autre ligne: la premiere la perd.
    await operation(1).selectOption({ label: await operation(1).locator('option', { hasText: 'Achat deux' }).textContent() });
    await expect(status).toContainText('L\'opération choisie l\'était déjà pour une autre ligne');
    expect(await picked(operation(0))).toContain('Achat un');
    expect(await picked(operation(1))).toContain('Achat deux');

    // Une ligne ignoree rend son operation; le choix deja fait reste.
    await action(0).selectOption('ignore');
    await expect(status).toContainText('ne changent pas');
    await expect(action(1)).toHaveValue('match');
    await action(0).selectOption('match');
    await expect(status).toContainText('Votre choix est retenu');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    await page.screenshot({ path: info.outputPath('releve.png'), fullPage: true });

    // Sans reponse du serveur, rien ne part.
    await page.route('**/bank/incoming/*', (route) => (route.request().method() === 'POST' ? route.abort() : route.continue()));
    await operation(0).selectOption({ index: 1 });
    await expect(status).toContainText('n\'ont pas pu être révisées');
    await expect(page.getByRole('button', { name: 'Intégrer ces opérations' })).toBeDisabled();
    await page.unroute('**/bank/incoming/*');
    await status.getByRole('button', { name: 'Réessayer' }).click();
    await expect(status).toContainText('Votre choix est retenu');
    expect(await picked(operation(0))).toContain('Achat deux');
    expect(await picked(operation(1))).toContain('Achat un');
    await page.getByRole('button', { name: 'Intégrer ces opérations' }).click();
    await page.waitForURL('**/bank/accounts/*');
    await expect(page.locator('body')).toContainText('2 rapprochées avec une opération existante');
});
