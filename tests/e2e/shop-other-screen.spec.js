const { test, expect, request } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');

// « Mes courses » pendant qu'un autre ecran du compte change les memes choses: liste archivee ou creee ailleurs, coche
// faite sans reseau avant un ajout, article disparu, envoi qui echoue plusieurs fois, quantite la plus grande. Cote
// serveur: tests/Functional/CourseMergedWhileOfflineTest.php.
test.describe.configure({ mode: 'serial', timeout: 60_000 });
test.use({ viewport: { width: 1280, height: 900 } });

test.beforeAll(() => {
    const result = spawnSync('php', [path.join(__dirname, '..', 'Fixtures', 'prepare_shop_lines_e2e.php')], { cwd: path.join(__dirname, '..', '..'), env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error('Preparation impossible:\n' + result.stdout + '\n' + result.stderr);
});

const read = (page, code) => page.evaluate((source) => new Function('shop', 'return ' + source)(window.Alpine.$data(document.querySelector('.shop-root'))), code);
const flush = (page) => page.evaluate(() => window.Alpine.$data(document.querySelector('.shop-root')).flush());
const line = (name) => 'shop.listItems.find((line) => line.name === ' + JSON.stringify(name) + ')';
const notes = (page) => read(page, 'shop.notes.map((note) => note.text)');
const open = async (page) => {
    await page.goto('/login');
    await page.getByLabel('Identifiant').fill('e2e-parent');
    await page.getByLabel('Mot de passe').fill('e2e-password');
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).toHaveURL('/');
    await page.goto('/courses');
    await expect.poll(() => read(page, 'shop.queueReady && shop.priceBook !== null')).toBe(true);
};
// Un autre ecran du meme compte: ses requetes ne passent pas par la page, meme coupee.
const elsewhere = async (page, context) => {
    const token = await read(page, 'shop.token');
    const { cookies } = await context.storageState();
    const other = await request.newContext({ baseURL: new URL(page.url()).origin, storageState: { cookies, origins: [] } });
    return async (url, data) => {
        const answer = await other.post(url, { data, headers: { 'X-CSRF-Token': token, 'X-Requested-With': 'XMLHttpRequest' } });
        expect(answer.ok()).toBe(true);
        return answer.json();
    };
};
const cut = async (page, context) => {
    await context.setOffline(true);
    await expect.poll(() => read(page, 'shop.offline')).toBe(true);
};
const settled = (page) => expect.poll(() => read(page, 'shop.waiting === 0 && shop.pendingCount === 0 && !shop.flushing && !shop.offline'), { timeout: 20_000 }).toBe(true);

test('a tick made offline keeps the quantity on screen; what was added elsewhere afterwards stays to take', async ({ page, context }) => {
    await open(page);
    const milk = line('Lait demi-écrémé');
    const before = await read(page, '(() => { const row = ' + milk + '; return { list: shop.state.list.id, key: row.key, qty: row.qty, unit: row.unit, article: row.article, add: shop.urls.add }; })()');
    const post = await elsewhere(page, context);
    await cut(page, context);
    await read(page, 'void shop.toggle(' + milk + ')');
    await expect.poll(() => read(page, 'shop.pendingCount')).toBe(1);
    await page.waitForTimeout(1200);
    await post(before.add, { list: before.list, key: before.key, article: before.article, unit: before.unit, quantity: 3 });
    await context.setOffline(false);
    await settled(page);
    const rows = await read(page, 'shop.listItems.filter((row) => row.name === "Lait demi-écrémé").map((row) => [row.checked, row.qty])');
    expect(rows.sort()).toEqual([[false, 3], [true, before.qty]]);
    expect((await notes(page)).join(' ')).toContain(before.qty + ' cochés, comme sur votre écran, et une ligne de 3 à prendre.');
    await expect(page.getByText('À savoir sur votre liste')).toBeVisible();
    // Le compteur et la vue « En magasin » suivent les deux lignes.
    expect(await read(page, 'shop.state.checked === shop.listItems.filter((row) => row.checked).length && shop.state.count === shop.listItems.length')).toBe(true);
});

test('an article that is gone is said instead of the success message, online and after an offline addition', async ({ page, context }) => {
    await open(page);
    const add = '({ list: shop.state.list.id, key: ' + line('Farine') + '.key, article: "01ARZ3NDEKTSV4RRFFQ69G5FAV", quantity: 1, unit: "piece" })';
    const said = '« Farine » a été ajouté à votre liste sans cet article.';
    // L'article de la tuile a disparu depuis l'ouverture de la page.
    await read(page, 'void (window.essai = shop.addArticle({ key: "01ARZ3NDEKTSV4RRFFQ69G5FAV", name: "Francine", typeName: "Farine", weighed: false, type: { key: ' + line('Farine') + '.key } }).then(() => { window.toast = shop.toast && shop.toast.text; }))');
    await expect.poll(async () => (await notes(page)).join(' ')).toContain(said);
    await page.evaluate(() => window.essai);
    expect(await page.evaluate(() => window.toast)).toBeNull();
    await read(page, 'void (shop.notes = [])');
    await cut(page, context);
    await read(page, 'void shop.call(shop.urls.add, ' + add + ')');
    await expect.poll(() => read(page, 'shop.pendingCount')).toBe(1);
    await context.setOffline(false);
    await settled(page);
    expect((await notes(page)).join(' ')).toContain(said);
});

test('repeated failures of the sending are said once, and again after a success', async ({ page, context }) => {
    await open(page);
    await read(page, 'void (window.said = [], window.sayBefore = shop.say, shop.say = function (text, bad) { window.said.push(text); return window.sayBefore.call(this, text, bad); })');
    const failures = () => page.evaluate(() => window.said.filter((text) => text.startsWith('L\'envoi n\'a pas abouti')).length);
    const fail = async () => {
        await page.route('**/shop/replay', (route) => route.fulfill({ status: 500, body: 'panne' }));
        await cut(page, context);
        await read(page, 'void shop.bump(' + line('Farine') + ', 1)');
        await expect.poll(() => read(page, 'shop.pendingCount')).toBe(1);
        await context.setOffline(false);
    };
    await fail();
    await expect.poll(failures, { timeout: 20_000 }).toBe(1);
    for (let turn = 0; turn < 3; turn += 1) await flush(page);
    expect(await failures()).toBe(1);
    await page.unroute('**/shop/replay');
    await flush(page);
    await settled(page);
    await fail();
    await expect.poll(failures, { timeout: 20_000 }).toBe(2);
    await page.unroute('**/shop/replay');
    await flush(page);
    await settled(page);
});

test('a line stops at 9 999, with the steps, with additions, online and offline', async ({ page, context }) => {
    await open(page);
    await read(page, 'void shop.call(shop.listUrl("/items/" + ' + line('Œufs') + '.id), { quantity: 9999 })');
    await expect.poll(() => read(page, line('Œufs') + '.qty')).toBe(9999);
    await read(page, 'void shop.bump(' + line('Œufs') + ', 1)');
    expect(await read(page, 'shop.toast.text')).toBe('La quantité d\'une ligne ne dépasse pas 9 999.');
    const add = 'void shop.call(shop.urls.add, (() => { const row = ' + line('Œufs') + '; return { list: shop.state.list.id, key: row.key, article: row.article, unit: row.unit, quantity: 2 }; })())';
    const said = 'La quantité d\'une ligne ne dépasse pas 9 999 : « Œufs » reste à 9 999.';
    await read(page, add);
    await expect.poll(() => notes(page)).toEqual([said]);
    await read(page, 'void (shop.notes = [])');
    await cut(page, context);
    await read(page, add);
    await expect.poll(() => notes(page)).toEqual([said]);
    expect(await read(page, line('Œufs') + '.qty')).toBe(9999);
    await context.setOffline(false);
    await settled(page);
    expect(await notes(page)).toEqual([said]);
});

test('a list archived elsewhere leaves the screen, and one created elsewhere appears, without a reload', async ({ page, context }) => {
    await open(page);
    await page.evaluate(() => { window.memePage = true; });
    const post = await elsewhere(page, context);
    const urls = await read(page, '({ add: shop.urls.add, replay: shop.urls.replay })');
    const shown = () => read(page, 'shop.state && shop.state.list.id');
    const archive = async (list) => {
        const { version } = await (await page.request.get('/courses/shop/lists/' + list + '/state', { headers: { 'X-Requested-With': 'XMLHttpRequest' } })).json();
        const result = await post(urls.replay, { actions: [{ id: 'arch-' + list, at: new Date().toISOString(), op: 'list.archive', list, base: { version } }] });
        expect(result.applied).toEqual(['arch-' + list]);
    };
    // Les listes en cours sont archivees ailleurs, l'une apres l'autre: l'ecran prend la suivante, puis aucune.
    for (let list = await shown(); list; list = await shown()) {
        await archive(list);
        await read(page, 'void shop.comeBack()');
        await expect.poll(shown).not.toBe(list);
        await expect.poll(async () => (await notes(page)).join(' ')).toContain('a été archivée depuis un autre écran : elle n\'est plus affichée ici.');
        await page.waitForTimeout(800);
    }
    // Creee ailleurs: elle arrive au retour sur l'ecran.
    const made = await post(urls.add, { label: 'Pain' });
    await read(page, 'void shop.comeBack()');
    await expect.poll(shown).toBe(made.list.id);
    await expect(page.getByText('Pain', { exact: true }).first()).toBeVisible();
    // Archivee pendant que l'ecran la montre: un geste est refuse, et l'ecran se met a jour de lui-meme.
    await archive(made.list.id);
    await read(page, 'void shop.bump(' + line('Pain') + ', 1)');
    await expect.poll(shown).toBeNull();
    expect(await page.evaluate(() => window.memePage)).toBe(true);
});
