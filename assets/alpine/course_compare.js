import Alpine from 'alpinejs';
import { sessionExpired, showSessionExpired } from '../lib/session';
import { fold } from './shop/shared';

// Choix des produits a comparer (templates/courses/analytics.html.twig): meme catalogue, meme facon de
// le parcourir. La comparaison elle-meme est rendue par le serveur et inseree dans la page.
Alpine.data('courseCompare', () => ({
    families: [],
    items: [],
    urls: {},
    family: null,
    sub: null,
    q: '',
    selected: [],
    loading: false,

    init() {
        const config = JSON.parse(document.getElementById('course-shop-config').textContent);
        this.families = config.catalog.families;
        this.items = config.catalog.items;
        this.urls = config.urls;
        const wanted = new URLSearchParams(window.location.search).getAll('k[]');
        this.selected = wanted.filter((key) => this.items.some((item) => item.key === key)).slice(0, 4);
        this.load();
    },

    get currentFamily() {
        return this.families.find((family) => family.id === this.family) || null;
    },

    get results() {
        const query = fold(this.q);
        if (query === '' && this.family === null) return [];
        return this.items.filter((item) => (query !== ''
            ? item.fold.includes(query)
            : item.family === this.family && (this.sub === null || item.sub === this.sub))).slice(0, 60);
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

    async load() {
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
        this.$refs.result.innerHTML = html;
        this.loading = false;
    },
}));
