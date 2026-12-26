import { cents } from './plan';
import { QUANTITY, de } from './shared';

// « Mes courses », ce qui se dit du prix d'une ligne: le prix de l'article tel que vendu, le meme ramene a l'unite
// de mesure, l'article concerne, le calcul du total et les remarques (ancien, promotion, contenu inconnu...).
// Les memes textes servent a la preparation, au mode « En magasin » et a la feuille imprimee.
// Une partie du composant Alpine « courseShop » (assets/alpine/course_shop.js): « this » est le composant entier.

const FAMILIES = { kg: ['mass', 1000], g: ['mass', 1], l: ['volume', 1000], ml: ['volume', 1] };

// Meme regle que CourseUnits::convert: null quand les deux unites ne se comparent pas.
const convert = (quantity, from, to) => {
    if (from === to) return quantity;
    const source = FAMILIES[from];
    const target = FAMILIES[to];
    return source && target && source[0] === target[0] ? quantity * source[1] / target[1] : null;
};

// La sorte d'unite d'une ligne, comme les cles de « byUnit » (CourseShoppingListOptimizer::pricesOf()).
const kindOf = (unit) => (FAMILIES[unit] ? FAMILIES[unit][0] : 'piece');

// Le prix d'un magasin pour l'unite de la ligne quand ce n'est pas celui de l'unite chiffree par le serveur: le prix
// ancien d'ici, ou le prix recent d'un magasin de la meme enseigne, selon ce qui chiffre la quantite.
const otherChoice = (line, store) => ((line.byUnit || {})[store] || {})[kindOf(line.unit)] || null;

// Paquets entiers a acheter pour la quantite de la ligne (300 g en paquets de 200 g: 2), ou null quand la ligne ne se
// compte pas en paquets. Six decimales: 0,3 kg en paquets de 100 g font 3 paquets, pas 4.
const packs = (line, price) => {
    if (line.unit === 'piece' || price.priceUnit !== 'piece' || !price.content || !(price.content.quantity > 0)) return null;
    const wanted = convert(line.qty, line.unit, price.content.unit);
    return wanted === null ? null : Math.max(1, Math.ceil(Number((wanted / price.content.quantity).toFixed(6))));
};

