const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// Le releve de prix de bout en bout: choix, fichier telecharge, rempli, apercu, confirmation. A lancer seul (la liste
// inventee de ShopListFixture ne se charge qu'une fois par base). Captures et fichiers dans PRICE_SURVEY_OUTPUT.
const root = path.join(__dirname, '..', '..');
const output = (info, name) => {
    const directory = process.env.PRICE_SURVEY_OUTPUT;
    if (!directory) return info.outputPath(name);
    fs.mkdirSync(directory, { recursive: true });
    return path.resolve(directory, name);
};
const php = (...args) => {
    const result = spawnSync('php', args, { cwd: root, env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error(result.stdout + '\n' + result.stderr);
    return result.stdout.trim();
};

test.beforeAll(() => { php(path.join(root, 'tests', 'Fixtures', 'prepare_shop_e2e.php')); });

const noSideScroll = (page) => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth);

test('a survey is chosen, downloaded, filled, previewed then recorded', async ({ page, context }, info) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.setViewportSize({ width: 1920, height: 1080 });
    await page.goto('/login');
    await page.getByLabel('Identifiant').fill('e2e-parent');
    await page.getByLabel('Mot de passe').fill('e2e-password');
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).toHaveURL('/');

    // Depuis la liste: elle est deja choisie.
    await page.goto('/courses');
    await page.screenshot({ path: output(info, 'liste-ordinateur.png') });
    await expect(page.getByRole('link', { name: 'Relevé de prix (Excel)' })).toHaveCount(0);
    await page.getByRole('button', { name: 'Listes de courses' }).click();
    const link = page.getByRole('link', { name: 'Relevé de prix (Excel)' });
    await link.click();
    await expect(page).toHaveURL(/price-survey\?list=/);
    const download = page.getByRole('button', { name: 'Télécharger le fichier Excel' });
    const size = page.locator('[data-course-price-survey-target="size"]');
    await expect(size).toHaveText('Le fichier aura 49 lignes d\'articles et 8 colonnes (2 pour l\'article, 3 par magasin).');
    await page.screenshot({ path: output(info, 'choix-ordinateur.png'), fullPage: true });

    // Familles, sous-categories, types: cocher une famille coche ses types, un type decoche la laisse a demi.
    await page.getByRole('radio', { name: /Des familles/ }).check();
    await expect(download).toBeDisabled();
    const family = page.getByRole('checkbox', { name: 'Toute la famille Épicerie salée' });
    await family.check();
    await expect(size).toContainText('5 lignes d\'articles');
    await page.locator('summary').filter({ has: family }).click({ position: { x: 5, y: 10 } });
    await page.locator('details[open] details > summary').first().click({ position: { x: 5, y: 10 } });
    await page.getByRole('checkbox', { name: /^Coquillettes/ }).uncheck();
    await expect(size).toContainText('3 lignes d\'articles');
    expect(await family.evaluate((box) => box.indeterminate)).toBe(true);
    await page.setViewportSize({ width: 360, height: 800 });
    expect(await noSideScroll(page)).toBe(true);
    await page.screenshot({ path: output(info, 'choix-telephone.png'), fullPage: true });
    await page.setViewportSize({ width: 1920, height: 1080 });

    await page.getByRole('radio', { name: /Tout le catalogue/ }).check();
    const [file] = await Promise.all([page.waitForEvent('download'), download.click()]);
    expect(file.suggestedFilename()).toMatch(/^releve-prix-\d{4}-\d{2}-\d{2}\.xlsx$/);
    const empty = output(info, 'releve-vide.xlsx');
    await file.saveAs(empty);

    // Sans reseau: les boutons attendent, et la page le dit.
    await context.setOffline(true);
    await page.evaluate(() => fetch('/offline/ping').catch(() => null));
    await expect(page.locator('[data-course-price-survey-target="offline"]')).toBeVisible();
    await expect(download).toBeDisabled();
    await expect(page.getByRole('button', { name: 'Voir l\'aperçu' })).toBeDisabled();
    await context.setOffline(false);
    await page.reload();

    const filled = output(info, 'releve-rempli.xlsx');
    php(path.join(root, 'tests', 'Fixtures', 'fill_price_survey.php'), empty, filled);
    await page.getByLabel(/Fichier \.xlsx rempli/).setInputFiles(filled);
    await page.getByRole('button', { name: 'Voir l\'aperçu' }).click();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('Aperçu du relevé de prix');
    await page.screenshot({ path: output(info, 'apercu-ordinateur.png'), fullPage: true });
    await page.setViewportSize({ width: 360, height: 800 });
    expect(await noSideScroll(page)).toBe(true);
    await page.screenshot({ path: output(info, 'apercu-telephone.png'), fullPage: true });

    const ready = await page.locator('[data-survey-group="ok"] li').count();
    expect(ready).toBeGreaterThan(0);
    await expect(page.locator('[data-survey-group="check"] li')).toHaveCount(1);
    await expect(page.locator('[data-survey-group="blocked"]')).toContainText('Prix illisible');
    const save = page.getByRole('button', { name: 'Enregistrer les prix cochés' });
    await expect(page.locator('[data-course-price-survey-preview-target="count"]')).toContainText(ready + ' prix ser');
    await page.locator('[data-survey-group="ok"] input[data-action*="#all"]').uncheck();
    await expect(save).toBeDisabled();
    await page.locator('[data-survey-group="ok"] input[data-action*="#all"]').check();
    await save.click();
    await expect(page).toHaveURL(/\/courses\/price-survey$/);
    await expect(page.getByText(/enregistrés? : vos comparaisons/)).toBeVisible();

    // Le meme fichier renvoye: tout ce qui a ete garde est reconnu.
    await page.getByLabel(/Fichier \.xlsx rempli/).setInputFiles(filled);
    await page.getByRole('button', { name: 'Voir l\'aperçu' }).click();
    await expect(page.locator('[data-survey-group="same"] li')).toHaveCount(ready);
    await expect(page.locator('[data-survey-group="ok"]')).toHaveCount(0);

    // Sans date dans le fichier: elle est demandee, aujourd'hui propose; un releve deja enregistre a une autre date est
    // dit.
    const undated = output(info, 'releve-rempli-sans-date.xlsx');
    php(path.join(root, 'tests', 'Fixtures', 'fill_price_survey.php'), empty, undated, 'sans-date');
    await page.goto('/courses/price-survey');
    await page.getByLabel(/Fichier \.xlsx rempli/).setInputFiles(undated);
    await page.getByRole('button', { name: 'Voir l\'aperçu' }).click();
    const date = page.getByLabel('Date du relevé chez Auchan Exempleville');
    await expect(date).toHaveValue(await date.getAttribute('max'));
    expect(await noSideScroll(page)).toBe(true);
    await page.screenshot({ path: output(info, 'date-telephone.png'), fullPage: true });
    await page.getByRole('button', { name: 'Voir l\'aperçu' }).click();
    await expect(page.getByText(/à une autre date \(/)).toBeVisible();
    await page.screenshot({ path: output(info, 'apercu-autre-date-telephone.png'), fullPage: true });
    await page.getByRole('button', { name: 'Changer la date' }).click();
    const day = new Date(await date.getAttribute('max') + 'T12:00:00Z');
    day.setUTCDate(day.getUTCDate() - 1);
    await date.fill(day.toISOString().slice(0, 10));
    await page.getByRole('button', { name: 'Voir l\'aperçu' }).click();
    await expect(page.locator('[data-survey-group="same"] li')).toHaveCount(ready);
    expect(errors).toEqual([]);
});
