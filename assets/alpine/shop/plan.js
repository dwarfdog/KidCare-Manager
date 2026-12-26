// « Mes courses », les parcours recalcules sur l'appareil quand des gestes attendent le reseau: memes regles et memes
// formes que CourseShoppingListOptimizer::plan() (parcours en un, deux ou trois magasins, tout dans un magasin,
// parcours conseille). Les regles des deux calculs doivent rester identiques: tests/e2e/shop-list.spec.js compare les
// deux.
const MAX_ROUTE_STORES = 3;

// Montant estime, au centime: un demi-centime compte pour un centime entier (0,665 donne 0,67), les restes de calcul en
// virgule flottante mis a part. Meme calcul que CourseUnits::cents(): l'appareil et le serveur donnent le meme montant.
export const cents = (value) => Math.round(Number((value * 100).toPrecision(12))) / 100;

function* subsets(values, size, from = 0) {
    if (size === 0) {
        yield [];
        return;
    }
    for (let index = from; index <= values.length - size; index += 1) {
        for (const rest of subsets(values, size - 1, index + 1)) yield [values[index], ...rest];
    }
}

const compare = (a, b) => {
    for (let index = 0; index < a.length; index += 1) {
        if (a[index] !== b[index]) return a[index] - b[index];
    }
    return 0;
};

// Un parcours dans les magasins donnes, ou null s'il ne couvre pas le panier ou si un magasin n'y sert a rien.
function routeIn(lines, stores, basket, byId) {
    const rows = new Map();
    const assign = {};
    const missing = [];
    const elsewhere = [];
    const used = new Set();
    let same = 0;
    let extraTotal = 0;
    let extra = 0;
    for (const line of lines) {
        let chosen = null;
        for (const id of stores) {
            if (line.totals.has(id) && (chosen === null || line.totals.get(id) < line.totals.get(chosen))) chosen = id;
        }
        if (chosen === null) {
            if (basket.has(line.id)) return null;
            missing.push(line.name);
            if (line.best) elsewhere.push({ name: line.name, store: byId.get(line.best).name });
            continue;
        }
        const total = line.totals.get(chosen);
        if (basket.has(line.id)) {
            same += total;
            used.add(chosen);
        } else {
            extraTotal += total;
            extra += 1;
        }
        assign[line.id] = chosen;
        if (!rows.has(chosen)) rows.set(chosen, { ...byId.get(chosen), total: 0, items: [] });
        const row = rows.get(chosen);
        row.items.push(line.id);
        row.total = cents(row.total + total);
    }
    if (used.size < stores.length) return null;
    return {
        count: stores.length, stores: [...rows.values()].sort((a, b) => b.total - a.total), assign,
        total: cents(same + extraTotal), same: cents(same), extra, extraTotal: cents(extraTotal), missing, elsewhere, gain: null, saving: null,
    };
}

function routesOf(lines, single, byId) {
    if (single.length === 0) return [];
    const order = single.map((row) => row.id);
    const basket = new Set(lines.filter((line) => line.totals.has(order[0])).map((line) => line.id));
    const routes = [routeIn(lines, [order[0]], basket, byId)];
    for (let count = 2; count <= Math.min(MAX_ROUTE_STORES, order.length); count += 1) {
        let best = null;
        for (const stores of subsets(order, count)) {
            const route = routeIn(lines, stores, basket, byId);
            if (route && (best === null || compare([route.same, -route.extra], [best.same, -best.extra]) < 0)) best = route;
        }
        const gain = best ? cents(routes[count - 2].same - best.same) : 0;
        if (!best || gain < 0.01) break;
        routes.push({ ...best, gain, saving: cents(routes[0].same - best.same) });
    }
    return routes;
}

/**
 * @param lines  [{ id, name, best, totals: Map(magasin => total), olds: Set(magasin), borrowed: Set(magasin) }]
 * @param stores [{ id, name, chain }] magasins d'habitude
 */
export function localPlan(lines, stores, maxStores, minGain) {
    const byId = new Map(stores.map((store) => [store.id, store]));
    const seen = new Set();
    const single = stores.map((store) => {
        const row = { ...store, total: 0, covered: 0, missing: [], elsewhere: [], old: 0, borrowed: 0 };
        for (const line of lines) {
            if (line.totals.has(store.id)) {
                row.total += line.totals.get(store.id);
                row.covered += 1;
                row.borrowed += line.borrowed.has(store.id) ? 1 : 0;
            } else {
                row.missing.push(line.name);
                row.old += line.olds.has(store.id) ? 1 : 0;
                if (line.best) row.elsewhere.push({ name: line.name, store: byId.get(line.best).name });
            }
        }
        row.total = cents(row.total);
        return row;
    }).filter((row) => row.covered > 0)
        .sort((a, b) => compare([b.covered, a.total, a.borrowed], [a.covered, b.total, b.borrowed]))
        // Deux magasins de la meme enseigne au meme total (l'un reprend les prix de l'autre) ne font qu'une ligne.
        .filter((row) => {
            const key = row.chain + '|' + row.covered + '|' + row.total.toFixed(2);
            if (seen.has(key) && row.borrowed > 0) return false;
            seen.add(key);
            return true;
        });
    const routes = routesOf(lines, single, byId);
    let advised = routes.length ? 1 : 0;
    while (advised > 0 && advised < Math.min(maxStores, routes.length) && routes[advised].gain >= minGain) advised += 1;
    return { single, routes, advised };
}
