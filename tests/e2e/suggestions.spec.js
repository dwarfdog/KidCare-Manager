const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { signIn } = require('./support/typing');

// « Rapprochements proposés » dans un vrai navigateur, au telephone (360 px) et sur grand ecran (1920 px): une paire a
// la fois (« Paire 1 sur 4 »), d'abord ce qui differe entre les deux fiches (« Tout voir » pour le reste), les quatre
// reponses et « Passer » en bas de l'ecran sur telephone, les explications dites une fois; le contenu d'une fiche
// corrige sur place (la page ne bouge pas, le prix au kilo se recalcule), la confirmation exigee pour reunir deux
// contenus differents. Rien ne deborde en largeur. Captures en theme clair et sombre. Compte a part
// (tests/Fixtures/prepare_suggestions_e2e.php), remis au meme etat avant chaque test.
const root = path.resolve(__dirname, '../..');
const ACCOUNT = 'e2e-rapprochements';
const sizes = { phone: { width: 360, height: 740 }, desktop: { width: 1920, height: 1080 } };
let pairs = {};

const output = (info, name) => {
    const directory = process.env.REVIEW_OUTPUT;
    if (!directory) return info.outputPath(name);
    fs.mkdirSync(directory, { recursive: true });
    return path.join(directory, name);
};

test.describe.configure({ mode: 'serial' });

test.beforeEach(() => {
    const result = spawnSync(process.env.PHP_BINARY || 'php', ['tests/Fixtures/prepare_suggestions_e2e.php'], { cwd: root, env: process.env, encoding: 'utf8' });
    if (result.error || result.status !== 0) throw new Error(result.error ? result.error.message : result.stdout + result.stderr);
    pairs = JSON.parse(result.stdout.slice(result.stdout.lastIndexOf('{')));
});

const open = async (page, size) => {
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.setViewportSize(size);
    await signIn(page, ACCOUNT);
    await page.goto('/courses/products/suggestions');
    await expect(page.locator('[data-suggestion]')).toHaveCount(1);
    return errors;
};
const overflow = (page) => page.evaluate(() => document.scrollingElement.scrollWidth - window.innerWidth);
// Les elements qui depassent la largeur de leur paire (un champ ou un bouton trop large).
const escaping = (page) => page.evaluate(() => [...document.querySelectorAll('[data-suggestion]')].flatMap((section) => {
    const box = section.getBoundingClientRect();
    return [...section.querySelectorAll('button, input, select, label, p, dd, dt, summary, a, [data-suggestion-cell]')].filter((element) => {
        const rect = element.getBoundingClientRect();
        return rect.width > 0 && (rect.right > box.right + 1 || rect.left < box.left - 1);
    }).map((element) => element.tagName + ':' + (element.textContent || element.name || '').trim().slice(0, 40));
}));
// Deux captures par theme: l'ecran affiche (les reponses en bas sur telephone), puis la page entiere.
const shots = async (page, info, name) => {
    for (const theme of ['', '-sombre']) {
        if (theme) await page.evaluate(() => { document.documentElement.dataset.theme = 'dark'; });
        await page.waitForTimeout(350);
        await page.screenshot({ path: output(info, name + theme + '.png'), animations: 'disabled' });
        await page.screenshot({ path: output(info, name + '-page-entiere' + theme + '.png'), fullPage: true, animations: 'disabled' });
    }
    await page.evaluate(() => { delete document.documentElement.dataset.theme; });
    await page.waitForTimeout(350);
};

