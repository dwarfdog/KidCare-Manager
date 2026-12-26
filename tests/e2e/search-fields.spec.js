const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { typeWatched, check, signIn } = require('./support/typing');

// Les champs de recherche ne perdent ni le focus, ni leur curseur, ni une lettre pendant la frappe; la recherche est
// tolerante; le catalogue s'affiche par type ou au detail; apres une modification, les filtres et le dernier produit
// touche sont retrouves. Compte a part, avec plusieurs centaines d'articles inventes
// (tests/Fixtures/prepare_catalogue_e2e.php).
const root = path.resolve(__dirname, '../..');
const ACCOUNT = 'e2e-catalogue';

test.beforeAll(() => {
    const result = spawnSync(process.env.PHP_BINARY || 'php', ['tests/Fixtures/prepare_catalogue_e2e.php'], { cwd: root, env: process.env, encoding: 'utf8' });
    if (result.error || result.status !== 0) throw new Error(result.error ? result.error.message : result.stdout + result.stderr);
});

const phone = { width: 360, height: 740 };
const desktop = { width: 1920, height: 1080 };
// Onglet a l'ordinateur, liste deroulante au telephone: le <select> porte le choix dans les deux cas.
const family = async (page, name) => {
    const tab = page.getByRole('tab', { name });
    if (page.viewportSize().width >= 640) await tab.click();
    else await page.getByLabel('Famille :').selectOption(await page.getByLabel('Famille :').locator('option', { hasText: name }).getAttribute('value'));
};
const catalogue = (page) => page.getByRole('searchbox', { name: 'Chercher un article ou un type de produit' });
const tiles = (page) => page.locator('article[data-row-key]');
const lines = (page) => page.locator('tr[data-row-key]:not(.hidden)');

const open = async (page, url, size = desktop) => {
    await page.setViewportSize(size);
    await signIn(page, ACCOUNT);
    await page.goto(url);
};

// Chaque champ de recherche: page, champ, texte tape, ce qui doit etre trouve.
const fields = [
    ['Mes courses', '/courses', catalogue, 'mimolette', (page) => tiles(page).first(), 'Mimolette'],
    ['Catalogue', '/courses/products', catalogue, 'mimolette', (page) => tiles(page).first(), 'Mimolette'],
    ['Comparer', '/courses/analytics', (page) => page.getByPlaceholder('Chercher, ou'), 'mimolette', (page) => page.locator('[x-data="courseCompare"]'), 'Mimolette'],
    ['Vue détaillée', '/courses/products/detail', (page) => page.locator('input[name="q"]'), 'mimolette', (page) => lines(page).first(), 'Mimolette'],
    ['Articles à compléter', '/courses/complete', (page) => page.getByLabel('Chercher un article'), 'farine', (page) => lines(page).first(), 'Farine'],
    ['Classer les articles', '/courses/products/classify', (page) => page.getByLabel('Chercher un article'), 'bougie', (page) => page.locator('[data-row-key]:not(.hidden)').first(), 'BOUGIE'],
    ['Tickets', '/courses/receipts', (page) => page.getByLabel('Chercher un ticket'), 'auchan', (page) => lines(page).first(), 'Auchan'],
    ['Opérations de la Banque', '/bank/transactions?range=all', (page) => page.getByRole('searchbox', { name: 'Rechercher un libellé' }), 'boulangerie', (page) => page.locator('section[data-live-region="liste"]'), ''],
    ['Archives', '/archives', (page) => page.getByPlaceholder('Rechercher dans les archives'), 'mimolette', null, ''],
];
for (const [name, url, field, text, result, expected] of fields) {
    for (const [device, size] of [['ordinateur', desktop], ['téléphone', phone]]) {
        test(name + ' : la frappe garde le focus, ' + device, async ({ page }) => {
            await open(page, url, size);
            for (const delay of [0, 220, 600]) {
                await field(page).fill('');
                await typeWatched(page, field(page), text, { delay, settle: 900 });
            }
            if (result) await expect(result(page)).toContainText(expected);
            // Effacer, puis reprendre: toujours le meme champ.
            for (let index = 0; index < text.length; index += 1) await page.keyboard.press('Backspace');
            await page.waitForTimeout(700);
            await check(page, '');
        });
    }
}

