const { test, expect } = require('@playwright/test');
const fs = require('node:fs');
const path = require('node:path');

const fixture = () => JSON.parse(fs.readFileSync(process.env.E2E_FIXTURE || path.join(__dirname, '..', '..', 'var', 'e2e-fixture.json'), 'utf8'));

test.beforeEach(async ({ page }) => {
    await page.goto('/login');
    await page.getByLabel('Identifiant').fill('e2e-parent');
    await page.getByLabel('Mot de passe').fill('e2e-password');
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).toHaveURL('/');
});

test('filters without reload, paginates and focuses a created operation', async ({ page }) => {
    const account = fixture().account;
    await page.goto(`/bank/accounts/${account}`);

    // 50 operations par page.
    await expect(page.locator('#real-transactions .bank-transaction-row')).toHaveCount(50);
    await expect(page.locator('#real-transactions')).toContainText('55 opérations');
    await expect(page.locator('#real-transactions')).toContainText('Page 1 / 2');

    // Les filtres sont replies par defaut.
    await page.locator('#real-transactions').getByRole('button', { name: 'Filtres' }).click();
    const responsePromise = page.waitForResponse((response) => response.url().includes('/transactions/real') && response.ok());
    await page.locator('select[name="real_type"]').selectOption('income');
    await responsePromise;
    await expect(page).toHaveURL(/real_type=income/);
    await expect(page.locator('#real-transactions .bank-transaction-row')).toHaveCount(27);
    await expect(page.locator('#real-transactions')).toContainText('27 opérations');

    await page.goto(`/bank/transactions/new?account=${account}`);
    await page.getByRole('button', { name: 'Dépense', exact: true }).click();
    await page.locator('input[name="bank_transaction[label]"]').fill('Operation ciblee E2E');
    await page.locator('input[name="bank_transaction[amount]"]').fill('12.34');
    await page.locator('input[name="bank_transaction[date]"]').fill(new Date().toISOString().slice(0, 10));
    await page.locator('form[name="bank_transaction"] button:not([type="button"]):not([name])').click();

    await expect(page).toHaveURL(new RegExp(`/bank/accounts/${account}\\?focus=`));
    const focused = page.locator('.bank-transaction-row.is-focused');
    await expect(focused).toContainText('Operation ciblee E2E');
});

test('bank pages render their charts without any script error', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));

    const pages = [
        '/bank', '/bank/transactions', '/bank/transactions?range=all&list_q=operation', '/bank/transactions/categorize',
        '/bank/loans', '/bank/loans/capacity', '/bank/loans/terms', '/bank/recurring', '/bank/calendar', '/bank/forecast',
        '/bank/analytics', '/bank/analytics?view=categories', '/bank/analytics?grain=pay', '/bank/report', '/bank/budget-split',
        '/bank/goals', '/bank/savings/convert', '/bank/budgets', '/bank/household', '/bank/balance-check', '/bank/import',
        '/bank/sync', '/bank/alerts',
    ];
    for (const url of pages) {
        const response = await page.goto(url);
        expect(response.status(), url).toBe(200);
        await page.waitForLoadState('networkidle');
    }

    await page.goto('/bank/forecast');
    await expect(page.locator('canvas').first()).toBeVisible();
    expect(errors).toEqual([]);
});

