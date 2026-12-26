const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');

// « Mes courses » sans reseau: ce que l'appareil calcule d'une ligne (prix de l'unite choisie, prix a verifier, meme produit
// dans une autre unite) est ce que le serveur calcule de la meme ligne; une part decochee rejoint celle a prendre; un geste
// fait pendant l'envoi d'une liste creee sans reseau la retrouve. Donnees: tests/Fixtures/prepare_shop_units_e2e.php.
// Sans service worker: seules les requetes de la page comptent ici.
test.use({ serviceWorkers: 'block', viewport: { width: 1920, height: 1080 } });
test.describe.configure({ timeout: 90_000 });

let errors;
test.beforeAll(() => {
    const made = spawnSync('php', [path.join(__dirname, '..', 'Fixtures', 'prepare_shop_units_e2e.php')], { cwd: path.join(__dirname, '..', '..'), env: process.env, encoding: 'utf8' });
    if (made.status !== 0) throw new Error('Preparation impossible:\n' + made.stdout + '\n' + made.stderr);
});
test.beforeEach(async ({ page }) => {
    errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto('/login');
    await page.getByLabel('Identifiant').fill('e2e-parent');
    await page.getByLabel('Mot de passe').fill('e2e-password');
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).toHaveURL('/');
    await page.goto('/courses');
    // La file de l'appareil et le releve des prix sont lus.
    await page.waitForFunction(() => { const shop = window.Alpine && window.Alpine.$data(document.querySelector('.shop-root')); return shop && shop.queueReady && shop.priceBook; });
});
test.afterEach(() => { expect(errors).toEqual([]); });

const shop = (page, run, value) => page.evaluate(([code, given]) => new Function('shop', 'given', 'return (' + code + ')(shop, given)')(window.Alpine.$data(document.querySelector('.shop-root')), given), [run.toString(), value]);
const rows = (page, name) => shop(page, (it, wanted) => it.state.items.filter((line) => line.name === wanted).map((line) => [line.id, line.qty, line.checked]), name);
const cut = async (page, context) => {
    await context.setOffline(true);
    await shop(page, (it) => { it.offline = true; });
};
const restore = async (page, context) => {
    await context.setOffline(false);
    await expect.poll(() => shop(page, async (it) => {
        it.offline = false;
        if (it.pendingCount > 0) await it.flush();
        return it.pendingCount;
    }), { timeout: 30_000 }).toBe(0);
};
// Ce que l'ecran montre et compte: total de chaque ligne par magasin, parcours, prix a verifier, autre unite.
const shown = (page) => shop(page, (it) => {
    const stores = it.stores.map((store) => store.id);
    it.refreshPlan();
    return {
        lines: Object.fromEntries(it.state.items.map((line) => [line.id, {
            name: line.name, unit: line.unit, qty: line.qty,
            totals: stores.map((store) => { const price = it.priceAt(line, store); return price ? store.slice(-4) + ' ' + price.total + ' ' + (price.borrowed || '') : null; }).filter(Boolean).sort(),
            olds: stores.filter((store) => it.oldAt(line, store)).sort(),
        }])),
        single: it.plan.single.map((row) => [row.id, row.total, row.covered]),
        stale: it.staleLines.map((row) => [row.name, row.store, row.sold, row.sizePhrase, row.date]),
        other: it.state.items.filter((line) => it.inOtherUnit(line)).map((line) => line.name + ' ' + line.unit),
    };
});

test('without a network, a changed unit takes the price the server would take, and the figures of the list follow', async ({ page, context }) => {
    const list = page.locator('aside[aria-label="Ma liste"]');
    const before = await shown(page);
    const server = await shop(page, (it) => ({ stale: it.state.stale.map((row) => [row.name, row.store, row.sold, row.sizePhrase, row.date]), other: it.state.items.filter((line) => line.otherUnit).map((line) => line.name + ' ' + line.unit) }));
    expect([before.stale, before.other]).toEqual([server.stale, server.other]);
    expect(before.stale.map((row) => row[0])).toEqual(['Farine', 'Gruyère']);

    await cut(page, context);
    const units = { 'Comté': 'kg', 'Gruyère': 'kg', 'Pommes': 'kg', 'Beurre doux': 'piece' };
    await shop(page, async (it, wanted) => { for (const line of [...it.state.items]) if (wanted[line.name]) await it.setUnit(line, wanted[line.name]); }, units);
    await shop(page, async (it) => it.remove(it.state.items.find((line) => line.name === 'Farine')));
    const device = await shown(page);
    expect(device.stale.map((row) => row[0])).toEqual(['Comté']);
    expect(device.other).toEqual([]);
    await expect(list.locator('[data-line-other-unit]:visible')).toHaveCount(0);
    await expect(list).toContainText('1 prix à vérifier, non compté');
    await expect(list).not.toContainText('Farine');

    await restore(page, context);
    expect(await shown(page)).toEqual(device);
    expect(await shop(page, (it) => it.state.stale.map((row) => [row.name, row.store, row.sold, row.sizePhrase, row.date]))).toEqual(device.stale);
});