for (const [device, size] of [['ordinateur', desktop], ['téléphone', phone]]) {
    test('Fiche d\'un magasin : la frappe garde le focus, ' + device, async ({ page }) => {
        await open(page, '/courses/stores', size);
        const href = await page.locator('tr[data-row-key]').filter({ hasText: 'Auchan' }).locator('a[href*="/courses/stores/"]').first().getAttribute('href');
        await page.goto(href);
        const field = page.locator('main input[type="search"]');
        for (const delay of [0, 220]) {
            await field.fill('');
            await typeWatched(page, field, 'mimolete', { delay, settle: 600 });
        }
        await expect(lines(page).first()).toContainText(/mimo/i);
    });
}

test('la palette Ctrl+K garde le focus', async ({ page }) => {
    await open(page, '/courses');
    await page.keyboard.press('Control+k');
    await typeWatched(page, page.locator('.app-palette-input'), 'mimolette', { delay: 60, settle: 1200 });
});

test('Banque : la recherche se fait sur place, l\'adresse la garde', async ({ page }) => {
    await open(page, '/bank/transactions?range=all');
    let loads = 0;
    page.on('framenavigated', () => { loads += 1; });
    await typeWatched(page, page.getByRole('searchbox', { name: 'Rechercher un libellé' }), 'introuvable', { delay: 30 });
    // L'adresse change quand la reponse du serveur est affichee: c'est elle qui est attendue, pas une duree.
    await expect.poll(() => new URL(page.url()).searchParams.get('list_q'), { timeout: 20_000 }).toBe('introuvable');
    await check(page, 'introuvable');
    await expect(page.getByLabel('Filtres actifs')).toContainText('Recherche : introuvable');
    await page.keyboard.press('Enter');
    await page.waitForTimeout(800);
    await check(page, 'introuvable');
    expect(await page.evaluate(() => window.performance.getEntriesByType('navigation').length)).toBe(1);
});

test('téléphone : peu de résultats ne font pas sauter le champ', async ({ page }) => {
    await open(page, '/courses/products', phone);
    await catalogue(page).waitFor();
    await catalogue(page).evaluate((element) => window.scrollTo(0, element.getBoundingClientRect().top + window.scrollY - 130));
    await catalogue(page).click();
    const top = () => catalogue(page).evaluate((element) => Math.round(element.getBoundingClientRect().top));
    const start = await top();
    for (const letter of 'mimolette') {
        await page.keyboard.type(letter);
        await page.waitForTimeout(220);
        expect(Math.abs(await top() - start)).toBeLessThanOrEqual(2);
    }
});

test('une fiche modifiée est relue sans recharger la page ni prendre le focus', async ({ page }) => {
    await open(page, '/courses/products');
    await catalogue(page).fill('emmental');
    await tiles(page).first().getByRole('link').click();
    await page.getByRole('button', { name: 'Ajouter à ma liste' }).click();
    await expect(page.getByText('Ajouté à ma liste')).toBeVisible();
    // La relecture du catalogue est lente: la recherche reprend avant sa reponse.
    await page.route('**/courses/products', async (route) => { await new Promise((resolve) => { setTimeout(resolve, 700); }); await route.continue(); });
    await page.keyboard.press('Escape');
    await typeWatched(page, catalogue(page), ' rape', { delay: 120, settle: 2500 });
    await expect(catalogue(page)).toHaveValue('emmental rape');
    await expect(tiles(page).first()).toContainText('Emmental');
});

