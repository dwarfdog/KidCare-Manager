const { test, expect } = require('@playwright/test');
const path = require('node:path');
const { pathToFileURL } = require('node:url');
const cases = require('../Fixtures/count_phrases.json');

// Nombre d'unites d'un paquet a la suite de son prix: assets/lib/count-phrase.js ecrit les textes de
// tests/Fixtures/count_phrases.json, comme CourseUnits::phrase() (tests/Unit/Course/CourseCatalogueModelTest.php).
test('le navigateur ecrit le nombre d\'unites d\'un paquet comme le serveur', async () => {
    const { countPhrase } = await import(pathToFileURL(path.join(__dirname, '..', '..', 'assets', 'lib', 'count-phrase.js')).href);
    expect(cases.map((one) => countPhrase(one.count, one.label))).toEqual(cases.map((one) => one.text));
    expect([countPhrase(1, 'œuf'), countPhrase(0.5, 'œuf'), countPhrase(NaN, 'œuf')]).toEqual(['', '', '']);
});

// Prix ramene a une unite: countedPrice() ecrit les textes de tests/Fixtures/counted_prices.json, comme
// CourseUnits::compare() puis CourseUnits::price() (tests/Unit/Course/CourseCatalogueModelTest.php).
test('le navigateur ecrit le prix d\'une unite comme le serveur', async () => {
    const prices = require('../Fixtures/counted_prices.json');
    const { countedPrice } = await import(pathToFileURL(path.join(__dirname, '..', '..', 'assets', 'lib', 'count-phrase.js')).href);
    expect(prices.map((one) => countedPrice(one.price, one.count ?? 1, one.label))).toEqual(prices.map((one) => one.text));
});

// Prix sous dix centimes: unitPriceText() ecrit les textes de tests/Fixtures/unit_prices.json, comme
// CourseUnits::unitPrice() et CourseUnits::price() (tests/Unit/Course/CourseUnitsTest.php).
test('le navigateur ecrit un petit prix comme le serveur', async () => {
    const prices = require('../Fixtures/unit_prices.json');
    const { unitPriceText } = await import(pathToFileURL(path.join(__dirname, '..', '..', 'assets', 'lib', 'money-text.js')).href);
    const { priceDecimals } = await import(pathToFileURL(path.join(__dirname, '..', '..', 'assets', 'lib', 'price_axis.js')).href);
    expect(prices.map((one) => unitPriceText(one.price, one.unit))).toEqual(prices.map((one) => one.text));
    expect(prices.map((one) => priceDecimals(one.price, one.label))).toEqual(prices.map((one) => one.text.split(',')[1].search(/\D/)));
});
