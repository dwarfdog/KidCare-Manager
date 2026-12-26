const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { openGate } = require('./support/gate');
const { needTesseract } = require('./support/needs');

// « Photographier l'étiquette » dans les trois ecrans de saisie d'un prix vu en rayon, puis sans reseau: la photo
// attend sur l'appareil, part au retour du reseau, est lue par le vrai Tesseract, et son prix attend la validation. Le
// serveur de l'essai ne voit pas le PATH du poste: donner TESSERACT_BINARY_PATH en entier (francais et allemand
// installes). L'appareil photo est remplace par une etiquette dessinee (tests/Fixtures/labels). Rien n'appelle Claude.
const PORT = Number(process.env.E2E_PORT || 8091);
const SERVER = 'http://127.0.0.1:' + PORT;
const PHONE = { width: 360, height: 800 };
const DESKTOP = { width: 1920, height: 1080 };
const project = path.join(__dirname, '..', '..');
const label = (name) => 'data:image/jpeg;base64,' + fs.readFileSync(path.join(__dirname, '..', 'Fixtures', 'labels', name + '.jpg')).toString('base64');

test.describe.configure({ mode: 'serial', timeout: 150_000 });
test.use({ actionTimeout: 15_000 });

// La camera: un canevas qui montre l'etiquette au milieu, entouree d'autres prix qui ne doivent pas etre envoyes.
const camera = (image) => {
    navigator.mediaDevices.getUserMedia = async () => {
        const picture = new Image();
        picture.src = image;
        await picture.decode();
        const canvas = document.createElement('canvas');
        canvas.width = 2560;
        canvas.height = 2560;
        const pen = canvas.getContext('2d');
        const draw = () => {
            pen.fillStyle = '#fff';
            pen.fillRect(0, 0, 2560, 2560);
            pen.fillStyle = '#000';
            pen.font = 'bold 180px sans-serif';
            pen.fillText('9,99 €', 1000, 220);
            pen.fillText('8,88 €', 1000, 2480);
            pen.drawImage(picture, 840, 1070, 880, 450);
        };
        draw();
        setInterval(draw, 100);
        return canvas.captureStream(10);
    };
};

async function signIn(page, base) {
    await page.goto(base + '/login');
    await page.getByLabel('Identifiant').fill('e2e-parent');
    await page.getByLabel('Mot de passe').fill('e2e-password');
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).toHaveURL(base + '/');
}
const config = async (page) => JSON.parse(await page.locator('#course-shop-config').textContent());
const typeOf = async (page, name) => {
    const html = await (await page.request.get(SERVER + '/courses/products')).text();
    return JSON.parse(html.match(/<script[^>]*id="course-shop-config"[^>]*>([\s\S]*?)<\/script>/)[1]).catalog.items.find((item) => item.name === name);
};
const noSideScroll = (page) => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth);
// Rien ne depasse de son cadre et, au telephone, tout bouton fait 44 px de haut.
const fits = (scope) => scope.evaluate((element) => [...element.querySelectorAll('button')].filter((button) => button.offsetParent).every((button) => window.innerWidth >= 640 || button.getBoundingClientRect().height >= 43.5) && element.scrollWidth <= element.clientWidth + 1);

async function shoot(page, scope) {
    await scope.locator('[data-label-take]').click();
    const capture = page.locator('[data-label-capture]');
    await expect(capture).toBeVisible();
    await expect(capture.locator('[data-status]')).toContainText('seul le cadre est envoyé');
    expect(await noSideScroll(page)).toBe(true);
    await capture.locator('[data-shoot]').click();
    await expect(capture).toHaveCount(0);
}

test.beforeAll(() => {
    needTesseract(['fra', 'deu']);
    const made = spawnSync('php', [path.join(__dirname, '..', 'Fixtures', 'prepare_offline_review_e2e.php')], { cwd: project, env: process.env, encoding: 'utf8' });
    if (made.status !== 0) throw new Error('Preparation impossible:\n' + made.stdout + '\n' + made.stderr);
});

