const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { signIn } = require('./support/typing');
const { check, covered, enlarge, small } = require('./support/touch');
const { LINKED, linked } = require('./support/pages');

// Ce qui reste lisible et a portee quand la place manque: fiche au telephone, champ refuse sous une barre collante,
// en-tete de « Mes courses », texte agrandi, telephone couche; magasins en double; image d'article absente.
const root = path.resolve(__dirname, '../..');
const PHONE = { width: 360, height: 740 };
const LANDSCAPE = { width: 740, height: 360 };

let review = '';
test.beforeAll(() => {
    for (const fixture of ['catalogue', 'review', 'panels', 'suggestions', 'tidy']) {
        const result = spawnSync(process.env.PHP_BINARY || 'php', ['tests/Fixtures/prepare_' + fixture + '_e2e.php'], { cwd: root, env: process.env, encoding: 'utf8' });
        if (result.status !== 0) throw new Error(result.stdout + result.stderr);
        if (fixture === 'review') review = '/courses/receipts/' + JSON.parse(result.stdout.slice(result.stdout.lastIndexOf('{'))).pending;
    }
});

const openCard = async (page) => {
    await page.goto('/courses/products');
    await page.locator('#shop-products a[data-card-url]').filter({ visible: true }).first().click();
    const card = page.getByRole('dialog');
    await expect(card.locator('h2').first()).toBeVisible();
    return card;
};

for (const width of [360, 390, 412]) {
    test('fiche en fenêtre à ' + width + ' px : le nom a la largeur de la fiche, le bouton passe dessous', async ({ page }) => {
        await page.setViewportSize({ width, height: 740 });
        await signIn(page, 'e2e-catalogue');
        const card = await openCard(page);
        const name = await card.locator('h2').first().evaluate((one) => one.getBoundingClientRect().width);
        expect(name).toBeGreaterThanOrEqual(180);
        const button = await card.getByRole('button', { name: 'Ajouter à ma liste' }).evaluate((one) => one.getBoundingClientRect().top - one.closest('.flex-wrap').querySelector('h2').getBoundingClientRect().bottom);
        expect(button).toBeGreaterThan(0);
    });
}

test('fiche : chaque bouton nomme son article', async ({ page }) => {
    await signIn(page, 'e2e-catalogue');
    await page.goto('/courses/products');
    const keys = await page.locator('#shop-products a[data-card-url]').evaluateAll((all) => all.map((one) => one.getAttribute('data-card-url')));
    let several = 0;
    for (const key of keys.slice(0, 12)) {
        const card = await openCardAt(page, key);
        const names = await card.locator('button, summary').evaluateAll((all) => all.filter((one) => /Celui-ci|Enregistrer l'article|J'ai vu son prix|Réglages de cet article/.test(one.textContent)).map((one) => one.textContent.trim().replace(/\s+/g, ' ')));
        if (names.filter((one) => one.includes('Celui-ci')).length > 1) several += 1;
        expect.soft(new Set(names).size, key + ' : ' + names.join(' | ')).toBe(names.length);
        await page.keyboard.press('Escape');
        await expect(page.getByRole('dialog')).toHaveCount(0);
    }
    expect(several, 'une fiche à plusieurs articles').toBeGreaterThan(0);
});
const openCardAt = async (page, key) => {
    await page.locator('#shop-products a[data-card-url="' + key + '"]').first().click();
    const card = page.getByRole('dialog');
    await expect(card.locator('h2').first()).toBeVisible();
    return card;
};

