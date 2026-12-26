const { test, expect, request } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');

// « Mes courses » sur un mauvais reseau: le serveur recoit le geste, mais sa reponse se perd. Le geste garde puis
// renvoye est reconnu (aucun message « un autre appareil »), et le geste fait ensuite n'est pas perdu. Aussi: une offre
// qui commence pendant la coupure, et la deconnexion dans un autre onglet. Cote serveur:
// tests/Functional/CourseLostAnswerTest.php.
test.describe.configure({ timeout: 60_000 });
test.use({ viewport: { width: 1280, height: 900 } });

test.beforeAll(() => {
    const result = spawnSync('php', [path.join(__dirname, '..', 'Fixtures', 'prepare_shop_lines_e2e.php'), 'offre-a-venir'], { cwd: path.join(__dirname, '..', '..'), env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error('Preparation impossible:\n' + result.stdout + '\n' + result.stderr);
});

const read = (page, code) => page.evaluate((source) => new Function('shop', 'return ' + source)(window.Alpine.$data(document.querySelector('.shop-root'))), code);
const line = (name) => 'shop.listItems.find((line) => line.name === ' + JSON.stringify(name) + ')';
const open = async (page) => {
    await page.goto('/login');
    await page.getByLabel('Identifiant').fill('e2e-parent');
    await page.getByLabel('Mot de passe').fill('e2e-password');
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).toHaveURL('/');
    await page.goto('/courses');
    await expect.poll(() => read(page, 'shop.queueReady && shop.priceBook !== null')).toBe(true);
};
// La prochaine requete vers « pattern » arrive au serveur (apres « late » ms), et sa reponse est perdue.
const loseAnswer = (page, pattern, late = 0) => page.route(pattern, async (route) => {
    await new Promise((resolve) => setTimeout(resolve, late));
    await route.fetch();
    await route.abort('connectionreset');
}, { times: 1 });
// La ligne telle que le serveur l'a, une fois la file videe; aucun message de refus a l'ecran.
const saved = async (page, name) => {
    await expect.poll(() => read(page, 'shop.waiting === 0 && shop.pendingCount === 0 && !shop.flushing'), { timeout: 20_000 }).toBe(true);
    expect(await read(page, 'shop.notes.map((note) => note.text)')).toEqual([]);
    const url = await read(page, "shop.listUrl('/state')");
    const state = await (await page.request.get(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })).json();
    return state.items.find((item) => item.name === name) || null;
};

test('a gesture whose answer is lost is recognised, not blamed on another device', async ({ page }) => {
    await open(page);
    await loseAnswer(page, '**/items/*');
    await read(page, 'void shop.toggle(' + line('Œufs') + ')');
    expect((await saved(page, 'Œufs')).checked).toBe(true);

    await loseAnswer(page, '**/items/*');
    await read(page, 'void shop.bump(' + line('Lait demi-écrémé') + ', 1)');
    expect((await saved(page, 'Lait demi-écrémé')).qty).toBe(7);

    await loseAnswer(page, '**/items/*');
    await read(page, 'void shop.setUnit(' + line('Farine') + ', "kg")');
    expect(await saved(page, 'Farine')).toMatchObject({ unit: 'kg', qty: 1 });

    await loseAnswer(page, '**/items/*');
    await read(page, 'void shop.remove(' + line('Pâté de campagne') + ')');
    expect(await saved(page, 'Pâté de campagne')).toBeNull();
});