for (const viewport of [PHONE, DESKTOP]) {
    test('les trois ecrans de saisie (' + viewport.width + ' px)', async ({ browser }) => {
        const context = await browser.newContext({ viewport, serviceWorkers: 'block' });
        await context.addInitScript(camera, label('fr-barre'));
        const page = await context.newPage();
        await signIn(page, SERVER);
        await page.goto(SERVER + '/courses');

        // 1. La fenetre de la liste, en magasin.
        await page.getByRole('button', { name: 'En magasin' }).click();
        await page.getByRole('button', { name: 'Saisir le prix vu en rayon pour Coquillettes' }).first().click();
        const dialog = page.locator('[role="dialog"][aria-labelledby="shelf-dialog-title"]');
        await expect(dialog).toBeVisible();
        const choices = dialog.locator('ul li button');
        if (await choices.count() > 0) await choices.first().click();
        const store = dialog.locator('select[name="store"]');
        if (await store.isEnabled()) await store.selectOption({ index: 1 });
        await shoot(page, dialog);
        const read = dialog.locator('[data-label-reading]');
        await expect(read).toBeVisible({ timeout: 60_000 });
        // Seul le cadre est parti: les prix ecrits autour ne sont pas lus.
        await expect(read.locator('[data-label-price]')).toHaveCount(2);
        await expect(read).not.toContainText('9,99');
        await expect(read).toContainText('L\'étiquette parle d\'une promotion');
        const price = dialog.locator('input[name="price"]');
        await expect(price).toHaveValue('');
        expect(await fits(dialog.locator('> div'))).toBe(true);
        expect(await noSideScroll(page)).toBe(true);
        if (process.env.E2E_SHOTS) await page.screenshot({ path: path.join(process.env.E2E_SHOTS, 'liste-' + viewport.width + '.png') });
        await read.locator('[data-label-price="2,99"]').getByRole('button').click();
        await expect(price).toHaveValue('2,99');
        await expect(dialog.locator('input[type="checkbox"]')).not.toBeChecked();
        await read.getByRole('button', { name: 'Pour ce prix seulement' }).click();
        await expect(read.locator('[data-label-content-note]')).toContainText('Le prix sera enregistré pour 250 g');
        const sent = page.waitForRequest((request) => request.url().endsWith('/shelf-price'));
        await dialog.locator('button[type="submit"]').click();
        expect((await sent).postDataJSON()).toMatchObject({ price: '2,99', unit: 'piece', promo: false, contentEach: '250', contentUnit: 'g' });
        await expect(dialog).toBeHidden();

        // 2. La fiche du produit.
        const farine = await typeOf(page, 'Farine');
        await page.goto(SERVER + '/courses/card/' + farine.key);
        const form = page.locator('form[action$="/products/' + farine.articles[0].id + '/shelf-price"]');
        await form.locator('xpath=ancestor::details').locator('summary').first().click();
        await shoot(page, form);
        await expect(form.locator('[data-label-price="2,99"]')).toBeVisible({ timeout: 60_000 });
        await form.locator('[data-label-price="3,99"]').getByRole('button').click();
        await expect(form.locator('input[name="price"]')).toHaveValue('3,99');
        expect(await noSideScroll(page)).toBe(true);
        expect(await fits(form)).toBe(true);
        if (process.env.E2E_SHOTS) await page.screenshot({ path: path.join(process.env.E2E_SHOTS, 'fiche-' + viewport.width + '.png') });

        // 3. Le lecteur de code-barres (le produit trouve est donne par le test).
        await page.route('**/courses/barcode/3017620422003', (route) => route.fulfill({ json: { valid: true, found: true, certainty: 'sure', candidates: [], off: null, product: { publicId: farine.articles[0].id, key: farine.key, name: 'Farine', label: 'Farine', family: 'Épicerie', size: '1 kg', hasPicture: true, cardUrl: null } } }));
        await page.goto(SERVER + '/courses');
        await page.locator('[data-action="course-barcode#open"]:visible').first().click();
        const scanner = page.locator('[data-course-barcode-target="dialog"]:visible');
        await scanner.locator('[data-course-barcode-target="manualInput"]').fill('3017620422003');
        await scanner.getByRole('button', { name: 'Chercher' }).click();
        await scanner.getByRole('button', { name: 'Prix vu en rayon' }).click();
        await scanner.locator('select[name="store"]').selectOption('');
        await scanner.locator('[data-label-take]').click();
        await expect(scanner.locator('[data-label-status]')).toContainText('Choisissez d\'abord le magasin');
        await scanner.locator('select[name="store"]').selectOption({ index: 1 });
        await shoot(page, scanner);
        await scanner.locator('[data-label-price="2,99"]').getByRole('button').click({ timeout: 60_000 });
        await expect(scanner.locator('input[name="price"]')).toHaveValue('2,99');
        expect(await fits(scanner.locator('form').last())).toBe(true);
        // Echap ferme la prise de vue seule, pas la fenetre qui l'a ouverte.
        await scanner.locator('[data-label-take]').click();
        await expect(page.locator('[data-label-capture]')).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(page.locator('[data-label-capture]')).toHaveCount(0);
        await expect(scanner).toBeVisible();
        await context.close();
    });
}

