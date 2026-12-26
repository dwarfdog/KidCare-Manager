const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');

// « Mes courses », l'article hors catalogue ecrit a la main: un double appui n'ajoute qu'une ligne, et ce qui est ecrit
// pendant l'envoi reste dans le champ. Les deux formulaires (preparation, « En magasin »), en ligne et sans reseau. Aussi:
// la coche et la decoche d'un ajout fait sans reseau, quand la liste portait deja ce produit.
// Donnees: tests/Fixtures/prepare_shop_units_e2e.php. Sans service worker: seules les requetes de la page comptent ici.
test.use({ serviceWorkers: 'block' });
test.describe.configure({ timeout: 90_000 });

test.beforeAll(() => {
    const made = spawnSync('php', [path.join(__dirname, '..', 'Fixtures', 'prepare_shop_units_e2e.php')], { cwd: path.join(__dirname, '..', '..'), env: process.env, encoding: 'utf8' });
    if (made.status !== 0) throw new Error('Preparation impossible:\n' + made.stdout + '\n' + made.stderr);
});

const shop = (page, run, value) => page.evaluate(([code, given]) => new Function('shop', 'given', 'return (' + code + ')(shop, given)')(window.Alpine.$data(document.querySelector('.shop-root')), given), [run.toString(), value]);
const named = (page, name) => shop(page, (it, wanted) => it.state.items.filter((line) => line.name === wanted).length, name);
const idle = (page) => expect.poll(() => shop(page, (it) => it.waiting), { timeout: 15_000 }).toBe(0);
const FORMS = {
    'Préparation': { size: { width: 1920, height: 1080 }, field: '#course-free-item', open: async () => {} },
    'En magasin': { size: { width: 360, height: 740 }, field: '#course-free-shop', open: async (page) => { await shop(page, (it) => { it.mode = 'shop'; it.freeOpen = true; }); } },
};

async function start(page, form) {
    await page.setViewportSize(form.size);
    await page.goto('/login');
    await page.getByLabel('Identifiant').fill('e2e-parent');
    await page.getByLabel('Mot de passe').fill('e2e-password');
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).toHaveURL('/');
    await page.goto('/courses');
    await page.waitForFunction(() => { const it = window.Alpine && window.Alpine.$data(document.querySelector('.shop-root')); return it && it.queueReady && it.priceBook; });
    await form.open(page);
    await expect(page.locator(form.field)).toBeVisible();
}
/** Chaque reponse a un ajout attend 1,5 s; « status »: ce que repond le serveur, sans le joindre. */
const slow = (page, status = null) => page.route(/\/courses\/shop\/add$/, async (route) => {
    await new Promise((resolve) => setTimeout(resolve, 1500));
    await (status === null ? route.continue() : route.fulfill({ status, contentType: 'application/json', body: '{"error":"Refus de l\'essai"}' }));
});

for (const [title, form] of Object.entries(FORMS)) {
    test(title + ' : un second appui pendant l\'envoi n\'ajoute pas une seconde ligne', async ({ page, context }) => {
        await start(page, form);
        await slow(page);
        const field = page.locator(form.field);
        const button = page.locator('form', { has: field }).getByRole('button', { name: 'Ajouter', exact: true });
        for (const gap of [30, 150, 600]) {
            for (const way of ['clavier', 'bouton']) {
                const name = 'Piles ' + title + ' ' + way + ' ' + gap;
                await form.open(page);
                await field.fill(name);
                const press = () => (way === 'clavier' ? field.press('Enter') : button.click({ force: true, timeout: 400 }).catch(() => null));
                await press();
                await page.waitForTimeout(gap);
                await press();
                await idle(page);
                expect(await named(page, name), name).toBe(1);
                await expect(field).toHaveValue('');
            }
        }
        await context.setOffline(true);
        await shop(page, (it) => { it.offline = true; });
        await form.open(page);
        const salt = 'Sel ' + title;
        await field.fill(salt);
        await field.press('Enter');
        await field.press('Enter');
        await idle(page);
        expect(await named(page, salt)).toBe(1);
    });

    test(title + ' : ce qui est écrit pendant l\'envoi reste, et un refus rend le texte', async ({ page }) => {
        await start(page, form);
        await slow(page);
        const field = page.locator(form.field);
        const [first, next] = ['Allumettes ' + title, 'Bougies ' + title];
        await field.fill(first);
        await field.press('Enter');
        await field.fill(next);
        await idle(page);
        await expect(field).toBeVisible();
        await expect(field).toHaveValue(next);
        await field.press('Enter');
        await idle(page);
        expect([await named(page, first), await named(page, next)]).toEqual([1, 1]);

        await page.unroute(/\/courses\/shop\/add$/);
        await slow(page, 422);
        await form.open(page);
        await field.fill('Ficelle');
        await field.press('Enter');
        await idle(page);
        await expect(field).toHaveValue('Ficelle');
        await field.press('Enter');
        await field.fill('Ruban');
        await idle(page);
        await expect(field).toHaveValue('Ruban');
    });
}