// Le champ que le navigateur montre (obligatoire et vide) est a l'ecran et rien ne le couvre.
const seen = (page) => page.evaluate(() => {
    const one = document.activeElement;
    const box = one.getBoundingClientRect();
    const at = (x, y) => { const hit = document.elementFromPoint(x, y); return hit !== null && (hit === one || one.contains(hit)); };
    return { invalid: one.matches(':invalid'), free: [box.left + 6, box.left + box.width / 2, box.right - 6].every((x) => at(x, box.top + 4) && at(x, box.bottom - 4)) };
});
const DEVICES = [['téléphone', PHONE], ['téléphone couché', LANDSCAPE], ['ordinateur', { width: 1920, height: 1080 }]];
for (const [device, viewport] of DEVICES) {
    test('champ refusé par le navigateur, ' + device + ' : jamais sous une barre collante', async ({ page }) => {
        test.setTimeout(120_000);
        await page.setViewportSize(viewport);
        await signIn(page, 'e2e-catalogue');
        let fields = 0;
        for (const url of ['/courses/settings', '/courses/complete', '/courses/products/new', '/courses/stores/new']) {
            await page.goto(url);
            await page.waitForTimeout(300);
            const all = page.locator('main form :is(input[type="text"], input[type="number"], input:not([type]), textarea, select)').filter({ visible: true });
            const count = await all.count();
            for (let index = 0; index < count; index += Math.max(1, Math.floor(count / 12))) {
                const field = all.nth(index);
                const usable = await field.evaluate((one) => {
                    if (one.disabled || one.readOnly || one.type === 'search' || one.closest('[class*="overflow-"]')) return false;
                    one.required = true;
                    one.value = '';
                    if (one.validity.valid) return false;
                    window.scrollTo(0, 0);
                    one.reportValidity();
                    return true;
                });
                if (!usable) continue;
                fields += 1;
                await page.waitForTimeout(80);
                expect.soft(await seen(page), url + ' : ' + await field.evaluate((one) => one.name || one.id)).toEqual({ invalid: true, free: true });
                await field.evaluate((one) => { one.required = false; one.blur(); });
            }
        }
        expect(fields).toBeGreaterThan(10);
    });

    test('ticket refusé, ' + device + ' : tous les points à la fois, chacun à côté de son champ', async ({ page }) => {
        await page.setViewportSize(viewport);
        await signIn(page, 'e2e-relecture');
        await page.goto(review + '/review');
        const families = page.locator('[data-review-category]');
        const count = await families.count();
        const emptied = [0, Math.floor(count / 2), count - 1];
        for (const index of emptied) await families.nth(index).evaluate((one) => { one.value = ''; });
        await page.locator('#review-purchase-date').evaluate((one) => { one.value = ''; });
        await page.locator('#review-total').evaluate((one) => { one.value = ''; });
        await page.locator('[name="store"]').evaluate((one) => { one.value = ''; });
        await page.locator('[name="newStoreName"]').evaluate((one) => { one.value = ''; });
        await page.locator('[data-review-totals] button.btn-primary').click();

        const summary = page.locator('#review-refusal');
        const links = summary.getByRole('link');
        // La date, le magasin, les trois familles, le total; un paiement a completer s'y ajoute.
        await expect(links.first()).toBeVisible();
        const points = await links.count();
        expect(points).toBeGreaterThanOrEqual(6);
        await expect(summary).toContainText('Choisissez un magasin existant');
        await expect(summary).toHaveAttribute('role', 'alert');
        await expect(summary).toContainText(points + ' points empêchent la confirmation de ce ticket');
        const free = () => page.evaluate(() => {
            const one = document.activeElement;
            const box = one.getBoundingClientRect();
            const hit = document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2);
            return { marked: one.getAttribute('aria-invalid'), said: (document.getElementById(one.getAttribute('aria-describedby'))?.textContent || '').length > 10, free: hit !== null && (one === hit || one.contains(hit) || hit.contains(one)) };
        });
        await expect(page.locator('#review-purchase-date')).toBeFocused();
        for (let index = 0; index < points; index += 1) {
            await links.nth(index).evaluate((one) => one.click());
            await page.waitForTimeout(100);
            expect.soft(await free(), await links.nth(index).textContent()).toEqual({ marked: 'true', said: true, free: true });
        }
        expect(await page.locator('[aria-invalid="true"]').count()).toBe(points);
        // Une correction efface son point, ici et a cote du champ.
        await page.locator('#review-purchase-date').fill('2026-10-01');
        await expect(links).toHaveCount(points - 1);
        await expect(page.locator('#review-purchase-date')).not.toHaveAttribute('aria-invalid', 'true');
        await expect(summary).toContainText((points - 1) + ' points empêchent');
    });
}

