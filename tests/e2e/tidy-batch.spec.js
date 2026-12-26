const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// Rangement complet par lot depuis le Journal de Claude: estimation, confirmation, attente, annulation. Rien ne part
// chez Claude: le serveur de test a des lots factices (tests/Support/FakeAiBatchClient.php), qui restent en attente.
const SIZES = [{ width: 1920, height: 1080, name: 'ordinateur' }, { width: 360, height: 800, name: 'telephone' }];
const NAME = 'Ranger tout le catalogue (par lot, -50 %)';
const output = (info, name) => {
    const directory = process.env.SHOP_LIST_OUTPUT;
    if (!directory) return info.outputPath(name);
    fs.mkdirSync(directory, { recursive: true });
    return path.join(directory, name);
};
const noSideScroll = (page) => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth);

test.beforeAll(() => {
    const result = spawnSync('php', [path.join(__dirname, '..', 'Fixtures', 'prepare_tidy_e2e.php')], { cwd: path.join(__dirname, '..', '..'), env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error(`Preparation impossible:\n${result.stdout}\n${result.stderr}`);
});

test('the complete tidy is announced, confirmed, awaited and cancelled', async ({ page }, info) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    const posts = [];
    page.on('request', (request) => { if (request.method() === 'POST') posts.push(new URL(request.url()).pathname); });
    await page.goto('/login');
    await page.getByLabel('Identifiant').fill('e2e-parent');
    await page.getByLabel('Mot de passe').fill('e2e-password');
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).toHaveURL('/');
    posts.length = 0;

    const button = page.getByRole('button', { name: NAME });
    const dialog = page.getByRole('dialog', { name: 'Ranger tout le catalogue ?' });
    for (const size of SIZES) {
        await page.setViewportSize(size);
        await page.goto('/courses/journal');
        const card = page.locator('section[aria-labelledby="journal-rangement"]');
        await expect(card).toContainText(/Estimation haute : \d+,\d\d\s\$ pour \d+ articles/);
        await expect(button).toBeEnabled();
        expect((await button.boundingBox()).height).toBeGreaterThanOrEqual(44);
        expect(await noSideScroll(page)).toBe(true);
        await card.screenshot({ path: output(info, 'rangement-annonce-' + size.name + '.png') });
        // Refuser la confirmation n'envoie rien.
        await button.click();
        await expect(dialog).toContainText(/Estimation haute : \d+,\d\d\s\$, sur votre budget Claude du mois/);
        await page.screenshot({ path: output(info, 'rangement-confirmation-' + size.name + '.png') });
        await dialog.getByRole('button', { name: 'Annuler' }).click();
        await expect(dialog).toBeHidden();
        expect(posts).toEqual([]);
    }

    // Sur telephone: envoi, attente, bouton eteint.
    await button.click();
    await dialog.getByRole('button', { name: 'Envoyer à Claude' }).click();
    await expect(page.getByText('En attente de Claude.')).toBeVisible();
    await expect(page.getByText(/résultat attendu sous 1 h le plus souvent, 24 h au plus/).first()).toBeVisible();
    expect(posts).toEqual(['/courses/journal/ranger-tout']);
    await expect(button).toBeDisabled();
    await expect(page.getByText('Un rangement complet est déjà en cours.')).toBeVisible();
    const cancel = page.getByRole('button', { name: 'Annuler le rangement' });
    expect((await cancel.boundingBox()).height).toBeGreaterThanOrEqual(44);
    await page.locator('section[aria-labelledby="journal-rangement"]').screenshot({ path: output(info, 'rangement-attente-telephone.png') });

    await cancel.click();
    await page.getByRole('dialog', { name: 'Annuler ce rangement ?' }).getByRole('button', { name: 'Annuler le rangement' }).click();
    await expect(page.getByText('Annulation demandée : Claude finit ce qu\'il avait commencé.')).toBeVisible();
    await expect(page.getByText(/Aucune famille sur \d+ rangée avant l'annulation/)).toBeVisible();
    await expect(button).toBeDisabled();
    expect(errors).toEqual([]);
});