test('sans appareil photo, une photo se choisit; sans prix lu, Claude est propose avec son cout, jamais appele seul (360 px)', async ({ browser }) => {
    const context = await browser.newContext({ viewport: PHONE, serviceWorkers: 'block' });
    await context.addInitScript(() => { navigator.mediaDevices.getUserMedia = async () => { throw new DOMException('refuse', 'NotAllowedError'); }; });
    const page = await context.newPage();
    await signIn(page, SERVER);
    const farine = await typeOf(page, 'Farine');
    const asked = [];
    page.on('request', (request) => { if (request.url().endsWith('/labels/ask')) asked.push(request.url()); });
    const empty = { prices: [], content: null, article: '1 kg', contentState: null, base: null, warning: null, deposit: null, promo: false, by: 'Lu sur le serveur, en français', empty: true };
    await page.route('**/courses/labels/read', (route) => route.fulfill({ json: { reading: empty, claude: { available: true, text: 'Coût maximal de cette demande : moins de 0,01 €, compté sur votre budget Claude du mois.' } } }));
    await page.route('**/courses/labels/ask', (route) => route.fulfill({ json: { reading: { ...empty, empty: false, by: 'Lu par Claude', prices: [{ value: '1,25', text: '1,25 €', unit: 'piece', says: 'prix lu sur l\'étiquette', check: null, agrees: null }] }, claude: null } }));
    await page.goto(SERVER + '/courses/card/' + farine.key);
    const form = page.locator('form[action$="/products/' + farine.articles[0].id + '/shelf-price"]');
    await form.locator('xpath=ancestor::details').locator('summary').first().click();
    await form.locator('[data-label-take]').click();
    const capture = page.locator('[data-label-capture]');
    await expect(capture.locator('[data-status]')).toContainText('L\'accès à l\'appareil photo est refusé');
    await capture.locator('[data-file]').setInputFiles(path.join(__dirname, '..', 'Fixtures', 'labels', 'fr-simple.jpg'));
    await expect(form.locator('[data-label-empty]')).toContainText('Aucun prix n\'a été lu');
    await expect(form).toContainText('moins de 0,01 €');
    expect(asked).toEqual([]);
    await form.locator('[data-label-ask]').click();
    await expect(form.locator('[data-label-price="1,25"]')).toBeVisible();
    await expect(form.locator('input[name="price"]')).toHaveValue('');
    expect(asked).toHaveLength(1);
    await context.close();
});

