const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { signIn } = require('./support/typing');

// « Prix à vérifier »: la liste, « Ce prix est juste » sur place, le contenu corrige; les trois cases du contenu sur
// une seule ligne; les petits boutons assez grands pour le doigt. Compte e2e-catalogue
// (tests/Fixtures/prepare_catalogue_e2e.php).
const root = path.resolve(__dirname, '../..');
const php = (args) => {
    const result = spawnSync(process.env.PHP_BINARY || 'php', args, { cwd: root, env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error(result.stdout + result.stderr);
};
const rows = (page) => page.locator('li[data-row-key]');
const focusedRow = (page) => page.evaluate(() => document.activeElement.closest('[data-row-key]')?.dataset.rowKey);

test.beforeEach(async ({ page }) => {
    php(['tests/Fixtures/prepare_catalogue_e2e.php']);
    // La mimolette rapee: 15 g au lieu de 150 (140 € le kilo a cote de 16 €).
    php(['bin/console', 'dbal:run-sql', "UPDATE course_product SET package_quantity = 15 WHERE package_quantity = 150 AND content_unit = 'g'", '--env=test']);
    await page.setViewportSize({ width: 1920, height: 1080 });
    await signIn(page, 'e2e-catalogue');
});

test('la liste s\'ouvre depuis le catalogue ; confirmer un prix garde la page et ce qui est déjà saisi', async ({ page }) => {
    await page.goto('/courses/products');
    await page.getByRole('link', { name: '2 prix à vérifier' }).click();
    await expect(page).toHaveURL('/courses/complete/prices');
    await expect(rows(page)).toHaveCount(2);
    const wrong = rows(page).filter({ hasText: 'MIMO RAP 150' });
    const other = rows(page).filter({ hasText: 'MIMOLETTE VIEILLE' });
    const each = wrong.locator('input[name$="[unitQuantity]"]');
    await expect(each).toHaveValue('');
    await each.fill('150');
    // Une ligne remplie ne se confirme pas: la saisie serait perdue.
    await wrong.getByRole('button', { name: /Ce prix est juste/ }).click();
    await expect(page.getByText('Vous avez saisi un contenu sur cette ligne')).toBeVisible();
    await expect(rows(page)).toHaveCount(2);

    const kept = await wrong.getAttribute('data-row-key');
    await other.getByRole('button', { name: /Ce prix est juste/ }).click();
    await expect(rows(page)).toHaveCount(1);
    await expect(page.locator('[data-row-search-target="total"]')).toHaveText('1');
    await expect.poll(() => focusedRow(page)).toBe(kept);
    await expect(each).toHaveValue('150');
    await each.press('Enter');
    await expect(page.getByText('1 contenu corrigé').first()).toBeVisible();
    await expect(page.getByText('Aucun prix à vérifier')).toBeVisible();
});

test('contenu du paquet : une seule ligne, aux mêmes largeurs partout', async ({ page }) => {
    for (const [width, url] of [[1920, '/courses/complete'], [1280, '/courses/complete'], [360, '/courses/complete'], [1920, '/courses/complete/prices'], [360, '/courses/complete/prices'], [1920, '/courses/products/new'], [768, '/courses/products/new'], [360, '/courses/products/new']]) {
        await page.setViewportSize({ width, height: 900 });
        await page.goto(url);
        const boxes = await page.locator('[data-controller="course-content"]').evaluateAll((widgets) => widgets.map((widget) => [...widget.querySelectorAll('[data-course-content-target="count"], [data-course-content-target="each"], [data-course-content-target="unit"]')].map((field) => {
            const box = field.getBoundingClientRect();
            return { bottom: Math.round(box.bottom - widget.getBoundingClientRect().top), width: Math.round(box.width) };
        })).filter((fields) => fields[0].width > 0));
        expect(boxes.length, url).toBeGreaterThan(0);
        for (const fields of boxes) {
            expect(new Set(fields.map((field) => field.bottom)).size, url + ' ' + width).toBe(1);
            expect(fields.map((field) => field.width), url + ' ' + width).toEqual(boxes[0].map((field) => field.width));
            expect(Math.min(...fields.map((field) => field.width))).toBeGreaterThanOrEqual(70);
        }
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), url + ' ' + width).toBe(true);
    }
});

test('petits boutons : 44 px au doigt, inchangés sur ordinateur', async ({ page }) => {
    const pages = ['/courses', '/courses/products', '/courses/products/detail?page=2', '/courses/complete', '/courses/complete/prices', '/courses/receipts', '/courses/stores', '/courses/analytics', '/courses/settings', '/bank', '/bank/transactions?range=all', '/nanny', '/care-template'];
    const heights = () => page.locator('.btn-sm:visible').evaluateAll((buttons) => buttons.map((button) => Math.round(button.getBoundingClientRect().height)));
    let seen = 0;
    for (const url of pages) {
        await page.setViewportSize({ width: 360, height: 740 });
        const response = await page.goto(url);
        expect(response.status(), url).toBe(200);
        const small = await heights();
        seen += small.length;
        expect(small.filter((height) => height < 44), url).toEqual([]);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), url + ' déborde').toBe(true);
    }
    expect(seen).toBeGreaterThan(0);
    await page.setViewportSize({ width: 1920, height: 1080 });
    await page.goto('/courses/complete/prices');
    expect(Math.max(...await heights())).toBeLessThan(40);
});
