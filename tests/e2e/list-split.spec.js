const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { openGate } = require('./support/gate');

// Une ligne de liste dont le type a ete reparti entre plusieurs: l'utilisateur choisit, sur la ligne, sans l'ouvrir.
const PORT = Number(process.env.E2E_PORT || 8099);
const SIZES = [{ width: 360, height: 740 }, { width: 1920, height: 1080 }];
const NAMES = ['Haricots', 'Lentilles'];
const output = (info, name) => {
    const directory = process.env.SHOP_LIST_OUTPUT;
    if (!directory) return info.outputPath(name);
    fs.mkdirSync(directory, { recursive: true });
    return path.join(directory, name);
};
const both = async (page, info, name) => {
    await page.waitForTimeout(400);
    await page.screenshot({ path: output(info, name + '-clair.png') });
    await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
    await page.waitForTimeout(400);
    await page.screenshot({ path: output(info, name + '-sombre.png') });
    await page.evaluate(() => document.documentElement.removeAttribute('data-theme'));
};
const login = async (page, base) => {
    await page.goto(base + '/login');
    await page.getByLabel('Identifiant').fill('e2e-parent');
    await page.getByLabel('Mot de passe').fill('e2e-password');
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).toHaveURL(base + '/');
};
const choices = (page, name) => page.locator('[data-line-split]:visible').and(page.getByRole('group', { name: 'Choisir le type de ' + name, exact: true }));
const names = (page) => page.evaluate(() => window.Alpine.$data(document.querySelector('.shop-root')).state.items.map((line) => line.name));

let gate;
test.beforeAll(async () => {
    const result = spawnSync('php', [path.join(__dirname, '..', 'Fixtures', 'prepare_split_e2e.php')], { cwd: path.join(__dirname, '..', '..'), env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error('Preparation impossible:\n' + result.stdout + '\n' + result.stderr);
    gate = await openGate(PORT + 100, PORT);
});
test.afterAll(async () => { await gate.stop(); });

SIZES.forEach((size, index) => {
    test('a split type is chosen on its line (' + size.width + ')', async ({ page }, info) => {
        const errors = [];
        page.on('pageerror', (error) => errors.push(error.message));
        const name = NAMES[index];
        await page.setViewportSize(size);
        await login(page, '');
        await page.goto('/courses');
        if (size.width < 1024) await page.getByRole('group', { name: 'Affichage' }).getByRole('button', { name: /^Ma liste/ }).click();
        const group = choices(page, name);
        await expect(group.getByRole('button')).toHaveCount(2);
        const line = page.locator('li').filter({ has: group });
        await expect(line).toContainText('Ce type a été réparti : choisissez');
        await expect(line).not.toContainText('Hors catalogue : pas de prix');
        for (const button of await group.getByRole('button').all()) {
            await expect(button).toContainText('(2 articles)');
            expect((await button.boundingBox()).height).toBeGreaterThanOrEqual(44);
        }
        // Les pommes sont sur la liste au kilo et a la piece.
        await expect(page.locator('[data-line-other-unit]:visible')).toHaveCount(2);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
        await group.scrollIntoViewIfNeeded();
        await page.mouse.wheel(0, 200);
        await both(page, info, 'type-reparti-liste-' + size.width);
        // En magasin aussi.
        await page.getByRole('button', { name: 'En magasin', exact: true }).filter({ visible: true }).first().click();
        await expect(choices(page, name).getByRole('button')).toHaveCount(2);
        await choices(page, name).scrollIntoViewIfNeeded();
        await page.mouse.wheel(0, 200);
        await both(page, info, 'type-reparti-magasin-' + size.width);
        const wanted = choices(page, name).getByRole('button').first();
        const chosen = (await wanted.textContent()).replace(/ \(.*/, '');
        await wanted.click();
        await expect.poll(() => names(page)).toContain(chosen);
        expect(await names(page)).not.toContain(name);
        await expect(choices(page, name)).toHaveCount(0);
        await page.reload();
        expect(await names(page)).toContain(chosen);
        expect(errors).toEqual([]);
    });
});

test('without a network the choice is kept on the device, then sent', async ({ page }) => {
    await page.setViewportSize(SIZES[0]);
    await login(page, gate.url);
    await page.goto(gate.url + '/courses');
    await page.evaluate(async () => { await navigator.serviceWorker.ready; });
    await page.waitForFunction(() => navigator.serviceWorker.controller !== null);
    await page.goto(gate.url + '/courses');
    await page.getByRole('group', { name: 'Affichage' }).getByRole('button', { name: /^Ma liste/ }).click();
    gate.close();
    const wanted = choices(page, 'Riz').getByRole('button').first();
    const chosen = (await wanted.textContent()).replace(/ \(.*/, '');
    await wanted.click();
    await expect.poll(() => names(page)).toContain(chosen);
    await expect(choices(page, 'Riz')).toHaveCount(0);
    expect(await page.evaluate(() => window.Alpine.$data(document.querySelector('.shop-root')).pendingCount)).toBe(1);
    gate.open();
    await expect.poll(() => page.evaluate(async () => {
        const shop = window.Alpine.$data(document.querySelector('.shop-root'));
        if (shop.pendingCount > 0) await shop.flush();
        return shop.pendingCount;
    }), { timeout: 30_000 }).toBe(0);
    await page.reload();
    expect(await names(page)).toContain(chosen);
    expect(await names(page)).not.toContain('Riz');
});
