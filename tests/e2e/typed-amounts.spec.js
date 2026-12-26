const { test, expect } = require('@playwright/test');
const { spawnSync } = require('node:child_process');
const path = require('node:path');
const { pathToFileURL } = require('node:url');
const { signIn } = require('./support/typing');
const cells = require('../Fixtures/amounts.json');

// Montants tapes ou colles: assets/lib/money-text.js lit la table de tests/Fixtures/amounts.json comme le serveur
// (tests/Unit/FrenchNumberTest.php), et le navigateur ne change rien a ce qui part.
const root = path.resolve(__dirname, '../..');
const php = (args) => {
    const result = spawnSync(process.env.PHP_BINARY || 'php', args, { cwd: root, env: process.env, encoding: 'utf8' });
    if (result.status !== 0) throw new Error(result.stdout + result.stderr);
};

test('les scripts de page lisent un montant comme le serveur', async () => {
    const { numberText } = await import(pathToFileURL(path.join(root, 'assets', 'lib', 'money-text.js')).href);
    const wrong = [];
    for (const { typed, read, percent } of cells) {
        for (const [asPercent, expected] of [[false, read], [true, percent ?? read]]) {
            const text = numberText(typed, asPercent);
            const seen = text === '' ? null : parseFloat(text);
            if (seen !== expected || (text !== '' && Number(text) !== seen)) wrong.push([typed, asPercent, text, expected]);
        }
    }
    expect(cells.length).toBeGreaterThan(60);
    expect(wrong).toEqual([]);
});

test('un montant de trois décimales s\'arrondit dans la page comme au serveur', async () => {
    const { decimalText, roundTo } = await import(pathToFileURL(path.join(root, 'assets', 'lib', 'money-text.js')).href);
    const result = spawnSync(process.env.PHP_BINARY || 'php', ['-r', 'for ($i = -20000; $i < 20000; ++$i) { $all[] = round($i / 1000, 2) + 0.0; } echo json_encode($all);'], { encoding: 'utf8' });
    const server = JSON.parse(result.stdout);
    expect(server.map((one, index) => [(index - 20000) / 1000, one]).filter(([value, one]) => roundTo(value) + 0 !== one + 0)).toEqual([]);
    expect([decimalText(1.005), decimalText(8.575)]).toEqual(['1,01', '8,58']);
});

/** Colle un texte dans un champ, comme depuis un relevé. */
async function paste(field, text) {
    await field.focus();
    await field.evaluate((element) => { if (element.select) element.select(); });
    await field.page().evaluate((value) => document.execCommand('insertText', false, value), text);
}

test('un montant collé arrive au serveur tel quel', async ({ page }) => {
    php(['tests/Fixtures/prepare_spaces_e2e.php']);
    await signIn(page, 'e2e-espaces');
    for (const [name, typed, shown] of [['Un', '1.234,56 €', '1 234,56'], ['Deux', '12€95', '12,95']]) {
        await page.goto('/bank/net-worth');
        const form = page.locator('form:has(input[name="name"]:not([type="hidden"]))');
        await form.locator('[name="name"]').fill(name);
        await paste(form.locator('[name="value"]'), typed);
        await expect(form.locator('[name="value"]')).toHaveValue(typed);
        await form.getByRole('button', { name: 'Enregistrer' }).click();
        await expect(page.locator('main')).toContainText(new RegExp(name + '[\\s\\S]*' + shown.replace(' ', '\\s')));
    }
});

test('« Prix à vérifier » : un contenu illisible est nommé et reste dans sa case', async ({ page }) => {
    php(['tests/Fixtures/prepare_catalogue_e2e.php']);
    php(['bin/console', 'dbal:run-sql', "UPDATE course_product SET package_quantity = 15 WHERE package_quantity = 150 AND content_unit = 'g'", '--env=test']);
    php(['bin/console', 'dbal:run-sql', 'UPDATE course_product SET price_checked_at = NULL', '--env=test']);
    await signIn(page, 'e2e-catalogue');
    await page.goto('/courses/complete/prices');
    const each = page.locator('li[data-row-key]').filter({ hasText: 'MIMO RAP 150' }).locator('input[name$="[unitQuantity]"]');
    await each.fill('150 g');
    await page.getByRole('button', { name: 'Enregistrer les contenus corrigés' }).click();
    await expect(page.locator('body')).toContainText('1 ligne n\'a pas été enregistrée');
    await expect(each).toHaveValue('150 g');
});
