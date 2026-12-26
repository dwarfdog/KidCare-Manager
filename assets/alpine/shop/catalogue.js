import { ZERO, fold } from './shared';
import { buildSearch } from '../../lib/search';
import { sessionExpired, showSessionExpired } from '../../lib/session';
import { cameBack, keep, kept, landing, showTouched, takeTouched } from '../../lib/return_state';
import { pendingCatalogue } from '../../lib/courses_queue';

// « Mes courses », le catalogue: famille et sous-categorie choisies, recherche, vue par type ou au detail, retour au
// meme endroit apres une modification, logos des enseignes.
// Une partie du composant Alpine « courseShop » (assets/alpine/course_shop.js): « this » est le composant entier.
const DETAIL = 'courses-catalogue-au-detail';
const PAGE = 48;

// Index de recherche de chaque vue et dernier resultat: hors de l'etat Alpine, ils n'ont pas a etre suivis.
let rankers = {};
let memo = { of: null, list: [] };

export default {
    // Vue « Au détail »: une tuile par article au lieu d'une par type (page Catalogue seulement; choix garde sur
    // l'appareil).
    detail: false,
    // Les articles, un par un, avec la famille de leur type: la meme forme que les types, donc les memes filtres.
    articles: [],
    // Le dernier produit touche quand les filtres en cours ne le montrent pas: il est montre quand meme, en tete.
    pinned: null,

    loadCatalogue(catalog) {
        this.families = catalog.families;
        this.items = catalog.items;
        this.chains = Object.fromEntries(catalog.chains.map((chain) => [chain.k, chain]));
        this.buildArticles();
        // Ce qui a ete cree ou modifie sans reseau et attend l'envoi est montre tout de suite, marque comme tel.
        this.markPending();
    },

    buildArticles() {
        this.articles = this.view !== 'catalogue' ? [] : this.items.flatMap((item) => [...item.articles].sort((a, b) => a.name.localeCompare(b.name, 'fr', { numeric: true, sensitivity: 'base' })).map((article) => ({
            key: article.id,
            type: item,
            name: article.name,
            typeName: item.named ? item.name : '',
            family: item.family,
            sub: item.sub,
            image: article.image,
            recent: article.recent,
            usual: article.usual,
            missing: article.missing,
            weighed: article.weighed,
            unitCode: item.unitCode,
            chains: article.chains,
            extra: article.extra,
            pending: article.pending || '',
        })));
        rankers = {};
        memo = { of: null, list: [] };
    },

    // Catalogue tel qu'il sera apres l'envoi de ce qui attend sur l'appareil (assets/lib/offline.js): un produit cree
    // sans reseau y figure deja, un nom de type change y est deja lu, une suppression y est annoncee. « pending »
    // porte le texte de la marque (« en attente d'envoi »); le serveur redonnera le catalogue exact a l'envoi.
    async markPending() {
        let actions = [];
        try {
            actions = await pendingCatalogue();
        } catch (error) {
            return;
        }
        const WAIT = 'en attente d\'envoi';
        const had = this.items.some((item) => item.pending);
        if (actions.length === 0 && !had) return;
        const items = this.items.filter((item) => !item.local);
        items.forEach((item) => {
            item.pending = '';
            item.articles.forEach((article) => { article.pending = ''; });
        });
        const holder = (id) => items.find((item) => item.articles.some((article) => article.id === id));
        for (const action of actions) {
            const fields = action.fields || {};
            if (action.op === 'product.create') {
                const name = fields.usualName || fields.name || 'Nouvel article';
                const label = fields.name || name;
                items.push({
                    key: 'p' + action.tempId, name, aliases: [], fold: fold(name + ' ' + label + ' ' + (fields.brand || '')), named: Boolean(fields.usualName), family: null, sub: null,
                    image: null, unit: '', unitCode: 'piece', weighed: false, chains: [], purchases: 0, recent: 0, missing: false, local: true, pending: 'nouveau, ' + WAIT,
                    articles: [{ id: action.tempId, name: label, label, brand: fields.brand || '', precision: fields.precision || '', pack: '', image: null, recent: 0, missing: false, weighed: false, chains: [], extra: '', pending: 'nouveau, ' + WAIT }],
                });
            } else if (action.op === 'type.edit') {
                const item = items.find((one) => one.key === action.target);
                if (!item) continue;
                if (fields.name) item.name = fields.name;
                item.pending = WAIT;
            } else {
                const item = holder(action.target);
                if (!item) continue;
                const text = action.op === 'product.delete' ? 'suppression ' + WAIT : WAIT;
                item.articles.find((article) => article.id === action.target).pending = text;
                item.pending = item.articles.length === 1 ? text : (item.pending || WAIT);
            }
        }
        this.items = items;
        this.buildArticles();
        rankers = {};
        memo = { of: null, list: [] };
    },

    // Les tuiles de la vue en cours: des types, ou des articles.
    get tiles() {
        return this.detail ? this.articles : this.items;
    },

    get currentFamily() {
        return this.families.find((family) => family.id === this.family) || null;
    },

    // Recherche tolerante, habituels d'abord (assets/lib/search.js). L'index d'une vue est construit a sa premiere
    // recherche; le resultat est garde tant que la recherche ne change pas.
    ranked() {
        const view = this.detail ? 'articles' : 'types';
        // Lu a chaque fois: un catalogue relu (refreshCatalogue) redessine aussi un resultat de recherche.
        const tiles = this.tiles;
        const of = view + ' ' + this.q;
        if (memo.of !== of) {
            if (!rankers[view]) {
                rankers[view] = buildSearch(this.detail ? tiles.map((row) => ({ key: row.key, name: row.typeName + ' ' + row.name, extra: row.extra, usual: row.usual, row })) : tiles);
            }
            const found = rankers[view](this.q) || [];
            memo = { of, list: this.detail ? found.map((one) => one.row) : found };
        }
        return memo.list;
    },

    matches(tile, family, sub) {
        if (family === 'usual') return tile.usual;
        if (family === 'all') return true;
        if (family === 'none') return tile.family === null;
        return tile.family === family && (sub === null || (sub === 'none' ? tile.sub === null : tile.sub === sub));
    },

    get filtered() {
        if (fold(this.q) !== '') return this.ranked();
        const list = this.tiles.filter((tile) => this.matches(tile, this.family, this.sub));
        return this.family === 'usual' ? list.sort((a, b) => b.recent - a.recent) : list;
    },

    get visible() {
        const list = this.filtered.slice(0, this.limit);
        const pinned = this.pinnedTile;
        return pinned ? [pinned, ...list] : list;
    },

    get pinnedTile() {
        if (this.pinned === null || this.filtered.some((tile) => tile.key === this.pinned)) return null;
        return this.tiles.find((tile) => tile.key === this.pinned) || null;
    },

    get typeTiles() {
        return this.detail ? [] : this.visible;
    },

    get articleTiles() {
        return this.detail ? this.visible : [];
    },

    // Vue au detail: la ligne de la liste en cours qui demande cet article precis.
    articleLine(tile) {
        return this.listItems.find((line) => line.key === tile.type.key && !line.checked && (line.article === tile.key || tile.type.key === 'p' + tile.key)) || null;
    },

    async addArticle(tile) {
        const ok = await this.call(this.urls.add, { list: this.state ? this.state.list.id : '', key: tile.type.key, article: tile.key, quantity: 1, unit: tile.weighed ? tile.unitCode : 'piece' });
        if (ok && ok !== 'note') this.say('« ' + (tile.typeName ? tile.typeName + ' : ' : '') + tile.name + ' » ajouté à votre liste.');
        return ok;
    },

    // Nombre de tuiles d'une famille ou d'une sous-categorie dans la vue en cours.
    countOf(family, sub = null) {
        if (!this.detail && sub !== 'none') return (sub === null ? this.families.find((one) => one.id === family) : this.families.find((one) => one.id === family).subs.find((one) => one.id === sub)).count;
        return this.tiles.filter((tile) => this.matches(tile, family, sub)).length;
    },

    get unfiled() {
        return this.currentFamily ? this.countOf(this.family, 'none') : 0;
    },

    get orphanCount() {
        return this.tiles.filter((tile) => tile.family === null).length;
    },

    get usualCount() {
        return this.tiles.filter((tile) => tile.usual).length;
    },

    pick(family) {
        this.family = family;
        this.sub = null;
        this.q = '';
        this.limit = PAGE;
        this.pinned = null;
    },

    pickSub(sub) {
        this.sub = sub;
        this.limit = PAGE;
        this.pinned = null;
    },

    setDetail(detail) {
        this.detail = detail;
        this.limit = PAGE;
        this.pinned = null;
        try { window.localStorage.setItem(DETAIL, detail ? '1' : '0'); } catch (error) { /* Choix non garde. */ }
    },

    // Retour au meme endroit.

    // A l'ouverture: les filtres quittes sont repris au retour (d'un formulaire, par « Précédent », ou en rechargeant);
    // un lien du menu ouvre le catalogue a neuf.
    openCatalogue() {
        if (this.view === 'catalogue') {
            try { this.detail = window.localStorage.getItem(DETAIL) === '1'; } catch (error) { /* Vue par type. */ }
        }
        const touched = takeTouched();
        const saved = kept('catalogue:' + this.view);
        const back = touched.length > 0 || cameBack();
        if (back && saved) {
            this.q = saved.q;
            if (['usual', 'all', 'none'].includes(saved.family) || this.families.some((one) => one.id === saved.family)) this.family = saved.family;
            this.sub = this.currentFamily && (saved.sub === 'none' || this.currentFamily.subs.some((one) => one.id === saved.sub)) ? saved.sub : null;
            this.limit = saved.limit;
        }
        window.addEventListener('pagehide', () => this.keepPlace());
        this.$nextTick(() => {
            if (touched.length) this.show(touched, saved ? saved.keys : []);
            else if (back && saved) window.scrollTo(0, saved.y);
        });
    },

    keepPlace() {
        keep('catalogue:' + this.view, { family: this.family, sub: this.sub, q: this.q, limit: this.limit, y: window.scrollY, keys: this.visible.map((tile) => tile.key) });
    },

    // Le dernier produit touche revient a l'ecran, surligne et au clavier. S'il n'est plus la, celui qui a pris sa
    // place; si les filtres en cours ne le montrent pas, il est montre quand meme, en tete, et c'est dit.
    show(touched, before) {
        const key = landing(touched, before, this.tiles.map((tile) => tile.key));
        if (key === null) return;
        const place = this.filtered.findIndex((tile) => tile.key === key);
        this.pinned = place === -1 ? key : null;
        if (place >= this.limit) this.limit = Math.ceil((place + 1) / PAGE) * PAGE;
        this.$nextTick(() => showTouched(document.querySelector('[data-row-key="' + key + '"]')));
    },

    // Le catalogue a change (fiche modifiee dans la fenetre, prix du jour arrives): il est relu sur place. La page
    // n'est pas rechargee, une recherche en cours de frappe garde donc son texte, son curseur et le focus.
    async refreshCatalogue(touched = []) {
        const before = this.visible.map((tile) => tile.key);
        const turn = this.refreshTurn = (this.refreshTurn || 0) + 1;
        try {
            const response = await fetch(window.location.pathname + window.location.search, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, cache: 'no-store' });
            if (sessionExpired(response)) return showSessionExpired(false);
            // Une copie gardee sur l'appareil n'apprend rien de neuf.
            if (!response.ok || response.headers.has('X-Copie') || turn !== this.refreshTurn) return undefined;
            const fresh = new DOMParser().parseFromString(await response.text(), 'text/html');
            const config = fresh.getElementById('course-shop-config');
            if (!config || turn !== this.refreshTurn) return undefined;
            const data = JSON.parse(config.textContent);
            this.loadCatalogue(data.catalog);
            this.loadRebuy(data.rebuy);
            this.loadBudget(data.budget);
            this.loadDeals(data.deals);
            // Un ajout depuis la fiche a pu creer la liste en cours.
            if (!this.state && data.state) {
                this.state = data.state;
                this.version = data.state.version !== undefined ? data.state.version : null;
                this.announce();
            }
            // Les nombres de l'en-tete (types, articles, a completer).
            document.querySelectorAll('[data-shop-live]').forEach((zone) => {
                const next = fresh.querySelector('[data-shop-live="' + zone.dataset.shopLive + '"]');
                if (next && !zone.contains(document.activeElement)) zone.innerHTML = next.innerHTML;
            });
        } catch (error) {
            return undefined;
        }
        this.comeBack();
        // Le focus n'est rendu au produit que s'il n'est pas deja ailleurs (dans la recherche, par exemple).
        const active = document.activeElement;
        if (touched.length && (!active || active === document.body || active.closest('[data-row-key]'))) this.show(touched, before);
        return undefined;
    },

    chainName(key) {
        return this.chains[key] ? this.chains[key].name : key;
    },

    chainLogo(key) {
        return this.chains[key] ? this.chains[key].logo : null;
    },

    initials(key) {
        return this.chainName(key).replace(/[^A-Za-zÀ-ÿ0-9 ]/g, '').split(' ').filter(Boolean).slice(0, 2).map((word) => word[0]).join('').toUpperCase();
    },

    cardUrl(key) {
        return this.urls.card.replace('g' + ZERO, key);
    },

    catalogItem(key) {
        return this.items.find((item) => item.key === key) || null;
    },

    unitChoices(line) {
        const item = this.catalogItem(line.key);
        const choices = [{ value: 'piece', label: line.qty >= 2 ? 'pièces' : 'pièce' }];
        if (item && item.unitCode === 'kg') choices.push({ value: 'kg', label: 'kg' }, { value: 'g', label: 'g' });
        if (item && item.unitCode === 'l') choices.push({ value: 'l', label: line.qty >= 2 ? 'litres' : 'litre' });
        // L'unite de la ligne y est toujours, meme quand le type de produit se compare maintenant dans une autre.
        if (!choices.some((choice) => choice.value === line.unit)) choices.push({ value: line.unit, label: line.unit === 'l' ? (line.qty >= 2 ? 'litres' : 'litre') : line.unit });
        return choices;
    },
};
