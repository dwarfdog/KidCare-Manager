import Alpine from 'alpinejs';
import { sessionExpired, showSessionExpired } from '../lib/session';
import { buildSearch } from '../lib/search';
import * as offlineQueue from '../lib/offline';
import { keepAwake, release as releaseScreen, supported as screenLockSupported } from '../lib/wakelock';
import { defaultUntil, lastStore, rememberStore, shelfBody, shelfProblem, today } from '../lib/shelf';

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
    poller: null,
    // Les appels partent un par un, dans l'ordre des gestes: une reponse ancienne ne peut pas ecraser une plus recente.
    queue: Promise.resolve(),
    waiting: 0,
    // Cases cochees a l'ecran dont l'enregistrement n'est pas encore revenu (identifiant de ligne => cochee).
    pendingChecks: {},

    // --- Sans reseau (proposition A) ---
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
    // Recherche tolerante (proposition I) et ecran maintenu allume en magasin.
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
        // Une fiche modifiee dans la fenetre (nom, photo, contenance) change le catalogue: la page est relue a sa fermeture.
        window.addEventListener('course:changed', () => window.location.reload());
        if (this.state && this.state.list.refreshing) {
            this.poll();
        }
        // Le scanner de code-barres (templates/courses/_scan_dialog.html.twig) ajoute par cet evenement.
        window.addEventListener('course:scan-add', (event) => this.scanAdd(event.detail || {}));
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

    // --- Catalogue -------------------------------------------------------------------------------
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

    call(url, body) {
        this.waiting += 1;
        this.busy = true;
        const run = () => this.dispatch(url, body).finally(() => {
            this.waiting -= 1;
            this.busy = this.waiting > 0;
        });
        const result = this.queue.then(run, run);
        this.queue = result.then(() => null, () => null);
        return result;
    },

    // Un geste part au serveur, sauf sans reseau (ou tant que des gestes plus anciens attendent): il est alors
    // applique a l'ecran et garde dans l'appareil, dans l'ordre. Ce qui ne se rejoue pas (renommer, terminer,
    // prix du jour...) demande le reseau.
    async dispatch(url, body) {
        const gestures = this.toGestures(url, body);
        const waiting = this.offline || this.pendingCount > 0;
        if (gestures && this.queueReady && waiting) {
            return this.enqueue(gestures);
        }
        if (waiting && this.queueReady) {
            // Les gestes plus anciens partent d'abord: sinon celui-ci passerait avant eux.
            if (this.offline || !(await this.flush())) {
                this.say('Cette action demande le réseau : elle sera possible à la reconnexion.', true);
                return false;
            }
        }
        return this.send(url, body, gestures);
    },

    async post(url, body) {
        const response = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': this.token, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(body || {}),
            // Mauvais reseau en magasin: sans reponse au bout de vingt secondes, le geste est traite comme sans reseau.
            signal: typeof AbortSignal !== 'undefined' && AbortSignal.timeout ? AbortSignal.timeout(20000) : undefined,
        });
        return { response, data: await response.json().catch(() => ({})) };
    },

    // Jeton de securite neuf, quand celui de la page n'a plus cours (session renouvelee entre-temps).
    async renewToken() {
        try {
            const response = await fetch(this.urls.token, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (sessionExpired(response)) showSessionExpired();
            if (!response.ok) return false;
            const data = await response.json();
            if (!data.token) return false;
            this.token = data.token;
            return true;
        } catch (error) {
            return false;
        }
    },

    async send(url, body, gestures) {
        try {
            let { response, data } = await this.post(url, body);
            this.offline = false;
            // Le geste est rejoue une fois avec un jeton neuf: rien a refaire a la main.
            if (response.status === 403 && data.stale && await this.renewToken()) {
                ({ response, data } = await this.post(url, body));
            }
            if (sessionExpired(response)) {
                showSessionExpired();
                return false;
            }
            if (!response.ok) {
                this.say(data.error || 'Cette action n\'a pas pu être enregistrée. Rechargez la page et réessayez.', true);
                return false;
            }
            const first = this.state === null;
            this.state = data;
            this.version = data.version !== undefined ? data.version : this.version;
            this.snapshot();
            // Une case cochee entre-temps, dont la reponse n'est pas encore revenue, reste cochee a l'ecran.
            for (const item of this.state.items) {
                if (item.id in this.pendingChecks) item.checked = this.pendingChecks[item.id];
            }
            if (first) this.remember();
            this.fixReading();
            return true;
        } catch (error) {
            // Reseau coupe: le geste est garde dans l'appareil s'il peut se rejouer plus tard.
            this.offline = true;
            // Sans reponse (delai depasse), on ne sait pas si le serveur a recu l'ajout: le rejouer pourrait le doubler.
            const unknown = error && (error.name === 'TimeoutError' || error.name === 'AbortError');
            if (gestures && this.queueReady && !(unknown && gestures.some((one) => one.op === 'add'))) return this.enqueue(gestures);
            this.say(gestures ? 'Le serveur ne répond pas : vérifiez la connexion, puis vérifiez votre liste.' : 'Cette action demande le réseau : elle sera possible à la reconnexion.', true);
            return false;
        }
    },

    // --- Sans reseau: file des gestes ------------------------------------------------------------

    // Le geste d'ecran (adresse + corps JSON) traduit en gestes rejouables par POST .../sync, ou null s'il demande le reseau.
    toGestures(url, body) {
        body = body || {};
        if (!this.state) return null;
        if (url === this.urls.add) {
            // Sans liste encore (la premiere ligne la cree), ou sans produit ni texte: seul le serveur sait faire.
            if (!body.list || (!body.key && !body.label)) return null;
            return [{ op: 'add', tempId: offlineQueue.newId(), key: body.key || null, label: body.label || null, quantity: body.quantity || 1, unit: body.unit || 'piece', article: body.article || null }];
        }
        const match = url.match(/\/items\/([^/?#]+)$/);
        if (!match) return null;
        const item = match[1];
        if (body.remove === true) return [{ op: 'remove', item }];
        const gestures = [];
        if ('unit' in body) gestures.push({ op: 'unit', item, unit: body.unit });
        if ('quantity' in body) gestures.push({ op: 'qty', item, quantity: body.quantity });
        if ('article' in body) gestures.push({ op: 'article', item, article: body.article || null });
        if ('checked' in body) {
            // En mode « Au magasin », la coche porte le magasin du bloc (elle apprend l'ordre de ses rayons) et l'heure du geste.
            const check = { op: body.checked ? 'check' : 'uncheck', item };
            if (body.store) check.store = body.store;
            if (body.at) check.at = body.at;
            gestures.push(check);
        }
        return gestures.length ? gestures : null;
    },

    async enqueue(gestures) {
        try {
            for (const gesture of gestures) {
                const entry = await offlineQueue.enqueue({ list: this.state.list.id, ...gesture });
                this.applyLocal(entry);
                this.pendingCount += 1;
            }
            this.snapshot();
        } catch (error) {
            this.say('Ce geste n\'a pas pu être gardé sur cet appareil.', true);
            return false;
        }
        if (window.navigator.onLine) this.scheduleFlush();
        return true;
    },

    scheduleFlush() {
        window.clearTimeout(this.flushTimer);
        this.flushTimer = window.setTimeout(() => this.flush(), 400);
    },

    quantityText(value) {
        return String(Math.round(value * 1000) / 1000).replace('.', ',');
    },

    // Applique un geste a la liste affichee, comme le ferait le serveur (sans recalculer les prix: ils reviennent a la reconnexion).
    applyLocal(gesture) {
        const items = this.state.items;
        const find = (id) => items.find((row) => row.id === id);
        if (gesture.op === 'add') {
            const catalog = gesture.key ? this.catalogItem(gesture.key) : null;
            const same = gesture.key ? items.find((row) => row.key === gesture.key && !row.checked && row.unit === gesture.unit && (row.article || null) === (gesture.article || null)) : null;
            if (items.some((row) => row.id === gesture.tempId)) return;
            if (same) {
                same.qty = Math.round((same.qty + gesture.quantity) * 1000) / 1000;
                same.qtyText = this.quantityText(same.qty);
            } else {
                const family = catalog && catalog.family !== null ? (this.families.find((one) => one.id === catalog.family) || {}).name : null;
                const line = {
                    id: gesture.tempId, key: gesture.key, name: catalog ? catalog.name : gesture.label, detail: '', free: !catalog,
                    qty: gesture.quantity, unit: gesture.unit, qtyText: this.quantityText(gesture.quantity), checked: false, image: catalog ? (catalog.image || null) : null,
                    family: family || 'Hors catalogue', familyId: catalog && catalog.family !== null ? catalog.family : null, article: null, prices: {}, olds: {}, best: null,
                };
                // Rangee avec les lignes de sa famille, comme le serveur le fait.
                let at = -1;
                items.forEach((row, index) => { if (row.family === line.family) at = index; });
                items.splice(at >= 0 ? at + 1 : items.length, 0, line);
            }
        } else {
            const line = find(gesture.item);
            if (!line) return;
            if (gesture.op === 'check') line.checked = true;
            else if (gesture.op === 'uncheck') line.checked = false;
            else if (gesture.op === 'qty') { line.qty = gesture.quantity; line.qtyText = this.quantityText(gesture.quantity); }
            else if (gesture.op === 'unit') line.unit = gesture.unit;
            else if (gesture.op === 'article') line.article = gesture.article;
            else if (gesture.op === 'remove') items.splice(items.indexOf(line), 1);
        }
        this.state.count = items.length;
        this.state.checked = items.filter((row) => row.checked).length;
    },

    // Copie de la liste telle que l'ecran la montre: elle sert a rouvrir la page sans reseau, gestes en attente compris.
    snapshot() {
        if (!this.queueReady || !this.state) return;
        try {
            offlineQueue.setMeta('state:' + this.state.list.id, { version: this.version, state: JSON.parse(JSON.stringify(this.state)) }).catch(() => null);
        } catch (error) { /* copie impossible: la page reste utilisable en ligne */ }
    },

    // A l'ouverture: la file de cet appareil est relue. Sans reseau, la page peut venir du cache (liste ancienne):
    // la derniere copie de la liste est reprise, puis les gestes en attente sont rejoues dessus.
    async restore() {
        if (!this.state) return;
        this.queueReady = await offlineQueue.available();
        if (!this.queueReady) return;
        const list = this.state.list.id;
        const pending = await offlineQueue.pending(list);
        this.pendingCount = pending.length;
        // navigator.onLine se trompe parfois (reseau present mais sans acces): l'envoi des gestes en attente tranche.
        if (!this.offline && pending.length === 0) {
            this.snapshot();
            return;
        }
        if (!this.offline && await this.flush()) return;
        const saved = await offlineQueue.getMeta('state:' + list).catch(() => null);
        if (saved && saved.state) {
            this.state = saved.state;
            this.version = saved.version;
            this.fixReading();
            return;
        }
        pending.forEach((gesture) => this.applyLocal(gesture));
    },

    // Le reseau revient: les gestes en attente partent, sinon la liste est relue (elle a pu changer ailleurs).
    async comeBack() {
        if (this.pendingCount > 0) {
            await this.flush();
            return;
        }
        if (!this.state || this.waiting > 0) return;
        try {
            const response = await fetch(this.listUrl('/state'), { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (sessionExpired(response)) {
                showSessionExpired(false);
                return;
            }
            if (!response.ok) return;
            const data = await response.json();
            if (this.waiting === 0 && this.pendingCount === 0) {
                this.state = data;
                this.version = data.version !== undefined ? data.version : this.version;
                this.fixReading();
                this.snapshot();
            }
        } catch (error) { /* toujours pas de reseau */ }
    },

    flush() {
        if (!this.flushing) {
            this.flushing = this.sync().finally(() => { this.flushing = null; });
        }
        return this.flushing;
    },

    // Envoie les gestes en attente. Vrai quand il n'en reste plus a envoyer.
    async sync() {
        if (!this.state || !this.queueReady) return true;
        const list = this.state.list.id;
        const pending = await offlineQueue.pending(list);
        this.pendingCount = pending.length;
        if (pending.length === 0) return true;
        this.syncing = true;
        try {
            const body = { base: this.version, gestures: pending.map(({ seq, list: ignored, ...gesture }) => gesture) };
            const url = this.syncUrl();
            let { response, data } = await this.post(url, body);
            if (response.status === 403 && data.stale && await this.renewToken()) {
                ({ response, data } = await this.post(url, body));
            }
            if (sessionExpired(response)) {
                // Les gestes restent dans l'appareil: ils partiront apres la reconnexion.
                showSessionExpired(false);
                return false;
            }
            if (!response.ok) {
                this.say(data.error || 'La liste n\'a pas pu être synchronisée : vos gestes restent sur cet appareil.', true);
                return false;
            }
            this.offline = false;
            const rejected = data.rejected || [];
            await offlineQueue.remove([...(data.applied || []), ...rejected.map((row) => row.id)]);
            if (data.idMap) await offlineQueue.rename(data.idMap);
            // Un geste refuse (ligne retiree ailleurs, liste archivee...): dit, jamais perdu en silence.
            rejected.forEach((row) => this.note(row));
            if (data.state) {
                this.state = data.state;
                this.version = data.state.version !== undefined ? data.state.version : this.version;
            }
            const rest = await offlineQueue.pending(list);
            this.pendingCount = rest.length;
            // Ce qui a ete fait pendant l'envoi est rejoue sur la liste du serveur.
            rest.forEach((gesture) => this.applyLocal(gesture));
            this.fixReading();
            this.snapshot();
            if (rest.length > 0) this.scheduleFlush();
            return rest.length === 0;
        } catch (error) {
            this.offline = true;
            return false;
        } finally {
            this.syncing = false;
        }
    },

    // Le scanner de code-barres demande d'ajouter un produit (ou un article libre).
    scanAdd(detail) {
        if (detail.key) return this.add(this.catalogItem(detail.key) || { key: detail.key, name: '' });
        if (detail.label) {
            this.freeLabel = detail.label;
            return this.addFree();
        }
        return null;
    },

    // Ecran maintenu allume en magasin (si l'utilisateur ne l'a pas coupe): relache en quittant le mode.
    async screen() {
        try { window.localStorage.setItem('courses-keep-screen', this.keepScreen ? '1' : '0'); } catch (error) { /* rien */ }
        if (this.mode === 'shop' && this.keepScreen) {
            this.awake = await keepAwake();
        } else {
            await releaseScreen();
            this.awake = false;
        }
    },

    // Adresse de synchronisation (config.urls.sync), l'identifiant de la liste remplaçant l'identifiant nul.
    syncUrl() {
        return this.urls.sync ? this.urls.sync.replace(ZERO, this.state.list.id) : this.listUrl('/sync');
    },

    // Un geste refuse par le serveur (invalid, archived, missing, conflict): le message du serveur est montre, jamais perdu en silence.
    note(row) {
        const fallback = {
            invalid: 'Un geste fait sans réseau n\'a pas été compris par le serveur : il a été ignoré.',
            archived: 'Cette liste est archivée : un geste fait sans réseau n\'a pas été appliqué.',
            missing: 'Une ligne avait été retirée entre-temps : le geste fait sans réseau sur cette ligne a été ignoré.',
            conflict: 'Un geste plus récent fait ailleurs l\'a emporté : votre geste fait sans réseau a été ignoré.',
        };
        const text = row.message || fallback[row.reason] || 'Un geste fait sans réseau n\'a pas pu être appliqué.';
        if (!this.notes.some((one) => one.text === text)) this.notes.push({ text, reason: row.reason || '' });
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

    // Le « + » d'une carte: la ligne deja dans la liste augmente d'un pas, dans son unite a elle.
    more(item) {
        const line = this.lineOf(item.key);
        return line ? this.bump(line, 1) : this.add(item);
    },

    setUnit(line, unit) {
        const quantity = unit === 'piece' ? Math.max(1, Math.round(line.qty)) : (unit === 'g' ? 500 : 1);
        return this.call(this.listUrl('/items/' + line.id), { unit, quantity: unit === line.unit ? line.qty : quantity });
    },

    setArticle(line, article) {
        return this.call(this.listUrl('/items/' + line.id), { article });
    },

    // `store`: identifiant du magasin dont le bloc contient la ligne (mode « Au magasin » seulement).
    async toggle(line, store) {
        const wanted = !line.checked;
        const id = line.id;
        line.checked = wanted;
        this.pendingChecks[id] = wanted;
        const body = { checked: wanted, at: new Date().toISOString() };
        if (store && this.mode === 'shop') body.store = store;
        const ok = await this.call(this.listUrl('/items/' + id), body);
        const latest = this.pendingChecks[id] === wanted;
        if (latest) delete this.pendingChecks[id];
        if (!ok && latest) {
            // Non enregistre: la case revient a son etat d'avant, pour que l'ecran dise vrai.
            const current = this.listItems.find((row) => row.id === id);
            if (current) current.checked = !wanted;
        }
        return ok;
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

    // --- Lectures: un parcours en un, deux ou trois magasins, ou tout dans un magasin choisi -----------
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

    storeChain(id) {
        const store = this.stores.find((row) => row.id === id);
        return store ? store.chain : '';
    },

    money(value) {
        return new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'EUR' }).format(value || 0);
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
                total: lines.reduce((sum, line) => sum + line.prices[id].total, 0),
                left: lines.filter((line) => !line.checked).length,
                families: this.groupLines(lines, id),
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
                families: this.groupLines(rest),
            });
        }
        return sections;
    },

    // --- Prix vu en rayon ------------------------------------------------------------------------
    // Saisie en deux gestes depuis une ligne de la liste en mode « Au magasin »: le bouton « Prix vu » de la ligne, puis le prix.
    // Un prix vu en rayon porte sur un ARTICLE precis et un magasin (le magasin du bloc). Une ligne n'ayant qu'un nom usuel
    // fait d'abord choisir l'article; une ligne hors catalogue ne propose pas la saisie.
    canShelf(line) {
        return Boolean(line && line.key && !line.free && this.shelfUrl !== '');
    },

    // Articles parmi lesquels choisir pour une ligne: celui qui est fixe, sinon ceux du nom usuel (catalogue de la config).
    shelfArticles(line) {
        const item = this.catalogItem(line.key);
        const all = item ? item.articles : [];
        return line.article ? all.filter((article) => article.id === line.article) : all;
    },

    openShelf(line, store) {
        if (!this.canShelf(line)) return;
        let articles = this.shelfArticles(line);
        if (articles.length === 0 && line.article) articles = [{ id: line.article, name: line.name }];
        if (articles.length === 0) {
            this.say('Cette ligne n\'a pas d\'article précis auquel rattacher un prix : ouvrez sa fiche.', true);
            return;
        }
        const known = store ? this.stores.some((row) => row.id === store) : false;
        const last = lastStore();
        this.shelf = {
            open: true, busy: false, error: '',
            step: articles.length > 1 ? 'article' : 'form',
            choices: articles,
            article: articles.length === 1 ? articles[0].id : '',
            articleName: articles.length === 1 ? (articles[0].name || line.name) : '',
            stores: this.stores,
            store: known ? store : (this.stores.some((row) => row.id === last) ? last : ''),
            fixedStore: known,
            price: '', unit: '', promo: false, until: '',
        };
    },

    chooseShelfArticle(article) {
        this.shelf.article = article.id;
        this.shelf.articleName = article.name;
        this.shelf.step = 'form';
    },

    closeShelf() {
        this.shelf.open = false;
    },

    // Cocher « promotion » propose la fin: aujourd'hui + 7 jours.
    shelfPromo() {
        this.shelf.until = this.shelf.promo ? (this.shelf.until || defaultUntil()) : '';
    },

    shelfToday() {
        return today();
    },

    async saveShelf() {
        const shelf = this.shelf;
        const problem = shelfProblem(shelf);
        if (problem) {
            shelf.error = problem;
            return;
        }
        if (this.offline) {
            shelf.error = 'Un prix vu en rayon demande le réseau : réessayez dès que la connexion est revenue.';
            return;
        }
        shelf.busy = true;
        shelf.error = '';
        try {
            const url = this.shelfUrl.replace(ZERO, shelf.article);
            const body = shelfBody(shelf);
            let { response, data } = await this.post(url, body);
            if (response.status === 403 && await this.renewToken()) {
                ({ response, data } = await this.post(url, body));
            }
            if (sessionExpired(response)) {
                showSessionExpired();
                return;
            }
            if (!response.ok) {
                shelf.error = response.status === 404 ? 'Cet article n\'existe plus : rechargez la page.'
                    : (response.status === 403 ? 'Jeton de sécurité périmé : rechargez la page.' : (data.error || 'Le prix n\'a pas pu être enregistré.'));
                return;
            }
            rememberStore(shelf.store);
            this.say(data.message || 'Prix enregistré.');
            shelf.open = false;
            // Les prix ont change: la liste est relue.
            await this.comeBack();
        } catch (error) {
            this.offline = !window.navigator.onLine;
            shelf.error = 'Le serveur ne répond pas : vérifiez la connexion, puis réessayez.';
        } finally {
            shelf.busy = false;
        }
    },

    // --- Prix du jour ----------------------------------------------------------------------------
    openPrices() {
        const preferred = this.readingStores;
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
                if (sessionExpired(response)) {
                    window.clearInterval(this.poller);
                    showSessionExpired(false);
                }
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
            if (sessionExpired(response)) showSessionExpired(false);
            this.$refs.result.innerHTML = response.ok ? await response.text() : '<p class="px-5 py-6 text-center text-sm text-rose-700">La comparaison n\'a pas pu être chargée.</p>';
        } catch (error) {
            this.$refs.result.innerHTML = '<p class="px-5 py-6 text-center text-sm text-rose-700">Le serveur ne répond pas.</p>';
        } finally {
            this.loading = false;
        }
    },
}));
