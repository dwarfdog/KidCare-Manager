const { expect } = require('@playwright/test');

// Frappe surveillee, touche par touche, dans un champ de recherche: apres chaque touche le champ doit toujours avoir
// le focus, etre le meme element, montrer tout ce qui a ete tape, garder son curseur a la fin et rester a l'ecran.
async function typeWatched(page, field, text, { delay = 0, settle = 0 } = {}) {
    await field.click();
    await field.evaluate((element) => { window.watchedField = element; });
    const start = await field.inputValue();
    for (let index = 0; index < text.length; index += 1) {
        await page.keyboard.type(text[index]);
        if (delay) await page.waitForTimeout(delay);
        await check(page, start + text.slice(0, index + 1));
    }
    if (settle) {
        await page.waitForTimeout(settle);
        await check(page, start + text);
    }
}

async function check(page, expected) {
    const seen = await page.evaluate(() => {
        const field = window.watchedField;
        if (!field) return { reloaded: true };
        const box = field.getBoundingClientRect();
        return {
            reloaded: false,
            active: document.activeElement === field ? 'field' : (document.activeElement ? document.activeElement.outerHTML.slice(0, 120) : 'none'),
            attached: field.isConnected,
            value: field.value,
            caret: field.selectionStart,
            onScreen: box.height > 0 && box.bottom > 0 && box.top < window.innerHeight,
        };
    });
    expect(seen).toEqual({ reloaded: false, active: 'field', attached: true, value: expected, caret: expected.length, onScreen: true });
}

async function signIn(page, username) {
    await page.goto('/login');
    await page.getByLabel('Identifiant').fill(username);
    await page.getByLabel('Mot de passe').fill('e2e-password');
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await expect(page).toHaveURL('/');
}

module.exports = { typeWatched, check, signIn };
