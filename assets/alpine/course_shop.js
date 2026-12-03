import Alpine from 'alpinejs';

// Ecran de preparation des courses (templates/courses/prepare.html.twig). Le catalogue arrive une fois
// avec la page (familles, sous-categories, noms usuels et leurs prix par enseigne): il est filtre ici,
// sans retour au serveur. Chaque geste sur la liste part en JSON vers App\Controller\CourseShopController,
// qui rend la liste rechiffree.
const ZERO = '00000000000000000000000000';
// Signes diacritiques (accents), une fois les lettres decomposees.
const MARKS = /\p{M}/gu;

export const fold = (text) => String(text || '')
    .toLowerCase()
    .replace(/œ/g, 'oe').replace(/æ/g, 'ae').replace(/ß/g, 'ss')
    .normalize('NFD').replace(MARKS, '')
    .replace(/[^a-z0-9]+/g, '');

Alpine.data('courseShop', () => ({
    view: 'prepare',
    families: [],
    items: [],
    chains: {},
    stores: [],
    state: null,
    token: '',
    urls: {},

    family: 'all',
    sub: null,
    q: '',
    limit: 48,
    mode: 'prepare',
    pane: 'products',
    reading: 'split',
    busy: false,
    toast: null,
    toastTimer: null,
    freeLabel: '',
    priceDialog: false,
    priceStores: [],
    allSingles: false,
    poller: null,

    init() {
        const config = JSON.parse(document.getElementById('course-shop-config').textContent);
        this.view = config.view;
        this.families = config.catalog.families;
        this.items = config.catalog.items;
        this.chains = Object.fromEntries(config.catalog.chains.map((chain) => [chain.k, chain]));
        this.stores = config.stores;
        this.state = config.state;
        this.token = config.token;
        this.urls = config.urls;
        this.family = this.items.some((item) => item.recent >= 2) ? 'usual' : 'all';
        try {
            const saved = JSON.parse(window.localStorage.getItem('courses-shop') || '{}');
            if (this.state && saved.list === this.state.list.id) {
                this.reading = saved.reading || 'split';
                this.mode = this.view === 'prepare' && saved.mode === 'shop' ? 'shop' : 'prepare';
            }
        } catch (error) { /* reglages illisibles: on repart des valeurs par defaut */ }
        this.fixReading();
        this.$watch('reading', () => this.remember());
        this.$watch('mode', () => { this.remember(); this.focusShop(); });
        this.focusShop();
        this.$watch('q', () => { this.limit = 48; });
        // Une fiche modifiee dans la fenetre (nom, photo, contenance) change le catalogue: la page est relue a sa fermeture.
        window.addEventListener('course:changed', () => window.location.reload());
        if (this.state && this.state.list.refreshing) {
            this.poll();
        }
    },

    // En magasin, sur un petit ecran, les onglets de Courses s'effacent: il ne reste que la liste.
    focusShop() {
        document.body.classList.toggle('course-shopping', this.mode === 'shop');
    },

    remember() {
        if (!this.state) return;
        try {
            window.localStorage.setItem('courses-shop', JSON.stringify({ list: this.state.list.id, reading: this.reading, mode: this.mode }));
        } catch (error) { /* stockage indisponible */ }
    },

    // --- Catalogue -------------------------------------------------------------------------------
    get currentFamily() {
        return this.families.find((family) => family.id === this.family) || null;
    },

    get filtered() {
        const query = fold(this.q);
        return this.items.filter((item) => {
            if (query !== '') {
                return item.fold.includes(query);
            }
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

    // --- Liste -----------------------------------------------------------------------------------
    get listItems() {
        return this.state ? this.state.items : [];
    },

    inList(key) {
        return this.listItems.filter((item) => item.key === key && !item.checked).reduce((sum, item) => sum + item.qty, 0);
    },

    lineOf(key) {
        return this.listItems.find((item) => item.key === key && !item.checked) || null;
    },

    async call(url, body) {
        this.busy = true;
        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': this.token, 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify(body || {}),
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok) {
                this.say(data.error || 'Cette action n\'a pas pu être enregistrée. Rechargez la page et réessayez.', true);
                return false;
            }
            const first = this.state === null;
            this.state = data;
            if (first) this.remember();
            this.fixReading();
            return true;
        } catch (error) {
            this.say('Le serveur ne répond pas : vérifiez la connexion.', true);
            return false;
        } finally {
            this.busy = false;
        }
    },

    listUrl(suffix) {
        return this.urls.list.replace(ZERO, this.state.list.id) + (suffix || '');
    },

    async add(item, quantity) {
        const ok = await this.call(this.urls.add, {
            list: this.state ? this.state.list.id : '',
            key: item.key,
            quantity: quantity || 1,
            unit: item.weighed ? item.unitCode : 'piece',
        });
        if (ok && this.view === 'catalogue') this.say('« ' + item.name + ' » ajouté à votre liste.');
    },

    async addFree() {
        const label = this.freeLabel.trim();
        if (label === '') return;
        if (await this.call(this.urls.add, { list: this.state ? this.state.list.id : '', label })) {
            this.freeLabel = '';
        }
    },

    step(line) {
        return line.unit === 'kg' || line.unit === 'l' ? 0.25 : (line.unit === 'g' || line.unit === 'ml' ? 50 : 1);
    },

    bump(line, direction) {
        const next = Math.round((line.qty + direction * this.step(line)) * 1000) / 1000;
        return next <= 0 ? this.remove(line) : this.call(this.listUrl('/items/' + line.id), { quantity: next });
    },

    less(item) {
        const line = this.lineOf(item.key);
        return line ? this.bump(line, -1) : null;
    },

    setUnit(line, unit) {
        const quantity = unit === 'piece' ? Math.max(1, Math.round(line.qty)) : (unit === 'g' ? 500 : 1);
        return this.call(this.listUrl('/items/' + line.id), { unit, quantity: unit === line.unit ? line.qty : quantity });
    },

    setArticle(line, article) {
        return this.call(this.listUrl('/items/' + line.id), { article });
    },

    toggle(line) {
        line.checked = !line.checked;
        return this.call(this.listUrl('/items/' + line.id), { checked: line.checked });
    },

    remove(line) {
        return this.call(this.listUrl('/items/' + line.id), { remove: true });
    },

    update(body) {
        return this.call(this.listUrl(''), body);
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

    // --- Lectures: un seul magasin, ou reparti -----------------------------------------------------
    fixReading() {
        if (!this.state) return;
        if (this.reading !== 'split' && !this.state.single.some((row) => row.id === this.reading)) {
            this.reading = 'split';
        }
    },

    get singles() {
        if (!this.state) return [];
        // Les deux magasins les plus complets; les autres a la demande, et toujours celui qui est choisi.
        return this.allSingles ? this.state.single : this.state.single.filter((row, index) => index < 2 || row.id === this.reading);
    },

    get readingStore() {
        return this.reading === 'split' || !this.state ? null : this.state.single.find((row) => row.id === this.reading) || null;
    },

    get readingTotal() {
        if (!this.state) return 0;
        return this.reading === 'split' ? this.state.split.total : (this.readingStore ? this.readingStore.total : 0);
    },

    // Prix d'une ligne selon la lecture choisie: dans le magasin retenu, ou la ou elle est le moins cher.
    priceOf(line) {
        const store = this.reading === 'split' ? line.best : this.reading;
        return store && line.prices[store] ? { store, ...line.prices[store] } : null;
    },

    storeName(id) {
        const store = this.stores.find((row) => row.id === id);
        return store ? store.name : '';
    },

    storeChain(id) {
        const store = this.stores.find((row) => row.id === id);
        return store ? store.chain : '';
    },

    money(value) {
        return new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'EUR' }).format(value || 0);
    },

    groupLines(lines) {
        const groups = [];
        for (const line of lines) {
            let group = groups.find((row) => row.name === line.family);
            if (!group) {
                group = { name: line.family, lines: [] };
                groups.push(group);
            }
            group.lines.push(line);
        }
        return groups;
    },

    get byFamily() {
        return this.groupLines(this.listItems);
    },

    // En magasin: un bloc par magasin a visiter, les articles ranges par famille (rayon), puis ce qui n'a pas de prix.
    get sections() {
        if (!this.state) return [];
        const sections = [];
        const placed = new Set();
        const targets = this.reading === 'split' ? this.state.split.stores.map((row) => row.id) : [this.reading];
        for (const id of targets) {
            const lines = this.listItems.filter((line) => (this.reading === 'split' ? line.best === id : Boolean(line.prices[id])));
            lines.forEach((line) => placed.add(line.id));
            sections.push({
                id,
                name: this.storeName(id),
                chain: this.storeChain(id),
                total: lines.reduce((sum, line) => sum + line.prices[id].total, 0),
                left: lines.filter((line) => !line.checked).length,
                families: this.groupLines(lines),
            });
        }
        const rest = this.listItems.filter((line) => !placed.has(line.id));
        if (rest.length) {
            sections.push({
                id: '',
                name: this.reading === 'split' ? 'Sans prix connu' : 'Sans prix connu dans ce magasin',
                chain: '',
                total: 0,
                left: rest.filter((line) => !line.checked).length,
                families: this.groupLines(rest),
            });
        }
        return sections;
    },

    // --- Prix du jour ----------------------------------------------------------------------------
    openPrices() {
        const preferred = this.reading === 'split' && this.state ? this.state.split.stores.map((row) => row.id) : [this.reading];
        this.priceStores = (preferred.length ? preferred : this.stores.slice(0, 3).map((row) => row.id)).slice(0, 6);
        this.priceDialog = true;
    },

    async launchPrices() {
        this.priceDialog = false;
        if (await this.call(this.listUrl('/prices'), { stores: this.priceStores })) {
            this.poll();
        }
    },

    poll() {
        window.clearInterval(this.poller);
        this.poller = window.setInterval(async () => {
            try {
                const response = await fetch(this.listUrl('/state'), { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                if (!response.ok) return;
                const data = await response.json();
                if (!data.list.refreshing) {
                    window.clearInterval(this.poller);
                    // Les prix du catalogue ont change avec ceux de la liste: la page est relue.
                    window.location.reload();
                }
            } catch (error) { /* on reessaiera au prochain tour */ }
        }, 6000);
    },

    say(text, error) {
        window.clearTimeout(this.toastTimer);
        this.toast = { text, error: Boolean(error) };
        this.toastTimer = window.setTimeout(() => { this.toast = null; }, error ? 7000 : 2600);
    },
}));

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
        try {
            const response = await fetch(this.urls.compare + (query ? '?' + query : ''), { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            this.$refs.result.innerHTML = response.ok ? await response.text() : '<p class="px-5 py-6 text-center text-sm text-rose-700">La comparaison n\'a pas pu être chargée.</p>';
        } catch (error) {
            this.$refs.result.innerHTML = '<p class="px-5 py-6 text-center text-sm text-rose-700">Le serveur ne répond pas.</p>';
        } finally {
            this.loading = false;
        }
    },
}));
