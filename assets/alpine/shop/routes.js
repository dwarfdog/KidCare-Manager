import { EUROS } from './shared';

// « Mes courses », les lectures de la liste: un parcours en un, deux ou trois magasins, ou tout dans un magasin
// choisi; prix de chaque ligne, totaux, articles sans prix, rangement par rayon.
// Une partie du composant Alpine « courseShop » (assets/alpine/course_shop.js): « this » est le composant entier.
export default {
    // Le parcours conseille par le serveur (reglages: magasins au plus, gain minimal d'un magasin de plus).
    advisedReading() {
        return 'r' + Math.max(1, this.state ? this.state.advised : 1);
    },

    isRoute(reading) {
        return /^r[1-3]$/.test(reading);
    },

    fixReading() {
        if (!this.state) return;
        const known = this.isRoute(this.reading)
            ? Boolean(this.state.routes[Number(this.reading[1]) - 1])
            : this.state.single.some((row) => row.id === this.reading);
        if (!known) {
            this.reading = this.advisedReading();
        }
    },

    // Le parcours affiche, ou null quand la lecture est « tout dans un magasin choisi » (ou que rien n'est chiffre).
    get route() {
        return this.state && this.isRoute(this.reading) ? this.state.routes[Number(this.reading[1]) - 1] || null : null;
    },

    // Les trois positions du curseur; une position sans parcours ne fait rien gagner.
    get routeChoices() {
        return [1, 2, 3].map((count) => ({ count, id: 'r' + count, route: this.state ? this.state.routes[count - 1] || null : null }));
    },

    routeTitle(route) {
        return route.count === 1 ? 'Tout chez ' + route.stores[0].name : route.stores.map((row) => row.name).join(' + ');
    },

    // « 0,20 € de moins qu'en 1 magasin, à articles égaux »
    gainText(route) {
        if (!route || route.count === 1) return '';
        return this.money(route.gain) + ' de moins qu\'en ' + (route.count - 1) + ' magasin' + (route.count > 2 ? 's' : '') + ', à articles égaux'
            + (route.count > 2 ? ' (' + this.money(route.saving) + ' de moins qu\'en un seul)' : '');
    },

    // Pourquoi ce parcours est, ou n'est pas, celui que les reglages conseillent.
    adviceText(route) {
        if (!route || !this.state) return '';
        const rule = this.state.maxStores + ' magasin' + (this.state.maxStores > 1 ? 's' : '') + ' au plus, un magasin de plus à partir de ' + this.money(this.state.minGain) + ' de gain';
        if (route.count === this.state.advised) return 'Parcours conseillé (' + rule + ').';
        if (route.count < this.state.advised) return '';
        if (route.count > this.state.maxStores) return 'Au-delà de vos réglages (' + rule + ').';
        return 'Non conseillé : gain inférieur à ' + this.money(this.state.minGain) + ' (' + rule + ').';
    },

    // « Beurre (prix chez Lidl Exempleville), Bougies »
    missingText(row) {
        const where = Object.fromEntries((row.elsewhere || []).map((one) => [one.name, one.store]));
        return row.missing.map((name) => (where[name] ? name + ' (prix chez ' + where[name] + ')' : name)).join(', ');
    },

    // Les autres magasins, pour tout y prendre: celui du parcours en un magasin est deja la premiere position du curseur.
    get singles() {
        if (!this.state) return [];
        const base = this.state.routes.length ? this.state.routes[0].stores[0].id : null;
        return this.state.single.filter((row) => row.id !== base);
    },

    get readingStore() {
        return this.route || !this.state ? null : this.state.single.find((row) => row.id === this.reading) || null;
    },

    get readingTotal() {
        if (!this.state) return 0;
        return this.route ? this.route.total : (this.readingStore ? this.readingStore.total : 0);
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

    // Magasins de la lecture en cours, dans l'ordre de visite.
    get readingStores() {
        if (this.route) return this.route.stores.map((row) => row.id);
        return this.readingStore ? [this.reading] : [];
    },

    // Prix d'une ligne selon la lecture choisie: dans le magasin ou le parcours la prend, ou dans le magasin choisi.
    priceOf(line) {
        const store = this.route ? this.route.assign[line.id] : this.reading;
        return store && line.prices[store] ? { store, ...line.prices[store] } : null;
    },

    // Prix ancien d'une ligne sans prix recent: jamais compte, montre « a verifier ». D'abord celui d'un magasin de la lecture.
    oldOf(line) {
        const known = Object.keys(line.olds || {});
        const store = this.readingStores.find((id) => line.olds[id]) || (this.route ? known[0] : null);
        return store ? { store, ...line.olds[store] } : null;
    },

    // Ce qui se dit d'une ligne que la lecture en cours ne chiffre pas.
    noPriceText(line) {
        if (line.free) return 'Hors catalogue : pas de prix';
        const old = this.oldOf(line);
        if (old) return 'Prix à vérifier : ' + old.sold + (old.sizePhrase ? ' ' + old.sizePhrase : '') + ' chez ' + this.storeName(old.store) + ' le ' + old.date + ' (ancien, non compté)';
        if (line.best) return 'Pas de prix ' + (this.readingStores.length > 1 ? 'dans ces magasins' : 'dans ce magasin') + ' · connu chez ' + this.storeName(line.best);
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
            const lines = this.listItems.filter((line) => (route ? route.assign[line.id] === id : Boolean(line.prices[id])));
            lines.forEach((line) => placed.add(line.id));
            sections.push({
                id,
                name: this.storeName(id),
                chain: this.storeChain(id),
                linked: this.storeLinked(id),
                map: this.storeMap(id),
                total: lines.reduce((sum, line) => sum + line.prices[id].total, 0),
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
                name: this.readingStores.length > 1 ? 'Sans prix récent dans ces magasins' : 'Sans prix récent dans ce magasin',
                chain: '',
                total: 0,
                left: rest.filter((line) => !line.checked).length,
                families: this.groupLines(rest.filter((line) => !line.checked)),
                taken: rest.filter((line) => line.checked),
            });
        }
        return sections;
    },
};
