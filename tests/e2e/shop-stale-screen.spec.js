const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');

// « Mes courses » sur un ecran en retard: « − » sur la quantite la plus petite et « Retirer » n'enlevent que la quantite
// affichee, ce qu'un autre appareil a ajoute demeure et un message le dit. « Retirer les articles pris », « Tout décocher »
// et « Terminer cette liste » ne valent que pour les lignes de l'ecran. Une liste qui quitte l'ecran apres un ajout fait
// sans reseau ne laisse aucune erreur. Cote serveur: tests/Functional/CourseListQuantityRulesTest.php.
// Donnees: tests/Fixtures/prepare_shop_units_e2e.php.
test.use({ serviceWorkers: 'block', viewport: { width: 1920, height: 1080 } });
test.describe.configure({ timeout: 120_000 });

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
    await page.waitForFunction(() => { const it = window.Alpine && window.Alpine.$data(document.querySelector('.shop-root')); return it && it.queueReady && it.priceBook; });
});
test.afterEach(() => { expect(errors).toEqual([]); });

const shop = (page, run, value) => page.evaluate(([code, given]) => new Function('it', 'given', 'return (' + code + ')(it, given)')(window.Alpine.$data(document.querySelector('.shop-root')), given), [run.toString(), value]);
const quantities = (page, name = 'Farine') => shop(page, (it, wanted) => it.state.items.filter((line) => line.name === wanted).map((line) => line.qty), name);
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

const aside = (page) => page.locator('aside[aria-label="Ma liste"]');
const BUTTONS = {
    '« − » de la liste': (page) => aside(page).getByRole('button', { name: 'Moins de Farine' }).click(),
    '« − » du catalogue, par type': (page) => page.getByRole('button', { name: 'Retirer un Farine', exact: true }).click(),
    '« − » du catalogue, par article': async (page) => page.getByRole('button', { name: 'Retirer un ' + await shop(page, (it) => it.items.find((item) => item.name === 'Coquillettes').articles[0].name), exact: true }).click(),
    '« Retirer »': async (page) => {
        const remove = aside(page).getByRole('button', { name: 'Retirer Farine de la liste' });
        if (!(await remove.isVisible())) await aside(page).getByRole('button', { name: 'Farine', exact: true }).click();
        await remove.click();
    },
};
for (const [name, press] of Object.entries(BUTTONS)) {
    test(name + ': only the quantity shown leaves', async ({ page, context }) => {
        const detail = name.includes('par article');
        if (detail) {
            // L'affichage par article est propre a la page du catalogue.
            await page.goto('/courses/products');
            await page.waitForFunction(() => { const it = window.Alpine && window.Alpine.$data(document.querySelector('.shop-root')); return it && it.queueReady && it.priceBook && it.state; });
        }
        const [token, list] = await shop(page, (it) => [it.token, it.state.list.id]);
        const other = async (line, data) => {
            const answer = await page.request.post('/courses/shop/lists/' + list + '/items/' + line, { headers: { 'X-CSRF-Token': token, 'X-Requested-With': 'XMLHttpRequest' }, data });
            expect(answer.ok()).toBe(true);
        };
        const type = detail ? 'Coquillettes' : 'Farine';
        for (const way of ['en ligne', 'avant le geste', 'apres le geste', 'rien ailleurs']) {
            const line = await shop(page, async (it, [one, wanted]) => {
                it.notes = [];
                for (const row of it.state.items.filter((item) => item.name === wanted)) await it.remove(row);
                const item = it.items.find((row) => row.name === wanted);
                await it.call(it.urls.add, { list: it.state.list.id, key: item.key, quantity: 1, unit: 'piece', ...(one ? { article: item.articles[0].id } : {}) });
                it.setDetail(one);
                it.q = one ? '' : wanted;
                it.family = 'all';
                return it.state.items.find((row) => row.name === wanted).id;
            }, [detail, type]);
            expect(await quantities(page, type), way).toEqual([1]);
            if (way !== 'en ligne') await cut(page, context);
            if (way !== 'apres le geste' && way !== 'rien ailleurs') await other(line, { quantity: 5 });
            await press(page);
            await expect.poll(() => quantities(page, type), way).toEqual(way === 'en ligne' ? [4] : []);
            if (way === 'apres le geste') await other(line, { step: 4, stepUnit: 'piece' });
            await restore(page, context);
            await expect.poll(() => quantities(page, type), way).toEqual(way === 'rien ailleurs' ? [] : [4]);
            expect(await shop(page, (it) => it.notes.map((note) => note.text)), way).toEqual(way === 'rien ailleurs' ? [] : ['La liste demandait plus de « ' + type + ' » que votre écran : 1 retiré, comme sur votre écran, et il en reste 4 à prendre.']);
        }
    });
}