test('téléphone : la case qui confirme deux contenus différents montre tout son texte au-dessus des réponses', async ({ page }) => {
    await open(page, sizes.phone);
    const box = page.locator('input[name="confirm_contents"]');
    for (let turn = 0; turn < 4 && await box.count() === 0; turn += 1) await page.getByRole('link', { name: /^Passer/ }).click();
    await expect(box).toHaveCount(1);
    // Des noms longs, comme sur un vrai ticket: le texte tient sur une dizaine de lignes.
    await page.locator('[data-suggestion-confirm] span').evaluate((text) => { text.textContent = text.textContent.replaceAll('»', 'au lait entier de montagne, boîte familiale »'); });
    await page.evaluate(() => window.scrollTo(0, 0));
    await box.focus();
    const label = await page.locator('[data-suggestion-confirm]').boundingBox();
    expect(label.height).toBeGreaterThan(180);
    const seen = await page.evaluate(({ x, y }) => Boolean(document.elementFromPoint(x, y)?.closest('[data-suggestion-confirm]')), { x: label.x + label.width / 2, y: label.y + label.height - 4 });
    expect(seen, JSON.stringify(label)).toBe(true);
});

test('les explications ne s\'ouvrent qu\'à la première visite, même si « Passer » précède les scripts ou si « toggle » arrive en retard', async ({ page }) => {
    const help = page.locator('details[data-suggestion-help]');
    const saved = () => page.evaluate(() => localStorage.getItem('courses.rapprochements.aide'));
    await signIn(page, ACCOUNT);
    // Les scripts de la page n'arrivent pas.
    await page.route('**/build/**/*.js', (route) => route.abort());
    await page.goto('/courses/products/suggestions');
    await expect(help).toHaveAttribute('open', '');
    await page.locator('[data-suggestion-skip]').click();
    await expect(page.locator('[data-suggestion-position]')).toHaveText('Paire 2 sur 4');
    await expect(help).not.toHaveAttribute('open', '');
    await page.unrouteAll();
    await page.evaluate(() => localStorage.clear());
    await page.goto('/courses/products/suggestions');
    await expect.poll(saved).toBe('vue');
    await help.evaluate((one) => one.dispatchEvent(new Event('toggle')));
    expect(await saved()).toBe('vue');
    // Un appui est retenu.
    await help.locator('summary').click();
    await help.locator('summary').click();
    await page.reload();
    await expect(help).toHaveAttribute('open', '');
});

