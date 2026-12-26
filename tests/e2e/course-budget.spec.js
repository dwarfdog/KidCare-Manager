const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { openGate } = require('./support/gate');

// « Budget courses »: saisie dans les reglages, ecran Depenses, ligne sous le total de « Mes courses », sans reseau
// compris. Les tests se suivent: le premier fixe l'objectif. Captures dans BUDGET_OUTPUT (sinon dans les resultats de
// Playwright).
test.describe.configure({ mode: 'serial' });

const PORT = Number(process.env.E2E_PORT || 8091);
const output = (info, name) => {
    const directory = process.env.BUDGET_OUTPUT;
    if (!directory) return info.outputPath(name);
    fs.mkdirSync(directory, { recursive: true });
    return path.join(directory, name);
};
const PHONE = { width: 360, height: 800 };
const DESKTOP = { width: 1920, height: 1080 };
const noSideScroll = (page) => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth);
const shop = (page, expression) => page.evaluate((code) => new Function('shop', 'return ' + code)(window.Alpine.$data(document.querySelector('[x-data="courseShop"]'))), expression);
const french = (date) => date.toLocaleDateString('fr-FR');

let gate;

test.beforeAll(async () => {
    const result = spawnSync('php', [path.join(__dirname, '..', 'Fixtures', 'prepare_budget_e2e.php')], { cwd: path.join(__dirname, '..', '..'), env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error(`Preparation du budget impossible:\n${result.stdout}\n${result.stderr}`);
    gate = await openGate(PORT + 100, PORT);
});
test.afterAll(async () => { await gate.stop(); });

const login = async (page, base = '') => {
    await page.goto(base + '/login');
    await page.getByLabel('Identifiant').fill('e2e-parent');
    await page.getByLabel('Mot de passe').fill('e2e-password');
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).toHaveURL(base + '/');
};

test('the target is set on a phone, then read on the spending screen', async ({ page }, info) => {
    await login(page);
    await page.setViewportSize(PHONE);
    await page.goto('/courses/dashboard');
    await expect(page.locator('#budget-courses')).toContainText('Fixez un objectif de dépenses');
    await page.getByRole('link', { name: 'Fixer un objectif' }).click();
    const section = page.locator('#budget-courses');
    await expect(section.getByLabel('Objectif global par période (€)')).toHaveValue('');
    await section.getByLabel('Objectif global par période (€)').fill('400');
    await section.getByLabel('Objectif de la famille Boissons, en euros (facultatif)').fill('50');
    await section.getByLabel('Hygiène & Beauté', { exact: true }).uncheck();
    expect(await noSideScroll(page)).toBe(true);
    for (const box of await section.locator('label:has([type="checkbox"]), input[type="text"], button').evaluateAll((all) => all.map((one) => one.getBoundingClientRect().height))) expect(box).toBeGreaterThanOrEqual(44);
    await section.scrollIntoViewIfNeeded();
    await page.screenshot({ path: output(info, 'reglages-360.png') });
    await section.getByRole('button', { name: 'Enregistrer le budget courses' }).click();
    await expect(section.getByLabel('Objectif global par période (€)')).toHaveValue('400,00');

    await page.goto('/courses/dashboard');
    await expect(section).toContainText('dépensés sur un objectif de 400,00 €');
    await expect(section.locator('[data-budget-estimate]')).toContainText(/environ \d+\s€ = \d+\s€ dépensés \+ \d+\s€ d'habitude sur les 9 jours restants/);
    await expect(section.locator('[data-budget-outside]')).toContainText('Hors budget : 40,00 €');
    await expect(section.locator('[data-budget-pending]')).toContainText('1 ticket à relire n\'est pas compté (total lu : 84,10 €)');
    await expect(section.locator('[data-budget-families] li').first()).toContainText('Objectif dépassé de 12 €');
    for (const [size, name] of [[PHONE, 'depenses-360.png'], [DESKTOP, 'depenses-1920.png']]) {
        await page.setViewportSize(size);
        expect(await noSideScroll(page)).toBe(true);
        await page.screenshot({ path: output(info, name), fullPage: true });
    }
    await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
    await page.screenshot({ path: output(info, 'depenses-sombre-1920.png') });
    await page.setViewportSize(PHONE);
    await page.getByRole('link', { name: 'Période précédente' }).click();
    await expect(section).toContainText('Aucun objectif n\'était fixé pour cette période.');
    expect(await noSideScroll(page)).toBe(true);
    await page.goto('/');
    await expect(page.locator('[data-home-course-budget]')).toContainText('sur 400,00 €');
});

test('the list says what is left and what it still asks for', async ({ page, context }, info) => {
    await login(page);
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.setViewportSize(DESKTOP);
    await page.goto('/courses');
    const line = page.locator('aside[aria-label="Ma liste"] [data-course-budget]');
    await expect(line).toContainText(/Budget courses · Reste \d+\s€ sur 400\s€ · cette liste : environ \d+\s€ encore à prendre/);
    await expect(page.locator('[data-budget-pill]').first()).toBeVisible();
    await page.screenshot({ path: output(info, 'liste-1920.png') });

    // Une ligne prise n'est plus « à prendre »; le total de la liste, lui, ne change pas.
    const before = await shop(page, 'shop.budgetToTake.total');
    const total = await shop(page, 'shop.readingTotal');
    const id = await shop(page, 'shop.listItems.find((row) => shop.priceOf(row)).id');
    const price = await shop(page, `shop.priceOf(shop.listItems.find((row) => row.id === '${id}')).total`);
    await shop(page, `shop.toggle(shop.listItems.find((row) => row.id === '${id}'), null)`);
    await expect.poll(() => shop(page, 'shop.budgetToTake.total')).toBeCloseTo(before - price, 2);
    expect(await shop(page, 'shop.readingTotal')).toBeCloseTo(total, 2);

    await page.setViewportSize(PHONE);
    await page.getByRole('button', { name: /Ma liste/ }).click();
    await expect(line).toBeVisible();
    expect(await noSideScroll(page)).toBe(true);
    await page.screenshot({ path: output(info, 'liste-360.png') });
    await page.getByRole('button', { name: /À voir/ }).first().click();
    await expect(page.locator('[data-budget-pill]').first()).toBeVisible();
    expect(await noSideScroll(page)).toBe(true);
    await page.getByRole('button', { name: 'En magasin' }).click();
    await expect(page.locator('section[aria-label="Ma liste en magasin"] [data-course-budget]')).toBeVisible();
    expect(await noSideScroll(page)).toBe(true);
    await page.screenshot({ path: output(info, 'magasin-360.png') });
    await page.getByRole('button', { name: 'Retour à la préparation de la liste' }).click();

    // Le ton et le texte suivent les chiffres.
    await shop(page, 'shop.state.budget.spent = 399');
    await expect(line).toContainText('Avec cette liste, l\'objectif serait dépassé d\'environ');
    await expect(line).toHaveClass(/text-amber-800/);
    await shop(page, 'shop.state.budget.spent = 423');
    await expect(line).toContainText(/Objectif de 400\s€ dépassé de 23\s€/);
    await expect(line).toHaveClass(/text-rose-700/);

    // Sans reseau: la date du dernier chiffre connu; et une fois la periode finie, il n'est plus donne pour la
    // nouvelle.
    await shop(page, 'shop.state.budget.spent = 300');
    await context.setOffline(true);
    await expect(line).toContainText(new RegExp('Reste 100\\s€ sur 400\\s€ au ' + french(new Date())));
    await shop(page, 'shop.panelDay = shop.panelDay + 10');
    await expect(line).toContainText('Une nouvelle période de paie a commencé');
    await context.setOffline(false);
    expect(errors).toEqual([]);
});

test('the page reopened without network still shows the last known figure and its date', async ({ page }, info) => {
    await login(page, gate.url);
    await page.setViewportSize(PHONE);
    await page.goto(gate.url + '/courses');
    await page.evaluate(async () => { await navigator.serviceWorker.ready; });
    await page.waitForFunction(() => navigator.serviceWorker.controller !== null);
    await page.goto(gate.url + '/courses');
    await expect.poll(() => page.evaluate(async () => Boolean(await caches.match('/courses', { ignoreVary: true }))), { timeout: 20_000 }).toBe(true);
    gate.close();
    await page.goto(gate.url + '/courses');
    await expect(page.locator('.app-network')).toContainText('Hors ligne', { timeout: 20_000 });
    await page.getByRole('button', { name: /Ma liste/ }).click();
    const line = page.locator('aside[aria-label="Ma liste"] [data-course-budget]');
    await expect(line).toContainText(new RegExp('sur 400\\s€ au ' + french(new Date())));
    await page.screenshot({ path: output(info, 'liste-hors-ligne-360.png') });
    gate.open();
});
