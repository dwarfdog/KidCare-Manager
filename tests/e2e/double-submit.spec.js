const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { signIn } = require('./support/typing');

// Un formulaire deja parti ne repart pas tant que la page n'a pas change: double clic, Entree puis clic, avec ou sans les
// scripts de l'application. Les reponses sont retenues deux secondes par le test. Compte e2e-espaces
// (tests/Fixtures/prepare_spaces_e2e.php).
test.use({ serviceWorkers: 'block' });
const root = path.resolve(__dirname, '../..');
const php = (args) => {
    const result = spawnSync(process.env.PHP_BINARY || 'php', args, { cwd: root, env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error(result.stdout + result.stderr);

    return result.stdout;
};
const count = (table) => Number(/^\s*(\d+)\s*$/m.exec(php(['bin/console', 'dbal:run-sql', 'SELECT COUNT(*) AS n FROM ' + table, '--env=test']))[1]);
const mark = () => 'Essai ' + Math.random().toString(36).slice(2, 8);

// [adresse, table, champ qui designe le formulaire, saisie]
const pages = [
    ['/bank/transactions/new', 'bank_transaction', '[name="bank_transaction[label]"]', { '[name="bank_transaction[label]"]': mark, '[name="bank_transaction[amount]"]': () => '12,34' }],
    ['/bank/accounts/new', 'bank_account', '[name="bank_account[name]"]', { '[name="bank_account[name]"]': mark }],
    ['/bank/goals', 'bank_goal', '[name="bank_goal[name]"]', { '[name="bank_goal[name]"]': mark, '[name="bank_goal[targetAmount]"]': () => '100' }],
    ['/bank/household', 'bank_household_member', 'section > div > form[action$="/members"] [name="name"]', { '[name="name"]': mark }],
    ['/bank/category-rules', 'bank_category_rule', '[name="pattern"]', { '[name="pattern"]': mark, '[name="category"]': null }],
    ['/courses/products/new', 'course_product', '[name="course_product[name]"]', { '[name="course_product[name]"]': mark }],
    ['/courses/stores/new', 'course_store', '[name="course_store[name]"]', { '[name="course_store[name]"]': mark }],
];

test.beforeEach(async ({ page }) => {
    php(['tests/Fixtures/prepare_spaces_e2e.php']);
    await signIn(page, 'e2e-espaces');
});

/** Ouvre la page, remplit son formulaire et retient deux secondes chaque reponse a un envoi. */
async function fill(page, [url, , field, values]) {
    await page.goto(url);
    const form = page.locator(field).first().locator('xpath=ancestor::form');
    for (const [name, value] of Object.entries(values)) {
        const input = form.locator(name);
        if (value === null) await input.selectOption({ index: 1 });
        else await input.fill(value());
    }

    return form;
}

async function slow(page) {
    const posts = [];
    await page.route('**/*', async (route) => {
        if (route.request().method() !== 'POST') return route.fallback();
        posts.push(route.request().url());
        const response = await route.fetch({ maxRedirects: 0 });
        await new Promise((resolve) => { setTimeout(resolve, 2000); });

        return route.fulfill({ response }).catch(() => {});
    });

    return posts;
}

/** Clics de la souris au meme endroit: ils n'attendent pas la page suivante, comme ceux d'un doigt presse. */
async function clicks(page, form, waits) {
    await button(form).scrollIntoViewIfNeeded();
    const box = await button(form).boundingBox();
    const at = [box.x + box.width / 2, box.y + box.height / 2];
    for (const wait of waits) {
        await page.waitForTimeout(wait);
        await page.mouse.click(...at);
    }

    return at;
}

const button = (form) => form.locator('button[type="submit"], button:not([type]), input[type="submit"]').last();

for (const one of pages) {
    test(one[0] + ' : un double clic n\'enregistre qu\'une ligne', async ({ page }) => {
        test.setTimeout(60_000);
        const posts = await slow(page);
        for (const wait of [80, 120, 300]) {
            const form = await fill(page, one);
            const before = count(one[1]);
            const sent = posts.length;
            const next = page.waitForEvent('load');
            await clicks(page, form, [0, wait]);
            await next;
            expect([posts.length - sent, count(one[1]) - before], wait + ' ms').toEqual([1, 1]);
        }
    });
}

test('Entrée puis clic : un seul envoi', async ({ page }) => {
    const posts = await slow(page);
    const form = await fill(page, pages[3]);
    const before = count('bank_household_member');
    await form.locator('[name="name"]').focus();
    const next = page.waitForEvent('load');
    await page.keyboard.press('Enter');
    await clicks(page, form, [80]);
    await next;
    expect([posts.length, count('bank_household_member') - before]).toEqual([1, 1]);
});

test('double clic avant l\'arrivée des scripts : un seul envoi', async ({ page }) => {
    const posts = await slow(page);
    let release;
    const gate = new Promise((resolve) => { release = resolve; });
    await page.route(/\/build\/.+\.js/, async (route) => { await gate; await route.continue().catch(() => {}); });
    await page.goto('/bank/household', { waitUntil: 'commit' });
    const form = page.locator('section > div > form[action$="/members"]');
    await form.locator('[name="name"]').fill(mark());
    const before = count('bank_household_member');
    await clicks(page, form, [0, 120]);
    await page.waitForTimeout(4000);
    release();
    expect([posts.length, count('bank_household_member') - before]).toEqual([1, 1]);
});

test('retour en arrière, puis question refusée : le formulaire repart', async ({ page }) => {
    const posts = [];
    page.on('request', (request) => { if (request.method() === 'POST') posts.push(request.url()); });
    const form = await fill(page, pages[3]);
    await button(form).click();
    await expect(page.locator('#flash-messages')).toHaveAttribute('data-flashes', /enregistr/);
    await page.goBack();
    await form.locator('[name="name"]').fill(mark());
    await button(form).click();
    await expect.poll(() => posts.length).toBe(2);
    // Quitter la page a ete demande, puis refuse: rien n'est parti, l'envoi reste possible.
    await page.goto('/bank/household');
    await form.locator('[name="name"]').fill(mark());
    await page.evaluate(() => { window.addEventListener('beforeunload', (event) => { if (!window.leave) event.preventDefault(); }); });
    page.once('dialog', (dialog) => dialog.dismiss());
    await button(form).click({ noWaitAfter: true });
    await page.waitForTimeout(500);
    expect(posts.length).toBe(2);
    await page.evaluate(() => { window.leave = true; });
    await button(form).click();
    await expect.poll(() => posts.length).toBe(3);
});

// Adresse sans reponse: l'envoi reste en cours jusqu'a ce qu'il soit arrete.
async function stuck(page) {
    const posts = [];
    await page.route('**/members', (route) => { posts.push(route.request().url()); });
    const form = await fill(page, pages[3]);
    // Playwright n'execute rien dans une page dont l'envoi est en cours: des touches le font.
    await page.evaluate(() => {
        const now = performance.now.bind(performance);
        let ahead = 0;
        let used = 0;
        performance.now = () => now() + ahead;
        window.addEventListener('keydown', (event) => {
            if (event.key === 'F2') history.replaceState(null, '', location.pathname + '?x=1');
            if (event.key === 'F4') used = 1;
            if (event.key === 'F8') ahead = 6 * 60_000;
            if (event.key === 'F9') ahead = 7.1 * 60_000;
            if (event.key === 'Escape' && used) { used = 0; event.preventDefault(); }
        }, true);
    });
    const at = await clicks(page, form, [0, 300]);
    await page.waitForTimeout(300);
    expect(posts.length).toBe(1);

    return { again: () => page.mouse.click(...at), posts };
}

test('envoi arrêté par le bouton du navigateur : le formulaire repart', async ({ page }) => {
    const browser = await page.context().newCDPSession(page);
    const { again, posts } = await stuck(page);
    await browser.send('Page.stopLoading');
    await again();
    await expect.poll(() => posts.length).toBe(2);
});

test('envoi arrêté par Échap : le formulaire repart, sauf si Échap a servi à la page', async ({ page }) => {
    const { again, posts } = await stuck(page);
    await page.keyboard.press('F4');
    await page.keyboard.press('Escape');
    await again();
    await page.waitForTimeout(300);
    expect(posts.length).toBe(1);
    await page.keyboard.press('Escape');
    await again();
    await expect.poll(() => posts.length).toBe(2);
});

test('sans signe d\'arrêt, le formulaire repart après sept minutes, pas avant', async ({ page }) => {
    const { again, posts } = await stuck(page);
    // Une adresse remplacee par la page n'arrete rien.
    await page.keyboard.press('F2');
    await again();
    await page.waitForTimeout(300);
    expect(posts.length).toBe(1);
    // L'horloge de la page est avancee de six minutes, puis d'un peu plus de sept.
    await page.keyboard.press('F8');
    await again();
    await page.waitForTimeout(300);
    expect(posts.length).toBe(1);
    await page.keyboard.press('F9');
    await again();
    await expect.poll(() => posts.length).toBe(2);
});

test('un formulaire qui rend un fichier laisse la page en place : il s\'envoie autant de fois que voulu', async () => {
    // Chaque adresse POST qui repond par un fichier a son formulaire marque « data-submit-again ».
    const wanted = [['courses/price_survey.html.twig', 'app_courses_price_survey_file']];
    for (const [file, route] of wanted) {
        const html = fs.readFileSync(path.join(root, 'templates', file), 'utf8');
        const form = new RegExp('<form[^>]*' + route + '[^>]*>').exec(html);
        expect(form && form[0], file).toContain('data-submit-again');
    }
});