test('an untick made while the tick is on its way is never lost, answered or not', async ({ page }) => {
    await open(page);
    const coffee = line('Café moulu');
    // La coche met trois secondes a arriver, puis sa reponse se perd; decochee entre-temps.
    await loseAnswer(page, '**/items/*', 3000);
    await read(page, 'void shop.toggle(' + coffee + ')');
    await page.waitForTimeout(1200);
    await read(page, 'void shop.toggle(' + coffee + ')');
    expect((await saved(page, 'Café moulu')).checked).toBe(false);

    // La coche met trois secondes a arriver et recoit sa reponse; c'est la decoche qui n'arrive pas au serveur.
    let request = 0;
    await page.route('**/items/*', async (route) => {
        request += 1;
        if (request === 2) return route.abort('connectionreset');
        await new Promise((resolve) => setTimeout(resolve, 3000));
        return route.continue();
    }, { times: 2 });
    await read(page, 'void shop.toggle(' + coffee + ')');
    await page.waitForTimeout(1200);
    await read(page, 'void shop.toggle(' + coffee + ')');
    await expect.poll(() => request, { timeout: 10_000 }).toBe(2);
    expect((await saved(page, 'Café moulu')).checked).toBe(false);

    // Meme chose quand c'est la file qui part lentement.
    await page.route('**/items/*', (route) => route.abort('connectionreset'), { times: 1 });
    await page.route('**/shop/replay', async (route) => {
        await new Promise((resolve) => setTimeout(resolve, 3000));
        return route.continue();
    }, { times: 1 });
    const sending = page.waitForRequest('**/shop/replay');
    await read(page, 'void shop.toggle(' + coffee + ')');
    await sending;
    await page.waitForTimeout(800);
    await read(page, 'void shop.toggle(' + coffee + ')');
    expect((await saved(page, 'Café moulu')).checked).toBe(false);
});

test('a promotion seen on the shelf whose answer is lost is saved once', async ({ page }) => {
    await open(page);
    const store = await read(page, 'shop.stores.find((one) => one.name === "Lidl Exempleville").id');
    await loseAnswer(page, '**/shelf-price');
    await read(page, 'shop.openShelf(' + line('Beurre doux') + ', "' + store + '")');
    await read(page, '(() => { if (shop.shelf.step === "article") shop.chooseShelfArticle(shop.shelf.choices[0]); shop.shelf.price = "1,45"; shop.shelf.promo = true; shop.shelfPromo(); void shop.saveShelf(); })()');
    await expect.poll(() => read(page, '!shop.shelf.open')).toBe(true);
    await saved(page, 'Beurre doux');
    await page.goto('/courses/offers');
    await expect(page.getByText('Vu en rayon')).toHaveCount(1);
});

test('a removal made offline before another device changed the line is refused, and the screen says so', async ({ page, context }) => {
    await open(page);
    const flour = line('Farine');
    const [url, token] = [await read(page, "shop.listUrl('/items/' + " + flour + '.id)'), await read(page, 'shop.token')];
    await context.setOffline(true);
    await expect.poll(() => read(page, 'shop.offline')).toBe(true);
    await read(page, 'void shop.remove(' + flour + ')');
    await expect.poll(() => read(page, flour)).toBeUndefined();
    await page.waitForTimeout(1500);
    // L'autre appareil: ses requetes ne passent pas par la page coupee.
    const { cookies } = await context.storageState();
    const other = await request.newContext({ baseURL: new URL(page.url()).origin, storageState: { cookies, origins: [] } });
    expect((await other.post(url, { data: { quantity: 4 }, headers: { 'X-CSRF-Token': token, 'X-Requested-With': 'XMLHttpRequest' } })).ok()).toBe(true);
    await other.dispose();
    await context.setOffline(false);
    await expect(page.getByText('« Farine » reste dans la liste : votre retrait n\'a pas été appliqué, car cette ligne a été modifiée depuis.')).toBeVisible({ timeout: 20_000 });
    await expect.poll(() => read(page, flour + '?.qty')).toBe(4);
});

