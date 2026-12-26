const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');

// Les blocs au-dessus du catalogue de « Mes courses »: « À racheter bientôt » et « Bonnes affaires », au telephone, sur
// ordinateur et sans reseau. Captures dans SHOP_PANELS_OUTPUT (sinon dans les resultats de Playwright).
const output = (info, name) => {
    const directory = process.env.SHOP_PANELS_OUTPUT;
    if (!directory) return info.outputPath(name);
    fs.mkdirSync(directory, { recursive: true });
    return path.join(directory, name);
};
const errors = [];

test.beforeAll(() => {
    const result = spawnSync('php', [path.join(__dirname, '..', 'Fixtures', 'prepare_panels_e2e.php')], { cwd: path.join(__dirname, '..', '..'), env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error(`Preparation des blocs impossible:\n${result.stdout}\n${result.stderr}`);
});

test.beforeEach(async ({ page }) => {
    errors.length = 0;
    page.on('pageerror', (error) => errors.push(error.message));
    await page.goto('/login');
    await page.getByLabel('Identifiant').fill('e2e-parent');
    await page.getByLabel('Mot de passe').fill('e2e-password');
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).toHaveURL('/');
});

test.afterEach(() => expect(errors).toEqual([]));

const panel = (page, id) => page.locator('[data-panel="' + id + '"]');
const rowOf = (page, id, name) => panel(page, id).locator('[data-panel-row]').filter({ has: page.getByRole('link', { name, exact: true }) });
const listed = (page, name) => page.locator('aside[aria-label="Ma liste"] li').filter({ has: page.getByRole('button', { name, exact: true }) });
const noSideScroll = (page) => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth);

test('the blocks on a phone: folded, then every fact, touch sizes, a quantity changed and added', async ({ page }, info) => {
    await page.setViewportSize({ width: 360, height: 800 });
    await page.goto('/courses');
    const rebuy = panel(page, 'rebuy');
    const title = rebuy.getByRole('button', { name: /À racheter bientôt/ });
    await expect(title).toHaveText(/\(7\)/);
    await expect(title).toHaveAttribute('aria-expanded', 'false');
    await title.click();
    await expect(rebuy.locator('[data-panel-row]')).toHaveCount(5);
    await expect(rebuy).toContainText('1 ticket à relire n\'est pas compté.');
    await expect(rebuy).toContainText('1 article acheté au moins 3 jours différents n\'a pas de type de produit');
    const milk = rowOf(page, 'rebuy', 'Lait');
    await expect(milk).toContainText(/acheté tous les 9 jours environ · dernier achat il y a 11 jours \(\d\d\/\d\d\/\d{4}\)/);
    await expect(milk).toContainText('Quantité habituelle par jour d\'achat : 6 pièces');
    await expect(rowOf(page, 'rebuy', 'Beurre doux')).toContainText('Quantité habituelle inconnue');
    for (const control of await rebuy.locator('button:visible:not(.help-tip), input:visible').all()) {
        expect((await control.boundingBox()).height).toBeGreaterThanOrEqual(44);
    }
    expect(await noSideScroll(page)).toBe(true);
    await page.screenshot({ path: output(info, 'racheter-telephone.png'), fullPage: true });

    // La quantite change au bouton, puis au clavier; une saisie fausse est refusee.
    const quantity = milk.getByRole('textbox', { name: /Quantité de Lait/ });
    await milk.getByRole('button', { name: 'Augmenter la quantité de Lait' }).click();
    await expect(quantity).toHaveValue('7');
    await quantity.fill('0');
    await quantity.blur();
    await expect(quantity).toHaveValue('7');
    await quantity.fill('4');
    await quantity.blur();
    await milk.getByRole('button', { name: 'Ajouter Lait à la liste' }).click();
    await expect(milk).toHaveCount(0);
    await expect(title).toHaveText(/\(6\)/);

    // Une pomme se pese: l'unite de vente habituelle suit.
    await rowOf(page, 'rebuy', 'Pommes').getByRole('button', { name: 'Ajouter Pommes à la liste' }).click();
    await expect(rowOf(page, 'rebuy', 'Pommes')).toHaveCount(0);

    const deals = panel(page, 'deals');
    await deals.getByRole('button', { name: /Bonnes affaires/ }).click();
    await expect(deals.locator('[data-panel-row]')).toHaveCount(4);
    await expect(deals.getByRole('button', { name: /Voir tout/ })).toBeHidden();
    expect(await noSideScroll(page)).toBe(true);
    await deals.scrollIntoViewIfNeeded();
    await page.screenshot({ path: output(info, 'affaires-telephone.png'), fullPage: true });

    await page.getByRole('button', { name: /Ma liste/ }).click();
    await expect(deals).toBeHidden();
    await expect(listed(page, 'Lait')).toContainText('4');
    await expect(listed(page, 'Pommes')).toContainText('1,2');
});