test('la recherche et le lecteur ajoutent leur texte sans toucher à celui du champ', async ({ page }) => {
    await start(page, FORMS['Préparation']);
    await slow(page);
    const field = page.locator('#course-free-item');
    await field.fill('Texte en cours');
    await shop(page, (it) => { it.family = 'all'; it.sub = null; it.q = 'Zeste confit'; });
    const button = page.getByRole('button', { name: 'Ajouter « Zeste confit »' });
    await button.click();
    await expect(button).toBeHidden();
    await idle(page);
    await shop(page, (it) => it.scanAdd({ label: 'Lu au lecteur' }));
    expect([await named(page, 'Zeste confit'), await named(page, 'Lu au lecteur'), await named(page, 'Texte en cours')]).toEqual([1, 1, 0]);
    await expect(field).toHaveValue('Texte en cours');
});

test('un prix vu en rayon noté sans réseau par un double appui n\'est gardé qu\'une fois', async ({ page, context }) => {
    await start(page, FORMS['Préparation']);
    await context.setOffline(true);
    const kept = await shop(page, async (it) => {
        it.offline = true;
        const article = it.items.find((item) => item.name === 'Farine').articles[0];
        const before = await it.recount();
        Object.assign(it.shelf, { open: true, busy: false, error: '', step: 'form', article: article.id, articleName: 'Farine', store: it.stores[0].id, price: '1,99', unit: 'piece', promo: false, until: '', content: null });
        await Promise.all([it.saveShelf(), it.saveShelf()]);
        return [(await it.recount()) - before, it.shelf.error, it.shelf.open];
    });
    expect(kept).toEqual([1, '', false]);
});

test('lecteur de code-barres : un prix écrit pendant l\'enregistrement du précédent reste dans le champ', async ({ page }) => {
    await start(page, FORMS['Préparation']);
    const farine = await shop(page, (it) => { const item = it.items.find((one) => one.name === 'Farine'); return { key: item.key, id: item.articles[0].id }; });
    await page.route('**/courses/barcode/3017620422003', (route) => route.fulfill({ json: { valid: true, found: true, certainty: 'sure', candidates: [], off: null, product: { publicId: farine.id, key: farine.key, name: 'Farine', label: 'Farine', family: 'Épicerie', size: '1 kg', hasPicture: true, cardUrl: null } } }));
    await page.route('**/shelf-price', async (route) => { await new Promise((resolve) => setTimeout(resolve, 1500)); await route.continue(); });
    await page.locator('[data-action="course-barcode#open"]:visible').first().click();
    const scanner = page.locator('[data-course-barcode-target="dialog"]:visible');
    await scanner.locator('[data-course-barcode-target="manualInput"]').fill('3017620422003');
    await scanner.getByRole('button', { name: 'Chercher' }).click();
    await scanner.getByRole('button', { name: 'Prix vu en rayon' }).click();
    await scanner.locator('select[name="store"]').selectOption({ index: 1 });
    const price = scanner.locator('input[name="price"]');
    for (const [next, left] of [['2,49', '2,49'], [null, '']]) {
        await price.fill(next === null ? '2,59' : '1,99');
        const answer = page.waitForResponse('**/shelf-price');
        await scanner.getByRole('button', { name: 'Enregistrer' }).click();
        if (next !== null) await price.fill(next);
        expect((await answer).ok()).toBe(true);
        await expect(scanner.getByRole('button', { name: 'Enregistrer' })).toBeEnabled();
        await expect(price).toHaveValue(left);
    }
});

test('la coche puis la décoche d\'un ajout fait sans réseau ne laissent rien de coché', async ({ page, context }) => {
    await start(page, FORMS['Préparation']);
    const [token, list, key] = await shop(page, (it) => [it.token, it.state.list.id, it.items.find((item) => item.name === 'Farine').key]);
    const lines = async () => (await shop(page, (it, wanted) => it.state.items.filter((line) => line.key === wanted).map((line) => [line.qty, line.checked]), key)).sort((a, b) => a[1] - b[1] || a[0] - b[0]);
    const cut = async () => { await context.setOffline(true); await shop(page, (it) => { it.offline = true; }); };
    for (const last of ['décochée', 'cochée']) {
        await shop(page, async (it, wanted) => { for (const line of it.state.items.filter((one) => one.key === wanted)) await it.remove(line); }, key);
        await cut();
        await shop(page, (it, wanted) => it.add(it.items.find((item) => item.key === wanted)), key);
        const other = await page.request.post('/courses/shop/add', { headers: { 'X-CSRF-Token': token, 'X-Requested-With': 'XMLHttpRequest' }, data: { list, key, quantity: 3 } });
        expect(other.ok()).toBe(true);
        const toggle = () => shop(page, (it, wanted) => it.toggle(it.state.items.find((line) => line.key === wanted), ''), key);
        await toggle();
        if (last === 'décochée') await toggle();
        expect(await lines()).toEqual([[1, last === 'cochée']]);
        await context.setOffline(false);
        await expect.poll(() => shop(page, async (it) => { it.offline = false; if (it.pendingCount > 0) await it.flush(); return it.pendingCount; }), { timeout: 30_000 }).toBe(0);
        expect(await lines()).toEqual(last === 'décochée' ? [[4, false]] : [[3, false], [1, true]]);
    }
});