test('the category list follows the direction of the operation', async ({ page }) => {
    await page.goto('/bank/transactions/new');
    const category = page.locator('select[name="bank_transaction[category]"]');
    await expect(category.locator('optgroup')).not.toHaveCount(0);

    await page.getByRole('button', { name: 'Entrée', exact: true }).click();
    await expect(category.locator('optgroup[label="Dépenses"]')).toBeHidden();
    // La nature d'une entree n'est demandee que pour une entree.
    await page.getByRole('button', { name: /Plus d'options/ }).click();
    await expect(page.locator('select[name="bank_transaction[nature]"]')).toBeVisible();
    await page.getByRole('button', { name: 'Dépense', exact: true }).click();
    await expect(page.locator('select[name="bank_transaction[nature]"]')).toBeHidden();
});

test('the categories offered follow the direction and the nature, and a chosen one is never replaced', async ({ page }) => {
    for (const [name, type] of [['Bricolage', 'expense'], ['Loisirs', 'expense'], ['Primes', 'income']]) {
        await page.goto('/bank/categories');
        await page.locator('input[name="bank_category[name]"]').fill(name);
        await page.locator('select[name="bank_category[type]"]').selectOption(type);
        await page.locator('form[name="bank_category"]').getByRole('button', { name: 'Ajouter' }).click();
        await expect(page.locator('main')).toContainText(name);
    }
    await page.goto('/bank/transactions/new');
    const category = page.locator('select[name="bank_transaction[category]"]');
    await expect(category.locator('optgroup[label="Dépenses"]')).toBeEnabled();
    await expect(category.locator('optgroup[label="Revenus"]')).toBeDisabled();
    await page.getByRole('button', { name: 'Entrée', exact: true }).click();
    await expect(category.locator('optgroup[label="Dépenses"]')).toBeDisabled();
    await expect(category.locator('optgroup[label="Revenus"]')).toBeEnabled();
    await page.getByRole('button', { name: /Plus d'options/ }).click();
    await page.locator('select[name="bank_transaction[nature]"]').selectOption('refund');
    await expect(category.locator('optgroup[label="Dépenses"]')).toBeEnabled();
    await expect(category.locator('optgroup[label="Revenus"]')).toBeDisabled();

    // Une categorie choisie reste visible et choisie quand le sens change; les autres du groupe disparaissent.
    const expense = category.locator('optgroup[label="Dépenses"] option').first();
    const chosen = await expense.getAttribute('value');
    await category.selectOption(chosen);
    await page.locator('select[name="bank_transaction[nature]"]').selectOption('income');
    await expect(category).toHaveValue(chosen);
    await expect(category.locator('optgroup[label="Dépenses"] option:enabled')).toHaveCount(1);

    await page.goto('/bank/recurring');
    const recurring = page.locator('select[name="bank_recurring_rule[category]"]');
    await expect(recurring.locator('optgroup[label="Revenus"]')).toBeDisabled();
    await expect(recurring.locator('optgroup[label="Dépenses"]')).toBeEnabled();
});

test('an operation is verified in one click, undone, and batch actions follow the selection', async ({ page }) => {
    await page.goto('/bank/transactions?range=all');
    const pending = page.locator('form[data-controller="bank-verify"]');
    const before = await pending.count();
    expect(before).toBeGreaterThan(0);

    // Un clic verifie sans fenetre ni rechargement, et un message propose d'annuler.
    await pending.first().locator('button').click();
    const toast = page.locator('.bank-toast');
    await expect(toast).toContainText('Opération vérifiée');
    await expect(page.locator('.swal2-popup')).toHaveCount(0);
    await toast.getByRole('button', { name: 'Annuler' }).click();
    await expect(toast).toContainText('Vérification annulée');
    await page.reload();
    await expect(pending).toHaveCount(before);

    // La barre d'actions n'apparait qu'avec une selection, et la verification par lot demande confirmation.
    const bar = page.locator('[data-bank-batch-target="bar"]');
    await expect(bar).toBeHidden();
    await page.locator('input[data-bank-batch-target="checkbox"]').first().check();
    await expect(bar).toBeVisible();
    await expect(bar).toContainText('1 opération');
    await bar.locator('button[data-action="bank-batch#verify"]').click();
    await expect(page.locator('.swal2-popup')).toContainText('Vérifier 1 opération');
    await page.locator('.swal2-popup').getByRole('button', { name: 'Annuler' }).click();
});

test('the entry panel opens over the list and the dark theme follows on every page', async ({ page }) => {
    await page.goto('/bank/transactions');
    // Le bouton de la page (la barre du haut a aussi un lien « Nouveau », dans un menu ferme).
    await page.locator('main a[href*="/bank/transactions/new"]').first().click();
    const panel = page.getByRole('dialog', { name: 'Nouvelle opération' });
    await expect(panel).toBeVisible();
    await expect(panel.locator('input[name="bank_transaction[label]"]')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(panel).toBeHidden();

    // Sur ordinateur, le bouton de theme est directement dans la barre du haut.
    const toggle = page.locator('[data-controller="theme"]:visible').first();
    await toggle.click();
    await toggle.click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    await page.goto('/');
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    await page.goto('/care/planning');
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
});

test('the bank categories page asks for the internal transfer category on a narrow screen', async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 800 });
    await page.goto('/bank/transfers/new');
    const notice = page.locator('[data-reference-notice="transfer"]');
    await expect(notice).toBeVisible();
    await notice.getByRole('link').click();
    await expect(page).toHaveURL(/\/bank\/categories#categorie-transfer/);
    const question = page.locator('[data-reference-question="transfer"]');
    await expect(question).toContainText('créez-en une');

    await page.locator('input[name="bank_category[name]"]').fill('Mouvements');
    await page.locator('select[name="bank_category[type]"]').selectOption('transfer');
    await page.locator('form[name="bank_category"]').getByRole('button', { name: 'Ajouter' }).click();
    const select = question.locator('select');
    await expect(select).toHaveValue('');
    for (const control of [select, question.getByRole('button')]) {
        expect((await control.boundingBox()).height).toBeGreaterThanOrEqual(44);
    }
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(360);
    await select.selectOption({ label: 'Mouvements' });
    await question.getByRole('button').click();
    await expect(question).toHaveCount(0);
    await page.goto('/bank/transfers/new');
    await expect(notice).toHaveCount(0);
});
