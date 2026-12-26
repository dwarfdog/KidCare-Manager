const { test: base, expect, chromium } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { signIn } = require('./support/typing');

// Boutons desactives et message d'attente a l'envoi (assets/controllers/busy_controller.js): rendus quand la page revient de
// la memoire du navigateur et quand l'envoi est arrete, la saisie gardee. Chaque formulaire des modeles qui porte ce
// controleur est essaye, avec ses attributs lus dans le modele: aucune demande n'arrive au serveur ni a un service exterieur.
const root = path.resolve(__dirname, '../..');
const php = (args) => {
    const result = spawnSync(process.env.PHP_BINARY || 'php', args, { cwd: root, env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error(result.stdout + result.stderr);

    return result.stdout;
};
// La memoire des pages precedentes est coupee par les reglages habituels de Playwright.
const test = base.extend({
    page: async ({ baseURL }, use) => {
        const browser = await chromium.launch({ channel: 'chromium', ignoreDefaultArgs: ['--disable-back-forward-cache'] });
        const context = await browser.newContext({ baseURL, serviceWorkers: 'block' });
        await use(await context.newPage());
        await browser.close();
    },
});

const forms = [];
for (const name of fs.readdirSync(path.join(root, 'templates'), { recursive: true }).filter((one) => String(one).endsWith('.twig'))) {
    const text = fs.readFileSync(path.join(root, 'templates', String(name)), 'utf8');
    for (const [tag] of text.matchAll(/<form\b(?:\{\{.*?\}\}|\{%.*?%\}|"[^"]*"|[^>"])*>/gs)) {
        if (/submit->busy#show/.test(tag)) forms.push([String(name).replaceAll('\\', '/') + ' ' + (forms.length + 1), tag]);
    }
}

/** Formulaire de la page courante, avec les controleurs « busy » et « confirm » du modele et un champ rempli. */
async function place(page, tag) {
    const get = /method="get"/.test(tag);
    const controllers = (/data-controller="([^"]*)"/.exec(tag)?.[1] || 'busy').split(' ').filter((one) => ['busy', 'confirm'].includes(one)).join(' ');
    await page.goto('/courses/stores');
    await page.evaluate(([method, names]) => {
        document.querySelector('main').insertAdjacentHTML('afterbegin', `<form id="tried" method="${method}" action="/essai-envoi" data-controller="${names}" data-action="${names.split(' ').map((name) => 'submit->' + name + '#' + (name === 'busy' ? 'show' : 'submit')).join(' ')}">
            <input name="typed"><button id="go">Envoyer</button><button type="button" id="off" disabled>Éteint</button><p class="hidden" data-busy-target="message">Patientez</p></form>`);
    }, [get ? 'get' : 'post', controllers]);
    await page.waitForFunction((names) => names.split(' ').every((name) => window.Stimulus.getControllerForElementAndIdentifier(document.querySelector('#tried'), name)), controllers);
    await page.fill('[name="typed"]', '12,50');

    return controllers.includes('confirm');
}

async function send(page, asks) {
    await page.locator('#go').click({ noWaitAfter: true });
    if (asks) await page.locator('.swal2-confirm').click({ noWaitAfter: true });
}

async function given(page) {
    await expect.poll(() => page.evaluate(() => [document.querySelector('#go').disabled, document.querySelector('#off').disabled, document.querySelector('[data-busy-target]').classList.contains('hidden'), document.querySelector('[name="typed"]').value])).toEqual([false, true, true, '12,50']);
}

test('chaque formulaire qui fait patienter est essayé', async () => {
    expect(forms.length).toBeGreaterThanOrEqual(8);
});

