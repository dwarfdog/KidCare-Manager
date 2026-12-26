import Alpine from 'alpinejs';
import { supported as screenLockSupported } from '../lib/wakelock';
import { holdFocus, isTop } from '../lib/dialog';
import { current as networkState } from '../lib/network';
import { departed } from '../lib/device';
import { compose } from './shop/compose';
import catalogue from './shop/catalogue';
import variants from './course_variants';
import server from './shop/server';
import gestures from './shop/gestures';
import offline from './shop/offline';
import routes from './shop/routes';
import shelf from './shop/shelf';
import prices from './shop/prices';
import pricing from './shop/pricing';
import print from './shop/print';
import panels from './shop/panels';
import rebuy from './shop/rebuy';
import budget from './shop/budget';
import deals from './shop/deals';

// Ecran de preparation des courses (templates/courses/prepare.html.twig). Le catalogue arrive une fois avec la page
// (familles, sous-categories, noms usuels et leurs prix par enseigne): il est filtre ici, sans retour au serveur.
// Chaque geste sur la liste part en JSON vers App\Controller\CourseShopController, qui rend la liste rechiffree. Le
// composant est assemble de parties rangees par sujet dans assets/alpine/shop/: ce fichier porte l'etat de l'ecran et
// sa mise en route; les parties portent le catalogue, l'envoi au serveur, les gestes sur la liste, le mode sans reseau,
// les lectures de la liste, le prix vu en rayon et les prix du jour.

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
    tabScroll: {},
    // Lecture en cours: 'r1', 'r2' ou 'r3' (parcours en un, deux ou trois magasins), ou l'identifiant d'un magasin
    // (tout chez lui).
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
    // Dernier geste sur toute la liste reste sans reponse du serveur: { id, screen } (wholeGesture()).
    asked: null,
    failing: false,

    // Sans reseau, chaque geste est applique a l'ecran et garde dans IndexedDB (assets/lib/offline.js); a la
    // reconnexion tout part dans l'ordre vers POST /courses/shop/replay (assets/lib/courses_sync.js), qui applique
    // chaque action une seule fois. « pendingCount »: tout ce qui attend sur l'appareil, pas seulement cette liste.
    offline: false,
    syncing: false,
    pendingCount: 0,
    queueReady: false,
    flushing: null,
    flushTimer: null,
    version: null,
    // Releve des prix garde sur l'appareil (par fiche du catalogue): il chiffre une ligne ajoutee sans reseau.
    priceBook: null,
    // Reglages des parcours (magasins au plus, gain minimal), pour une liste creee sans reseau.
    planRules: {},
    // Ce que la synchronisation a refuse ou laisse de cote: message affiche jusqu'a sa lecture.
    notes: [],
    // Ordre des rayons appris par magasin (config.aisles); state.aisles, plus recent, le remplace.
    aislesInit: {},
    // Prix vu en rayon (fenetre): article choisi, magasin, prix, promotion.
    shelfUrl: '',
    shelf: { open: false, busy: false, error: '', step: 'form', choices: [], article: '', articleName: '', stores: [], store: '', fixedStore: false, price: '', unit: '', promo: false, until: '' },
    // Ecran maintenu allume en magasin.
    keepScreen: true,
    awake: false,
    screenOk: false,

    init() {
        const config = JSON.parse(document.getElementById('course-shop-config').textContent);
        this.view = config.view;
        this.loadCatalogue(config.catalog);
        this.stores = config.stores;
        this.state = config.state;
        this.token = config.token;
        this.urls = config.urls;
        this.dayPrices = Boolean(config.dayPrices);
        this.aislesInit = config.aisles || {};
        this.planRules = config.rules || {};
        this.loadRebuy(config.rebuy);
        this.loadBudget(config.budget);
        this.loadDeals(config.deals);
        this.addPanel('rebuy');
        this.addPanel('deals');
        this.watchDay();
        this.shelfUrl = (this.$el && this.$el.dataset ? this.$el.dataset.shelfUrl : '') || '';
        this.version = this.state && this.state.version !== undefined ? this.state.version : null;
        this.screenOk = screenLockSupported();
        try { this.keepScreen = window.localStorage.getItem('courses-keep-screen') !== '0'; } catch (error) { /* Reglage illisible: active par defaut. */ }
        this.reading = this.advisedReading();
        this.whereOpen = window.matchMedia('(min-width: 64em)').matches;
        this.family = this.items.some((item) => item.usual) ? 'usual' : 'all';
        this.openCatalogue();
        try {
            const saved = JSON.parse(window.localStorage.getItem('courses-shop') || '{}');
            if (this.state && saved.list === this.state.list.id) {
                this.reading = saved.reading || this.advisedReading();
                this.mode = this.view === 'prepare' && saved.mode === 'shop' ? 'shop' : 'prepare';
            }
        } catch (error) { /* Reglages illisibles: valeurs par defaut appliquees. */ }
        this.fixReading();
        this.$watch('reading', () => this.remember());
        this.$watch('mode', () => { this.remember(); this.focusShop(); this.screen(); });
        this.focusShop();
        this.$watch('q', () => { this.limit = 48; this.pinned = null; });
        this.$watch('priceDialog', (open) => this.holdDialog('priceDialog', open, () => { this.priceDialog = false; }));
        this.$watch('resultDialog', (open) => this.holdDialog('resultDialog', open, () => { this.resultDialog = false; }));
        this.$watch('shelf.open', (open) => this.holdDialog('shelfDialog', open, () => this.closeShelf()));
        this.$watch('freeOpen', (open) => this.holdDialog('freeDialog', open, () => { this.freeOpen = false; }, 'freeShop'));
        // Page laissee ouverte la nuit: les prix du web et les offres finies de la veille ne comptent plus.
        this.$watch('panelDay', () => this.fixReading());
        // Une fiche modifiee dans la fenetre (nom, photo, contenance) change le catalogue: il est relu sur place a sa
        // fermeture.
        window.addEventListener('course:changed', (event) => this.refreshCatalogue((event.detail && event.detail.touched) || []));
        // Une action du catalogue gardee sur l'appareil (fiche modifiee sans reseau): le catalogue la montre, le
        // compteur suit.
        window.addEventListener('courses:en-attente', () => { this.markPending(); this.recount(); });
        if (this.state && this.state.list.refreshing) {
            this.poll();
        }
        // Le scanner de code-barres (templates/courses/_scan_dialog.html.twig) ajoute par cet evenement. detail.result:
        // la promesse de l'ajout (vrai s'il est fait ou garde pour plus tard; un texte s'il differe de la demande), que le lecteur attend pour le dire.
        window.addEventListener('course:scan-add', (event) => {
            const detail = event.detail || {};
            detail.result = Promise.resolve(this.scanAdd(detail)).then((ok) => (ok === 'note' ? this.notes[this.notes.length - 1].text : Boolean(ok)), () => false);
        });
        // Un prix vu en rayon saisi depuis le lecteur de code-barres: la liste est relue (ses prix ont change).
        window.addEventListener('course:shelf-saved', () => this.comeBack());
        // L'etat du reseau vient de vraies requetes (assets/lib/network.js), pas de navigator.onLine: sur le reseau
        // mobile le telephone se dit en ligne alors que le serveur local est injoignable. L'evenement peut repeter le
        // meme etat; au retour du reseau, les gestes en attente partent ou la liste est relue.
        this.offline = networkState().online === false || window.navigator.onLine === false;
        window.addEventListener('reseau:etat', (event) => {
            const online = event.detail ? event.detail.online : null;
            if (online === false) {
                this.offline = true;
            } else if (online === true && this.offline) {
                this.offline = false;
                this.comeBack();
            }
        });
        // Le bandeau de l'application (assets/controllers/network_controller.js) suit l'envoi, et le declenche par ici.
        this.$watch('syncing', (sending) => window.dispatchEvent(new CustomEvent('reseau:envoi', { detail: { sending } })));
        this.announce();
        // Gestes en attente: retentes toutes les quinze secondes tant qu'il en reste et que le serveur repond.
        window.setInterval(() => { if (this.pendingCount > 0 && !this.syncing && !this.offline) this.flush(); }, 15000);
        this.watchPrint();
        // Des gestes attendent le reseau: les parcours et leurs totaux suivent, calcules sur l'appareil.
        this.$watch('planKey', () => this.fixReading());
        this.watchReturn();
        this.restore().then(() => this.rebuyCopies());
        this.screen();
    },

    // Telephone: les trois vues de l'ecran, dans une seule rangee (templates/courses/prepare.html.twig).
    get tab() {
        return this.mode === 'shop' ? 'shop' : this.pane;
    },

    // Chaque vue retrouve l'endroit ou elle a ete laissee.
    goTab(name) {
        if (name === this.tab) return;
        this.tabScroll[this.tab] = window.scrollY;
        this.mode = name === 'shop' ? 'shop' : 'prepare';
        if (name !== 'shop') this.pane = name;
        this.$nextTick(() => window.scrollTo(0, this.tabScroll[name] || 0));
    },

    // En magasin, sur un petit ecran, les onglets de Courses s'effacent: il ne reste que la liste.
    focusShop() {
        document.body.classList.toggle('course-shopping', this.mode === 'shop');
    },

    remember() {
        if (!this.state || departed()) return;
        try {
            window.localStorage.setItem('courses-shop', JSON.stringify({ list: this.state.list.id, reading: this.reading, mode: this.mode }));
        } catch (error) { /* Stockage indisponible. */ }
    },

    // Echap ne ferme que la fenetre du dessus.
    onTop(ref) {
        return isTop(this.$refs[ref]);
    },

    // Fenetre ouverte: le focus y entre (sur « first », ou son premier element) et y reste; fermee: il revient d'ou il
    // venait.
    holdDialog(ref, open, close, first) {
        if (heldDialogs[ref]) {
            heldDialogs[ref]();
            delete heldDialogs[ref];
        }
        if (!open) return;
        const opener = document.activeElement;
        // Apres l'affichage: la fenetre et son contenu ne sont a l'ecran qu'une fois la page redessinee.
        this.$nextTick(() => window.requestAnimationFrame(() => {
            if (!this.$refs[ref] || heldDialogs[ref] || this.$refs[ref].getClientRects().length === 0) return;
            const release = holdFocus(this.$refs[ref], first ? this.$refs[first] : undefined, close);
            // L'element d'origine est celui d'avant l'ouverture, pas celui que la fenetre vient de viser.
            heldDialogs[ref] = () => { release(); if (opener && opener.focus && document.contains(opener)) opener.focus(); };
        }));
    },
}, catalogue, variants, server, gestures, offline, routes, shelf, prices, pricing, print, panels, rebuy, budget, deals));
