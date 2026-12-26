const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { signIn } = require('./support/typing');
const { enlarge } = require('./support/touch');

// Formulaire refuse, au telephone et sur un ordinateur, dans les trois espaces (assets/lib/refused-form.js): le premier champ
// en erreur est a l'ecran et a le focus, il est relie a son message, sa saisie est gardee, et une notification dit le refus.
// Comptes e2e-espaces et e2e-catalogue.
test.use({ serviceWorkers: 'block' });
const root = path.resolve(__dirname, '../..');
test.beforeAll(() => {
    for (const fixture of ['catalogue', 'spaces']) {
        const result = spawnSync(process.env.PHP_BINARY || 'php', ['tests/Fixtures/prepare_' + fixture + '_e2e.php'], { cwd: root, env: process.env, encoding: 'utf8' });
        if (result.status !== 0) throw new Error(result.stdout + result.stderr);
    }
});

const link = (from, form) => async (page) => {
    await page.goto(from);
    const links = await page.locator('a[href]').evaluateAll((all) => all.map((one) => one.getAttribute('href')));

    return links.find((one) => form.test(one));
};
const soon = new Date(Date.now() + 10 * 86_400_000).toISOString().slice(0, 10);
const nanny = link('/nanny?liste=1', /^\/nanny\/\w{26}$/);
// [nom, compte, adresse, saisies, champ attendu, texte de la notification]
const cases = [
    ['Banque, nouvelle opération', 'e2e-espaces', '/bank/transactions/new', { 'bank_transaction[label]': 'Essai', 'bank_transaction[amount]': '12 95' }, 'bank_transaction[amount]', 'un point est à corriger'],
    ['Banque, opération récurrente', 'e2e-espaces', '/bank/recurring', { 'bank_recurring_rule[label]': 'Essai', 'bank_recurring_rule[amount]': '3,50.' }, 'bank_recurring_rule[amount]', 'à corriger'],
    ['Banque, hypothèse', 'e2e-espaces', '/bank/forecast', { label: 'Prime', amount: '-7,5', date: soon }, 'amount', '« -7,5 » est négatif'],
    ['Nounou, nouveau tarif', 'e2e-espaces', async (page) => (await nanny(page)) + '/rate/new', { 'nanny_rate[effectiveFrom]': soon, 'nanny_rate[hourlyRate]': '4', 'nanny_rate[mealRate]': '3,50.' }, 'nanny_rate[mealRate]', 'un point est à corriger'],
    ['Nounou, régularisation', 'e2e-espaces', link('/monthly-payment', /^\/monthly-payment\/show\/\w{26}$/), { amount: '12 95', label: 'Essai' }, 'amount', '« 12 95 »'],
    ['Courses, nombre d\'unités et consigne', 'e2e-catalogue', '/courses/products/new', { 'course_product[name]': 'ESSAI REFUS', 'course_product[unitCount]': '12.5,0', 'course_product[deposit]': '3,50.' }, 'course_product[unitCount]', '2 points sont à corriger'],
    ['Courses, consigne seule', 'e2e-catalogue', '/courses/products/new', { 'course_product[name]': 'ESSAI REFUS', 'course_product[deposit]': '12 95' }, 'course_product[deposit]', 'un point est à corriger'],
];

for (const [device, options] of [['téléphone', { viewport: { width: 360, height: 740 }, hasTouch: true, isMobile: true }], ['ordinateur', { viewport: { width: 1440, height: 900 } }]]) {
    test.describe(device, () => {
        test.use(options);
        for (const [name, user, address, typed, wanted, said] of cases) {
            test(name, async ({ page }) => {
                await signIn(page, user);
                const url = typeof address === 'string' ? address : await address(page);
                expect(url).toBeTruthy();
                await page.goto(url);
                // Le formulaire est celui qui porte tous les champs; ses zones repliees sont ouvertes comme par l'utilisateur.
                await page.waitForLoadState('load');
                await page.waitForTimeout(300);
                await page.evaluate(([values, target]) => {
                    const form = [...document.forms].filter((one) => Object.keys(values).every((key) => one.elements[key] && one.elements[key].type !== 'hidden'))
                        .sort((a, b) => (b.action.includes('adjustment') ? 1 : 0) - (a.action.includes('adjustment') ? 1 : 0))[0];
                    if (!form) throw new Error('formulaire absent: ' + target);
                    for (const [key, value] of Object.entries(values)) {
                        form.elements[key].value = value;
                        form.elements[key].dispatchEvent(new Event('input', { bubbles: true }));
                    }
                    const income = form.querySelector('[name="direction"][value="income"], select[name="direction"]');
                    if (income) { income.value = 'income'; income.checked = true; }
                    form.noValidate = true;
                    form.requestSubmit(form.querySelector('button[type="submit"], button:not([type])'));
                }, [typed, wanted]);
                const field = page.locator('[name="' + wanted + '"][aria-invalid="true"]');
                await expect(field).toHaveCount(1);
                await expect(field).toHaveValue(typed[wanted]);
                await expect(field).toBeFocused();
                await expect(page.locator('.notyf__toast--error, .notyf')).toContainText(said);
                const seen = await field.evaluate((element) => {
                    const box = element.getBoundingClientRect();
                    const top = document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2);

                    return [box.top >= 0 && box.bottom <= window.innerHeight, top === element || element.contains(top), element.getAttribute('aria-describedby').split(' ').map((id) => document.getElementById(id)?.textContent || '').join(' ')];
                });
                expect(seen.slice(0, 2)).toEqual([true, true]);
                expect(seen[2]).toContain('« ' + typed[wanted] + ' »');
                await field.fill('5');
                await expect(page.locator('[name="' + wanted + '"][aria-invalid="true"]')).toHaveCount(0);
            });
        }
    });
}