for (const [name, size] of Object.entries(sizes)) {
    test(name + ' : une paire à la fois, ce qui diffère d\'abord, « Passer » sans rien enregistrer', async ({ page }, info) => {
        const errors = await open(page, size);
        // La premiere paire en attente; les explications sont ouvertes a la premiere visite seulement.
        const first = page.locator('#suggestion-' + pairs.twin);
        await expect(first.locator('[data-suggestion-position]')).toHaveText('Paire 1 sur 4');
        const help = page.locator('details[data-suggestion-help]');
        await expect(help).toHaveCount(1);
        await expect(help).toHaveAttribute('open', '');
        await expect(help).toContainText('La réunion ne s\'annule pas d\'un clic.');
        await shots(page, info, 'rapprochements-premiere-visite-' + name);

        // « Passer »: la paire suivante, rien d'enregistre; les explications sont maintenant repliees.
        await first.locator('[data-suggestion-skip]').click();
        await expect(page).toHaveURL(new RegExp('paire=' + pairs.lenor + '$'));
        await expect(page.locator('[data-suggestion-position]')).toHaveText('Paire 2 sur 4');
        await expect(help).not.toHaveAttribute('open', '');
        // La proposition de Claude reste a cote des cases, qui sont vides.
        const lenor = page.locator('#suggestion-' + pairs.lenor + ' [data-suggestion-content="product"]');
        await expect(lenor).toContainText('Proposé par Claude : 1,491 l');
        await expect(lenor.locator('input[name="unitQuantity"]')).toHaveValue('');
        await page.locator('[data-suggestion-skip]').click();
        await expect(page.locator('[data-suggestion-position]')).toHaveText('Paire 3 sur 4');

        const milka = page.locator('#suggestion-' + pairs.milka);
        await expect(milka.locator('[data-suggestion-contents]')).toContainText('Les contenus diffèrent : 2 × 100 g d\'un côté, 100 pièces de l\'autre.');
        await expect(milka.locator('[data-suggestion-answer] button')).toHaveText(['Même article : réunir', 'Déclinaison différente', 'Format différent', 'Rien à voir']);
        await expect(milka.locator('[data-suggestion-cell="price"][data-side="product"]')).toContainText('12,45 € / kg');
        await expect(milka.locator('[data-suggestion-cell="price"][data-side="target"]')).toContainText('non calculable avec le contenu de cette fiche');
        // Ce qui est identique des deux cotes (type, marque, precision…) est replie derriere « Tout voir ».
        await expect(milka.locator('[data-suggestion-compare] [data-suggestion-cell="brand"]')).toHaveCount(0);
        const same = milka.locator('details[data-suggestion-same]');
        await expect(same.locator('dd').first()).toBeHidden();
        expect(await overflow(page)).toBeLessThanOrEqual(0);
        expect(await escaping(page)).toEqual([]);
        const height = await page.evaluate(() => document.scrollingElement.scrollHeight);
        info.annotations.push({ type: 'hauteur de la page (px)', description: name + ' : ' + height });
        if (name === 'phone') {
            // Les reponses restent en bas de l'ecran, au-dessus du menu, sans faire defiler la page.
            const bar = await milka.locator('[data-suggestion-answers]').boundingBox();
            expect(await page.evaluate(() => window.scrollY)).toBe(0);
            expect(bar.y + bar.height).toBeLessThanOrEqual(size.height - 60);
            expect(bar.y).toBeGreaterThan(size.height / 2);
            for (const button of await milka.locator('[data-suggestion-answers] button, [data-suggestion-answers] a').all()) await expect(button).toBeInViewport();
            // Au doigt: 44 px au moins pour chaque bouton, chaque repli, chaque lien et la case a cocher.
            const small = await page.evaluate(() => [...document.querySelectorAll('[data-suggestion] button, [data-suggestion] summary, [data-suggestion-confirm], [data-suggestion] a, [data-suggestion-help] summary')]
                .filter((element) => element.getBoundingClientRect().height > 0 && element.getBoundingClientRect().height < 43.5)
                .map((element) => element.tagName + ':' + element.textContent.trim().slice(0, 30) + ':' + Math.round(element.getBoundingClientRect().height)));
            expect(small).toEqual([]);
        } else {
            // Grand ecran: la paire entiere et ses reponses tiennent sans faire defiler.
            expect(height).toBeLessThanOrEqual(1500);
        }
        await shots(page, info, 'rapprochements-paire-' + name);
        await same.locator('summary').click();
        await expect(same.locator('[data-suggestion-cell="brand"]')).toHaveText('Milka');
        expect(await escaping(page)).toEqual([]);

        // Apres la derniere paire, « Passer » revient a la premiere: une paire passee revient apres les autres.
        await page.locator('[data-suggestion-skip]').click();
        await expect(page.locator('[data-suggestion-position]')).toHaveText('Paire 4 sur 4');
        await page.locator('[data-suggestion-skip]').click();
        await expect(page.locator('[data-suggestion-position]')).toHaveText('Paire 1 sur 4');
        await expect(page.locator('#suggestion-' + pairs.twin)).toHaveCount(1);
        expect(errors).toEqual([]);
    });

    test(name + ' : corriger le contenu d\'une fiche garde la place et recalcule le prix', async ({ page }, info) => {
        const errors = await open(page, size);
        await page.goto('/courses/products/suggestions?paire=' + pairs.milka);
        const milka = page.locator('#suggestion-' + pairs.milka);
        const side = milka.locator('[data-suggestion-content="target"]');
        await side.locator('button').scrollIntoViewIfNeeded();
        await page.evaluate(() => { window.__stays = true; });
        // « 100 pièces » au lieu de 100 g: le nombre d'unites est efface, le contenu saisi.
        await side.locator('input[name="unitCount"]').fill('');
        await side.locator('input[name="unitQuantity"]').fill('100');
        await side.locator('select[name="contentUnit"]').selectOption('g');
        const save = side.getByRole('button', { name: /Enregistrer le contenu/ });
        await save.scrollIntoViewIfNeeded();
        const place = () => page.evaluate((id) => document.querySelector('#' + id + ' [data-suggestion-content="target"] form').getBoundingClientRect().top, 'suggestion-' + pairs.milka);
        const before = await place();
        // La page ne peut se recaler que si elle defile: sur grand ecran, la paire entiere tient presque a l'ecran.
        const scrolled = await page.evaluate(() => window.scrollY);
        await save.click();
        await expect(milka.locator('[data-suggestion-content="target"] [data-suggestion-saved]')).toContainText('Contenu enregistré : 100 g.');
        // Ni rechargement ni saut: meme page, et le formulaire envoye est reste au meme endroit de l'ecran (le message
        // du haut de la paire a pourtant change de hauteur).
        expect(await page.evaluate(() => window.__stays)).toBe(true);
        if (scrolled >= 100) expect(Math.abs((await place()) - before)).toBeLessThanOrEqual(2);
        else expect(Math.abs((await place()) - before)).toBeLessThanOrEqual(60);
        await expect(milka.locator('[data-suggestion-content="target"] [data-suggestion-saved]')).toBeInViewport();
        // La paire est remise a jour: deux formats, le prix au kilo de la fiche corrigee, la confirmation qui nomme les
        // deux contenus.
        await expect(milka.locator('[data-suggestion-position]')).toHaveText('Paire 3 sur 4');
        await expect(milka.locator('[data-suggestion-contents]')).toContainText('Formats différents : 2 × 100 g et 100 g.');
        await expect(milka.locator('[data-suggestion-cell="price"][data-side="target"]')).toContainText('12,90 € / kg');
        await expect(milka.locator('[data-suggestion-cell="price"][data-side="product"]')).toContainText('12,45 € / kg');
        await expect(milka.locator('[data-suggestion-confirm]')).toContainText('« 2 × 100 g » (fiche reprise) et « 100 g » (fiche gardée). La fiche gardée conserve « 100 g ». Les achats repris gardent « 200 g » : leur prix au kilo ne change pas.');
        await expect(milka.locator('[data-suggestion-content="target"] input[name="unitQuantity"]')).toHaveValue('100');
        expect(await overflow(page)).toBeLessThanOrEqual(0);
        expect(await escaping(page)).toEqual([]);
        await shots(page, info, 'rapprochements-corrige-' + name);

        // Une saisie qui n'est pas un nombre: dite sur place, rien ne change.
        const again = milka.locator('[data-suggestion-content="target"]');
        await again.locator('input[name="unitQuantity"]').fill('cent');
        await again.getByRole('button', { name: /Enregistrer le contenu/ }).click();
        await expect(again.locator('[data-suggestion-error]')).toContainText('doit être un nombre plus grand que zéro');
        expect(await page.evaluate(() => window.__stays)).toBe(true);

        // Reunir deux contenus differents: le navigateur refuse l'envoi tant que la case n'est pas cochee.
        await milka.getByRole('button', { name: 'Même article : réunir' }).click();
        await expect(page.locator('#suggestion-' + pairs.milka)).toHaveCount(1);
        expect(await page.evaluate(() => window.__stays)).toBe(true);
        // « Format différent »: la paire quitte la liste, la page montre la suivante.
        await milka.getByRole('button', { name: 'Format différent' }).click();
        await expect(page).toHaveURL(new RegExp('paire=' + pairs.sizes + '$'));
        await expect(page.locator('#suggestion-' + pairs.sizes + ' [data-suggestion-position]')).toHaveText('Paire 3 sur 3');
        await expect(page.locator('#suggestion-' + pairs.milka)).toHaveCount(0);
        expect(errors).toEqual([]);
    });
}
