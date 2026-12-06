import { ZERO, fold } from './shared';

// « Mes courses », le catalogue: famille et sous-categorie choisies, recherche, articles affiches, logos des enseignes.
// Une partie du composant Alpine « courseShop » (assets/alpine/course_shop.js): « this » est le composant entier.
export default {
    get currentFamily() {
        return this.families.find((family) => family.id === this.family) || null;
    },

    // Recherche tolerante aux fautes, habituels d'abord (assets/lib/search.js); le resultat est garde tant que la recherche ne change pas.
    ranked() {
        if (this.rankMemo.q !== this.q) {
            this.rankMemo = { q: this.q, list: this.ranker ? (this.ranker(this.q) || []) : [] };
        }
        return this.rankMemo.list;
    },

    get filtered() {
        const query = fold(this.q);
        if (query !== '') {
            return this.ranked();
        }
        return this.items.filter((item) => {
            if (this.family === 'usual') return item.recent >= 2;
            if (this.family === 'all') return true;
            if (this.family === 'none') return item.family === null;
            return item.family === this.family && (this.sub === null || (this.sub === 'none' ? item.sub === null : item.sub === this.sub));
        });
    },

    get visible() {
        const list = this.filtered;
        if (this.family === 'usual' && this.q === '') {
            return [...list].sort((a, b) => b.recent - a.recent).slice(0, this.limit);
        }
        return list.slice(0, this.limit);
    },

    get unfiled() {
        return this.currentFamily ? this.items.filter((item) => item.family === this.family && item.sub === null).length : 0;
    },

    get orphanCount() {
        return this.items.filter((item) => item.family === null).length;
    },

    get usualCount() {
        return this.items.filter((item) => item.recent >= 2).length;
    },

    pick(family) {
        this.family = family;
        this.sub = null;
        this.q = '';
        this.limit = 48;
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
        const choices = [{ value: 'piece', label: 'pièce(s)' }];
        if (item && item.unitCode === 'kg') choices.push({ value: 'kg', label: 'kg' }, { value: 'g', label: 'g' });
        if (item && item.unitCode === 'l') choices.push({ value: 'l', label: 'litre(s)' });
        return choices;
    },
};