test('the unit of the line is always one of the choices', async ({ page }) => {
    const line = page.locator('aside[aria-label="Ma liste"] li').filter({ has: page.getByRole('button', { name: 'Sirop d\'érable', exact: true }) });
    await line.getByRole('button', { name: 'Sirop d\'érable', exact: true }).click();
    const select = line.locator('select').first();
    await expect(select).toHaveValue('kg');
    await expect(select.locator('option')).toHaveText(['pièce', 'litre', 'kg']);
});

test('an unticked part joins the one still to take, online and without a network', async ({ page, context }) => {
    const untick = (name) => shop(page, async (it, wanted) => {
        const line = it.state.items.find((row) => row.name === wanted && row.checked);
        const done = it.toggle(line, '');
        // Un appui sur « + » avant la reponse porte sur la ligne reunie.
        const more = it.bump(it.state.items.find((row) => row.name === wanted), 1);
        await done;
        return more;
    }, name);
    const [taken] = (await rows(page, 'Riz long')).filter((row) => row[2]);
    await untick('Riz long');
    expect(await rows(page, 'Riz long')).toEqual([[taken[0], 6, false]]);

    await cut(page, context);
    const [grain] = (await rows(page, 'Semoule')).filter((row) => row[2]);
    await untick('Semoule');
    expect(await rows(page, 'Semoule')).toEqual([[grain[0], 6, false]]);
    await restore(page, context);
    expect(await rows(page, 'Semoule')).toEqual([[grain[0], 6, false]]);

    await shop(page, (it) => it.update({ uncheckAll: true }));
    expect((await rows(page, 'Lentilles')).map((row) => row.slice(1))).toEqual([[5, false]]);
    await page.reload();
    for (const name of ['Riz long', 'Semoule', 'Lentilles']) expect(await rows(page, name)).toHaveLength(1);
});

