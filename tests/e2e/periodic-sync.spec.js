const { test, expect } = require('@playwright/test');

// Relecture application fermee (public/sw.js, « periodicsync »). Chrome ne la declenche jamais seul pendant un
// essai: elle est declenchee ici par le protocole de ses outils de developpement. Ce que ce test ne joue pas: la
// permission accordee a l'application installee, l'inscription, et le moment choisi par un vrai telephone.
const TAG = 'maisonnee-actualisation';

// Le Chromium complet: la version allegee sans ecran n'a pas l'inscription periodique (« UnknownError »).
test.use({ channel: 'chromium' });

const ask = (page, type) => page.evaluate((kind) => new Promise((resolve) => {
    const channel = new MessageChannel();
    channel.port1.onmessage = (event) => resolve(event.data);
    navigator.serviceWorker.controller.postMessage({ type: kind }, [channel.port2]);
    setTimeout(() => resolve(null), 15000);
}), type);

const keptPages = (page) => page.evaluate(async () => (await (await caches.open('maisonnee-pages-v2')).keys()).length);

// Comme apres une nuit: plus de copies, plus de trace de la derniere lecture.
const forget = (page) => page.evaluate(async () => {
    await caches.delete('maisonnee-pages-v2');
    const state = await caches.open('maisonnee-etat-v2');
    await state.delete('/__etat/rechauffage');
    await state.delete('/__etat/periodique');
});

const registered = (page) => page.evaluate(async () => {
    const registration = await navigator.serviceWorker.getRegistration();
    return registration && registration.periodicSync ? registration.periodicSync.getTags() : [];
});

test('inscription quand la permission est la, retrait a la deconnexion, et l\'ecran « Hors ligne » le dit', async ({ page, context, browser }) => {
    await page.goto('/login');
    await page.getByLabel('Identifiant').fill('e2e-parent');
    await page.getByLabel('Mot de passe').fill('e2e-password');
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await page.goto('/offline');
    const line = page.locator('[data-offline-page-target="periodic"]');
    await expect(line).toContainText('non active sur cet appareil', { timeout: 20_000 });
    expect(await registered(page)).toEqual([]);

    // La permission que Chrome accorde a l'application installee.
    const devtools = await browser.newBrowserCDPSession();
    const { targetInfo } = await (await context.newCDPSession(page)).send('Target.getTargetInfo');
    await devtools.send('Browser.grantPermissions', { permissions: ['periodicBackgroundSync'], origin: new URL(page.url()).origin, browserContextId: targetInfo.browserContextId });
    await page.reload();
    await expect.poll(() => registered(page), { timeout: 30_000 }).toEqual([TAG]);
    await page.reload();
    await expect(line).toContainText('fermée : active sur cet appareil', { timeout: 20_000 });
    await expect(line).toContainText('sans la case « Se souvenir de moi sur cet appareil »');

    await page.locator('a[href*="/logout"]').first().evaluate((element) => element.click());
    await expect(page.getByRole('link', { name: 'Se connecter' }).or(page.getByRole('button', { name: 'Se connecter' })).first()).toBeVisible();
    expect(await registered(page)).toEqual([]);
});

test('relecture application fermee: les pages sont relues, et rien n\'est remplace sans session', async ({ page, context }) => {
    test.setTimeout(300_000);
    await page.goto('/login');
    await page.getByLabel('Identifiant').fill('e2e-parent');
    await page.getByLabel('Mot de passe').fill('e2e-password');
    await page.getByLabel('Se souvenir de moi sur cet appareil').check();

    const devtools = await context.newCDPSession(page);
    let registrationId = null;
    devtools.on('ServiceWorker.workerRegistrationUpdated', ({ registrations }) => {
        registrations.filter((one) => !one.isDeleted).forEach((one) => { registrationId = one.registrationId; });
    });
    await devtools.send('ServiceWorker.enable');

    await page.getByRole('button', { name: 'Se connecter' }).click();
    await page.evaluate(async () => { await navigator.serviceWorker.ready; });
    await page.waitForFunction(() => navigator.serviceWorker.controller !== null);
    const finished = async () => {
        const answer = await ask(page, 'etat');
        return Boolean(answer && answer.status && answer.status.last && !answer.status.run);
    };
    await expect.poll(finished, { timeout: 100_000, intervals: [1000] }).toBe(true);
    await expect.poll(() => registrationId).not.toBeNull();
    const dispatch = () => devtools.send('ServiceWorker.dispatchPeriodicSyncEvent', { origin: new URL(page.url()).origin, registrationId, tag: TAG });

    // Session perdue (seul reste « se souvenir de moi »): la relecture reprend.
    await forget(page);
    await context.clearCookies({ name: /^(?!REMEMBERME)/ });
    await dispatch();
    await expect.poll(async () => Boolean((await ask(page, 'etat')).periodic), { timeout: 150_000, intervals: [1000] }).toBe(true);
    expect((await ask(page, 'etat')).periodic.error).toBeNull();
    expect(await keptPages(page)).toBeGreaterThan(20);

    // Plus aucune session: une seule reponse 401, aucune copie ecrite ni remplacee.
    const before = await page.evaluate(async () => (await (await caches.open('maisonnee-pages-v2')).match('/courses')).headers.get('X-Garde-Le'));
    await page.evaluate(async () => {
        const state = await caches.open('maisonnee-etat-v2');
        await state.delete('/__etat/rechauffage');
        await state.delete('/__etat/periodique');
    });
    await context.clearCookies();
    await dispatch();
    await expect.poll(async () => ((await ask(page, 'etat')).periodic || {}).error, { timeout: 30_000 }).toBe('session');
    expect(await page.evaluate(async () => (await (await caches.open('maisonnee-pages-v2')).match('/courses')).headers.get('X-Garde-Le'))).toBe(before);
});