test('ticket : un nombre que le navigateur ne sait pas lire est refusé avec les champs vides, sans envoi', async ({ page }) => {
    await signIn(page, 'e2e-relecture');
    await page.goto(review + '/review');
    await page.getByRole('button', { name: /Tout déplier/ }).click();
    await page.locator('[name="lines[0][category]"]').evaluate((one) => { one.value = ''; });
    const quantity = page.locator('[name="lines[1][quantity]"]');
    await quantity.fill('');
    await quantity.pressSequentially('1e');
    await page.locator('[data-review-totals] button.btn-primary').click();
    await expect(page.locator('#review-refusal').getByRole('link')).toHaveCount(2);
    await expect(page.locator('#review-refusal')).toContainText('Ligne 2, Quantité');
    await expect(page.locator('[name="lines[0][category]"]')).toBeFocused();
    await expect(page.locator('[data-review-totals] button.btn-primary')).toBeEnabled();
});

const PILLS = ['1 ticket à relire', '138 articles à compléter', '11 prix à vérifier', '32 rapprochements proposés', '11 alertes de prix'];
for (const width of [1024, 1100, 1280, 1366, 1440, 1600]) {
    test('Mes courses à ' + width + ' px : pastilles sur une ou deux rangées, nom de la liste en entier', async ({ page }) => {
        await page.setViewportSize({ width, height: 800 });
        await signIn(page, 'e2e-parent');
        await page.goto('/courses');
        const name = page.getByLabel('Nom de la liste');
        await name.evaluate((one) => { one.value = 'Courses du 13/12/2026'; });
        const header = await page.locator('main [x-ref="alerts"], main a[href$="/courses/receipts"], main a[href$="/courses/complete"]').filter({ visible: true }).first().evaluate((one, texts) => {
            const row = one.closest('.flex-wrap');
            const copy = row.querySelector('a, button').cloneNode(false);
            copy.removeAttribute('x-ref');
            row.replaceChildren(...texts.map((text) => { const pill = copy.cloneNode(false); pill.textContent = text; return pill; }));
            const boxes = [...row.children].map((pill) => pill.getBoundingClientRect());
            return { rows: new Set(boxes.map((box) => Math.round(box.top))).size, broken: boxes.filter((box) => box.height > 50).length };
        }, PILLS);
        expect(header.rows).toBeLessThanOrEqual(2);
        expect(header.broken).toBe(0);
        expect(await name.evaluate((one) => one.scrollWidth - one.clientWidth)).toBeLessThanOrEqual(0);
    });
}

test.describe('au doigt', () => {
    test.use({ viewport: PHONE, hasTouch: true, isMobile: true });

    for (const percent of [130, 150]) {
        test('texte à ' + percent + ' % : ma liste et la fiche d\'un magasin tiennent dans l\'écran', async ({ page }) => {
            await enlarge(page, percent);
            await signIn(page, 'e2e-parent');
            await page.goto('/courses');
            await page.getByRole('button', { name: /^Ma liste/ }).filter({ visible: true }).first().click();
            const names = page.locator('aside li button[aria-expanded] > span:first-child').filter({ visible: true });
            await names.first().evaluate((one) => { one.textContent = 'Haricots verts en conserve'; });
            await names.nth(1).evaluate((one) => { one.textContent = 'Eau gazeuse'; });
            await page.locator('aside li [aria-label^="Plus de"]').first().evaluate((one) => { one.previousElementSibling.textContent = '1,5 kg'; });
            await page.waitForTimeout(300);
            expect.soft(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth), 'liste : débordement').toBeLessThanOrEqual(0);
            expect.soft(await covered(page), 'liste').toEqual([]);

            await page.context().clearCookies();
            await signIn(page, 'e2e-relecture');
            await page.goto(review + '/review');
            await page.waitForTimeout(300);
            expect.soft((await covered(page)).filter((one) => /Aucun|Écart/.test(one)), 'relecture').toEqual([]);

            await page.context().clearCookies();
            await signIn(page, 'e2e-catalogue');
            await page.goto(await linked(page, LINKED.find(([, form]) => String(form).includes('stores') && String(form).includes('edit'))));
            expect.soft(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth), 'magasin : débordement').toBeLessThanOrEqual(0);
        });
    }

    test('catalogue : le nom d\'une enseigne sans logo se lit en entier', async ({ page }) => {
        await signIn(page, 'e2e-catalogue');
        await page.goto('/courses/products');
        await expect(page.locator('#shop-products article').first()).toBeVisible();
        for (const mode of ['types', 'détail']) {
            if (mode === 'détail') await page.getByRole('button', { name: /Au détail/ }).filter({ visible: true }).first().click();
            await page.waitForTimeout(300);
            const rows = await page.locator('#shop-products').evaluate((zone) => [...zone.querySelectorAll('[data-chain-name]')].filter((one) => one.checkVisibility()).map((one) => {
                one.textContent = 'Super U';
                one.parentElement.querySelector('.tabular-nums').textContent = '0,58 € / culotte';
                const box = one.closest('li').getBoundingClientRect();
                return one.scrollWidth <= one.clientWidth && one.parentElement.querySelector('.tabular-nums').getBoundingClientRect().right <= box.right + 1;
            }));
            expect(rows.length, mode).toBeGreaterThan(0);
            expect(rows.filter((one) => !one).length, mode).toBe(0);
        }
    });
});