test('les prix du jour arrivent pendant la frappe : rien n\'est rechargé', async ({ browser }) => {
    // Sans service worker: la page modifiee ci-dessous doit venir d'ici, pas de sa copie.
    const context = await browser.newContext({ serviceWorkers: 'block', baseURL: test.info().project.use.baseURL });
    const page = await context.newPage();
    await open(page, '/courses');
    await tiles(page).first().getByRole('button', { name: /Ajouter/ }).click();
    await expect(page.getByText(/^\d+ articles?/).first()).toBeVisible();
    // Une recherche de prix est en cours quand la page s'ouvre; elle finit pendant la frappe (la page le demande toutes
    // les 6 s).
    await page.route(/\/courses$/, async (route) => {
        const response = await route.fetch();
        await route.fulfill({ response, body: (await response.text()).replace('"refreshing":false', '"refreshing":true') });
    });
    let asked = 0;
    page.on('request', (request) => { if (/\/state$/.test(request.url())) asked += 1; });
    await page.goto('/courses');
    await typeWatched(page, catalogue(page), 'mimolette isigny', { delay: 450, settle: 2500 });
    expect(asked).toBeGreaterThan(0);
    await context.close();
});

test('la page des tickets ne se recharge pas pendant la frappe', async ({ page }) => {
    await open(page, '/courses/receipts');
    // Le bloc qui recharge la page tant qu'un ticket est en cours de lecture (templates/courses/receipts.html.twig).
    await page.evaluate(() => {
        const block = document.createElement('div');
        block.dataset.controller = 'auto-refresh';
        block.dataset.autoRefreshSecondsValue = '2';
        document.querySelector('main').append(block);
    });
    await typeWatched(page, page.getByLabel('Chercher un ticket'), 'kaufland', { delay: 400, settle: 2500 });
    // Le champ quitte: la page se recharge, la recherche reste.
    const reloaded = page.waitForEvent('load');
    await page.evaluate(() => document.activeElement.blur());
    await reloaded;
    await expect(page.getByLabel('Chercher un ticket')).toHaveValue('kaufland');
    await expect(lines(page)).toHaveCount(1);
});

test('la recherche tolère accents, ordre, débuts de mots et fautes, et regarde partout', async ({ page }) => {
    await open(page, '/courses/products');
    for (const [typed, found] of [['MIMOLÈTE', 'Mimolette'], ['mimo', 'Mimolette'], ['fraiche creme', 'Crème fraîche'], ['milch', 'Lait demi-écrémé'], ['entremont', 'Emmental'], ['nutella', 'Pâte à tartiner'], ['3017620422003', 'Pâte à tartiner'], ['huile olive', "Huile d'olive"]]) {
        await catalogue(page).fill(typed);
        await expect(tiles(page).first(), typed).toContainText(found);
    }
    await page.goto('/courses/products/detail');
    for (const [typed, found] of [['rapee mimo', 'MIMO RAP 150'], ['mimolete viele', 'MIMOLETTE VIEILLE'], ['3017620422003', 'NUTELLA 400'], ['tartiner', 'NUTELLA 400']]) {
        await page.locator('input[name="q"]').fill(typed);
        await expect(lines(page).first(), typed).toContainText(found);
    }
});

for (const [device, size] of [['ordinateur', desktop], ['téléphone', phone]]) {
    test('catalogue au détail : un article par tuile, ses prix, choix gardé, ' + device, async ({ page }) => {
        await open(page, '/courses/products', size);
        await expect(page.getByRole('button', { name: 'Par type de produit' })).toHaveAttribute('aria-pressed', 'true');
        await catalogue(page).fill('mimolette');
        await expect(tiles(page)).toHaveCount(1);
        await page.getByRole('button', { name: 'Au détail, par article' }).click();
        await expect(tiles(page)).toHaveCount(2);
        const old = tiles(page).filter({ hasText: 'demi-vieille' });
        await expect(old).toContainText('Mimolette');
        await expect(old).toContainText('Isigny · demi-vieille · 200 g');
        await expect(old).toContainText('3,20 € / pièce');
        await expect(old).toContainText('16,00 € / kg');
        await catalogue(page).fill('');
        await family(page, 'Crèmerie & Produits laitiers');
        await page.getByRole('button', { name: /^Fromages/ }).click();
        await expect(tiles(page)).toHaveCount(3);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
        await page.goto('/courses/products');
        await expect(page.getByRole('button', { name: 'Au détail, par article' })).toHaveAttribute('aria-pressed', 'true');
    });
}

