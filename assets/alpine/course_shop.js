import Alpine from 'alpinejs';
import { buildSearch } from '../lib/search';
import { supported as screenLockSupported } from '../lib/wakelock';
import { holdFocus } from '../lib/dialog';
import { compose } from './shop/compose';
import catalogue from './shop/catalogue';
import server from './shop/server';
import gestures from './shop/gestures';
import offline from './shop/offline';
import routes from './shop/routes';
import shelf from './shop/shelf';
import prices from './shop/prices';

// Ecran de preparation des courses (templates/courses/prepare.html.twig). Le catalogue arrive une fois
// avec la page (familles, sous-categories, noms usuels et leurs prix par enseigne): il est filtre ici,
// sans retour au serveur. Chaque geste sur la liste part en JSON vers App\Controller\CourseShopController,
// qui rend la liste rechiffree.
// Le composant est assemble de parties rangees par sujet dans assets/alpine/shop/: ici l'etat de l'ecran et sa
// mise en route; la-bas le catalogue, l'envoi au serveur, les gestes sur la liste, le mode sans reseau, les
// lectures de la liste, le prix vu en rayon et les prix du jour.

// Fenetres ouvertes de cet ecran (prix du jour, prix vu en rayon): ce qui rend le focus a leur fermeture.
const heldDialogs = {};

Alpine.data('courseShop', () => compose({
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
    // Lecture en cours: 'r1', 'r2' ou 'r3' (parcours en un, deux ou trois magasins), ou l'identifiant d'un magasin (tout chez lui).
    reading: 'r1',
    dayPrices: false,
    busy: false,
    toast: null,
    toastTimer: null,
    freeLabel: '',
    priceDialog: false,
    priceStores: [],
    allSingles: false,
    // « Où faire ces courses ? » deplie (ordinateur) ou replie (telephone): voir init().
    whereOpen: false,
    // Mode « En magasin »: blocs « Pris (n) » deplies (par magasin) et tiroir d'ajout libre.
    takenOpen: {},
    freeOpen: false,
    poller: null,
    // Les appels partent un par un, dans l'ordre des gestes: une reponse ancienne ne peut pas ecraser une plus recente.
    queue: Promise.resolve(),
    waiting: 0,
    // Cases cochees a l'ecran dont l'enregistrement n'est pas encore revenu (identifiant de ligne => cochee).
    pendingChecks: {},

    // --- Sans reseau ---
    // Hors ligne, chaque geste est applique a l'ecran et garde dans IndexedDB (assets/lib/offline.js); a la
    // reconnexion ils partent en un lot vers POST .../sync, qui les applique sans jamais les doubler.
    offline: false,
    syncing: false,
    pendingCount: 0,
    queueReady: false,
    flushing: null,
    flushTimer: null,
    version: null,
    // Ce que la synchronisation a refuse ou laisse de cote: dit a l'ecran jusqu'a ce que l'utilisateur l'ait lu.
    notes: [],
    // Ordre des rayons appris par magasin (config.aisles); state.aisles, plus recent, le remplace.
    aislesInit: {},
    // Prix vu en rayon (fenetre): article choisi, magasin, prix, promotion.
    shelfUrl: '',
    shelf: { open: false, busy: false, error: '', step: 'form', choices: [], article: '', articleName: '', stores: [], store: '', fixedStore: false, price: '', unit: '', promo: false, until: '' },
    // Recherche tolerante et ecran maintenu allume en magasin.
    ranker: null,
    rankMemo: { q: null, list: [] },
    keepScreen: true,
    awake: false,
    screenOk: false,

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
        this.dayPrices = Boolean(config.dayPrices);
        this.aislesInit = config.aisles || {};
        this.shelfUrl = (this.$el && this.$el.dataset ? this.$el.dataset.shelfUrl : '') || '';
        this.version = this.state && this.state.version !== undefined ? this.state.version : null;
        this.ranker = buildSearch(this.items);
        this.screenOk = screenLockSupported();
        try { this.keepScreen = window.localStorage.getItem('courses-keep-screen') !== '0'; } catch (error) { /* reglage illisible: active par defaut */ }
        this.reading = this.advisedReading();
        this.whereOpen = window.matchMedia('(min-width: 1024px)').matches;
        this.family = this.items.some((item) => item.recent >= 2) ? 'usual' : 'all';
        try {
            const saved = JSON.parse(window.localStorage.getItem('courses-shop') || '{}');
            if (this.state && saved.list === this.state.list.id) {
                this.reading = saved.reading || this.advisedReading();
                this.mode = this.view === 'prepare' && saved.mode === 'shop' ? 'shop' : 'prepare';
            }
        } catch (error) { /* reglages illisibles: on repart des valeurs par defaut */ }
        this.fixReading();
        this.$watch('reading', () => this.remember());
        this.$watch('mode', () => { this.remember(); this.focusShop(); this.screen(); });
        this.focusShop();
        this.$watch('q', () => { this.limit = 48; });
        this.$watch('priceDialog', (open) => this.holdDialog('priceDialog', open));
        this.$watch('shelf.open', (open) => this.holdDialog('shelfDialog', open));
        // Une fiche modifiee dans la fenetre (nom, photo, contenance) change le catalogue: la page est relue a sa fermeture.
        window.addEventListener('course:changed', () => window.location.reload());
        if (this.state && this.state.list.refreshing) {
            this.poll();
        }
        // Le scanner de code-barres (templates/courses/_scan_dialog.html.twig) ajoute par cet evenement.
        // detail.result: la promesse de l'ajout (vrai s'il est fait ou garde pour plus tard), que le lecteur attend pour le dire.
        window.addEventListener('course:scan-add', (event) => {
            const detail = event.detail || {};
            detail.result = Promise.resolve(this.scanAdd(detail)).then(Boolean, () => false);
        });
        // Un prix vu en rayon saisi depuis le lecteur de code-barres: la liste est relue (ses prix ont change).
        window.addEventListener('course:shelf-saved', () => this.comeBack());
        this.offline = !window.navigator.onLine;
        window.addEventListener('online', () => { this.offline = false; this.comeBack(); });
        window.addEventListener('offline', () => { this.offline = true; });
        // Gestes en attente: retentes toutes les quinze secondes tant qu'il en reste.
        window.setInterval(() => { if (this.pendingCount > 0 && !this.syncing && window.navigator.onLine) this.flush(); }, 15000);
        this.restore();
        this.screen();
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

    // Fenetre ouverte: le focus y entre et y reste; fermee: il revient d'ou il venait.
    holdDialog(ref, open) {
        if (heldDialogs[ref]) {
            heldDialogs[ref]();
            delete heldDialogs[ref];
        }
        if (!open) return;
        const opener = document.activeElement;
        // Apres l'affichage: la fenetre et son contenu ne sont a l'ecran qu'une fois la page redessinee.
        this.$nextTick(() => window.requestAnimationFrame(() => {
            if (!this.$refs[ref] || heldDialogs[ref] || this.$refs[ref].getClientRects().length === 0) return;
            const release = holdFocus(this.$refs[ref]);
            // L'element d'origine est celui d'avant l'ouverture, pas celui que la fenetre vient de viser.
            heldDialogs[ref] = () => { release(); if (opener && opener.focus && document.contains(opener)) opener.focus(); };
        }));
    },
}, catalogue, server, gestures, offline, routes, shelf, prices));
