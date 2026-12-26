import Alpine from 'alpinejs';
import { sessionExpired, showSessionExpired } from '../lib/session';
import { buildSearch } from '../lib/search';

// Choix des produits a comparer (templates/courses/analytics.html.twig): meme catalogue, meme facon de
// le parcourir. La comparaison elle-meme est rendue par le serveur et inseree dans la page.
// Index de recherche, construit a la premiere frappe (hors de l'etat Alpine: il n'a pas a etre suivi).
let rank = null;
// « Tout » est affiche a l'arrivee: peu de produits, pour que la comparaison reste a portee sous la liste. Une famille
// ou une recherche, choisies explicitement, en montrent davantage.
const FEW = 12;
const MANY = 60;

Alpine.data('courseCompare', () => ({
    families: [],
    items: [],
    urls: {},
    family: null,
    sub: null,
    q: '',
    limit: FEW,
    selected: [],
    loading: false,

    init() {
        const config = JSON.parse(document.getElementById('course-shop-config').textContent);
        this.families = config.catalog.families;
        this.items = config.catalog.items;
        this.urls = config.urls;
        rank = null;
        this.$watch('q', () => this.rewind());
        const wanted = new URLSearchParams(window.location.search).getAll('k[]');
        this.selected = wanted.filter((key) => this.items.some((item) => item.key === key)).slice(0, 4);
        this.load();
    },

    get currentFamily() {
        return this.families.find((family) => family.id === this.family) || null;
    },

    /** Tous les produits de la recherche ou de la famille; results: ceux qui sont montres. */
    get matches() {
        if (this.q.trim() !== '') {
            if (!rank) rank = buildSearch(this.items);
            return rank(this.q) || [];
        }
        return this.family === null ? this.items : this.items.filter((item) => item.family === this.family && (this.sub === null || item.sub === this.sub));
    },

    get results() {
        return this.matches.slice(0, this.limit);
    },

    rewind() {
        this.limit = this.q.trim() === '' && this.family === null ? FEW : MANY;
    },

    /** Famille choisie dans les onglets ou la liste deroulante; chaine vide: « Tout ». */
    pick(value) {
        const chosen = this.families.find((family) => String(family.id) === value);
        this.family = chosen ? chosen.id : null;
        this.sub = null;
        this.rewind();
    },

    item(key) {
        return this.items.find((item) => item.key === key) || { name: '', image: null, unit: '' };
    },

    isSelected(key) {
        return this.selected.includes(key);
    },

    toggle(key) {
        if (this.isSelected(key)) {
            this.selected = this.selected.filter((one) => one !== key);
        } else if (this.selected.length < 4) {
            this.selected = [...this.selected, key];
        }
        this.load();
    },

    // Type retire par sa croix: le focus passe a la croix voisine, sinon a la recherche.
    remove(key) {
        const at = this.selected.indexOf(key);
        const { chosen, search } = this.$refs;
        this.toggle(key);
        this.$nextTick(() => {
            const crosses = chosen.querySelectorAll('button');
            (crosses[Math.min(at, crosses.length - 1)] || search).focus();
        });
    },

    async load() {
        // Reference lue avant l'appel asynchrone: « this.$refs » n'est plus resolu quand l'element declencheur a quitte
        // le DOM.
        const { result } = this.$refs;
        const params = new URLSearchParams();
        this.selected.forEach((key) => params.append('k[]', key));
        const query = params.toString();
        window.history.replaceState(null, '', window.location.pathname + (query ? '?' + query : ''));
        this.loading = true;
        // Seule la derniere demande s'affiche: une reponse plus lente, partie avant, est ignoree.
        this.turn = (this.turn || 0) + 1;
        const turn = this.turn;
        let html;
        try {
            const response = await fetch(this.urls.compare + (query ? '?' + query : ''), { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (turn !== this.turn) return;
            if (sessionExpired(response)) showSessionExpired(false);
            html = response.ok ? await response.text() : '<p class="px-5 py-6 text-center text-sm text-rose-700">La comparaison n\'a pas pu être chargée.</p>';
        } catch (error) {
            html = '<p class="px-5 py-6 text-center text-sm text-rose-700">Le serveur ne répond pas.</p>';
        }
        if (turn !== this.turn) return;
        result.innerHTML = html;
        this.loading = false;
    },
}));