test('formulaires jumeaux : le focus va dans celui qui a été envoyé', async ({ page }) => {
    await signIn(page, 'e2e-espaces');
    const save = async (url, form, values) => {
        await page.goto(url);
        await page.waitForTimeout(300);
        await page.evaluate(([selector, typed]) => {
            const one = [...document.querySelectorAll(selector)].filter((candidate) => !candidate.closest('details:not([open])') || typed.in).find((candidate) => !typed.in || candidate.elements[typed.in[0]]?.value === typed.in[1]);
            for (const [name, value] of Object.entries(typed)) if (name !== 'in') one.elements[name].value = value;
            one.noValidate = true;
            one.requestSubmit();
        }, [form, values]);
        await page.waitForLoadState('load');
        await expect(page.locator('.notyf__toast').first()).toBeVisible();
    };
    const people = 'form[action$="/household/members"]';
    for (const name of ['Jumeau un', 'Jumeau deux']) await save('/bank/household', people + ':not(:has([name="member"]))', { name });
    const assets = 'main form:has([name="value"])';
    for (const name of ['Bien un', 'Bien deux']) await save('/bank/net-worth', assets + ':not(:has([name="asset"]))', { name, value: '10' });
    for (const [url, form, key, first, second, field] of [['/bank/household', people + ':has([name="member"])', 'name', 'Jumeau un', 'Jumeau deux', 'share'], ['/bank/net-worth', assets + ':has([name="asset"])', 'name', 'Bien un', 'Bien deux', 'value']]) {
        for (const name of [first, second]) {
            await save(url, form, { in: [key, name], [field]: '12 95' });
            await expect(page.locator('[name="' + field + '"][aria-invalid="true"]')).toBeFocused();
            expect(await page.evaluate((one) => [document.activeElement.form.elements[one].value, document.activeElement.value], key)).toEqual([name, '12 95']);
        }
    }
    // Refus qui ne cite pas la saisie: un nom vide, dans le second formulaire.
    await save('/bank/household', people + ':has([name="member"])', { in: ['name', 'Jumeau deux'], name: ' ', share: '37' });
    await expect(page.locator('[name="name"][aria-invalid="true"]')).toBeFocused();
    expect(await page.evaluate(() => document.activeElement.form.elements.share.value)).toBe('37');
});

test.describe('360 px à 150 %', () => {
    test.use({ viewport: { width: 360, height: 740 }, hasTouch: true, isMobile: true });
    test('la barre du haut tient dans l\'écran', async ({ page }) => {
        await signIn(page, 'e2e-espaces');
        for (const [url, width, percent] of [['/bank', 240, 100], ['/', 360, 150], ['/bank', 360, 150], ['/courses', 360, 150]]) {
            await enlarge(page, percent);
            await page.setViewportSize({ width, height: 740 });
            await page.goto(url);
            const bar = await page.locator('.app-topbar').evaluate((element) => ({
                over: [document.documentElement.scrollWidth - document.documentElement.clientWidth, element.scrollWidth - element.clientWidth],
                small: [...element.querySelectorAll('button, a')].filter((one) => one.offsetWidth > 0 && one.matches('button')).filter((one) => one.getBoundingClientRect().width < 43.5 || one.getBoundingClientRect().right > window.innerWidth + 0.5).map((one) => one.getAttribute('aria-label')),
            }));
            expect(bar, url + ' ' + width).toEqual({ over: [0, 0], small: [] });
        }
    });
});
