const { expect } = require('@playwright/test');

// Les ecrans de l'application, communs aux tests qui les parcourent tous (cibles, tailles d'ecran, texte agrandi).
// Un nouvel ecran s'ajoute ici.
const PAGES = [
    '/courses', '/courses/shopping-lists', '/courses/shopping-lists/new', '/courses/products', '/courses/products/detail',
    '/courses/products/classify', '/courses/products/new', '/courses/products/suggestions', '/courses/analytics', '/courses/receipts',
    '/courses/upload', '/courses/stores', '/courses/stores/new', '/courses/stores/nearby', '/courses/dashboard', '/courses/offers',
    '/courses/price-survey', '/courses/complete', '/courses/complete/prices', '/courses/complete/deposits', '/courses/labels',
    '/courses/conflicts', '/courses/journal', '/courses/categories', '/courses/categories/new', '/courses/import-profiles',
    '/courses/import-profiles/new', '/courses/settings', '/offline',
];
const SPACES = {
    'Accueil et compte': ['/', '/notifications', '/account', '/account/second-step/setup', '/archives', '/privacy-policy', '/terms-of-service', '/offline'],
    'Banque, comptes et opérations': [
        '/bank', '/bank/transactions?range=all', '/bank/transactions?list_status=planned', '/bank/transactions/new', '/bank/transfers/new',
        '/bank/transactions/categorize', '/bank/accounts', '/bank/accounts/new', '/bank/accounts/new?type=loan', '/bank/import',
        '/bank/balance-check', '/bank/sync', '/bank/categories', '/bank/category-rules', '/bank/alerts',
    ],
    'Banque, suivi': [
        '/bank/recurring', '/bank/anticipated-charges', '/bank/calendar', '/bank/forecast', '/bank/loans', '/bank/loans/capacity',
        '/bank/loans/terms', '/bank/analytics', '/bank/analytics?view=categories', '/bank/analytics?view=flows', '/bank/report',
        '/bank/budget-split', '/bank/budgets', '/bank/goals', '/bank/savings/convert', '/bank/net-worth', '/bank/household',
    ],
    'Nounou': ['/care/planning', '/monthly-payment', '/nanny', '/nanny?liste=1', '/nanny/new', '/care-template', '/care-template?tab=vignettes', '/care-template/new', '/reports/kidcare'],
};

// Ecrans d'un element: [page qui porte le lien, forme du lien, suite de l'adresse].
const LINKED = [
    ['/courses/receipts', /^\/courses\/receipts\/\w{26}$/, ''],
    ['/courses/receipts', /^\/courses\/receipts\/\w{26}$/, '/edit'],
    ['/courses/stores', /^\/courses\/stores\/\w{26}$/, ''],
    ['/courses/stores', /^\/courses\/stores\/\w{26}\/edit$/, ''],
    ['/courses/categories', /^\/courses\/categories\/\w{26}\/edit$/, ''],
    ['/courses/products/detail', /^\/courses\/products\/\w{26}\/edit/, ''],
    ['/courses/products/detail', /^\/courses\/products\/\w{26}\/edit/, '/../barcode'],
    ['/courses/products/detail', /^\/courses\/card\/\w+$/, ''],
];

const linked = async (page, [from, form, suffix]) => {
    await page.goto(from);
    const links = await page.locator('main a[href]').evaluateAll((all) => all.map((one) => one.getAttribute('href')));
    const link = links.find((one) => form.test(one));
    expect(link, 'aucun lien ' + form + ' dans ' + from).toBeTruthy();
    return suffix.startsWith('/..') ? link.replace(/\/\w+(\?.*)?$/, suffix.slice(3)) : link + suffix;
};

module.exports = { PAGES, SPACES, LINKED, linked };