test.describe('téléphone couché', () => {
    test.use({ viewport: LANDSCAPE, hasTouch: true, isMobile: true });

    test('ma liste, relecture : au moins la moitié de l\'écran reste au contenu', async ({ page }) => {
        const free = () => page.evaluate(() => {
            window.scrollTo(0, 400);
            const seen = [...Array(window.innerHeight).keys()].filter((y) => {
                const hit = document.elementFromPoint(window.innerWidth / 2, y);
                for (let up = hit; up; up = up.parentElement) if (['sticky', 'fixed'].includes(getComputedStyle(up).position)) return false;
                return true;
            });
            return seen.length;
        });
        await signIn(page, 'e2e-parent');
        await page.goto('/courses');
        await page.getByRole('button', { name: /^Ma liste/ }).filter({ visible: true }).first().click();
        await page.waitForTimeout(300);
        expect.soft(await free(), 'ma liste').toBeGreaterThanOrEqual(180);
        await page.context().clearCookies();
        await signIn(page, 'e2e-relecture');
        await page.goto(review + '/review');
        expect.soft(await free(), 'relecture').toBeGreaterThanOrEqual(180);
    });

    for (const viewport of [LANDSCAPE, { width: 768, height: 1024 }]) {
        test('ticket, magasin, article, rapprochements à ' + viewport.width + ' x ' + viewport.height + ' : cibles de 44 px', async ({ page }) => {
            test.setTimeout(180_000);
            await page.setViewportSize(viewport);
            await signIn(page, 'e2e-catalogue');
            for (const one of LINKED) {
                const url = await linked(page, one);
                await page.goto(url);
                await page.waitForTimeout(200);
                expect.soft(await small(page), url).toEqual([]);
            }
            await page.context().clearCookies();
            await signIn(page, 'e2e-relecture');
            await page.goto(review + '/review');
            await page.getByRole('button', { name: /Tout déplier/ }).click();
            await page.evaluate(() => document.querySelectorAll('main details').forEach((one) => { one.open = true; }));
            expect.soft(await small(page), 'relecture').toEqual([]);
            await page.context().clearCookies();
            await signIn(page, 'e2e-rapprochements');
            await page.goto('/courses/products/suggestions');
            await page.waitForTimeout(200);
            expect(await page.locator('[data-suggestion-merge]').count()).toBeGreaterThan(0);
            expect.soft(await small(page), 'rapprochements').toEqual([]);
        });
    }
});

test('magasins en double : chaque réunion nomme le magasin gardé et demande confirmation', async ({ page }) => {
    await signIn(page, 'e2e-catalogue');
    for (const name of ['Super U Exempleville', 'Super U Exémpleville', 'Lidl Autreville', 'LIDL AUTREVILLE', 'Auchan Drive Exempleville-Sur-Mer', 'AuchanDrive Exempleville']) {
        await page.goto('/courses/stores/new');
        await page.locator('main form input[type="text"]').first().fill(name);
        if (name.startsWith('Auchan')) await page.locator('main form input[name$="[chain]"]').fill(name.startsWith('Auchan Drive') ? 'Auchan Drive' : 'AuchanDrive');
        await page.locator('main form button.btn-primary').click();
        await expect(page).toHaveURL(/\/courses\/stores/);
    }
    await page.goto('/courses/stores');
    const pairs = page.locator('[data-store-duplicate]');
    await expect(pairs).toHaveCount(2);
    const lidl = pairs.filter({ hasText: 'Lidl Autreville' });
    await expect(lidl).toContainText('Magasin gardé : « Lidl Autreville »');
    await lidl.getByRole('button', { name: /Réunir/ }).click();
    const question = page.getByRole('dialog');
    await expect(question).toContainText('Fusionner ces deux magasins ?');
    await expect(question).toContainText('« LIDL AUTREVILLE » sera archivé');
    await expect(question).toContainText('« Lidl Autreville »');
    await expect(question).toContainText('Cette fusion ne se défait pas d\'un clic.');
    await question.getByRole('button', { name: 'Annuler' }).click();
    await expect(pairs).toHaveCount(2);
    await lidl.getByRole('button', { name: /Réunir/ }).click();
    await question.getByRole('button', { name: 'Fusionner' }).click();
    // L'autre paire attend sa propre reponse.
    await expect(pairs).toHaveCount(1);
    await expect(pairs).toContainText('Super U');
    // Des noms seulement proches: un lien vers la fusion de chaque magasin.
    const close = page.locator('[data-store-lookalike]').first();
    await close.getByRole('link').first().click();
    await expect(page.getByRole('heading', { name: 'Fusionner avec un autre magasin' })).toBeInViewport();
});

