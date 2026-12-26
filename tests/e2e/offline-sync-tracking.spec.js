const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { openGate } = require('./support/gate');
const { check, covered, enlarge, small } = require('./support/touch');

// Suivi de la synchronisation de l'appareil (public/sw.js, assets/controllers/offline_page_controller.js,
// network_controller.js, course_card_controller.js): progression en direct sur l'ecran « Hors ligne », detail par
// groupe, lecture interrompue puis reprise sans rien relire, rappel du bandeau sur les autres pages, fiche produit pas
// encore copiee. Le navigateur passe par une « porte » (support/gate.js): elle retient des adresses pour arreter la
// lecture a un endroit connu, puis se ferme. Rien n'appelle Claude.
const PORT = Number(process.env.E2E_PORT || 8091);
const PHONE = { width: 360, height: 800 };
const project = path.join(__dirname, '..', '..');
// e2e-parent: une liste de courses et son catalogue (fiches produit). e2e-espaces: Banque avec un pret et Nounou, dont
// des pages qui renvoient ailleurs (compte d'un pret, accueil de la Nounou).
const SHOPPER = ['e2e-parent', 'e2e-password'];
const HOUSEHOLD = ['e2e-espaces', 'e2e-password'];
let gate;

test.describe.configure({ mode: 'serial', timeout: 240_000 });
test.use({ viewport: PHONE });

test.beforeAll(async () => {
    test.setTimeout(240_000);
    for (const name of ['prepare_offline_review_e2e.php', 'prepare_spaces_e2e.php']) {
        const made = spawnSync('php', [path.join(__dirname, '..', 'Fixtures', name)], { cwd: project, env: process.env, encoding: 'utf8' });
        if (made.status !== 0) throw new Error('Preparation impossible (' + name + '):\n' + made.stdout + '\n' + made.stderr);
    }
    gate = await openGate(PORT + 100, PORT);
});
test.afterAll(async () => { await gate.stop(); });
test.beforeEach(async () => {
    gate.hold(null);
    gate.open();
});

async function signIn(page, who) {
    await page.goto(gate.url + '/login');
    await page.getByLabel('Identifiant').fill(who[0]);
    await page.getByLabel('Mot de passe').fill(who[1]);
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).not.toHaveURL(/\/login/);
}

// Question posee au service worker (meme dialogue que assets/lib/device.js).
const ask = (page, type, payload = {}) => page.evaluate(([kind, extra]) => new Promise((resolve) => {
    const channel = new MessageChannel();
    channel.port1.onmessage = (event) => resolve(event.data);
    navigator.serviceWorker.controller.postMessage({ type: kind, ...extra }, [channel.port2]);
    setTimeout(() => resolve(null), 15000);
}), [type, payload]);

// La liste d'adresses que le serveur donne a ce compte.
const manifest = async (page) => (await page.request.get(gate.url + '/offline/manifest', { headers: { 'X-Requested-With': 'XMLHttpRequest' } })).json();
const listed = (list) => list.files.length + list.pages.length + list.data.length + list.images.length;
// Demande faite par la lecture de fond (et non par une page).
const background = (request) => request.headers['x-maisonnee-copie'] === '1';

const title = (page) => page.locator('[data-offline-page-target="stateTitle"]');
const reason = (page) => page.locator('[data-offline-page-target="stateText"]');
const now = (page) => page.locator('[data-offline-page-target="now"]');
const note = (page) => page.locator('[data-offline-page-target="note"]');
const row = (page, group) => page.locator('[data-offline-page-target="groups"] [data-group="' + group + '"]');
const banner = (page) => page.locator('.app-network');
// « 1 240 sur 2 586 »: les deux nombres (l'espace des milliers est un blanc pour « \s »).
const figures = (text) => (text.match(/(\d[\d\s]*) sur (\d[\d\s]*)/) || []).slice(1).map((one) => Number(one.replace(/\D/g, '')));
const overflow = (page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);

// Ce que l'ecran montre a cet instant.
const screen = (page) => page.evaluate(() => {
    const one = (name) => document.querySelector('[data-offline-page-target="' + name + '"]');
    return {
        state: one('sync').dataset.state,
        title: one('stateTitle').textContent,
        now: one('now').textContent,
        bar: [one('bar').getAttribute('aria-valuenow'), one('bar').getAttribute('aria-valuemin'), one('bar').getAttribute('aria-valuemax'), one('bar').getAttribute('aria-valuetext')],
        gauge: one('gaugeText').textContent,
        rows: [...one('groups').querySelectorAll('[data-group]')].map((item) => ({ group: item.dataset.group, state: item.dataset.groupState, numbers: item.querySelector('[data-group-numbers]').textContent, text: item.textContent })),
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        banner: !document.querySelector('.app-network').classList.contains('hidden'),
    };
});