// Les gestes de toute la liste: seules les lignes que l'ecran montre prises sont touchees.
const WHOLE = {
    'Retirer les articles pris': { after: { Beurre: true }, said: ': il reste dans la liste, coché.' },
    'Tout décocher': { after: { Beurre: true, Tomates: false }, said: ': il reste coché.' },
};
for (const [name, { after, said }] of Object.entries(WHOLE)) {
    test('« ' + name + ' »: only the lines shown as taken', async ({ page, context }) => {
        const [token, list] = await shop(page, (it) => [it.token, it.state.list.id]);
        const other = async (line, data) => {
            const answer = await page.request.post('/courses/shop/lists/' + list + '/items/' + line, { headers: { 'X-CSRF-Token': token, 'X-Requested-With': 'XMLHttpRequest' }, data });
            expect(answer.ok()).toBe(true);
        };
        const press = async () => {
            await page.getByRole('button', { name: 'Listes de courses' }).click();
            await page.getByRole('button', { name, exact: true }).click();
            await shop(page, (it) => it.queue);
        };
        const lines = () => shop(page, (it) => Object.fromEntries(it.state.items.filter((row) => ['Beurre', 'Tomates'].includes(row.name)).map((row) => [row.name, Boolean(row.checked)])));
        let sent = [];
        const text = '« Beurre » a été coché entre-temps, sans que votre écran le montre ' + said;
        // L'autre appareil coche Beurre pendant que l'ecran est en ligne; sans reseau, avant puis apres la coche de
        // Tomates; enfin, la reponse du serveur se perd et le geste est refait.
        for (const way of ['en ligne', 'ailleurs avant', 'ailleurs apres', 'reponse perdue']) {
            const [butter, tomatoes] = await shop(page, async (it) => {
                it.notes = [];
                for (const row of it.state.items.filter((one) => one.checked || ['Beurre', 'Tomates'].includes(one.name))) await it.remove(row);
                await it.addFree('Beurre');
                await it.addFree('Tomates');
                return ['Beurre', 'Tomates'].map((wanted) => it.state.items.find((row) => row.name === wanted).id);
            });
            const tick = () => shop(page, (it, id) => it.toggle(it.state.items.find((row) => row.id === id)), tomatoes);
            const alone = way === 'en ligne' || way === 'reponse perdue';
            if (alone) {
                await tick();
                await other(butter, { checked: true });
            } else {
                await cut(page, context);
                if (way === 'ailleurs avant') await other(butter, { checked: true });
                await tick();
                if (way === 'ailleurs apres') await other(butter, { checked: true });
                // Sans reseau, le geste est refuse et rien ne change.
                await press();
                expect(await shop(page, (it) => it.toast.text), way).toBe('Cette action demande le réseau : elle sera possible à la reconnexion.');
                expect(await lines(), way).toEqual({ Beurre: false, Tomates: true });
                await context.setOffline(false);
            }
            if (way === 'reponse perdue') {
                sent = [];
                const route = async (one) => { sent.push(one.request().postDataJSON().id); await one.fetch(); await one.abort(); };
                await page.route('**/courses/shop/lists/' + list, route, { times: 1 });
                await press();
                expect(await lines(), way).toEqual({ Beurre: false, Tomates: true });
                // L'ecran n'a pas ete relu: le meme geste, sous le meme identifiant.
                await shop(page, (it) => { it.offline = false; });
            }
            if (alone) {
                expect(await lines(), way).toEqual({ Beurre: false, Tomates: true });
                const [request] = await Promise.all([page.waitForRequest('**/courses/shop/lists/' + list), press()]);
                if (way === 'reponse perdue') expect(sent).toEqual([request.postDataJSON().id]);
            } else {
                // Appui avant que l'ecran soit relu (l'application le relit d'elle-meme au retour du reseau): la coche en
                // attente part d'abord.
                const before = await shop(page, async (it, body) => {
                    it.offline = false;
                    const [waiting, butter] = [it.pendingCount, it.state.items.find((row) => row.name === 'Beurre').checked];
                    await it.update(body);
                    return [waiting, Boolean(butter)];
                }, name === 'Tout décocher' ? { uncheckAll: true } : { removeChecked: true });
                expect(before, way).toEqual([1, false]);
            }
            await expect.poll(lines, way).toEqual(after);
            expect(await shop(page, (it) => it.notes.map((note) => note.text)), way).toEqual([text]);
        }
        // L'ecran a jour montre Beurre pris: le geste vaut pour lui.
        await press();
        await expect.poll(lines).toEqual(name === 'Tout décocher' ? { Beurre: false, Tomates: false } : {});
    });
}

