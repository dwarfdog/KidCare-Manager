import { localPlan } from './plan';
import { EUROS } from '../../lib/money-text';

// « Mes courses », les lectures de la liste: un parcours en un, deux ou trois magasins, ou tout dans un magasin
// choisi; prix de chaque ligne, totaux, articles sans prix, rangement par rayon.
// Une partie du composant Alpine « courseShop » (assets/alpine/course_shop.js): « this » est le composant entier.
export default {
    // Parcours et totaux par magasin recalcules sur l'appareil tant que des gestes attendent le reseau; null: ceux du
    // serveur.
    offlinePlan: null,

    // Les parcours a montrer: « routes », « single », « advised » du serveur, ou les memes recalcules ici. Sans liste: aucun.
    get plan() {
        return this.offlinePlan || this.state || { routes: [], single: [], advised: 1 };
    },

    // Ce dont les parcours dependent quand des gestes attendent (coches exclues: elles ne changent aucun prix).
    get planKey() {
        return this.state && (this.pendingCount > 0 || this.state.repriced)
            ? [this.version, ...this.listItems.map((line) => [line.id, line.key, line.qty, line.unit, line.article].join(' '))].join('|') : '';
    },

    refreshPlan() {
        // « repriced »: prix du web d'un autre jour, ou offres finies, retires de la copie (prices.js), les parcours du
        // serveur ne valent plus.
        if (!this.state || (this.pendingCount === 0 && !this.state.repriced)) {
            this.offlinePlan = null;
            return;
        }
        // L'ordre du serveur d'abord: il departage deux magasins a egalite.
        const rank = this.state.single.map((row) => row.id);
        const place = (store) => (rank.includes(store.id) ? rank.indexOf(store.id) : rank.length);
        const stores = this.stores.map(({ id, name, chain }) => ({ id, name, chain })).sort((a, b) => place(a) - place(b));
        const lines = this.listItems.map((line) => {
            const priced = stores.map((store) => this.priceAt(line, store.id)).filter(Boolean);
            return {
                id: line.id, name: line.name, best: this.bestOf(line),
                totals: new Map(priced.map((price) => [price.store, price.total])),
                borrowed: new Set(priced.filter((price) => price.borrowed).map((price) => price.store)),
                olds: new Set(stores.filter((store) => this.oldAt(line, store.id)).map((store) => store.id)),
            };
        });
        this.offlinePlan = localPlan(lines, stores, this.state.maxStores, this.state.minGain);
    },

    // Le magasin le moins cher pour une ligne, parmi tous ceux qui la chiffrent.
    bestOf(line) {
        let best = null;
        for (const store of new Set([line.prices, line.uncosted, line.byUnit].flatMap((rows) => Object.keys(rows || {})))) {
            const price = this.priceAt(line, store);
            if (price && this.storeName(store) !== '' && (best === null || price.total < best.total)) best = price;
        }
        return best ? best.store : null;
    },

    // Le parcours conseille (reglages: magasins au plus, gain minimal d'un magasin de plus).
    advisedReading() {
        return 'r' + Math.max(1, this.state ? this.plan.advised : 1);
    },

    isRoute(reading) {
        return /^r[1-3]$/.test(reading);
    },

    fixReading() {
        this.dropPastPrices();
        this.refreshPlan();
        if (!this.state) return;
        const known = this.isRoute(this.reading)
            ? Boolean(this.plan.routes[Number(this.reading[1]) - 1])
            : this.plan.single.some((row) => row.id === this.reading);
        if (!known) {
            this.reading = this.advisedReading();
        }
    },

    // Le parcours affiche, ou null quand la lecture est « tout dans un magasin choisi » (ou que rien n'est chiffre).
    get route() {
        return this.state && this.isRoute(this.reading) ? this.plan.routes[Number(this.reading[1]) - 1] || null : null;
    },

    // Les trois positions du curseur; une position sans parcours ne fait rien gagner.
    get routeChoices() {
        return [1, 2, 3].map((count) => ({ count, id: 'r' + count, route: this.state ? this.plan.routes[count - 1] || null : null }));
    },

    // « Nombre de magasins » au clavier: fleches, Debut et Fin choisissent; un choix sans parcours est passe.
    moveRoute(event) {
        const open = this.routeChoices.filter((choice) => choice.route);
        const step = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[event.key];
        const here = Math.max(0, open.findIndex((choice) => choice.id === this.reading));
        let to = null;
        if (event.key === 'Home') to = 0;
        else if (event.key === 'End') to = open.length - 1;
        else if (step) to = (here + step + open.length) % open.length;
        if (to === null || open.length === 0) return;
        event.preventDefault();
        this.reading = open[to].id;
        const buttons = event.currentTarget.querySelectorAll('[role="radio"]');
        this.$nextTick(() => buttons[this.routeChoices.findIndex((choice) => choice.id === this.reading)]?.focus());
    },

    // Un seul bouton du groupe s'atteint par Tab: le choix courant, sinon le premier.
    routeStop(choice) {
        return choice.id === (this.routeChoices.some((one) => one.id === this.reading) ? this.reading : this.routeChoices[0].id) ? 0 : -1;
    },

    routeTitle(route) {
        return route.count === 1 ? 'Tout chez ' + route.stores[0].name : route.stores.map((row) => row.name).join(' + ');
    },

    // Sur le bouton d'un parcours: « 6,30 € de moins qu'en 2 magasins ». « à articles égaux » est dit quand il chiffre
    // plus d'articles que le precedent: l'ecart entre les deux totaux n'est alors pas ce gain.
    gainShort(route) {
        if (!route || route.count === 1) return '';
        const before = this.plan.routes[route.count - 2];
        return this.money(route.gain) + ' de moins qu\'en ' + (route.count - 1) + ' magasin' + (route.count > 2 ? 's' : '') + (before && before.extra !== route.extra ? ', à articles égaux' : '');
    },

    // « 0,20 € de moins qu'en 1 magasin, à articles égaux ».
    gainText(route) {
        if (!route || route.count === 1) return '';
        return this.money(route.gain) + ' de moins qu\'en ' + (route.count - 1) + ' magasin' + (route.count > 2 ? 's' : '') + ', à articles égaux'
            + (route.count > 2 ? ' (' + this.money(route.saving) + ' de moins qu\'en un seul)' : '');
    },

    // Pourquoi ce parcours est, ou n'est pas, celui que les reglages conseillent.
    adviceText(route) {
        if (!route || !this.state) return '';
        const rule = this.state.maxStores + ' magasin' + (this.state.maxStores > 1 ? 's' : '') + ' au plus, un magasin de plus à partir de ' + this.money(this.state.minGain) + ' de gain';
        if (route.count === this.plan.advised) return 'Parcours conseillé (' + rule + ').';
        if (route.count < this.plan.advised) return '';
        if (route.count > this.state.maxStores) return 'Au-delà de vos réglages (' + rule + ').';
        return 'Non conseillé : gain inférieur à ' + this.money(this.state.minGain) + ' (' + rule + ').';
    },

    // « Beurre (prix chez Lidl Exempleville), Bougies ».
    missingText(row) {
        const where = Object.fromEntries((row.elsewhere || []).map((one) => [one.name, one.store]));
        return row.missing.map((name) => (where[name] ? name + ' (prix chez ' + where[name] + ')' : name)).join(', ');
    },

    // Les autres magasins, pour tout y prendre: celui du parcours en un magasin est deja la premiere position du
    // curseur.
    get singles() {
        if (!this.state) return [];
        const base = this.plan.routes.length ? this.plan.routes[0].stores[0].id : null;
        return this.plan.single.filter((row) => row.id !== base);
    },

    get readingStore() {
        return this.route || !this.state ? null : this.plan.single.find((row) => row.id === this.reading) || null;
    },

    get readingTotal() {
        if (!this.state) return 0;
        // Somme des lignes montrees: egale au total du serveur, et juste aussi quand des gestes attendent le reseau.
        return this.listItems.reduce((sum, line) => sum + (this.priceOf(line)?.total || 0), 0);
    },

    get readingLabel() {
        if (this.route) return this.route.count === 1 ? 'Total chez ' + this.route.stores[0].name : 'Total en ' + this.route.count + ' magasins';
        return this.readingStore ? 'Total chez ' + this.readingStore.name : 'Total';
    },

    // Articles de la liste qui n'entrent pas dans le total affiche.
    get uncounted() {
        if (!this.state) return 0;
        return this.listItems.filter((line) => !this.priceOf(line)).length;
    },

    // « 3 articles non comptés : prix ancien », ou, quand les raisons different, un renvoi a chaque ligne, qui dit la
    // sienne.
    get uncountedText() {
        const lines = this.listItems.filter((line) => !this.priceOf(line));
        if (lines.length === 0) return '';
        const causes = new Set(lines.map((line) => this.uncountedCause(line)));
        const plural = lines.length > 1 ? 's' : '';
        return lines.length + ' article' + plural + ' non compté' + plural + (causes.size === 1 ? ' : ' + [...causes][0] : ' : la raison est indiquée sur chaque ligne');
    },

    // Les articles qui n'ont que des prix anciens, avec le plus recent: memes regles que « stale »
    // (CourseShoppingListOptimizer::plan()), d'apres les lignes montrees; un geste sans reseau y compte tout de suite.
    get staleLines() {
        const day = (row) => row.date.split('/').reverse().join('');
        return this.listItems.filter((line) => !this.bestOf(line)).map((line) => {
            const stores = [...new Set([line.olds, line.byUnit, line.uncosted, line.prices].flatMap((rows) => Object.keys(rows || {})))];
            const last = stores.map((store) => this.oldAt(line, store)).filter(Boolean).sort((a, b) => day(b).localeCompare(day(a)))[0];
            return last ? { id: line.id, name: line.name, store: this.storeName(last.store), sold: last.sold, sizePhrase: last.sizePhrase, date: last.date } : null;
        }).filter(Boolean);
    },

    // La raison que la ligne affiche (lineView), en quelques mots.
    uncountedCause(line) {
        if ((line.split || []).length) return 'type réparti, à choisir';
        if (line.free) return 'hors catalogue, sans prix';
        const price = this.fallbackOf(line);
        if (price) return price.reason ? 'quantité impossible à chiffrer' : 'prix ancien, à vérifier';
        if (this.awaitsPrice(line)) return 'prix affiché au retour du réseau';
        return this.bestOf(line) ? 'prix connu seulement dans un autre magasin' : 'aucun prix connu';
    },

    // Ligne ajoutee, ou article change, sans reseau: ses prix arrivent avec la reponse du serveur.
    awaitsPrice(line) {
        const changed = Object.values(line.prices || {}).some((price) => line.article && price.articleId && price.articleId !== line.article);
        return this.pendingCount > 0 && (line.pricedQty === undefined || changed);
    },

    // Magasins de la lecture en cours, dans l'ordre de visite.
    get readingStores() {
        if (this.route) return this.route.stores.map((row) => row.id);
        return this.readingStore ? [this.reading] : [];
    },

    // Prix d'une ligne selon la lecture choisie: dans le magasin ou le parcours la prend, ou dans le magasin choisi.
    priceOf(line) {
        const store = this.route ? this.route.assign[line.id] : this.reading;
        return this.priceAt(line, store);
    },

    // Ce qui se dit d'une ligne que la lecture en cours ne chiffre pas.
    noPriceText(line) {
        if ((line.split || []).length) return 'Ce type a été réparti : choisissez';
        if (line.free) return 'Hors catalogue : pas de prix';
        const best = this.bestOf(line);
        if (this.awaitsPrice(line)) return 'Prix affiché au retour du réseau';
        if (best) return 'Pas de prix ' + (this.readingStores.length > 1 ? 'dans ces magasins' : 'dans ce magasin') + ' · connu chez ' + this.storeName(best);
        return 'Aucun prix connu';
    },

    storeName(id) {
        const store = this.stores.find((row) => row.id === id);
        return store ? store.name : '';
    },

    // Magasin rattache a un magasin du secteur, et lien Google Maps vers sa position (vide sinon).
    storeLinked(id) {
        const store = this.stores.find((row) => row.id === id);
        return store ? Boolean(store.linked) : false;
    },

    storeMap(id) {
        const store = this.stores.find((row) => row.id === id);
        return store && store.map ? store.map : '';
    },

    storeChain(id) {
        const store = this.stores.find((row) => row.id === id);
        return store ? store.chain : '';
    },

    money(value) {
        return EUROS.format(value || 0);
    },

    // Les lignes rangees par famille. Avec un magasin, les familles suivent l'ordre de ses rayons appris;
    // celles qui n'y figurent pas viennent apres, dans l'ordre habituel (sans ordre appris: ordre habituel).
    groupLines(lines, store) {
        const groups = [];
        for (const line of lines) {
            let group = groups.find((row) => row.name === line.family);
            if (!group) {
                group = { name: line.family, id: line.familyId || null, lines: [] };
                groups.push(group);
            }
            group.lines.push(line);
        }
        const order = store ? this.aisleOrder(store) : [];
        if (order.length === 0) return groups;
        const rank = (group) => (group.id !== null && order.includes(group.id) ? order.indexOf(group.id) : order.length);
        return groups.map((group, index) => ({ group, index })).sort((a, b) => (rank(a.group) - rank(b.group)) || (a.index - b.index)).map((row) => row.group);
    },

    // Familles d'un magasin, dans l'ordre ou l'utilisateur y passe (appris des coches faites en magasin).
    aisleOrder(store) {
        const all = (this.state && this.state.aisles) || this.aislesInit || {};
        return Array.isArray(all[store]) ? all[store] : [];
    },

    get byFamily() {
        return this.groupLines(this.listItems);
    },

    // En magasin: un bloc par magasin a visiter, les articles ranges par famille (rayon), puis ce qui n'a pas de prix.
    get sections() {
        if (!this.state) return [];
        const sections = [];
        const placed = new Set();
        const route = this.route;
        for (const id of this.readingStores) {
            const lines = this.listItems.filter((line) => (route ? route.assign[line.id] === id : true) && this.priceAt(line, id));
            lines.forEach((line) => placed.add(line.id));
            sections.push({
                id,
                name: this.storeName(id),
                chain: this.storeChain(id),
                linked: this.storeLinked(id),
                map: this.storeMap(id),
                total: lines.reduce((sum, line) => sum + this.priceAt(line, id).total, 0),
                lines,
                left: lines.filter((line) => !line.checked).length,
                // Les articles pris quittent leur place: ils rejoignent le bloc « Pris (n) » du magasin.
                families: this.groupLines(lines.filter((line) => !line.checked), id),
                taken: lines.filter((line) => line.checked),
            });
        }
        const rest = this.listItems.filter((line) => !placed.has(line.id));
        if (rest.length) {
            sections.push({
                id: '',
                name: this.readingStores.length > 1 ? 'Sans prix compté dans ces magasins' : 'Sans prix compté dans ce magasin',
                chain: '',
                total: 0,
                lines: rest,
                left: rest.filter((line) => !line.checked).length,
                families: this.groupLines(rest.filter((line) => !line.checked)),
                taken: rest.filter((line) => line.checked),
            });
        }
        return sections;
    },
};