test('a change made offline on a line removed by another device is not applied, and the message names the line', async ({ page, context }) => {
    await open(page);
    const milk = line('Lait demi-écrémé');
    const [url, token] = [await read(page, "shop.listUrl('/items/' + " + milk + '.id)'), await read(page, 'shop.token')];
    await context.setOffline(true);
    await expect.poll(() => read(page, 'shop.offline')).toBe(true);
    const { cookies } = await context.storageState();
    const other = await request.newContext({ baseURL: new URL(page.url()).origin, storageState: { cookies, origins: [] } });
    expect((await other.post(url, { data: { remove: true }, headers: { 'X-CSRF-Token': token, 'X-Requested-With': 'XMLHttpRequest' } })).ok()).toBe(true);
    await other.dispose();
    await page.waitForTimeout(1500);
    await read(page, 'void shop.bump(' + milk + ', 1)');
    await expect.poll(() => read(page, 'shop.pendingCount')).toBe(1);
    await context.setOffline(false);
    await expect(page.getByText('La ligne « Lait demi-écrémé » a été retirée de la liste entre-temps : votre modification n\'a pas été appliquée.')).toBeVisible({ timeout: 20_000 });
    await expect.poll(() => read(page, milk)).toBeUndefined();
});

test('a promotion noted on a card whose answer is lost is saved once, in the window and on the page', async ({ page }) => {
    await open(page);
    const key = await read(page, line('Farine') + '.key');
    const seen = async () => {
        const html = await (await page.request.get('/courses/offers')).text();
        return html.split('Vu en rayon').length - 1;
    };
    let count = await seen();
    for (const [where, price] of [['window', '0,39'], ['page', '0,37']]) {
        if (where === 'window') {
            await page.goto('/courses');
            await expect.poll(() => read(page, 'shop.queueReady')).toBe(true);
            await page.evaluate((url) => {
                const link = document.createElement('a');
                link.href = url;
                link.dataset.cardUrl = url;
                document.body.append(link);
                link.click();
            }, '/courses/card/' + key);
        } else {
            await page.goto('/courses/card/' + key);
        }
        const form = page.locator('form[action$="/shelf-price"]').first();
        await form.locator('xpath=ancestor::details[1]').locator('summary').first().click();
        await form.locator('[name="price"]').fill(price);
        await form.locator('[name="promo"]').check();
        await loseAnswer(page, '**/shelf-price');
        const first = page.waitForRequest('**/shelf-price');
        const replayed = page.waitForResponse('**/shop/replay', { timeout: 30_000 });
        await form.getByRole('button', { name: 'Enregistrer', exact: true }).click();
        expect((await replayed).ok()).toBe(true);
        // Le meme identifiant: le serveur reconnait l'enregistrement deja fait, quel qu'en soit le contenu.
        const id = (await first).headers()['x-maisonnee-action'];
        expect(id).toBeTruthy();
        expect((await replayed).request().postDataJSON().actions.map((action) => action.id)).toEqual([id]);
        expect(await seen(), where).toBe(count + 1);
        count += 1;
    }
});

test('without a network an offer that starts later counts from its first day, then no more after its last', async ({ page, context }) => {
    await page.clock.install();
    await open(page);
    const price = (list) => 'Object.values(' + list + ').some((price) => price.unitPrice === 0.5)';
    const butter = line('Beurre doux');
    const key = await read(page, butter + '.key');
    await context.setOffline(true);
    await expect.poll(() => read(page, 'shop.offline')).toBe(true);
    for (const [days, counted] of [[0, false], [3, true], [7, false]]) {
        await page.clock.setSystemTime(Date.now() + days * 86400000);
        await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
        await expect.poll(() => read(page, price(butter + '.prices')), { message: days + ' jours' }).toBe(counted);
        // Et pour une ligne ajoutee ce jour-la, d'apres le releve garde.
        expect(await read(page, price('shop.bookPrices("' + key + '", null).prices')), days + ' jours, releve').toBe(counted);
    }
});