test.describe('pages', () => {
    test.beforeEach(async ({ page }) => {
        php(['tests/Fixtures/prepare_catalogue_e2e.php']);
        await signIn(page, 'e2e-catalogue');
    });
    for (const [name, tag] of forms) {
        test(name + ' : « Précédent » et envoi arrêté rendent les boutons', async ({ page }) => {
            const asks = await place(page, tag);
            // Reponse recue, puis retour a la page gardee en memoire.
            await page.route('**/essai-envoi*', (route) => route.fulfill({ contentType: 'text/html', body: '<h1>Suite</h1>' }));
            await page.evaluate(() => { window.kept = true; });
            await send(page, asks);
            await expect(page.locator('h1')).toHaveText('Suite');
            await page.evaluate(() => { setTimeout(() => history.back(), 50); });
            await page.waitForSelector('#tried');
            expect(await page.evaluate(() => window.kept), 'page gardée en mémoire').toBe(true);
            await given(page);
            // Demande sans reponse, arretee par le bouton du navigateur, puis par Echap.
            await page.unroute('**/essai-envoi*');
            let sent = 0;
            await page.route('**/essai-envoi*', () => { sent += 1; });
            const browser = await page.context().newCDPSession(page);
            for (const stop of [() => browser.send('Page.stopLoading'), () => page.keyboard.press('Escape')]) {
                const before = sent;
                await send(page, asks);
                await expect.poll(() => sent).toBe(before + 1);
                await page.waitForTimeout(200);
                await stop();
                if (stop.toString().includes('Escape')) await browser.send('Page.stopLoading');
                await given(page);
            }
            if (asks) {
                // Un envoi arrete ne vaut plus confirmation.
                await page.locator('#go').click({ noWaitAfter: true });
                await expect(page.locator('.swal2-confirm')).toBeVisible();
            }
        });
    }

    test('recherche de magasins : la page rendue garde la commune tapée', async ({ page }) => {
        await page.goto('/courses/stores/nearby');
        await page.route('**/courses/stores/nearby?**', (route) => route.fulfill({ contentType: 'text/html', body: '<h1>Suite</h1>' }));
        await page.fill('#nearby-place', 'Exempleville');
        await page.locator('form:has(#nearby-place) button').click();
        await expect(page.locator('h1')).toHaveText('Suite');
        await page.evaluate(() => { setTimeout(() => history.back(), 50); });
        await expect(page.locator('#nearby-place')).toHaveValue('Exempleville');
        await expect(page.locator('form:has(#nearby-place) button')).toBeEnabled();
        await expect(page.locator('[data-busy-target="message"]').first()).toBeHidden();
    });
});

test('relecture d\'un ticket : un envoi arrêté rend les boutons et garde les corrections', async ({ page }) => {
    test.setTimeout(120_000);
    const output = php(['tests/Fixtures/prepare_review_e2e.php']);
    const { pending } = JSON.parse(output.slice(output.lastIndexOf('{')));
    await signIn(page, 'e2e-relecture');
    const url = '/courses/receipts/' + pending + '/review';
    await page.goto(url);
    await expect(page.locator('[data-review-row]')).toHaveCount(60);
    let sent = 0;
    await page.route('**' + url, (route) => { if (route.request().method() === 'POST') sent += 1; else route.continue(); });
    const form = page.locator('form[data-controller~="course-receipt-review"]');
    const price = form.locator('input[data-number]:visible').first();
    await expect(price).toBeVisible({ timeout: 10_000 });
    await price.fill('7,77');
    const enabled = await form.locator('button:enabled').count();
    // Envoi avec les controles de la page neutralises: seul l'arret est essaye ici.
    const neutral = () => page.evaluate(() => {
        const one = document.querySelector('form[data-controller~="course-receipt-review"]');
        one.dataset.action = one.dataset.action.replace(/submit->course-receipt-review#\w+/g, '');
        one.noValidate = true;
    });
    await neutral();
    const browser = await page.context().newCDPSession(page);
    await page.evaluate(() => { setTimeout(() => document.querySelector('form[data-controller~="course-receipt-review"]').requestSubmit(), 50); });
    await expect.poll(() => sent).toBe(1);
    await page.waitForTimeout(300);
    await browser.send('Page.stopLoading');
    await expect.poll(() => form.locator('button:enabled').count()).toBe(enabled);
    await expect(price).toHaveValue('7,77');
    // Envoi parti, puis « Précédent »: la page revient de la memoire avec ses corrections.
    await page.unroute('**' + url);
    await page.goto(url);
    await price.fill('7,77');
    await neutral();
    await page.route('**/essai-envoi', (route) => route.fulfill({ contentType: 'text/html', body: '<h1>Suite</h1>' }));
    await page.evaluate(() => {
        window.kept = true;
        const one = document.querySelector('form[data-controller~="course-receipt-review"]');
        one.action = '/essai-envoi';
        setTimeout(() => one.requestSubmit(), 50);
    });
    await expect(page.locator('h1')).toHaveText('Suite');
    await page.evaluate(() => { setTimeout(() => history.back(), 50); });
    await expect(page.locator('[data-review-row]')).toHaveCount(60);
    expect(await page.evaluate(() => window.kept), 'page gardée en mémoire').toBe(true);
    await expect.poll(() => form.locator('button:enabled').count()).toBe(enabled);
    await expect(price).toHaveValue('7,77');
});