test('la synchronisation se suit en direct, groupe par groupe, jusqu\'a « Synchronisation complète » (360 px)', async ({ page }) => {
    await signIn(page, SHOPPER);
    const list = await manifest(page);
    await page.goto(gate.url + '/offline');
    await expect(page.locator('[data-offline-page-target="sync"]')).toHaveAttribute('data-state', 'cours', { timeout: 30_000 });

    const seen = [];
    const states = new Set();
    let named = 0;
    let estimated = 0;
    for (const until = Date.now() + 200_000; Date.now() < until;) {
        const shot = await screen(page);
        expect(shot.overflow, 'défilement horizontal pendant la lecture').toBeLessThanOrEqual(0);
        // Rien dans le bandeau sur cet ecran: il porte deja tout le suivi.
        expect(shot.banner).toBe(false);
        if (shot.state !== 'cours') break;
        const [done, total] = figures(shot.title);
        if (total > 0) {
            expect(done, shot.title).toBeLessThanOrEqual(total);
            expect(shot.title).toMatch(/^Synchronisation en cours : .+ sur .+ \(\d+ %\)$/);
            const percent = Number(shot.title.match(/\((\d+) %\)/)[1]);
            expect(percent === 100).toBe(done === total);
            expect(shot.bar[0]).toBe(String(done));
            expect(shot.bar[1]).toBe('0');
            expect(shot.bar[2]).toBe(String(total));
            expect(figures(shot.gauge)).toEqual([done, total]);
            seen.push(done);
            shot.rows.forEach((one) => {
                states.add(one.state);
                const [kept, of] = figures(one.numbers);
                expect(kept, one.text).toBeLessThanOrEqual(of);
            });
            // Les groupes passent dans l'ordre: rien « en attente » avant le groupe en cours.
            const current = shot.rows.findIndex((one) => one.state === 'cours');
            if (current >= 0) expect(shot.rows.slice(0, current).map((one) => one.state)).not.toContain('attente');
            if (/^En ce moment : .+, .+ sur .+\./.test(shot.now)) named += 1;
            if (/Temps restant estimé : (environ \d+ min|moins d'une minute)\./.test(shot.now)) estimated += 1;
        }
        await page.waitForTimeout(250);
    }
    // La progression avance, sans jamais reculer.
    expect(new Set(seen).size, 'valeurs vues : ' + seen.join(' ')).toBeGreaterThanOrEqual(3);
    seen.slice(1).forEach((done, index) => expect(done).toBeGreaterThanOrEqual(seen[index]));
    expect([...states]).toEqual(expect.arrayContaining(['complet', 'cours', 'attente']));
    expect(named).toBeGreaterThan(0);
    expect(estimated).toBeGreaterThan(0);

    await expect(title(page)).toHaveText('Synchronisation complète', { timeout: 30_000 });
    await expect(reason(page)).toContainText('Tout s\'ouvre sans réseau sur cet appareil');
    await expect(reason(page)).toContainText('Dernière synchronisation complète : aujourd\'hui à');
    const end = await screen(page);
    const total = listed(list);
    expect(figures(end.gauge)).toEqual([total, total]);
    expect(end.bar[0]).toBe(String(total));
    expect(end.bar[2]).toBe(String(total));
    // Le detail: chaque groupe de la liste, dans l'ordre de lecture, complet, et leur somme fait le total.
    const order = list.groups.map((group) => group.k);
    expect(end.rows.map((one) => one.group)).toEqual(order.filter((group) => end.rows.some((one) => one.group === group)));
    expect(end.rows.map((one) => one.group)).toEqual(expect.arrayContaining(['files', 'base', 'courses', 'cards', 'bank']));
    expect(end.rows.every((one) => one.state === 'complet')).toBe(true);
    expect(end.rows.reduce((sum, one) => sum + figures(one.numbers)[1], 0)).toBe(total);
    expect(end.rows.find((one) => one.group === 'cards').text).toContain('Courses : fiches produit');
    expect(figures(end.rows.find((one) => one.group === 'cards').numbers)[1]).toBe(list.data.filter((entry) => entry.g === 'cards').length);
    // Ce que le service worker a compte: tout, une fois, sans rien que le serveur n'ait pas donne.
    const state = await ask(page, 'etat');
    expect(state.status.run).toBeNull();
    expect(state.status.last.total).toBe(total);
    expect(state.status.last.done).toBe(total);
    expect(state.status.last.failed).toBe(0);
    expect(state.status.last.fetched).toBeLessThanOrEqual(total);
    expect((await ask(page, 'inventaire')).complete).toBe(true);
    expect(end.overflow).toBeLessThanOrEqual(0);
    await check(page, 'Hors ligne, synchronisation complète, 360 px');
});

test('lecture interrompue: « incomplète » avec les bons nombres, rappel du bandeau, puis reprise sans rien relire (360 px)', async ({ page }) => {
    await signIn(page, HOUSEHOLD);
    const list = await manifest(page);
    const total = listed(list);
    // Les donnees de la Nounou attendent a la porte: la lecture s'arrete la, tout le reste est copie.
    const late = list.data.filter((entry) => entry.g === 'nanny').map((entry) => entry.u);
    expect(late.length).toBeGreaterThan(1);
    gate.hold((request) => background(request) && late.includes(request.url));
    await page.goto(gate.url + '/offline');
    const nanny = list.pages.filter((entry) => entry.g === 'nanny').length;
    await expect(now(page)).toContainText('En ce moment : Nounou, ' + nanny + ' sur ' + (nanny + late.length) + '.', { timeout: 150_000 });
    await expect(row(page, 'nanny')).toHaveAttribute('data-group-state', 'cours');
    await expect(row(page, 'bank')).toHaveAttribute('data-group-state', 'complet');
    await expect(title(page)).toHaveText(new RegExp('^Synchronisation en cours : ' + (total - late.length) + ' sur ' + total + ' \\(\\d+ %\\)$'));

    // Sur une autre page: le rappel, avec les memes nombres, qui mene a l'ecran « Hors ligne ».
    await page.goto(gate.url + '/bank');
    await expect(banner(page)).toContainText('Synchronisation : ' + (total - late.length) + ' sur ' + total + ' (', { timeout: 15_000 });
    // Le lien « Voir » repond sur tout le bandeau, haut de 44 px au moins: un appui sur le texte y mene aussi.
    await expect(banner(page).getByRole('link', { name: 'Voir' })).toBeVisible();
    expect((await banner(page).boundingBox()).height).toBeGreaterThanOrEqual(44);
    expect(await small(page, '.app-network')).toEqual([]);
    expect(await overflow(page)).toBeLessThanOrEqual(0);
    // Texte agrandi a 150 %: le rappel tient dans l'ecran, son lien repond encore sur 44 px, rien ne se couvre.
    await enlarge(page, 150);
    await page.reload();
    await expect(banner(page)).toContainText('Synchronisation : ', { timeout: 15_000 });
    expect(await overflow(page)).toBeLessThanOrEqual(0);
    expect(await small(page, '.app-network')).toEqual([]);
    expect(await covered(page)).toEqual([]);
    await enlarge(page, 100);
    await page.reload();
    await expect(banner(page)).toContainText('Synchronisation : ', { timeout: 15_000 });
    const words = await banner(page).locator('[data-network-target="text"]').boundingBox();
    await page.mouse.click(words.x + words.width / 2, words.y + words.height / 2);
    await expect(page).toHaveURL(gate.url + '/offline');

    // Des pages de la liste renvoient ailleurs: leur copie est sous l'adresse d'arrivee, et elles comptent.
    const renvois = await page.evaluate(async () => (await (await caches.open('maisonnee-etat-v2')).match('/__etat/renvois')).json());
    expect(Object.keys(renvois).length).toBeGreaterThan(0);

    // Le serveur ne repond plus: la lecture s'arrete.
    gate.close();
    await expect(title(page)).toHaveText('Synchronisation incomplète : ' + (total - late.length) + ' sur ' + total, { timeout: 60_000 });
    await expect(reason(page)).toContainText('Le serveur ne répond pas');
    await expect(reason(page)).toContainText('reprendra d\'elle-même');
    await expect(row(page, 'nanny')).toHaveAttribute('data-group-state', 'incomplet');
    await expect(row(page, 'nanny').locator('[data-group-numbers]')).toHaveText(nanny + ' sur ' + (nanny + late.length));
    await expect(row(page, 'nanny')).toContainText('Les écrans de la Nounou pas encore copiés ne s\'ouvrent pas sans réseau.');
    await expect(row(page, 'bank')).toHaveAttribute('data-group-state', 'complet');
    await expect(page.getByRole('button', { name: 'Synchroniser maintenant' })).toBeDisabled();
    const kept = await ask(page, 'inventaire');
    expect([kept.kept, kept.total, kept.complete]).toEqual([total - late.length, total, false]);
    expect(await overflow(page)).toBeLessThanOrEqual(0);
    await check(page, 'Hors ligne, synchronisation incomplète, 360 px');

    // Le serveur repond de nouveau: la lecture reprend d'elle-meme, et ne redemande que ce qui manquait.
    const asked = [];
    gate.hold((request) => {
        if (background(request)) asked.push(request.url);
        return false;
    });
    gate.open();
    await expect(title(page)).toHaveText('Synchronisation complète', { timeout: 120_000 });
    expect([...asked].sort()).toEqual([...late].sort());
    const state = await ask(page, 'etat');
    expect([state.status.last.done, state.status.last.total, state.status.last.failed]).toEqual([total, total, 0]);
    expect(state.status.last.fetched).toBeLessThanOrEqual(total + 1);
});

test('fiche produit pas encore copiee, sans serveur: le message le dit et mene a la synchronisation (360 px)', async ({ page }) => {
    await signIn(page, SHOPPER);
    // Les fiches produit attendent a la porte: aucune n'est copiee.
    gate.hold((request) => background(request) && request.url.startsWith('/courses/card/'));
    await page.goto(gate.url + '/offline');
    await expect(row(page, 'cards')).toHaveAttribute('data-group-state', 'cours', { timeout: 150_000 });
    await page.goto(gate.url + '/courses/products');
    const link = page.locator('[data-card-url]:visible').first();
    await expect(link).toBeVisible();
    gate.close();
    await link.click();
    const dialog = page.locator('[data-course-card-target="body"]');
    await expect(dialog.getByRole('alert')).toHaveText('Cette fiche n\'est pas encore copiée sur cet appareil, et le serveur ne répond pas. Elle s\'ouvrira sans réseau une fois la synchronisation complète. La liste, elle, reste utilisable.', { timeout: 30_000 });
    await expect(dialog.getByRole('button', { name: 'Réessayer' })).toBeVisible();
    await expect(dialog.getByRole('button', { name: 'Fermer' })).toBeVisible();
    const see = dialog.getByRole('link', { name: 'Voir la synchronisation' });
    expect((await see.boundingBox()).height).toBeGreaterThanOrEqual(44);
    expect(await overflow(page)).toBeLessThanOrEqual(0);
    await see.click();
    await expect(page).toHaveURL(gate.url + '/offline');
    // L'ecran « Hors ligne » vient de sa copie, et dit ce qui manque.
    await expect(page.locator('html')).not.toHaveAttribute('data-repli', '1');
    await expect(title(page)).toContainText('Synchronisation incomplète : ', { timeout: 60_000 });
    await expect(row(page, 'cards')).toHaveAttribute('data-group-state', 'incomplet');
    await expect(row(page, 'cards')).toContainText('Les fiches produit pas encore copiées ne s\'ouvrent pas sans réseau.');
    await expect(row(page, 'cards').locator('[data-group-numbers]')).toHaveText(/^0 sur \d+$/);
});

test('rappel du bandeau: pendant la premiere synchronisation, « complète » a la fin, plus rien ensuite, de retour quand une copie manque, dit aussi hors reseau', async ({ page }) => {
    await signIn(page, SHOPPER);
    await page.goto(gate.url + '/bank');
    // Ecran etroit: « Synchronisation : X sur Y (P %) »; ecran large: « Synchronisation de cet appareil : … ».
    await expect(banner(page)).toContainText(/^\s*Synchronisation : .+ sur .+ \(\d+ %\)/, { timeout: 30_000 });
    await page.setViewportSize({ width: 1280, height: 800 });
    await expect(banner(page)).toContainText(/Synchronisation de cet appareil : .+ sur .+ \(\d+ %\)/, { timeout: 15_000 });
    await page.setViewportSize(PHONE);
    await expect(banner(page)).toContainText(/^\s*Synchronisation : .+ sur .+ \(\d+ %\)/, { timeout: 15_000 });
    await expect(banner(page).getByRole('link', { name: 'Voir' })).toBeVisible();
    const [done, total] = figures(await banner(page).textContent());
    expect(done).toBeLessThanOrEqual(total);
    await expect(banner(page)).toHaveText(/Synchronisation complète : tout s'ouvre sans réseau\./, { timeout: 200_000 });
    await expect(banner(page)).toBeHidden({ timeout: 20_000 });
    // Tout est garde: plus de rappel sur les pages suivantes, ni pendant une remise a jour des copies.
    await page.goto(gate.url + '/bank/transactions');
    await page.waitForFunction(() => navigator.serviceWorker.controller !== null);
    await page.waitForTimeout(2000);
    await expect(banner(page)).toBeHidden();
    await page.evaluate(() => { navigator.serviceWorker.controller.postMessage({ type: 'rechauffer', force: true }); });
    await expect.poll(async () => Boolean((await ask(page, 'etat')).status.run), { timeout: 20_000 }).toBe(true);
    await page.waitForTimeout(3000);
    await expect(banner(page)).toBeHidden();
    await expect.poll(async () => Boolean((await ask(page, 'etat')).status.run), { timeout: 150_000 }).toBe(false);

    // Une copie vient a manquer: le rappel revient, avec les nombres de l'inventaire.
    const full = await ask(page, 'inventaire');
    expect(full.complete).toBe(true);
    const removed = await page.evaluate(async () => {
        const cache = await caches.open('maisonnee-pages-v2');
        const one = (await cache.keys()).find((request) => new URL(request.url).pathname.startsWith('/courses/card/'));
        return one ? cache.delete(one) : false;
    });
    expect(removed).toBe(true);
    await page.goto(gate.url + '/bank/transactions');
    const missing = (full.total - 1) + ' sur ' + full.total;
    await expect(banner(page)).toContainText('Synchronisation incomplète : ' + missing, { timeout: 15_000 });
    await expect(banner(page).getByRole('link', { name: 'Voir' })).toBeVisible();
    // Hors reseau: le bandeau « Hors ligne » le dit aussi, avec le meme lien vers l'ecran « Hors ligne ».
    gate.close();
    await expect(banner(page)).toContainText('Hors ligne', { timeout: 60_000 });
    await expect(banner(page)).toContainText('synchronisation incomplète : ' + missing);
    await expect(banner(page).getByRole('link', { name: 'Voir' })).toBeVisible();
    expect(await small(page, '.app-network')).toEqual([]);
    expect(await overflow(page)).toBeLessThanOrEqual(0);
    await banner(page).getByRole('link', { name: 'Voir' }).click();
    await expect(page).toHaveURL(gate.url + '/offline');
    await expect(title(page)).toHaveText('Synchronisation incomplète : ' + missing, { timeout: 30_000 });
    gate.open();
});

test('service worker arrete pendant la lecture (mise en veille): au retour, l\'ecran dit l\'interruption et la lecture reprend', async ({ page, context }) => {
    await signIn(page, SHOPPER);
    const list = await manifest(page);
    const total = listed(list);
    gate.hold((request) => background(request) && request.url.startsWith('/courses/card/'));
    await page.goto(gate.url + '/offline');
    await expect(row(page, 'cards')).toHaveAttribute('data-group-state', 'cours', { timeout: 150_000 });
    // L'etat de la lecture est enregistre toutes les deux secondes.
    await page.waitForTimeout(2500);
    const before = (await ask(page, 'inventaire')).kept;
    // Le navigateur arrete le service worker au milieu d'une tranche: la page n'en recoit plus rien.
    const devtools = await context.newCDPSession(page);
    await devtools.send('ServiceWorker.enable');
    await devtools.send('ServiceWorker.stopAllWorkers');
    const asked = [];
    gate.hold((request) => {
        if (background(request)) asked.push(request.url);
        return false;
    });
    // Retour au premier plan.
    await page.evaluate(() => document.dispatchEvent(new Event('visibilitychange')));
    await expect(note(page)).toHaveText('La synchronisation avait été interrompue : elle reprend.', { timeout: 30_000 });
    await expect(title(page)).toHaveText('Synchronisation complète', { timeout: 150_000 });
    // Ce qui etait deja copie n'est pas redemande.
    expect(asked.length).toBeGreaterThan(0);
    expect(asked.length).toBeLessThanOrEqual(total - before);
    const after = new Set([...list.pages, ...list.data, ...list.images].filter((entry) => ['cards', 'images', 'bank', 'nanny'].includes(entry.g)).map((entry) => entry.u));
    expect(asked.filter((url) => !after.has(url))).toEqual([]);
});
