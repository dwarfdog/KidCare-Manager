const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { signIn } = require('./support/typing');

// Au clavier, un champ qui recoit le focus se voit: aucune barre collee n'en couvre plus d'un tiers
// (assets/lib/focus-clear.js). Relecture d'un ticket (tests/Fixtures/prepare_review_e2e.php), « Articles à compléter »
// et « Prix à vérifier » (tests/Fixtures/prepare_catalogue_e2e.php), sur ordinateur et sur telephone.
const root = path.resolve(__dirname, '../..');
const php = (args) => {
    const result = spawnSync(process.env.PHP_BINARY || 'php', args, { cwd: root, env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error(result.stdout + result.stderr);
    return result.stdout;
};
const SIZES = [{ width: 1366, height: 768 }, { width: 360, height: 740 }];
let review = '';

test.beforeAll(() => {
    const output = php(['tests/Fixtures/prepare_review_e2e.php']);
    review = '/courses/receipts/' + JSON.parse(output.slice(output.lastIndexOf('{'))).pending + '/review';
    php(['tests/Fixtures/prepare_catalogue_e2e.php']);
    php(['bin/console', 'dbal:run-sql', "UPDATE course_product SET package_quantity = 15 WHERE package_quantity = 150 AND content_unit = 'g'", '--env=test']);
});

// Part de l'element qui a le focus cachee par une barre, une fois la page posee; null hors du contenu de la page.
const hidden = (page) => page.evaluate(async () => {
    for (let frame = 0; frame < 3; ++frame) await new Promise(requestAnimationFrame);
    const focused = document.activeElement;
    if (!focused.closest('main')) return null;
    const element = focused.getBoundingClientRect().width <= 1 ? focused.closest('label') || focused : focused;
    const box = element.getBoundingClientRect();
    let covered = 0;
    let points = 0;
    for (let column = 1; column <= 5; ++column) {
        for (let line = 1; line <= 9; ++line) {
            const [x, y] = [box.left + box.width * column / 6, box.top + box.height * line / 10];
            ++points;
            let top = document.elementFromPoint(x, y);
            if (!top) { ++covered; continue; }
            if (element.contains(top) || top.contains(element)) continue;
            while (top && !['sticky', 'fixed'].includes(getComputedStyle(top).position)) top = top.parentElement;
            if (top && !top.contains(element)) ++covered;
        }
    }
    const name = (focused.getAttribute('aria-label') || focused.labels?.[0]?.innerText || focused.innerText || focused.name || focused.tagName).trim().replace(/\s+/g, ' ').slice(0, 60);
    return { share: covered / points, name: name + ' (' + Math.round(box.top) + '-' + Math.round(box.bottom) + ')' };
});

test('un champ refusé à l\'envoi, au clic, se voit en entier', async ({ page }) => {
    await page.setViewportSize(SIZES[0]);
    await signIn(page, 'e2e-relecture');
    await page.goto(review);
    const field = page.locator('[data-review-row] input[name$="[quantity]"]').filter({ visible: true }).first();
    await field.evaluate((one) => {
        one.value = '';
        one.required = true;
        // Champ a mi-hauteur de la barre du bas, comme apres un defilement quelconque.
        const bar = document.querySelector('[data-review-totals]').getBoundingClientRect();
        window.scrollBy({ top: one.getBoundingClientRect().top - bar.top - 20, behavior: 'instant' });
        const button = document.querySelector('[data-review-totals] button:not([type="button"])');
        button.addEventListener('click', (event) => { event.preventDefault(); event.stopImmediatePropagation(); one.focus({ preventScroll: true }); }, { capture: true, once: true });
        button.setAttribute('data-send', '');
    });
    await page.locator('[data-send]').click();
    await expect(field).toBeFocused();
    expect((await hidden(page)).share).toBeLessThanOrEqual(1 / 3);
});

test.describe('au doigt', () => {
    test.use({ viewport: SIZES[1], hasTouch: true, isMobile: true });
    for (const [account, address] of [['e2e-relecture', () => review], ['e2e-catalogue', () => '/courses/complete']]) {
        test('un champ à moitié sous la barre du bas, touché, ne fait pas bouger la page : ' + account, async ({ page }) => {
            await signIn(page, account);
            await page.goto(address());
            const field = page.locator('main form select:visible, main form input[type="text"]:not([data-number]):visible').nth(4);
            const point = await field.evaluate((one) => {
                one.scrollIntoView({ block: 'center', behavior: 'instant' });
                const box = one.getBoundingClientRect();
                const x = box.left + box.width / 2;
                // Le haut du champ depasse de 16 px au-dessus de la barre.
                let edge = window.innerHeight - 1;
                const fixed = (top) => { for (let up = top; up; up = up.parentElement) if (['sticky', 'fixed'].includes(getComputedStyle(up).position) && !up.contains(one)) return true; return false; };
                while (edge > 0 && fixed(document.elementFromPoint(x, edge))) --edge;
                window.scrollBy({ top: box.top - (edge - 16), behavior: 'instant' });
                return { x, y: one.getBoundingClientRect().top + 8 };
            });
            expect((await field.evaluate((one) => { one.addEventListener('mousedown', () => {}, true); return document.activeElement === one; }))).toBe(false);
            const before = await page.evaluate(() => window.scrollY);
            await page.touchscreen.tap(point.x, point.y);
            await expect(field).toBeFocused();
            await page.waitForTimeout(300);
            expect(await page.evaluate(() => window.scrollY)).toBe(before);
        });
    }
});

const travel = async (page, key, steps) => {
    const found = [];
    let seen = 0;
    for (let step = 0; step < steps; ++step) {
        await page.keyboard.press(key);
        const one = await hidden(page);
        if (one === null) { if (seen > 0) break; continue; }
        ++seen;
        if (one.share > 1 / 3) found.push(key + ' : ' + one.name + ', ' + Math.round(one.share * 100) + ' % couvert');
    }
    expect(seen, 'champs parcourus').toBeGreaterThan(8);
    return found;
};

for (const size of SIZES) {
    for (const [name, account, address] of [
        ['relecture d\'un ticket', 'e2e-relecture', () => review],
        ['articles à compléter', 'e2e-catalogue', () => '/courses/complete'],
        ['prix à vérifier', 'e2e-catalogue', () => '/courses/complete/prices'],
    ]) {
        test(`au clavier, aucun champ sous une barre : ${name}, ${size.width} x ${size.height}`, async ({ page }) => {
            test.setTimeout(120_000);
            await page.setViewportSize(size);
            await signIn(page, account);
            await page.goto(address());
            await page.locator('main').waitFor();
            await page.evaluate(() => { const start = document.querySelector('main a[href], main button, main input'); start.focus(); });
            const down = await travel(page, 'Tab', 110);
            const up = await travel(page, 'Shift+Tab', 60);
            expect([...down, ...up]).toEqual([]);
        });
    }
}