// Une ligne changee ailleurs sans que l'ecran le montre: le geste est refuse, la ligne a jour s'affiche et le message la nomme.
const STALE = {
    'Retirer': { act: (it, row) => it.remove(row), other: { checked: true }, line: [1, 'piece', true], said: '« Sel » a été coché entre-temps, sans que votre écran le montre : il reste dans la liste, coché.' },
    'unite': { act: (it, row) => it.setUnit(row, 'kg'), other: { step: 1, stepUnit: 'piece' }, line: [2, 'piece', false], said: '« Sel » a changé entre-temps, sans que votre écran le montre : votre changement d\'unité n\'a pas été appliqué, la ligne reste à 2.' },
    'coche': { act: (it, row) => it.toggle(row), other: { unit: 'kg', quantity: 2 }, line: [2, 'kg', false], said: 'L\'unité de « Sel » a changé entre-temps, sans que votre écran le montre : votre coche n\'a pas été appliquée, la ligne reste à 2 kg à prendre.' },
};
for (const [name, { act, other, line, said }] of Object.entries(STALE)) {
    test('a line changed elsewhere stays, and is named (' + name + ')', async ({ page, context }) => {
        const [token, list] = await shop(page, (it) => [it.token, it.state.list.id]);
        const shownLine = () => shop(page, (it) => it.state.items.filter((row) => row.name === 'Sel').map((row) => [row.qty, row.unit, Boolean(row.checked)]));
        for (const way of ['en ligne', 'sans reseau']) {
            const id = await shop(page, async (it) => {
                it.notes = [];
                for (const row of it.state.items.filter((one) => one.name === 'Sel')) await it.remove(row);
                await it.addFree('Sel');
                return it.state.items.find((row) => row.name === 'Sel').id;
            });
            if (way === 'sans reseau') await cut(page, context);
            const answer = await page.request.post('/courses/shop/lists/' + list + '/items/' + id, { headers: { 'X-CSRF-Token': token, 'X-Requested-With': 'XMLHttpRequest' }, data: other });
            expect(answer.ok()).toBe(true);
            await page.evaluate(([code, wanted]) => {
                const it = window.Alpine.$data(document.querySelector('.shop-root'));
                return new Function('it', 'row', 'return (' + code + ')(it, row)')(it, it.state.items.find((row) => row.id === wanted));
            }, [act.toString(), id]);
            if (way === 'sans reseau') await restore(page, context);
            await expect.poll(shownLine, way).toEqual([line]);
            // Sans reseau, le renvoi vers « Conflits » suit, comme pour tout geste refuse.
            const texts = await shop(page, (it) => it.notes.map((note) => note.text));
            expect(texts[0], way).toBe(said);
            expect(texts.slice(1).every((text) => text.includes('« Conflits »')), way).toBe(true);
            expect(texts.length, way).toBe(way === 'en ligne' ? 1 : 2);
        }
    });
}

test('finishing a list names what is still to take elsewhere', async ({ page }) => {
    const [token, list] = await shop(page, (it) => [it.token, it.state.list.id]);
    const answer = await page.request.post('/courses/shop/add', { headers: { 'X-CSRF-Token': token, 'X-Requested-With': 'XMLHttpRequest' }, data: { list, label: 'Citrons' } });
    expect(answer.ok()).toBe(true);
    await shop(page, (it) => it.update({ completed: true }));
    expect(await shop(page, (it) => [it.state.list.completed, it.state.items.some((row) => row.name === 'Citrons' && !row.checked), it.notes.map((note) => note.text)])).toEqual([true, true, ['La liste est terminée, mais « Citrons » est encore à prendre, sans que votre écran le montre. « Rouvrir cette liste » la remet en cours.']]);
    await shop(page, async (it) => { it.notes = []; await it.update({ completed: false }); await it.update({ completed: true }); });
    expect(await shop(page, (it) => it.notes.length)).toBe(0);
    await shop(page, (it) => it.update({ completed: false }));
});

test('« + » then « Retirer », before the first answer: the line leaves', async ({ page }) => {
    await shop(page, async (it) => {
        if (!it.state.items.some((row) => row.name === 'Farine')) await it.add(it.items.find((row) => row.name === 'Farine'));
        const row = it.state.items.find((one) => one.name === 'Farine');
        await Promise.all([it.bump(row, 1), it.remove(row)]);
    });
    expect(await quantities(page)).toEqual([]);
    expect(await shop(page, (it) => it.notes.length)).toBe(0);
    // « + » puis « − »: la difference de chacun.
    await shop(page, async (it) => {
        await it.add(it.items.find((one) => one.name === 'Farine'));
        const row = it.state.items.find((one) => one.name === 'Farine');
        await Promise.all([it.bump(row, 1), it.bump(row, -1)]);
    });
    expect(await quantities(page)).toEqual([1]);
});

for (const mode of ['prepare', 'shop']) {
    test('a list leaving the screen after an addition made without a network raises no error (' + mode + ')', async ({ page, context }) => {
        await shop(page, async (it, wanted) => {
            if (!it.state) await it.addFree('Base');
            it.mode = wanted;
        }, mode);
        // La fenetre de confirmation est chargee avant la coupure (sans service worker ici).
        await shop(page, (it) => { it.archiveList(); });
        await page.locator('.swal2-cancel').click();
        await expect(page.locator('.swal2-container')).toHaveCount(0);
        await cut(page, context);
        const count = await shop(page, (it) => it.state.count);
        await shop(page, async (it) => { await it.addFree('Bougies'); });
        expect(await shop(page, (it) => it.state.count)).toBe(count + 1);
        await page.waitForTimeout(300);
        await shop(page, (it) => { it.archiveList(); });
        await page.locator('.swal2-confirm').click();
        await expect.poll(() => shop(page, (it) => it.state)).toBeNull();
        await page.waitForTimeout(300);
        expect(errors).toEqual([]);
        await restore(page, context);
        await shop(page, async (it) => { if (!it.state) await it.addFree('Suite'); });
    });
}