export default {
    de,

    // Total d'une ligne a un prix donne. Celui du serveur tant que la quantite n'a pas change; sans reseau, le meme
    // calcul que CourseShoppingListOptimizer::cost(). Null: la quantite ne se chiffre pas a ce prix.
    lineTotal(line, price) {
        if (line.pricedQty === undefined || (line.qty === line.pricedQty && line.unit === line.pricedUnit)) return price.total;
        if (price.unitPrice === undefined) return price.total;
        const direct = convert(line.qty, line.unit, price.priceUnit);
        const count = direct !== null ? direct : packs(line, price);
        return count === null ? null : cents(price.unitPrice * count);
    },

    // Le prix qui chiffre la ligne dans un magasin, ou null. Un article choisi sans reseau n'a pas encore ses prix.
    priceAt(line, store) {
        const row = store ? otherChoice(line, store) || (line.prices || {})[store] || (line.uncosted || {})[store] : null;
        if (!row || row.old || (line.article && row.articleId && row.articleId !== line.article)) return null;
        const total = this.lineTotal(line, row);
        return total === null ? null : { store, ...row, total };
    },

    // Un prix connu mais jamais compte: il ne chiffre pas la quantite voulue, ou il est ancien.
    uncountedAt(line, store) {
        const row = store ? otherChoice(line, store) || (line.uncosted || {})[store] || (line.prices || {})[store] || (line.olds || {})[store] : null;
        if (!row || (line.article && row.articleId && row.articleId !== line.article) || this.priceAt(line, store)) return null;
        return { store, ...row, total: null, reason: row.old && this.lineTotal(line, row) !== null ? null : this.uncostedReason(line, row) };
    },

    // Un prix ancien qui chiffrerait la quantite voulue (CourseShoppingListOptimizer::pricesOf(), « olds »): a verifier,
    // jamais compte. Null: aucun.
    oldAt(line, store) {
        const row = this.uncountedAt(line, store);
        return row && row.old && row.reason === null ? row : null;
    },

    // Pourquoi la quantite ne se chiffre pas. L'unite changee sans reseau: la raison du serveur ne vaut plus.
    uncostedReason(line, price) {
        if (price.reason && (line.pricedUnit === undefined || line.unit === line.pricedUnit)) return price.reason;
        if (price.weighed) return 'Quantité en pièces, article vendu au ' + (['l', 'ml'].includes(price.priceUnit) ? 'volume' : 'poids') + ' : ligne non chiffrée';
        return price.content ? 'Quantité et contenu de l\'article dans deux unités différentes : ligne non chiffrée' : 'Contenu de l\'article à compléter : ligne non chiffrée pour cette quantité';
    },

    // Le prix non compte a montrer quand la lecture en cours n'en a pas d'autre: d'abord dans un de ses magasins.
    fallbackOf(line) {
        const elsewhere = this.route ? [...Object.keys(line.uncosted || {}), ...Object.keys(line.prices || {}), ...Object.keys(line.olds || {})] : [];
        for (const store of [...this.readingStores, ...elsewhere]) {
            const price = this.uncountedAt(line, store);
            if (price) return price;
        }
        return null;
    },

    // Tout ce qu'une ligne montre de son prix. `store`: le magasin du bloc (mode « En magasin », impression);
    // absent ou vide: la lecture en cours. `counted` faux: le prix montre n'entre dans aucun total.
    lineView(line, store) {
        const counted = store ? this.priceAt(line, store) : this.priceOf(line);
        const price = counted || (store ? null : this.fallbackOf(line));
        return price ? this.priceView(line, price, Boolean(counted)) : { price: null, counted: false, article: '', sold: '', measure: '', calc: '', notes: [], total: null, detail: line.detail || '', none: this.noPriceText(line) };
    },

    priceView(line, price, counted) {
        const article = price.article || '';
        // Un prix lu sur une copie ancienne de la liste (sans reseau) n'a pas encore « unitText ».
        const measure = price.unitText === undefined ? price.text : price.unitText || '';
        const deposit = this.depositText(line, price);
        return {
            price,
            deposit,
            // Prix d'un autre magasin de la meme enseigne: dit aussi sur la ligne courte.
            borrowed: price.borrowed ? 'prix vu chez ' + price.borrowed : '',
            counted,
            store: this.storeName(price.store),
            article: article === '' ? '' : this.articleKind(line, price) + article,
            // Vendu au poids: le prix de l'article est son prix au kilo, il n'est ecrit qu'une fois.
            sold: price.weighed ? '' : price.sold + ' l\'article',
            measure,
            weighed: price.weighed ? (['l', 'ml'].includes(price.priceUnit) ? 'vendu au volume' : 'vendu au poids') : '',
            calc: counted ? this.calcText(line, price, measure) : '',
            // Combien de paquets sont comptes, et pourquoi: avant les autres remarques.
            notes: [...(counted ? this.packNotes(line, price) : []), ...this.priceNotes(price), ...(deposit ? [{ warn: false, text: deposit + (counted ? ', hors du total' : '') }] : [])],
            total: counted ? price.total : null,
            detail: article === '' ? line.detail || '' : '',
            none: '',
        };
    },

    // Lignes courtes: l'article et son contenu, sans dire s'il est choisi ou le moins cher (dit ligne ouverte, et dans
    // la fiche).
    articleText(view) {
        return (view.price && view.price.article) || view.detail || '';
    },

    // Ce qui empeche de compter une ligne, ou de comparer son prix: jamais cache derriere un geste.
    lineAlert(view) {
        return view.none || view.notes.filter((note) => note.warn).map((note) => note.text).join(' · ');
    },

    // En magasin, ce que la ligne courte ne dit pas: montre en tete de la fiche du produit, meme sans reseau
    // (attribut data-card-line, lu par assets/controllers/course_card_controller.js).
    lineFacts(line, store) {
        const view = this.lineView(line, store);
        const price = view.price;
        const rows = [];
        const add = (text, warn) => { if (text) rows.push({ text, warn: Boolean(warn) }); };
        add(view.article || view.detail);
        if (price) {
            add([view.sold, view.measure, view.weighed].filter(Boolean).join(' · '));
            if (view.counted) add('Total de la ligne : ' + (view.calc ? view.calc + ' = ' : '') + this.money(view.total));
            // Les autres sources (rayon, web, releve public, prix ancien) sont deja dites par les remarques.
            if (price.src === 'ticket' && !price.old && price.date) add('Prix du ticket du ' + price.date);
            if (price.src === 'offer' && !price.promo && price.date) add('Offre relevée le ' + price.date);
        }
        view.notes.forEach((note) => add(note.text, note.warn));
        add(view.none, true);
        return JSON.stringify({ title: 'Dans votre liste : ' + line.qtyText + (line.unit === 'piece' ? ' × ' + line.name : ' ' + de(line.name)), store: view.store || '', rows });
    },

    // « + 1,50 € de consigne »: la consigne des paquets de la ligne, a part. Aucun total ne la compte.
    depositText(line, price) {
        if (!price.deposit || price.weighed) return '';
        const count = line.unit === 'piece' ? line.qty : packs(line, price);
        return count === null ? '' : '+ ' + this.money(cents(price.deposit * count)) + ' de consigne';
    },

    articleKind(line, price) {
        if (!line.key || line.key[0] !== 'g') return '';
        if (line.article) return 'Article choisi : ';
        // « Le moins cher » se dit a partir de deux articles aux prix comparables dans ce magasin.
        return price.cheapest ? 'Article le moins cher : ' : 'Article connu : ';
    },

    // « 2 × 2,10 € »: d'ou vient le total de la ligne. Rien quand il est egal au prix de l'article.
    calcText(line, price, measure) {
        if (price.weighed) return line.qtyText + ' × ' + measure;
        const count = packs(line, price);
        if (count !== null) return count + ' × ' + price.sold;
        return line.qty === 1 ? '' : line.qtyText + ' × ' + price.sold;
    },

    // « 2 paquets de 200 g comptés pour 300 g : vendu en paquets entiers, soit 400 g ». Rien pour une quantite en
    // pieces, ni pour un article vendu au poids (compte en proportion).
    packNotes(line, price) {
        const count = packs(line, price);
        if (count === null) return [];
        const bought = count * price.content.quantity;
        const plural = count > 1 ? 's' : '';
        const exact = Math.abs(convert(line.qty, line.unit, price.content.unit) - bought) < 0.000001 * bought;
        return [{ warn: false, text: count + ' paquet' + plural + ' de ' + (price.size || QUANTITY.format(price.content.quantity) + ' ' + price.content.unit) + ' compté' + plural + ' pour ' + line.qtyText
            + (exact ? '' : ' : vendu en paquets entiers' + (count > 1 ? ', soit ' + this.weightText(bought, price.content.unit) : '')) }];
    },

    // « 400 g », « 1,2 kg »: au kilo ou au litre a partir de mille.
    weightText(quantity, unit) {
        const large = { g: 'kg', ml: 'l' }[unit];
        return large && quantity >= 1000 ? QUANTITY.format(quantity / 1000) + ' ' + large : QUANTITY.format(quantity) + ' ' + unit;
    },

    priceNotes(price) {
        const notes = [];
        const add = (text, warn) => notes.push({ text, warn: Boolean(warn) });
        if (price.old) add('Prix ancien (' + price.date + '), à vérifier : non compté', true);
        if (price.reason) add(price.reason, true);
        if (price.promo) add(price.promo);
        if (price.unitNote) add(price.unitNote, true);
        if (price.src === 'web') add('Prix trouvé sur le web le ' + price.date + ', compté ce jour-là seulement');
        if (price.src === 'shelf') add('Prix vu en rayon le ' + price.date);
        if (price.src === 'public') add('Relevé public du ' + price.date);
        if (price.borrowed) add('Prix vu chez ' + price.borrowed + ' (même enseigne)');
        return notes;
    },

    // Les autres magasins ou un prix est connu, le total le plus bas d'abord, puis les prix non comptes.
    otherPrices(line) {
        const shown = this.priceOf(line) || this.fallbackOf(line);
        return this.stores.filter((store) => !shown || store.id !== shown.store).map((store) => {
            const counted = this.priceAt(line, store.id);
            const price = counted || this.uncountedAt(line, store.id);
            return price ? this.priceView(line, price, Boolean(counted)) : null;
        }).filter(Boolean).sort((a, b) => (a.counted === b.counted ? (a.total || 0) - (b.total || 0) : (a.counted ? -1 : 1)));
    },
};