test('catalogue : après une modification, mêmes filtres et retour au produit', async ({ page }) => {
    await open(page, '/courses/products');
    await page.getByRole('button', { name: 'Au détail, par article' }).click();
    await family(page, 'Crèmerie & Produits laitiers');
    await page.getByRole('button', { name: /^Fromages/ }).click();
    const tile = tiles(page).filter({ hasText: 'râpée' });
    await tile.getByRole('link').click();
    // « Tous ses réglages » de cet article, dans la fenetre de la fiche (bloc replie).
    const id = await tile.getAttribute('data-row-key');
    const settings = page.locator('a[href*="/products/' + id + '/edit?back="]');
    await settings.waitFor({ state: 'attached' });
    await settings.evaluate((link) => link.click());
    await page.getByRole('button', { name: 'Enregistrer', exact: true }).click();
    await expect(page).toHaveURL('/courses/products');
    await expect(page.getByRole('button', { name: /^Fromages/ })).toHaveClass(/bg-slate-800/);
    await expect(tiles(page)).toHaveCount(3);
    const active = await page.evaluate(() => document.activeElement.closest('[data-row-key]')?.classList.contains('just-touched'));
    expect(active).toBe(true);
});

test('vue détaillée : page, tri, recherche et produit touché retrouvés ; suppression sur le voisin', async ({ page }) => {
    await open(page, '/courses/products/detail');
    await page.getByRole('button', { name: 'Libellé' }).or(page.locator('th[data-key="name"] button')).first().click();
    await page.getByRole('link', { name: 'Suivants' }).click();
    await expect(page).toHaveURL(/page=2/);
    await expect(page).toHaveURL(/tri=name/);
    const row = lines(page).nth(20);
    const id = await row.getAttribute('data-row-key');
    await row.locator('a[data-edit-link]').click();
    await page.getByRole('button', { name: 'Enregistrer', exact: true }).click();
    await expect(page).toHaveURL(/\/courses\/products\/detail\?.*page=2/);
    await expect(page).toHaveURL(/tri=name/);
    expect(page.url()).not.toContain('focus');
    const focused = () => page.evaluate(() => document.activeElement.closest('[data-row-key]')?.dataset.rowKey);
    await expect.poll(focused).toBe(id);
    await expect(page.locator('[data-row-key="' + id + '"]')).toBeInViewport();
    // Supprimer: le produit suivant prend la place et le clavier.
    const next = await lines(page).nth(21).getAttribute('data-row-key');
    await page.locator('[data-row-key="' + id + '"] form button').click();
    await page.getByRole('button', { name: 'Archiver', exact: true }).click();
    await expect(page.getByText('a été archivé').first()).toBeVisible();
    await expect(page).toHaveURL(/page=2/);
    await expect.poll(focused).toBe(next);
});

test('un nouveau produit hors des filtres est montré quand même, et c\'est dit', async ({ page }) => {
    await open(page, '/courses/products/detail?q=mimolette');
    await page.getByRole('link', { name: 'Nouvel article' }).click();
    await page.locator('input[name$="[name]"]').fill('ZZ ESSAI HORS FILTRE');
    await page.getByRole('button', { name: 'Enregistrer', exact: true }).click();
    await expect(page).toHaveURL(/q=mimolette/);
    await expect(lines(page).first()).toContainText('ZZ ESSAI HORS FILTRE');
    await expect(page.getByText('est montré en tête')).toBeVisible();
    await expect(lines(page)).toHaveCount(3);
});

test('à compléter : la recherche couvre toutes les pages, et enregistrer passe à la ligne suivante', async ({ page }) => {
    await open(page, '/courses/complete?page=2');
    const search = page.getByLabel('Chercher un article');
    await search.fill('farine');
    await expect(lines(page)).toHaveCount(1);
    await search.fill('essai');
    await expect.poll(() => lines(page).count()).toBeGreaterThan(5);
    const row = lines(page).first();
    const after = await lines(page).nth(1).getAttribute('data-row-key');
    await row.locator('input[name$="[unitCount]"]').fill('1');
    await row.locator('input[name$="[unitQuantity]"]').fill('500');
    await page.getByRole('button', { name: "Enregistrer ce que j'ai rempli" }).click();
    await expect(page).toHaveURL(/q=essai/);
    await expect(page).toHaveURL(/page=2/);
    await expect(page.getByText(/articles? complétés?/).first()).toBeVisible();
    await expect.poll(() => page.evaluate(() => document.activeElement.closest('[data-row-key]')?.dataset.rowKey)).toBe(after);
});