test('good deals on a desktop: savings, dates, other brand, cheaper elsewhere, added to the list', async ({ page }, info) => {
    await page.setViewportSize({ width: 1920, height: 1080 });
    await page.goto('/courses');
    const deals = panel(page, 'deals');
    // Le plus grand ecart d'abord, l'offre a venir en dernier.
    await expect(deals.locator('[data-panel-row] a')).toHaveText(['Lessive', 'Comté', 'Jus d\'orange', 'Miel']);
    await expect(rowOf(page, 'deals', 'Lessive')).toContainText(/3,30\s€ \/ l au lieu de 4,20\s€ \/ l \(-21\s%\)/);
    await expect(rowOf(page, 'deals', 'Lessive')).toContainText('le plus bas relevé en 12 mois, hors promotions');
    const cheese = rowOf(page, 'deals', 'Comté');
    await expect(cheese).toContainText('8,90 € / kg au lieu de 10,50 € / kg (-15 %) · note de l\'offre : pour 2 achetés');
    await expect(cheese).toContainText('Juraflore · 500 g — autre marque que d\'habitude');
    // L'autre offre du meme article dans le meme magasin (9,90 € / kg, plus longue) n'est pas le prix utilise.
    await expect(cheese).not.toContainText('9,90 € / kg');
    await expect(cheese).toContainText(/votre dernier prix payé : 10,50\s€ \/ kg \(Super U, /);
    await expect(rowOf(page, 'deals', 'Jus d\'orange')).toContainText(/reste moins cher chez Super U Exempleville : 1,20\s€ \/ l \(Marque U · 1 l, vu en rayon le /);
    await expect(rowOf(page, 'deals', 'Miel')).toContainText(/à partir du \d\d\/\d\d\/\d{4}, jusqu'au /);
    expect(await noSideScroll(page)).toBe(true);
    await page.screenshot({ path: output(info, 'blocs-ordinateur.png'), fullPage: true });
    // L'article precis de l'offre est ajoute, pas le type; il se change ensuite sur la ligne.
    await cheese.getByRole('button', { name: 'Ajouter Comté : Juraflore · 500 g à la liste' }).click();
    await expect(cheese).toContainText('Déjà dans votre liste');
    await expect(listed(page, 'Comté')).toHaveCount(1);
    await expect(listed(page, 'Comté')).toContainText('Juraflore');
    const shop = () => page.evaluate(() => {
        const data = window.Alpine.$data(document.querySelector('.shop-root'));
        const line = data.state.items.find((item) => item.name === 'Comté');
        const deal = data.dealRows.find((row) => row.name === 'Comté').deals[0];
        return { chosen: line.article === deal.add.article, unit: line.unit, listed: data.dealListed({ key: line.key }, deal) };
    });
    expect(await shop()).toEqual({ chosen: true, unit: 'piece', listed: 'Déjà dans votre liste' });
    await page.evaluate(() => {
        const data = window.Alpine.$data(document.querySelector('.shop-root'));
        return data.setArticle(data.state.items.find((item) => item.name === 'Comté'), '');
    });
    expect((await shop()).chosen).toBe(false);
    await expect(cheese).toContainText('Type déjà dans votre liste');

    // Demain et plus tard, sur la meme page: l'offre a venir commence, les autres finissent.
    await page.evaluate(() => { window.Alpine.$data(document.querySelector('.shop-root')).panelDay += 6; });
    await expect(deals.locator('[data-panel-row] a')).toHaveText(['Lessive', 'Miel', 'Comté']);
    // L'offre la moins chere du comte est finie: l'autre offre du meme magasin prend le relais.
    await expect(cheese).toContainText('9,90 € / kg au lieu de 10,50 € / kg');
    await expect(cheese).not.toContainText('8,90 € / kg');
    await expect(rowOf(page, 'deals', 'Miel')).toContainText('offre jusqu\'au');
});

test('the rest on a desktop: no longer proposed, restored from the card, added without a network, all added', async ({ page, context }) => {
    await page.setViewportSize({ width: 1920, height: 1080 });
    await page.goto('/courses');
    const rebuy = panel(page, 'rebuy');
    await expect(rebuy.locator('[data-panel-row]')).toHaveCount(5);
    await rebuy.getByRole('button', { name: 'Ne plus proposer Œufs' }).click();
    await expect(rowOf(page, 'rebuy', 'Œufs')).toHaveCount(0);
    await expect(page.locator('[role="status"]').filter({ hasText: 'ne sera plus proposé ici' })).toBeVisible();
    await page.reload();
    await expect(rowOf(page, 'rebuy', 'Café')).toHaveCount(1);
    await expect(rowOf(page, 'rebuy', 'Œufs')).toHaveCount(0);

    // La fiche dit l'etat, et le remet; le bloc suit a la fermeture.
    await page.getByRole('searchbox', { name: 'Chercher un article ou un type de produit' }).fill('œufs');
    await page.getByRole('link', { name: 'Détail d\'Œufs' }).click();
    const card = page.locator('[data-card-rebuy]');
    await expect(card).toContainText('de ne plus voir ce type proposé');
    await card.getByRole('button', { name: 'Le proposer à nouveau' }).click();
    // L'etat « ne plus proposer » se voyait sans rien ouvrir; de nouveau propose, il rejoint les reglages replies.
    await expect(card.getByRole('button', { name: 'Ne plus proposer' })).toBeHidden();
    await page.locator('[data-card-settings] > summary').click();
    await expect(card.getByRole('button', { name: 'Ne plus proposer' })).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(rowOf(page, 'rebuy', 'Œufs')).toHaveCount(1);

    // Sans reseau: « Ne plus proposer » le dit, l'ajout est garde puis envoye.
    await page.evaluate(() => navigator.serviceWorker && navigator.serviceWorker.ready.then(() => null));
    await context.setOffline(true);
    await page.evaluate(() => window.dispatchEvent(new CustomEvent('reseau:etat', { detail: { online: false } })));
    await rebuy.getByRole('button', { name: 'Ne plus proposer Café' }).click();
    await expect(page.getByText('« Ne plus proposer » demande le réseau')).toBeVisible();
    await expect(rowOf(page, 'rebuy', 'Café')).toHaveCount(1);
    await rowOf(page, 'rebuy', 'Café').getByRole('button', { name: 'Ajouter Café à la liste' }).click();
    await expect(rowOf(page, 'rebuy', 'Café')).toHaveCount(0);
    await expect(listed(page, 'Café')).toHaveCount(1);
    await context.setOffline(false);
    await page.evaluate(() => window.dispatchEvent(new CustomEvent('reseau:etat', { detail: { online: true } })));
    await expect.poll(async () => page.evaluate(() => window.Alpine.$data(document.querySelector('.shop-root')).pendingCount), { timeout: 20_000 }).toBe(0);

    const all = rebuy.getByRole('button', { name: /Tout ajouter/ });
    await expect(all).toHaveText('Tout ajouter (4)');
    await all.click();
    await expect(rebuy).toBeHidden();
    await page.reload();
    await expect(panel(page, 'rebuy')).toBeHidden();
    for (const name of ['Café', 'Œufs', 'Beurre doux', 'Savon', 'Farine']) await expect(listed(page, name)).toHaveCount(1);
});

test('a ticked product is not proposed again while its list is open, even without a network', async ({ page, context }) => {
    await page.setViewportSize({ width: 360, height: 800 });
    await page.goto('/courses');
    const shop = (run, arg) => page.evaluate(([code, value]) => new Function('data', 'value', code)(window.Alpine.$data(document.querySelector('.shop-root')), value), [run, arg]);
    const names = () => shop('return data.rebuyRows.map((row) => row.name)');
    const network = async (online) => {
        await context.setOffline(!online);
        await page.evaluate((state) => window.dispatchEvent(new CustomEvent('reseau:etat', { detail: { online: state } })), online);
    };
    const tick = (name) => shop('return data.toggle(data.state.items.find((item) => item.name === value))', name);
    await page.evaluate(() => navigator.serviceWorker.ready.then(() => null));
    await page.reload();
    await expect.poll(() => shop('return data.queueReady && !data.busy')).toBe(true);
    expect(await names()).not.toContain('Lait');

    await tick('Lait');
    expect(await names()).not.toContain('Lait');
    // Le jour se lit sur l'appareil: cachee jusqu'au septieme jour compris, proposee le huitieme.
    const later = async (days) => {
        await shop('data.panelDay += value', days);
        const found = await names();
        await shop('data.panelDay -= value', days);
        return found;
    };
    expect(await later(7)).not.toContain('Lait');
    expect(await later(8)).toContain('Lait');
    // Decoche puis retire: propose a nouveau; remis et recoche sans reseau: plus propose.
    await tick('Lait');
    await shop('return data.remove(data.state.items.find((item) => item.name === "Lait"))');
    expect(await names()).toContain('Lait');
    await network(false);
    await shop('return data.rebuyAdd(data.rebuyRows.find((row) => row.name === "Lait"))');
    await tick('Lait');
    expect(await names()).not.toContain('Lait');
    // Une autre liste, creee sans reseau: la premiere reste ouverte, ses coches comptent toujours.
    await shop('return data.createLocalList("Autre liste")');
    expect(await shop('return data.state.items.length')).toBe(0);
    expect(await names()).not.toContain('Lait');
    expect(await names()).toContain('Café');
    // Page rouverte sans reseau (sa copie date d'avant la coche): les copies des listes, sur l'appareil, le disent.
    await page.reload();
    await expect.poll(() => shop('return data.queueReady && data.state && data.state.list.name')).toBe('Autre liste');
    await expect.poll(names).not.toContain('Lait');
    expect(await names()).toContain('Café');
    // Sans reseau aussi, et pour une autre liste que celle affichee.
    expect(await later(7)).not.toContain('Lait');
    expect(await later(8)).toContain('Lait');
    await network(true);
    await expect.poll(() => shop('return data.pendingCount'), { timeout: 20_000 }).toBe(0);
    await page.reload();
    expect(await names()).not.toContain('Lait');

    // La liste ou il est coche est terminee: seuls les tickets confirmes comptent, il est propose a nouveau.
    const id = await shop('return Object.entries(data.rebuy.ticked).find(([, one]) => Object.keys(one.days).length > 0)[0]');
    await page.goto('/courses/shopping-lists/' + id);
    expect(await names()).not.toContain('Lait');
    await shop('return data.update({ completed: true })');
    expect(await names()).toContain('Lait');
    await page.goto('/courses');
    expect(await names()).toContain('Lait');
});
