const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { signIn } = require('./support/typing');

// Contenu du paquet connu sans nombre d'unites (« 630 g »): ajouter un nombre pose la question « en tout ou par
// unité ? », obligatoire. Rien ne part sans reponse: formulaire du produit, fiche, « Articles à compléter », « Prix à
// vérifier », et la file hors reseau. Compte e2e-catalogue (tests/Fixtures/prepare_catalogue_e2e.php).
const root = path.resolve(__dirname, '../..');
const php = (args) => {
    const result = spawnSync(process.env.PHP_BINARY || 'php', args, { cwd: root, env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error(result.stdout + result.stderr);
};
const sql = (query) => php(['bin/console', 'dbal:run-sql', query, '--env=test']);
const BARCODE = '3017620422003';
// Le code-barres est chiffre dans la base: l'article est le seul de ce compte a en porter un.
const ARTICLE = "barcode_key IS NOT NULL AND user_id = (SELECT id FROM \"user\" WHERE username = 'e2e-catalogue')";

test.beforeEach(async ({ page }) => {
    php(['tests/Fixtures/prepare_catalogue_e2e.php']);
    // Un article de 630 g sans nombre d'unites, dans un type compare au litre: il est aussi « à compléter ».
    sql("UPDATE course_product SET package_quantity = 630, content_unit = 'g', unit_count = NULL WHERE " + ARTICLE);
    sql("UPDATE course_product_group SET compare_unit = 'l', encrypted_compare_label = NULL WHERE id = (SELECT product_group_id FROM course_product WHERE " + ARTICLE + ")");
    await signIn(page, 'e2e-catalogue');
});

// Le compte est partage avec les autres suites: ses articles retrouvent leurs valeurs.
test.afterAll(() => {
    sql("UPDATE course_product SET package_quantity = 400, content_unit = 'g', unit_count = NULL WHERE " + ARTICLE);
    sql("UPDATE course_product_group SET compare_unit = 'kg', encrypted_compare_label = NULL WHERE id = (SELECT product_group_id FROM course_product WHERE " + ARTICLE + ")");
    sql("UPDATE course_product SET package_quantity = 150, unit_count = NULL WHERE package_quantity = 15 AND content_unit = 'g'");
});

const parts = (box) => ({
    count: box.locator('[data-course-content-target="count"]'),
    each: box.locator('[data-course-content-target="each"]'),
    question: box.locator('[data-course-content-target="question"]'),
    total: box.getByRole('radio', { name: /en tout, soit 52,5\sg par unité/ }),
    single: box.getByRole('radio', { name: /630\sg par unité, soit 7\s560\sg en tout/ }),
});

const productPage = async (page) => {
    await page.goto('/courses/products/detail?q=' + BARCODE);
    await page.goto(await page.locator('tr[data-row-key] a[data-edit-link]').first().getAttribute('href'));
};
const surfaces = {
    'formulaire du produit': async (page) => {
        await productPage(page);
        const box = page.locator('[data-controller="course-content"]');
        return { box, save: page.getByRole('button', { name: 'Enregistrer', exact: true }) };
    },
    fiche: async (page) => {
        await page.goto('/courses/products');
        await page.getByRole('searchbox', { name: 'Chercher un article ou un type de produit' }).fill(BARCODE);
        const card = page.locator('article[data-row-key]').filter({ visible: true });
        await expect(card).toHaveCount(1);
        await expect(card).toContainText('Pâte à tartiner');
        await card.getByRole('link').first().click();
        // Le type a plusieurs articles: celui de 630 g.
        const form = page.locator('form[action*="/article/"]').filter({ has: page.locator('[data-course-content-target="each"][value^="630"]') });
        await form.waitFor({ state: 'attached' });
        await form.evaluate((element) => { element.closest('details').open = true; });
        return { box: form.locator('[data-controller="course-content"]'), save: form.getByRole('button', { name: /Enregistrer l'article/ }) };
    },
    'ligne à compléter': async (page) => {
        await page.goto('/courses/complete?q=' + BARCODE);
        const row = page.locator('tr[data-row-key]:not(.hidden)');
        await expect(row).toHaveCount(1);
        return { box: row.locator('[data-controller="course-content"]'), save: page.getByRole('button', { name: "Enregistrer ce que j'ai rempli" }) };
    },
};

for (const [name, open] of Object.entries(surfaces)) {
    for (const width of [360, 1920]) {
        test(name + ' : la question est obligatoire, ' + width + ' px', async ({ page }) => {
            await page.setViewportSize({ width, height: 800 });
            const { box, save } = await open(page);
            const { count, each, question, total, single } = parts(box);
            const posts = [];
            page.on('request', (request) => { if (request.method() === 'POST') posts.push(request.url()); });
            await expect(each).toHaveValue('630');
            await expect(question).toBeHidden();
            await count.fill('1');
            await expect(question).toBeHidden();
            await count.fill('12');
            await expect(total).toBeVisible();
            await expect(total).not.toBeChecked();
            await expect(single).not.toBeChecked();
            expect(await page.evaluate(() => [...document.querySelectorAll('main *, [role="dialog"] *')].filter((node) => document.documentElement.scrollWidth > window.innerWidth && node.getBoundingClientRect().right > window.innerWidth + 1).map((node) => node.tagName + '.' + node.className).slice(0, 6))).toEqual([]);
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
            // Ni par le bouton, ni par la touche Entree.
            await save.click();
            await count.press('Enter');
            await page.waitForTimeout(500);
            expect(posts).toEqual([]);
            await expect(question).toBeVisible();

            // Elle disparait quand le contenu est saisi a la main, ou le nombre retire.
            await each.fill('55');
            await expect(question).toBeHidden();
            await each.fill('630');
            await expect(question).toBeVisible();
            await count.fill('');
            await expect(question).toBeHidden();

            // « par unité » laisse le contenu; « en tout » le partage, et le tout reste 630 si le nombre change.
            await count.fill('12');
            await single.check();
            await expect(each).toHaveValue('630');
            await total.check();
            await expect(each).toHaveValue('52,5');
            await count.fill('10');
            await expect(each).toHaveValue('63');
            await count.fill('');
            await expect(each).toHaveValue('630');
            await count.fill('12');
            await expect(total).not.toBeChecked();
            await total.check();
            const answer = page.waitForResponse((response) => response.request().method() === 'POST');
            await save.click();
            expect((await answer).status()).toBeLessThan(400);
            await page.waitForTimeout(500);
            await productPage(page);
            await expect(page.locator('[data-course-content-target="count"]')).toHaveValue('12');
            await expect(page.locator('[data-course-content-target="each"]')).toHaveValue('52,5');
        });
    }
}

test('par unité : le contenu reste celui d\'une unité', async ({ page }) => {
    const { box, save } = await surfaces['formulaire du produit'](page);
    const { count, single } = parts(box);
    await count.fill('12');
    await single.check();
    await save.click();
    await expect(page).not.toHaveURL(/\/edit/);
    await productPage(page);
    await expect(page.locator('[data-course-content-target="each"]')).toHaveValue('630');
    await expect(page.locator('[data-course-content-target="summary"]')).toContainText('7560 g en tout');
});

test('ligne à compléter cachée par une recherche : l\'envoi refusé la montre de nouveau', async ({ page }) => {
    const { box, save } = await surfaces['ligne à compléter'](page);
    const { count } = parts(box);
    const question = page.locator('fieldset[data-course-content-target="question"]:not([disabled])');
    await count.fill('12');
    await expect(question).toBeVisible();
    await page.getByLabel('Chercher un article').fill('farine');
    await expect(question).toBeHidden();
    await save.click();
    await expect(question).toBeVisible();
    await expect(page).toHaveURL(/q=farine/);
});

test('prix à vérifier : la case vide garde le contenu connu, la question est posée aussi', async ({ page }) => {
    sql("UPDATE course_product SET package_quantity = 15, unit_count = NULL WHERE content_unit = 'g' AND package_quantity IN (150, 15)");
    await page.goto('/courses/complete/prices');
    const row = page.locator('li[data-row-key]').filter({ hasText: 'MIMO RAP 150' });
    await row.locator('[data-course-content-target="count"]').fill('5');
    const total = row.getByRole('radio', { name: /15\sg en tout, soit 3\sg par unité/ });
    await expect(total).toBeVisible();
    await page.getByRole('button', { name: 'Enregistrer les contenus corrigés' }).click();
    await page.waitForTimeout(400);
    await expect(total).toBeVisible();
    await total.check();
    await expect(row.locator('[data-course-content-target="each"]')).toHaveValue('3');
    await page.getByRole('button', { name: 'Enregistrer les contenus corrigés' }).click();
    await expect(page.getByText('1 contenu corrigé').first()).toBeVisible();
    await expect(row).toContainText('5 × 3 g');
});

for (const name of ['formulaire du produit', 'fiche']) {
    test('hors réseau, ' + name + ' : rien n\'entre dans la file sans réponse', async ({ page, context }) => {
        await page.goto('/courses');
        await page.evaluate(() => navigator.serviceWorker.ready);
        const { box, save } = await surfaces[name](page);
        const { count, total } = parts(box);
        await context.setOffline(true);
        await count.fill('12');
        await save.click();
        await page.waitForTimeout(700);
        await expect(total).toBeVisible();
        expect(await page.locator('main, [role="dialog"]').getByText(/attente d'envoi|gardée? sur (cet|votre) appareil/i).filter({ visible: true }).allTextContents()).toEqual([]);
        await total.check();
        await save.click();
        await expect(page.getByText(/attente d'envoi|gardée? sur (cet|votre) appareil/i).filter({ visible: true }).first()).toBeVisible();
        await context.setOffline(false);
    });
}