// Le nom montre n'est plus celui du ticket: chaque liste se cherche par ce nom, par le libelle, la marque, le type,
// sans accents ni ordre.
const typed = ['MIMO RAP 150', '150 rap mimo', 'mimo', 'president', 'rapee president', 'mimolette rapee'];
for (const [name, url, label] of [
    ['fusion', null, 'Article à garder'],
    ['offres', '/courses/offers', 'Article'],
]) {
    test('liste « ' + name + ' » : l\'article se trouve par son nom et par le libellé du ticket', async ({ page }) => {
        await open(page, url || '/courses/products/detail?q=emmental');
        if (!url) await lines(page).first().locator('a[data-edit-link]').click();
        // Une liste native porte aussi le role « combobox »: seul le champ pose a sa place se remplit.
        const field = page.getByRole('combobox', { name: label, exact: true }).and(page.locator('input'));
        await expect(field).toBeVisible();
        for (const text of typed) {
            await field.fill(text);
            const found = page.getByRole('listbox').getByRole('option').filter({ hasText: 'Président · râpée · 150 g' });
            await expect(found, text).toHaveCount(1);
            await expect(found, text).toContainText('Libellé : MIMO RAP 150');
        }
    });
}

test('à classer et fiche d\'un magasin : le libellé du ticket trouve l\'article', async ({ page }) => {
    await open(page, '/courses/products/classify');
    const row = page.locator('[data-row-key]:not(.hidden)');
    for (const text of ['PILES LR06 X8', 'lr06 piles']) {
        await page.getByLabel('Chercher un article').fill(text);
        await expect(row, text).toHaveCount(1);
        await expect(row, text).toContainText('PILES LR06 X8');
    }
    await page.goto('/courses/stores');
    await page.goto(await page.locator('tr[data-row-key]').filter({ hasText: 'Auchan' }).locator('a[href*="/courses/stores/"]').first().getAttribute('href'));
    for (const text of typed) {
        await page.locator('main input[type="search"]').fill(text);
        await expect(lines(page).filter({ hasText: 'Président · râpée · 150 g' }), text).toContainText('MIMO RAP 150');
    }
    // Au telephone, la colonne du libelle est remplacee par une ligne sous le nom.
    await page.setViewportSize(phone);
    await expect(page.getByText('Libellé sur le ticket : MIMO RAP 150')).toBeVisible();
});

test('fusion : le produit à garder se cherche en tapant, retour à la liste sur lui', async ({ page }) => {
    await open(page, '/courses/products/detail?q=emmental');
    await lines(page).first().locator('a[data-edit-link]').click();
    const target = page.getByRole('combobox', { name: 'Article à garder' }).and(page.locator('input'));
    await expect(target).toBeVisible();
    await typeWatched(page, target, 'presidnt', { delay: 60, settle: 300 });
    await expect(page.getByRole('listbox').getByRole('option')).toHaveCount(1);
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Enter');
    await expect(target).toHaveValue(/Président · râpée · 150 g/);
    await page.getByRole('button', { name: /Fusionner dans/ }).click();
    await page.getByRole('button', { name: 'Fusionner', exact: true }).click();
    // 250 g et 150 g: les deux contenus sont a confirmer, l'article choisi reste choisi.
    await expect(target).toHaveValue(/Président · râpée · 150 g/);
    await page.getByRole('checkbox', { name: /Je confirme la réunion de deux contenus différents/ }).check();
    await page.getByRole('button', { name: /Fusionner dans/ }).click();
    await page.getByRole('button', { name: 'Fusionner', exact: true }).click();
    await expect(page).toHaveURL(/\/courses\/products\/detail\?q=emmental/);
    await expect(lines(page).first()).toContainText('MIMO RAP 150');
});