test('aucun prix lu sur une photo prise sans reseau: elle reste jusqu\'a la decision (360 px, puis 1920)', async ({ browser }) => {
    const context = await browser.newContext({ viewport: PHONE, serviceWorkers: 'block' });
    const page = await context.newPage();
    await signIn(page, SERVER);
    await page.goto(SERVER + '/courses');
    const { token } = await config(page);
    const farine = await typeOf(page, 'Farine');
    await page.goto(SERVER + '/courses/card/' + farine.key);
    const store = await page.locator('form[action$="/shelf-price"] select[name="store"] option:not([value=""])').first().getAttribute('value');
    const send = async (id) => {
        const blank = await page.evaluate(() => {
            const canvas = document.createElement('canvas');
            canvas.width = 900;
            canvas.height = 450;
            const pen = canvas.getContext('2d');
            pen.fillStyle = '#e8e8e8';
            pen.fillRect(0, 0, 900, 450);
            return canvas.toDataURL('image/jpeg').split(',')[1];
        });
        const answer = await page.request.post(SERVER + '/courses/offline/label', { headers: { 'X-CSRF-Token': token }, multipart: { id, at: new Date().toISOString(), product: farine.articles[0].id, store, label: 'Farine', file: { name: 'etiquette.jpg', mimeType: 'image/jpeg', buffer: Buffer.from(blank, 'base64') } } });
        expect((await answer.json()).outcome).toBe('applied');
    };
    await send('e2e-vide-1');
    await send('e2e-vide-2');
    // Le budget de l'essai est ferme et rien n'appelle Claude: l'offre et la reponse sont donnees par le test.
    const offer = JSON.stringify({ available: true, text: 'Coût maximal de cette demande : moins de 0,01 €, compté sur votre budget Claude du mois.' }).replaceAll('"', '&quot;');
    await page.route('**/courses/labels', async (route) => {
        const response = await route.fetch();
        await route.fulfill({ response, body: (await response.text()).replace(/data-course-label-claude-value="[^"]*"/g, 'data-course-label-claude-value="' + offer + '"') });
    });
    const asked = [];
    let works = false;
    await page.route('**/courses/labels/*/ask', (route) => {
        asked.push(route.request().url());
        return works
            ? route.fulfill({ json: { reading: { prices: [{ value: '1,25', text: '1,25 €', unit: 'piece', says: 'prix lu sur l\'étiquette', check: null, agrees: null }], content: null, article: '1 kg', contentState: null, base: null, warning: null, deposit: null, promo: false, by: 'Lu par Claude', empty: false }, claude: null } })
            : route.fulfill({ status: 422, json: { error: 'Claude ne répond pas. La photo reste gardée.' } });
    });
    await page.goto(SERVER + '/courses/labels');
    const rows = page.locator('[data-label-row]');
    await expect(rows).toHaveCount(2);
    const row = rows.first();
    await expect(row.locator('[data-label-photo-note]')).toContainText('Sans décision de votre part, elle est effacée le');
    await expect.poll(() => row.locator('[data-label-photo] img').evaluate((image) => image.naturalWidth)).toBe(900);
    await expect(row.locator('[data-label-empty]')).toContainText('demandez à Claude');
    await expect(row).toContainText('moins de 0,01 €');
    for (const viewport of [DESKTOP, PHONE]) {
        await page.setViewportSize(viewport);
        expect(await noSideScroll(page)).toBe(true);
        expect(await fits(row)).toBe(true);
        if (process.env.E2E_SHOTS) await page.screenshot({ path: path.join(process.env.E2E_SHOTS, 'gardee-' + viewport.width + '.png'), fullPage: true });
    }
    expect(asked).toEqual([]);
    await row.locator('[data-label-ask]').click();
    await expect(row.locator('[data-label-status]')).toContainText('La photo reste gardée');
    await expect(row.locator('[data-label-ask]')).toBeEnabled();
    works = true;
    await row.locator('[data-label-ask]').click();
    await expect(row.locator('[data-label-price="1,25"]')).toBeVisible();
    await expect(row.locator('[data-label-photo-note]')).toContainText('effacée du serveur');
    await expect(row.locator('input[name="price"]')).toHaveValue('');
    expect(asked).toHaveLength(2);
    // Le prix tape a la main, puis l'etiquette ecartee: les deux photos quittent le serveur.
    const photos = await page.locator('[data-label-photo] img').evaluateAll((images) => images.map((image) => image.src));
    await row.locator('input[name="price"]').fill('1,30');
    await row.getByRole('button', { name: 'Enregistrer ce prix' }).click();
    await expect(rows).toHaveCount(1);
    await rows.getByRole('button', { name: 'Écarter sans enregistrer de prix' }).click();
    await expect(page.locator('[data-labels-none]')).toBeVisible();
    for (const url of photos) expect((await page.request.get(url)).status()).toBe(404);
    await context.close();
});

test('sans reseau: la photo attend sur l\'appareil, part au retour du reseau, puis son prix est valide (360 px, puis 1920)', async ({ browser }) => {
    test.setTimeout(300_000);
    const gate = await openGate(PORT + 100, PORT);
    const context = await browser.newContext({ viewport: PHONE });
    await context.addInitScript(camera, label('fr-simple'));
    const page = await context.newPage();
    const waiting = () => page.evaluate(() => Number(window.localStorage.getItem('courses-gestes-en-attente') || 0));
    const kept = () => page.evaluate(() => new Promise((resolve) => {
        const open = window.indexedDB.open('courses-hors-ligne');
        open.onsuccess = () => {
            const all = open.result.transaction('etiquettes').objectStore('etiquettes').getAll();
            all.onsuccess = () => { open.result.close(); resolve(all.result.map((row) => ({ at: row.at, size: row.blob.size, account: row.account }))); };
        };
    }));
    try {
        await signIn(page, gate.url);
        const farine = await typeOf(page, 'Farine');
        await page.goto(gate.url + '/courses');
        await page.evaluate(async () => { await navigator.serviceWorker.ready; });
        await page.waitForFunction(() => navigator.serviceWorker.controller !== null);
        await expect.poll(() => page.evaluate(() => new Promise((resolve) => {
            const channel = new MessageChannel();
            channel.port1.onmessage = (event) => resolve(Boolean(event.data && event.data.status && event.data.status.last && !event.data.status.run));
            navigator.serviceWorker.controller.postMessage({ type: 'etat' }, [channel.port2]);
            setTimeout(() => resolve(false), 15000);
        })), { timeout: 200_000, intervals: [1000] }).toBe(true);

        gate.close();
        await page.goto(gate.url + '/courses/products');
        await expect(page.locator('.app-network')).toContainText('Hors ligne', { timeout: 45_000 });
        await page.evaluate((key) => {
            const link = document.createElement('a');
            link.href = '#';
            link.dataset.cardUrl = '/courses/card/' + key;
            document.body.append(link);
            link.click();
        }, farine.key);
        const form = page.locator('form[action$="/products/' + farine.articles[0].id + '/shelf-price"]');
        await form.locator('xpath=ancestor::details').locator('summary').first().click();
        await shoot(page, form);
        await expect(form.locator('[data-label-status]')).toContainText('Photo gardée sur cet appareil');
        const rows = await kept();
        expect(rows).toHaveLength(1);
        expect(rows[0].size).toBeGreaterThan(1000);
        expect(rows[0].account).toBeTruthy();
        expect(await waiting()).toBe(1);
        await page.goto(gate.url + '/offline');
        await expect(page.locator('[data-offline-page-target="labelCount"]')).toContainText('1 photo d\'étiquette attend l\'envoi');
        await expect(page.locator('[data-label]')).toContainText('photo prise aujourd\'hui');
        expect(await noSideScroll(page)).toBe(true);

        gate.open();
        await expect.poll(waiting, { timeout: 90_000, intervals: [500] }).toBe(0);
        await expect(page.locator('.app-network')).toContainText('1 étiquette de rayon envoyée attend votre validation');
        expect(await kept()).toEqual([]);

        await page.goto(gate.url + '/courses');
        await page.getByRole('button', { name: /À voir/ }).click();
        await page.getByRole('link', { name: /1 prix d'étiquette à valider/ }).click();
        const row = page.locator('[data-label-row]');
        await expect(row).toHaveCount(1);
        await expect(row.locator('[data-label-price="1,89"]')).toBeVisible();
        await expect(row.locator('input[name="price"]')).toHaveValue('');
        expect(await noSideScroll(page)).toBe(true);
        expect(await fits(row)).toBe(true);
        if (process.env.E2E_SHOTS) await page.screenshot({ path: path.join(process.env.E2E_SHOTS, 'valider-360.png'), fullPage: true });
        await page.setViewportSize(DESKTOP);
        expect(await noSideScroll(page)).toBe(true);
        if (process.env.E2E_SHOTS) await page.screenshot({ path: path.join(process.env.E2E_SHOTS, 'valider-1920.png') });
        await row.locator('[data-label-price="1,89"]').getByRole('button').click();
        await expect(row.locator('input[name="price"]')).toHaveValue('1,89');
        await row.getByRole('button', { name: 'Enregistrer ce prix' }).click();
        await expect(page.locator('[data-labels-none]')).toBeVisible();
        const card = await (await page.request.get(SERVER + '/courses/card/' + farine.key)).text();
        expect(card).toContain('1,89');
    } finally {
        await context.close();
        await gate.stop();
    }
});