test('what another device changed meanwhile is kept: ticks, additions and steps made without a network', async ({ page, context }) => {
    // L'autre appareil: les memes requetes, sans passer par cet ecran.
    const token = await shop(page, (it) => it.token);
    const list = await shop(page, (it) => it.state.list.id);
    const other = async (url, data) => {
        const answer = await page.request.post(url, { headers: { 'X-CSRF-Token': token, 'X-Requested-With': 'XMLHttpRequest' }, data });
        expect(answer.ok()).toBe(true);
        return answer.json();
    };
    const line = (name) => shop(page, (it, wanted) => it.state.items.find((row) => row.name === wanted && !row.checked).id, name);
    const key = (name) => shop(page, (it, wanted) => it.items.find((item) => item.name === wanted).key, name);
    const quantities = async (name) => (await rows(page, name)).map((row) => row.slice(1)).sort((a, b) => a[1] - b[1] || a[0] - b[0]);
    const url = (id) => '/courses/shop/lists/' + list + '/items/' + id;
    const act = (name, run) => shop(page, async (it, [wanted, code]) => new Function('it', 'line', 'return (' + code + ')(it, line)')(it, it.state.items.find((row) => row.name === wanted && !row.checked)), [name, run.toString()]);

    // En ligne, sur un ecran en retard: la coche vaut pour ses 6 briques, le « + » s'ajoute.
    const eggs = await line('Œufs');
    await other(url(await line('Lait demi-écrémé')), { quantity: 8 });
    await other(url(eggs), { quantity: 4 });
    await act('Lait demi-écrémé', (it, row) => it.toggle(row, ''));
    expect(await quantities('Lait demi-écrémé')).toEqual([[2, false], [6, true]]);
    await expect(page.getByRole('alert').filter({ hasText: 'À savoir sur votre liste' })).toContainText('« Lait demi-écrémé » que votre écran : 6 cochés, comme sur votre écran, et une ligne de 2 à prendre.');
    await act('Œufs', (it, row) => it.bump(row, 1));
    expect(await quantities('Œufs')).toEqual([[5, false]]);

    await act('Beurre doux', (it, row) => it.call(it.listUrl('/items/' + row.id), { unit: 'piece', quantity: 1 }));
    await cut(page, context);
    const coffee = await key('Café moulu');
    const butter = await line('Beurre doux');
    // Ajoute ici sans reseau, et la-bas en meme temps; ici, change puis retire: la part de l'autre reste.
    await act('Café moulu', (it, row) => it.remove(row));
    await shop(page, async (it, wanted) => it.add(it.items.find((item) => item.key === wanted)), coffee);
    await act('Café moulu', (it, row) => it.bump(row, 1));
    expect(await quantities('Café moulu')).toEqual([[2, false]]);
    await act('Beurre doux', (it, row) => it.bump(row, 1));
    await act('Beurre doux', (it, row) => it.bump(row, 1));
    await other(url(butter), { step: 1, stepUnit: 'piece' });
    await restore(page, context);
    expect(await quantities('Beurre doux')).toEqual([[4, false]]);
    expect(await quantities('Café moulu')).toEqual([[2, false]]);

    // Produit absent de cet ecran, ajoute des deux cotes.
    await act('Café moulu', (it, row) => it.remove(row));
    await cut(page, context);
    await other('/courses/shop/add', { list, key: coffee, quantity: 3 });
    await shop(page, async (it, wanted) => it.add(it.items.find((item) => item.key === wanted)), coffee);
    await act('Café moulu', (it, row) => it.bump(row, 1));
    expect(await quantities('Café moulu')).toEqual([[2, false]]);
    await restore(page, context);
    expect(await quantities('Café moulu')).toEqual([[5, false]]);
    await act('Café moulu', (it, row) => it.remove(row));
    await cut(page, context);
    await other('/courses/shop/add', { list, key: coffee, quantity: 3 });
    await shop(page, async (it, wanted) => it.add(it.items.find((item) => item.key === wanted)), coffee);
    await act('Café moulu', (it, row) => it.remove(row));
    expect(await quantities('Café moulu')).toEqual([]);
    await restore(page, context);
    expect(await quantities('Café moulu')).toEqual([[3, false]]);

    // L'ecran et le serveur disent la meme chose.
    const here = await shown(page);
    await page.reload();
    await page.waitForFunction(() => { const it = window.Alpine && window.Alpine.$data(document.querySelector('.shop-root')); return it && it.queueReady; });
    expect(await shown(page)).toEqual(here);
});

test('a gesture made while a list created without a network is being sent reaches that list', async ({ page, context }) => {
    await cut(page, context);
    await shop(page, async (it) => { await it.createLocalList('Essai sans reseau'); await it.add(it.items.find((item) => item.name === 'Farine')); });
    expect(await shop(page, (it) => it.state.list.id)).toMatch(/^tmp-/);
    // Le reseau revient et la liste n'est pas encore envoyee: le releve de prix ne s'ouvre pas sans elle.
    expect(await page.evaluate(() => {
        document.documentElement.dataset.reseau = 'en-ligne';
        document.querySelector('[data-list-survey]').click();
        const it = window.Alpine.$data(document.querySelector('.shop-root'));
        const said = it.toast.text;
        it.toast = null;
        return said;
    })).toContain('pas encore enregistrée sur le serveur');
    expect(new URL(page.url()).pathname).toBe('/courses');
    const missing = [];
    page.on('response', (response) => { if (response.status() === 404) missing.push(response.url()); });
    await context.setOffline(false);
    // « Terminer cette liste » demande le reseau: la file part d'abord, puis la liste porte son vrai identifiant.
    const done = await shop(page, async (it) => { it.offline = false; return [await it.update({ completed: true }), it.state.list.id, it.state.list.completed, it.toast && it.toast.text]; });
    expect(done[0]).toBe(true);
    expect(done[1]).toMatch(/^[0-9A-Z]{26}$/);
    expect(done[2]).toBe(true);
    expect(done[3]).toBeNull();
    expect(missing).toEqual([]);
});
