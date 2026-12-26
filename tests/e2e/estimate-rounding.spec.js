const { test, expect } = require('@playwright/test');
const path = require('node:path');
const { pathToFileURL } = require('node:url');
const pairs = require('../Fixtures/estimate_cents.json');

// Montants estimes d'une liste de courses, au centime: le calcul de l'appareil (assets/alpine/shop/plan.js) donne les
// totaux de tests/Fixtures/estimate_cents.json, comme celui du serveur
// (tests/Unit/Course/CourseEstimateRoundingTest.php).
test('le calcul de l\'appareil donne les memes centimes que le serveur pour chaque prix et chaque quantite', async () => {
    const { cents } = await import(pathToFileURL(path.join(__dirname, '..', '..', 'assets', 'alpine', 'shop', 'plan.js')).href);
    const wrong = [];
    let count = 0;
    pairs.prices.forEach((price, row) => pairs.quantities.forEach((quantity, column) => {
        count += 1;
        if (cents(price * quantity) !== pairs.cents[row][column] / 100) wrong.push([price, quantity, cents(price * quantity), pairs.cents[row][column] / 100]);
    }));
    expect(count).toBeGreaterThan(22000);
    expect(wrong).toEqual([]);
    expect(cents(1.9 * 0.35)).toBe(0.67);
});
