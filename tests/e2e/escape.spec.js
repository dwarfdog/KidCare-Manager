const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { signIn } = require('./support/typing');

// Echap ferme chaque menu et chaque fenetre, meme quand le focus n'est plus dedans, et le focus revient au bouton
// d'ouverture. Un nouveau menu ou une nouvelle fenetre s'ajoute ici.
const root = path.resolve(__dirname, '../..');
let review = '';

test.use({ viewport: { width: 360, height: 740 }, hasTouch: true, isMobile: true });
test.beforeAll(() => {
    for (const fixture of ['spaces', 'catalogue', 'review', 'panels', 'day_prices']) {
        const result = spawnSync(process.env.PHP_BINARY || 'php', ['tests/Fixtures/prepare_' + fixture + '_e2e.php'], { cwd: root, env: process.env, encoding: 'utf8' });
        if (result.status !== 0) throw new Error(result.stdout + result.stderr);
        if (fixture === 'review') review = '/courses/receipts/' + JSON.parse(result.stdout.slice(result.stdout.lastIndexOf('{'))).pending;
    }
});

const button = (page, name) => page.getByRole('button', { name }).filter({ visible: true }).first();
const outside = (page) => page.evaluate(() => document.activeElement.blur());
const menu = async (page, opener, what) => {
    await opener.click();
    await expect(opener, what).toHaveAttribute('aria-expanded', 'true');
    await outside(page);
    await page.keyboard.press('Escape');
    await expect(opener, what).toHaveAttribute('aria-expanded', 'false');
    await expect(opener, what).toBeFocused();
};
const dialog = async (page, opener, name) => {
    const opened = page.getByRole('dialog', { name });
    await opener.click();
    await expect(opened).toBeVisible();
    // Le focus entre dans la fenetre une fois celle-ci affichee.
    await expect.poll(() => opened.evaluate((one) => one.contains(document.activeElement))).toBe(true);
    await outside(page);
    await page.keyboard.press('Escape');
    await expect(opened).toBeHidden();
    await expect(opener).toBeFocused();
};

test('Mes courses : menus et fenêtres', async ({ page }) => {
    test.setTimeout(90_000);
    await signIn(page, 'e2e-parent');
    await page.goto('/courses');
    await menu(page, button(page, /^Nouveau/), 'Nouveau');
    await menu(page, button(page, /^Menu personnel/), 'Menu personnel');
    await button(page, /^Ma liste/).click();
    await page.locator('[aria-controls="course-where"]').click();
    await dialog(page, button(page, 'Prix du jour'), 'Chercher les prix du jour');
    await dialog(page, button(page, 'Voir le résultat'), 'Prix du jour trouvés');
    await menu(page, button(page, 'Listes de courses'), 'Listes de courses');
    await button(page, /^\s*En magasin/).click();
    await menu(page, button(page, 'Réglages du mode en magasin'), 'Réglages du mode en magasin');
    await dialog(page, button(page, 'Ajouter un article hors catalogue'), 'Ajouter un article');
    await dialog(page, page.locator('button[aria-label^="Saisir le prix vu"]').filter({ visible: true }).first(), /.+/);
    await dialog(page, button(page, /Scanner/), 'Lire un code-barres');
});

test('magasins, fiche du catalogue, choix de l\'article', async ({ page }) => {
    test.setTimeout(90_000);
    await signIn(page, 'e2e-catalogue');
    await page.goto('/courses/stores');
    await menu(page, button(page, /^Actions pour/), 'Actions d\'un magasin');
    await page.goto('/courses/products');
    await button(page, /Au détail/).click();
    await dialog(page, page.locator('#shop-products a[data-card-url]').filter({ visible: true }).first(), 'Fiche du catalogue');
    await page.context().clearCookies();
    await signIn(page, 'e2e-relecture');
    await page.goto(review + '/review');
    await button(page, /Tout déplier/).click();
    await dialog(page, page.locator('[data-action="course-article-picker#open"]').filter({ visible: true }).first(), 'Quel article pour cette ligne ?');
});

test('Banque : menus', async ({ page }) => {
    await signIn(page, 'e2e-espaces');
    await page.goto('/bank/transactions?range=all');
    await menu(page, button(page, 'Exporter'), 'Exporter');
    await page.goto('/bank/loans');
    await menu(page, button(page, /^Plus d'actions pour/), 'Actions d\'un prêt');
    await page.goto('/bank/accounts');
    await page.goto(await page.locator('main a[href*="/bank/accounts/"]:not([href$="/edit"]):not([href$="/new"])').first().getAttribute('href'));
    await menu(page, button(page, 'Autres actions'), 'Actions d\'un compte');
});