test('an online change on a line removed by another device says so and names the line', async ({ page, context }) => {
    await open(page);
    for (const [name, gesture, message] of [
        ['Café moulu', 'shop.bump(LINE, 1)', 'La ligne « Café moulu » a été retirée de la liste entre-temps : votre modification n\'a pas été appliquée.'],
        ['Farine', 'shop.toggle(LINE)', 'La ligne « Farine » a été retirée de la liste entre-temps : votre modification n\'a pas été appliquée.'],
        ['Beurre doux', 'shop.remove(LINE)', 'La ligne « Beurre doux » n\'était déjà plus dans la liste.'],
    ]) {
        const url = await read(page, "shop.listUrl('/items/' + " + line(name) + '.id)');
        const { cookies } = await context.storageState();
        const other = await request.newContext({ baseURL: new URL(page.url()).origin, storageState: { cookies, origins: [] } });
        expect((await other.post(url, { data: { remove: true }, headers: { 'X-CSRF-Token': await read(page, 'shop.token'), 'X-Requested-With': 'XMLHttpRequest' } })).ok()).toBe(true);
        await other.dispose();
        await read(page, 'void ' + gesture.replace('LINE', line(name)));
        await expect(page.getByText(message)).toBeVisible();
        await expect.poll(() => read(page, line(name))).toBeUndefined();
    }
    expect(await read(page, 'shop.offline || shop.pendingCount > 0')).toBe(false);
});

test('the first product added without a current list, its answer lost: one list, each product once', async ({ page }) => {
    await open(page);
    await read(page, 'shop.update({ completed: true })');
    await page.goto('/courses');
    await expect.poll(() => read(page, 'shop.queueReady && shop.state === null')).toBe(true);
    let made = null;
    await page.route('**/shop/add', async (route) => {
        made = (await (await route.fetch()).json()).list.id;
        await route.abort('connectionreset');
    }, { times: 1 });
    // L'envoi de la file attend: la suite est faite avant que le serveur ne reponde de nouveau.
    let open_ = null;
    const opened = new Promise((resolve) => { open_ = resolve; });
    await page.route('**/shop/replay', async (route) => { await opened; await route.continue(); });
    const add = (label) => read(page, '(() => { shop.freeLabel = ' + JSON.stringify(label) + '; return shop.addFree(); })()');
    expect(await add('Bougies')).toBe(true);
    expect(made).not.toBeNull();
    await expect(page.getByText('Cette action demande le réseau')).toHaveCount(0);
    expect(await read(page, 'shop.listItems.map((line) => line.name)')).toEqual(['Bougies']);
    expect(await add('Allumettes')).toBe(true);
    open_();
    await expect.poll(() => read(page, 'shop.pendingCount'), { timeout: 30_000 }).toBe(0);
    expect(await read(page, 'shop.state.list.id')).toBe(made);
    await page.reload();
    await expect.poll(() => read(page, 'shop.queueReady')).toBe(true);
    expect(await read(page, 'shop.state.list.id')).toBe(made);
    expect(await read(page, 'shop.listItems.map((line) => line.name + " " + line.qty).sort()')).toEqual(['Allumettes 1', 'Bougies 1']);
});

test('signing out in one tab: the other one keeps nothing more', async ({ page, context }) => {
    await open(page);
    const other = await context.newPage();
    await other.goto('/courses/products');
    const search = (text) => other.evaluate((q) => { window.Alpine.$data(document.querySelector('.shop-root')).q = q; }, text);
    const places = () => other.evaluate(() => Object.entries(window.sessionStorage).filter(([name]) => name.startsWith('retour:')).map(([, value]) => value).join(' '));
    // Gardee quand la page se ferme.
    await search('premiere recherche');
    await other.reload();
    expect(await places()).toContain('premiere recherche');
    await page.locator('a[href*="/logout"]').first().evaluate((element) => element.click());
    await expect(page.getByRole('link', { name: 'Se connecter' }).or(page.getByRole('button', { name: 'Se connecter' })).first()).toBeVisible();
    await expect.poll(places).toBe('');
    await search('seconde recherche');
    await other.reload();
    expect(await places()).toBe('');
});