test('image d\'article injoignable : un panier, jamais l\'image cassée du navigateur', async ({ page }) => {
    await page.route(/openfoodfacts|images\.example/, (route) => route.abort());
    await signIn(page, 'e2e-catalogue');
    await page.goto('/courses/products');
    await page.evaluate(() => {
        const add = (attributes) => { const image = document.createElement('img'); Object.entries(attributes).forEach(([name, value]) => image.setAttribute(name, value)); document.querySelector('main').append(image); };
        add({ 'data-essai': 'article', alt: '', referrerpolicy: 'no-referrer', src: 'https://images.example.test/panier.jpg' });
        add({ 'data-essai': 'ticket', alt: 'Photo du ticket', src: '/courses/pictures/inconnue' });
    });
    const article = page.locator('[data-essai="article"]');
    await expect(article).toHaveAttribute('data-image-missing', '');
    await expect.poll(() => article.evaluate((one) => one.naturalWidth)).toBeGreaterThan(0);
    // Une photo qui porte un texte garde ce texte.
    await expect(page.locator('[data-essai="ticket"]')).not.toHaveAttribute('data-image-missing', '');
    // Une nouvelle adresse valide remplace le panier.
    await article.evaluate((one) => { one.src = 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'; });
    await expect(article).not.toHaveAttribute('data-image-missing', '');
});

test('comparer : les titres se suivent sans saut de niveau', async ({ page }) => {
    await signIn(page, 'e2e-catalogue');
    await page.goto('/courses/analytics/compare');
    const choices = page.locator('#compare-choices button[aria-pressed]');
    await choices.nth(0).click();
    await choices.nth(1).click();
    await expect(page.locator('[x-ref="result"] thead th a[data-card-url]')).toHaveCount(2);
    await expect(page.locator('[x-ref="result"] canvas').first()).toBeVisible();
    const levels = await page.locator('main :is(h1, h2, h3, h4)').evaluateAll((all) => all.filter((one) => one.checkVisibility()).map((one) => Number(one.tagName[1])));
    expect(levels.filter((level, index) => index > 0 && level > levels[index - 1] + 1)).toEqual([]);
});

test('confirmer une annulation : le bouton de refus dit « Ne pas annuler »', async ({ page }) => {
    await signIn(page, 'e2e-catalogue');
    await page.goto('/courses/stores');
    await page.evaluate(() => {
        const form = document.createElement('form');
        form.innerHTML = '<button>Annuler</button>';
        Object.entries({ controller: 'confirm', action: 'submit->confirm#submit', confirmTitleValue: 'Annuler cet import ?', confirmConfirmTextValue: 'Annuler l\'import' }).forEach(([name, value]) => { form.dataset[name] = value; });
        form.id = 'essai';
        document.querySelector('main').prepend(form);
    });
    await page.waitForTimeout(300);
    await page.locator('#essai button').click();
    const question = page.getByRole('dialog');
    await expect(question.getByRole('button', { name: 'Annuler l\'import', exact: true })).toBeVisible();
    await expect(question.getByRole('button', { name: 'Ne pas annuler', exact: true })).toBeFocused();
    await expect(question.getByRole('button', { name: 'Annuler', exact: true })).toHaveCount(0);
});
