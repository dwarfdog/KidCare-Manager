import { sessionExpired, showSessionExpired } from '../../lib/session';
import * as offlineQueue from '../../lib/offline';
import { current as networkState, report as reportNetwork } from '../../lib/network';
import { flushAll } from '../../lib/courses_sync';
import { keepAwake, release as releaseScreen } from '../../lib/wakelock';
import { ask as confirmAsk } from '../../lib/confirm';
import { dayText } from '../../lib/days';
import { today as isoToday } from '../../lib/shelf';
import { departed } from '../../lib/device';
import { pricesOn } from './prices';
import { MAX_QUANTITY, QUANTITY } from './shared';

// Delai minimal entre deux relectures de la liste dues au retour de la page au premier plan.
const REREAD_EVERY = 15000;

// « Mes courses » sans reseau: les gestes sont appliques a l'ecran, gardes dans l'appareil
// (lib/offline.js) et envoyes dans l'ordre au retour du reseau; l'ecran reste allume en magasin.
// Une liste peut etre creee, renommee et archivee sans reseau; une ligne ajoutee sans reseau prend ses prix dans le
// releve garde sur l'appareil (« prix »: une copie de GET /courses/shop/price-book). L'envoi est celui de toute
// l'application (lib/courses_sync.js, flushAll): cet ecran y prend l'etat de sa liste (evenement « courses:rejoue »).
// Une partie du composant Alpine « courseShop » (assets/alpine/course_shop.js): « this » est le composant entier.
export default {
    // Ligne provisoire => ligne de l'ecran qui a recu son ajout.
    aliases: {},

    // Le geste d'ecran (adresse + corps JSON) traduit en gestes rejouables par POST /courses/shop/replay, ou null s'il
    // demande le reseau.
    toGestures(url, body) {
        body = body || {};
        if (!this.state) return null;
        if (url === this.urls.add) {
            // Sans produit ni texte: rien a garder. (Sans liste encore, elle est creee sur l'appareil:
            // createLocalList.)
            if (!body.key && !body.label) return null;
            // L'identifiant de l'ajout est celui deja envoye au serveur (server.js, dispatch): rejoue, il ne compte
            // qu'une fois.
            return [{ ...(body.id ? { id: body.id } : {}), ...(body.at ? { at: body.at } : {}), op: 'add', tempId: offlineQueue.newId(), key: body.key || null, label: body.label || null, ...(body.name ? { name: body.name } : {}), quantity: body.quantity || 1, unit: body.unit || 'piece', article: body.article || null }];
        }
        if (url === this.listUrl('')) {
            // Renommer la liste se rejoue (avec le nom d'avant, pour ne rien ecraser); terminer, tout decocher...
            // demandent le reseau.
            const name = typeof body.name === 'string' ? body.name.trim() : '';
            return Object.keys(body).length === 1 && name !== '' ? [{ op: 'list.rename', name, base: { name: this.state.list.name } }] : null;
        }
        const match = url.match(/\/items\/([^/?#]+)$/);
        if (!match) return null;
        const item = match[1];
        // Un identifiant par geste, connu du serveur des l'envoi en ligne (server.js, « ids »), et l'heure ou il a ete
        // fait. « label »: le nom de la ligne, pour le message du serveur si elle a ete retiree entre-temps.
        const known = this.listItems.find((row) => row.id === item);
        // « own »: la ligne de l'ecran n'est que l'ajout fait sans reseau; le serveur l'a peut-etre joint a une autre.
        // « checked »: la coche d'avant ce geste; celle d'une coche ou d'une decoche est deja changee a l'ecran (toggle()).
        const own = known && known.own ? { own: { add: known.own, quantity: known.qty, unit: known.unit, checked: 'checked' in body ? !body.checked : Boolean(known.checked) } } : {};
        const gesture = (op, fields = {}) => ({ id: this.gestureId(), ...(body.at ? { at: body.at } : {}), op, item, ...(known && known.name ? { label: known.name } : {}), ...own, ...fields });
        if (body.remove === true) {
            const shown = body.shown || (known ? { quantity: known.qty, unit: known.unit } : null);
            return [gesture('remove', shown ? { shown, checked: Boolean(body.stepChecked) } : {})];
        }
        if (typeof body.type === 'string') {
            // Le produit choisi est deja sur la liste: le serveur reunirait les deux lignes, et les gestes suivants sur
            // celle-ci seraient perdus. Ce choix-la demande le reseau.
            const line = this.listItems.find((row) => row.id === item);
            return line && !this.typeTwin(line, body.type) ? [gesture('type', { type: body.type })] : null;
        }
        const gestures = [];
        // « shown »: ce que l'ecran montrait; la ligne a change ailleurs, l'unite n'est pas changee. La quantite choisie avec
        // l'unite porte la nouvelle: les deux gestes vont ensemble.
        if ('unit' in body) gestures.push(gesture('unit', { unit: body.unit, ...(known ? { shown: { quantity: known.qty, unit: known.unit } } : {}) }));
        if ('step' in body) gestures.push(gesture('step', { delta: body.step, unit: body.stepUnit, checked: body.stepChecked }));
        // Apres un changement d'unite, la part est deja dans la nouvelle.
        if ('quantity' in body) gestures.push(gesture('qty', { quantity: body.quantity, ...('unit' in body ? { unit: body.unit } : {}), ...(own.own && 'unit' in body ? { own: { ...own.own, unit: body.unit } } : {}) }));
        if ('article' in body) gestures.push(gesture('article', { article: body.article || null }));
        if ('checked' in body) {
            // En mode « En magasin », la coche porte le magasin du bloc (elle apprend l'ordre de ses rayons). « shown »:
            // la quantite a l'ecran, celle qui est prise si la ligne augmente ailleurs avant l'envoi.
            const shown = body.checked && known ? { shown: { quantity: known.qty, unit: known.unit } } : {};
            gestures.push(gesture(body.checked ? 'check' : 'uncheck', { ...(body.store ? { store: body.store } : {}), ...(!body.checked && body.with ? { with: body.with } : {}), ...shown }));
        }
        return gestures.length ? gestures : null;
    },

    // Identifiant d'un geste, fabrique avant son premier envoi.
    gestureId() {
        return offlineQueue.newId();
    },

    async enqueue(gestures) {
        this.asked = null;
        try {
            for (const gesture of gestures) {
                const entry = await offlineQueue.enqueue({ list: this.state.list.id, ...gesture });
                // Garde sous le vrai identifiant de la ligne alors que l'ecran montre encore le provisoire (envoi en
                // cours): le geste s'applique a la ligne affichee.
                this.applyLocal({ ...entry, ...(gesture.item ? { item: gesture.item } : {}), ...(gesture.with ? { with: gesture.with } : {}) });
                this.pendingCount += 1;
            }
            this.snapshot();
        } catch (error) {
            this.say(await offlineQueue.notKept('Ce geste n\'a pas pu être gardé sur cet appareil', error), true);
            return false;
        }
        if (!this.offline) this.scheduleFlush();
        return true;
    },

    // Tout ce qui attend l'envoi sur cet appareil (toutes listes, catalogue, prix en rayon, photos): tant qu'il en
    // reste, un nouveau geste se range derriere, pour partir dans l'ordre.
    async recount() {
        try { this.pendingCount = await offlineQueue.count(); } catch (error) { /* File illisible. */ }
        return this.pendingCount;
    },

    // Le bandeau de l'application et les autres ecrans passent par ici pour envoyer quand une liste est affichee:
    // l'ecran suit l'envoi (« syncing ») et demande l'etat de sa liste.
    announce() {
        window.courseShopSync = { list: this.state ? this.state.list.id : null, flush: () => this.flush(), flushAll: () => this.sendAll() };
        // Le bandeau se redit: sur cet ecran, les gestes faits sans reseau sont gardes.
        window.dispatchEvent(new CustomEvent('reseau:attente'));
    },

    scheduleFlush() {
        window.clearTimeout(this.flushTimer);
        this.flushTimer = window.setTimeout(() => this.flush(), 400);
    },

    // Listes creees, renommees, archivees sans reseau.

    // Une liste vide, telle que le serveur la rendrait, sous un identifiant provisoire (« tmp-... »): le serveur
    // donnera le vrai a l'envoi, et les gestes faits entre-temps suivront. « first »: l'identifiant d'un ajout deja
    // envoye, dont la reponse s'est perdue: si le serveur l'a recu et a cree sa liste, c'est elle qui est reprise.
    async createLocalList(name, first = null) {
        const tempId = 'tmp-' + offlineQueue.newId();
        const day = new Date().toLocaleDateString('fr-FR');
        const label = (name || '').trim() || 'Courses du ' + day;
        const rules = this.planRules || {};
        const previous = this.state || {};
        try {
            await offlineQueue.enqueue({ op: 'list.create', tempId, name: label, ...(first ? { first } : {}) });
        } catch (error) {
            this.say(await offlineQueue.notKept('La liste n\'a pas pu être créée sur cet appareil', error), true);
            return false;
        }
        this.state = {
            list: { id: tempId, name: label, created: day, completed: false, archived: false, refreshing: false, refreshedAt: null, note: null },
            items: [], single: [], routes: [], advised: 0, stale: [], unpriced: [], count: 0, checked: 0, version: 0,
            maxStores: previous.maxStores || rules.maxStores || 2, minGain: previous.minGain !== undefined ? previous.minGain : (rules.minGain !== undefined ? rules.minGain : 0),
            aisles: previous.aisles || this.aislesInit || {},
            budget: this.budget, day: isoToday(),
        };
        this.version = 0;
        this.mode = 'prepare';
        offlineQueue.setMeta('courante', tempId).catch(() => null);
        this.announce();
        await this.recount();
        this.remember();
        this.fixReading();
        this.snapshot();
        return true;
    },

    // « Nouvelle liste » du menu: en ligne, le lien mene au formulaire; sans reseau, la liste est creee ici.
    async newList(event) {
        if (!this.offline || !this.queueReady) return;
        event.preventDefault();
        if (await this.createLocalList('')) this.say('Nouvelle liste créée sur cet appareil : elle sera envoyée au retour du réseau. Son nom se change en haut de l\'écran.');
    },

    // « Archiver cette liste »: gardee comme une action (elle part tout de suite en ligne, au retour du reseau sinon).
    async archiveList() {
        if (!this.state || !this.queueReady) {
            this.say('Cette action demande le réseau : elle sera possible à la reconnexion.', true);
            return;
        }
        if (!(await confirmAsk('Archiver cette liste ?', '« ' + this.state.list.name + ' » quittera vos listes en cours. Elle restera consultable dans « Toutes les listes ».', 'Archiver'))) return;
        const list = this.state.list.id;
        try {
            // La liste telle qu'elle est montree: si le compteur du serveur a avance par des gestes d'ici dont la
            // reponse s'est perdue, il indique qu'aucune autre modification n'a eu lieu.
            const lines = this.state.items.map((line) => ({ id: line.id, qty: line.qty, unit: line.unit, checked: Boolean(line.checked), article: line.article || null }));
            await offlineQueue.enqueue({ op: 'list.archive', list, base: { version: this.version, name: this.state.list.name, completed: Boolean(this.state.list.completed), lines } });
            this.state.list.archived = true;
            this.snapshot();
            await offlineQueue.setMeta('courante', null);
        } catch (error) {
            this.say(await offlineQueue.notKept('L\'archivage n\'a pas pu être gardé sur cet appareil', error), true);
            return;
        }
        this.state = null;
        this.mode = 'prepare';
        this.announce();
        await this.recount();
        if (this.offline) {
            this.say('Liste archivée sur cet appareil : ce sera envoyé au retour du réseau.');
            return;
        }
        await this.flush();
        // En ligne: retour a « Mes courses », qui montre la liste en cours suivante (ou aucune).
        window.location.href = this.urls.token.replace(/\/shop\/token$/, '');
    },

    // Prix gardes sur l'appareil, pour chiffrer une ligne ajoutee ou un article choisi sans reseau.

    // En ligne: le releve est relu et garde; sans reseau: celui de la derniere fois.
    async loadPriceBook() {
        if (!this.queueReady) return;
        if (!this.offline && this.urls.priceBook) {
            try {
                const response = await fetch(this.urls.priceBook, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                const data = response.ok ? await response.json().catch(() => null) : null;
                if (data && data.entries) {
                    this.priceBook = data.entries;
                    offlineQueue.setMeta('prix', { at: Date.now(), entries: data.entries }).catch(() => null);
                    return;
                }
            } catch (error) { /* Pas de reseau: la copie. */ }
        }
        const kept = await offlineQueue.getMeta('prix').catch(() => null);
        if (kept && kept.entries) this.priceBook = kept.entries;
    },

    // Les prix d'une fiche (et d'un article precis, s'il est choisi) tels que le serveur les a chiffres pour une
    // unite: l'ecran recalcule le total pour la quantite de la ligne (pricing.js, lineTotal).
    bookPrices(key, article) {
        const entry = key && this.priceBook ? this.priceBook[key] : null;
        if (!entry) return { prices: {}, olds: {}, uncosted: {}, byUnit: {}, best: null, recorded: null, later: [] };
        const of = (one) => (article && one.articles && one.articles[article]) || one;
        const copy = (value) => JSON.parse(JSON.stringify(value || {}));
        const side = (rows) => ({ prices: copy(rows.prices), olds: copy(rows.olds), uncosted: copy(rows.uncosted), byUnit: copy(rows.byUnit), best: rows.best || null });
        // Les offres finies depuis le releve n'y comptent plus; celles qui finiront plus tard suivront la ligne.
        const { now, later } = pricesOn(entry.later, isoToday());
        return { ...side(of(now || entry)), recorded: null, later: later.map((one) => ({ from: one.from, ...side(of(one)) })), pricedQty: 1, pricedUnit: entry.unit || 'piece' };
    },

    // Nom de l'article choisi pour une ligne, lu dans le catalogue de l'ecran.
    articleDetail(key, article) {
        const item = article ? this.catalogItem(key) : null;
        const found = item ? item.articles.find((one) => one.id === article) : null;
        return found ? found.name : '';
    },

    // Meme ecriture que le serveur (CourseUnits::quantity): « 3 » pour des pieces, « 0,5 kg » pour un poids.
    quantityText(value, unit) {
        const number = QUANTITY.format(Math.round(value * 1000) / 1000).replace(/\s/g, ' ');
        return !unit || unit === 'piece' ? number : number + ' ' + unit;
    },

    // Applique un geste a la liste affichee, comme le ferait le serveur. Les prix d'une ligne ajoutee, ou dont
    // l'article change, viennent du releve garde sur l'appareil; le serveur les redonnera a l'envoi.
    applyLocal(gesture) {
        if (gesture.op === 'list.rename') {
            this.state.list.name = gesture.name;
            return;
        }
        if (gesture.op === 'list.archive') {
            this.state.list.archived = true;
            return;
        }
        if (!offlineQueue.GESTURES.includes(gesture.op)) return;
        const items = this.state.items;
        const find = (id) => items.find((row) => row.id === id) || items.find((row) => row.id === this.aliases[id]);
        if (gesture.op === 'add') {
            const catalog = gesture.key ? this.catalogItem(gesture.key) : null;
            const same = gesture.key ? items.find((row) => row.key === gesture.key && !row.checked && row.unit === gesture.unit && (row.article || null) === (gesture.article || null)) : null;
            if (items.some((row) => row.id === gesture.tempId)) return;
            if (same) {
                this.aliases[gesture.tempId] = same.id;
                const sum = Math.round((same.qty + gesture.quantity) * 1000) / 1000;
                same.qty = Math.min(sum, MAX_QUANTITY);
                if (sum > MAX_QUANTITY) this.note({ reason: 'quantity', message: 'La quantité d\'une ligne ne dépasse pas 9 999 : « ' + same.name + ' » reste à 9 999.' });
                same.qtyText = this.quantityText(same.qty, same.unit);
            } else {
                const family = catalog && catalog.family !== null ? (this.families.find((one) => one.id === catalog.family) || {}).name : null;
                const article = catalog && catalog.named ? (gesture.article || null) : null;
                const line = {
                    id: gesture.tempId, key: gesture.key, name: catalog ? catalog.name : gesture.label, detail: this.articleDetail(gesture.key, article), free: !catalog,
                    qty: gesture.quantity, unit: gesture.unit, qtyText: this.quantityText(gesture.quantity, gesture.unit), checked: false, image: catalog ? (catalog.image || null) : null,
                    family: family || 'Hors catalogue', familyId: catalog && catalog.family !== null ? catalog.family : null, article, own: gesture.id,
                    ...this.bookPrices(catalog ? gesture.key : null, article),
                };
                // Rangee avec les lignes de sa famille, comme le serveur le fait.
                let at = -1;
                items.forEach((row, index) => { if (row.family === line.family) at = index; });
                items.splice(at >= 0 ? at + 1 : items.length, 0, line);
            }
        } else {
            let line = find(gesture.item);
            if (!line) return;
            // La part d'un ajout, sur la ligne du serveur qui l'a recu: ce qui n'est pas a cette part ne change pas.
            const others = gesture.own && line.unit === gesture.own.unit ? Math.max(0, Math.round((line.qty - gesture.own.quantity) * 1000) / 1000) : 0;
            const setQuantity = (row, value) => { row.qty = value; row.qtyText = this.quantityText(value, row.unit); };
            if (others > 0 && gesture.op === 'remove') {
                setQuantity(line, others);
                return;
            }
            // La ligne demande plus que ce que montrait l'ecran du retrait: le reste demeure.
            if (gesture.op === 'remove' && !gesture.own && gesture.shown && gesture.shown.unit === line.unit && line.qty > gesture.shown.quantity) {
                setQuantity(line, Math.round((line.qty - gesture.shown.quantity) * 1000) / 1000);
                return;
            }
            if (others > 0 && ['unit', 'article', 'type'].includes(gesture.op)) {
                setQuantity(line, others);
                const part = JSON.parse(JSON.stringify({ ...line, id: gesture.own.add, own: gesture.own.add }));
                setQuantity(part, gesture.own.quantity);
                items.splice(items.indexOf(line) + 1, 0, part);
                this.aliases[gesture.item] = part.id;
                line = find(part.id);
            }
            if (gesture.op === 'check') {
                line.checked = true;
                line.tickedOn = dayText(gesture.at ? new Date(gesture.at) : new Date());
            } else if (gesture.op === 'uncheck') {
                line.checked = false;
                // Reunie a l'autre ligne a prendre du meme produit, comme le fera le serveur.
                const twin = this.twinOf(line);
                if (twin && twin.id === gesture.with) this.joinLines(line, twin);
            } else if (gesture.op === 'qty') setQuantity(line, Math.min(Math.round((others + gesture.quantity) * 1000) / 1000, MAX_QUANTITY));
            else if (gesture.op === 'step') {
                const least = Math.min(line.qty, this.step(line));
                setQuantity(line, Math.max(least, Math.min(Math.round((line.qty + gesture.delta) * 1000) / 1000, MAX_QUANTITY)));
            }
            else if (gesture.op === 'unit') { line.unit = gesture.unit; line.qtyText = this.quantityText(line.qty, line.unit); }
            else if (gesture.op === 'article') {
                line.article = gesture.article;
                line.detail = this.articleDetail(line.key, gesture.article);
                // Les prix de cet article (ou de tout le type, s'il n'y a plus d'article choisi), quand l'appareil les
                // a.
                if (this.priceBook && this.priceBook[line.key]) Object.assign(line, this.bookPrices(line.key, gesture.article));
            } else if (gesture.op === 'type') {
                this.applyType(line, gesture.type);
            } else if (gesture.op === 'remove') items.splice(items.indexOf(line), 1);
        }
        this.state.count = items.length;
        this.state.checked = items.filter((row) => row.checked).length;
    },

    // La ligne a prendre du meme produit que rien ne distingue de celle-ci (CourseShopListEditor::rejoin()), ou null.
    twinOf(line) {
        const same = line.key ? (row) => row.key === line.key && (row.article || null) === (line.article || null) && row.detail === line.detail : (row) => line.free && row.free && row.name === line.name;
        return this.listItems.find((row) => row.id !== line.id && !row.checked && row.unit === line.unit && same(row) && row.qty + line.qty <= MAX_QUANTITY) || null;
    },

    joinLines(line, twin) {
        line.qty = Math.round((line.qty + twin.qty) * 1000) / 1000;
        line.qtyText = this.quantityText(line.qty, line.unit);
        this.state.items.splice(this.state.items.indexOf(twin), 1);
    },

    // Une autre ligne de la liste qui designe deja ce produit, dans la meme unite et le meme etat.
    typeTwin(line, key) {
        return this.listItems.find((row) => row.id !== line.id && row.key === key && row.unit === line.unit && row.checked === line.checked) || null;
    },

    // Le type choisi pour une ligne dont l'ancien type a ete reparti: nom, famille et prix viennent de l'appareil.
    applyType(line, key) {
        const choice = (line.split || []).find((one) => one.key === key);
        const catalog = this.catalogItem(key);
        const family = catalog && catalog.family !== null ? (this.families.find((one) => one.id === catalog.family) || {}).name : null;
        const article = catalog && catalog.articles.some((one) => one.id === line.article) ? line.article : null;
        Object.assign(line, {
            key, article, split: [], free: !catalog, name: catalog ? catalog.name : (choice ? choice.name : line.name), detail: this.articleDetail(key, article),
            image: catalog ? (catalog.image || null) : null, family: family || 'Hors catalogue', familyId: catalog && catalog.family !== null ? catalog.family : null,
            ...this.bookPrices(catalog ? key : null, article),
        });
        // Rangee avec les lignes de sa famille.
        const items = this.state.items;
        items.splice(items.indexOf(line), 1);
        let at = -1;
        items.forEach((row, index) => { if (row.family === line.family) at = index; });
        items.splice(at >= 0 ? at + 1 : items.length, 0, line);
    },

    // Copie de la liste telle que l'ecran la montre: elle sert a rouvrir la page sans reseau, gestes en attente
    // compris.
    snapshot() {
        if (this.state) this.rebuyKeep(this.state, this.version);
        if (!this.queueReady || !this.state) return;
        try {
            offlineQueue.setMeta('state:' + this.state.list.id, { version: this.version, state: JSON.parse(JSON.stringify(this.state)) }).catch(() => null);
        } catch (error) { /* Copie impossible: la page reste utilisable en ligne. */ }
    },

    // A l'ouverture: la file de cet appareil est relue. Une page venue du serveur est a jour: sa liste est gardee comme
    // copie, et les gestes en attente partent. Une page venue de sa copie sur l'appareil (serveur injoignable, ou trop
    // lent) porte la liste du jour ou elle a ete gardee: la copie de la liste tenue ici a chaque geste est plus
    // recente, c'est elle qui est montree, avec les gestes en attente. Jamais l'inverse: une page ancienne n'ecrase pas
    // une copie plus recente. Une liste creee sans reseau et pas encore envoyee (« tmp-... ») passe devant celle que la
    // page apporte.
    async restore() {
        this.queueReady = await offlineQueue.available();
        if (!this.queueReady) return;
        window.addEventListener('courses:rejoue', (event) => this.adopt(event.detail || {}));
        this.loadPriceBook();
        const copy = networkState().copy !== null;
        const current = this.view !== 'catalogue' && /\/courses\/?$/.test(window.location.pathname);
        const known = current ? await offlineQueue.getMeta('courante').catch(() => null) : null;
        const local = typeof known === 'string' && known.startsWith('tmp-');
        if (!this.state || (local && this.state.list.id !== known)) {
            // Page gardee avant que la liste existe, ou liste creee sans reseau: la liste en cours connue de l'appareil
            // est reprise.
            const saved = known && (copy || local) ? await offlineQueue.getMeta('state:' + known).catch(() => null) : null;
            if (saved && saved.state && !saved.state.list.completed && !saved.state.list.archived) {
                this.state = saved.state;
                this.version = saved.version;
                this.announce();
                await this.recount();
                this.remember();
                this.fixReading();
                if (!this.offline && this.pendingCount > 0) this.scheduleFlush();
                return;
            }
        }
        if (!this.state) {
            this.announce();
            // Des actions faites sans reseau ailleurs (catalogue, autre liste) attendent encore: elles partent.
            if ((await this.recount()) > 0 && !this.offline && !copy) this.scheduleFlush();
            return;
        }
        const list = this.state.list.id;
        this.announce();
        if (current && !copy) offlineQueue.setMeta('courante', list).catch(() => null);
        await this.readNotes(list);
        const pending = await offlineQueue.pending(list);
        await this.recount();
        if (!copy && !this.offline) {
            if (this.pendingCount === 0) {
                this.snapshot();
                return;
            }
            if (await this.flush()) return;
        }
        const saved = await offlineQueue.getMeta('state:' + list).catch(() => null);
        // Le compteur de la liste (version) avance a chaque changement sur le serveur: la plus recente des deux gagne.
        const newer = saved && saved.state && (this.version === null || saved.version === null || saved.version === undefined || saved.version >= this.version);
        if (newer) {
            this.state = saved.state;
            this.version = saved.version;
        } else {
            // La page gardee est plus recente que la copie de la liste (relue en arriere-plan depuis): les gestes en
            // attente s'y rejouent.
            pending.forEach((gesture) => this.applyLocal(gesture));
        }
        // Archivee sans reseau: elle n'est plus la liste en cours de cet appareil.
        if (this.state.list.archived && pending.some((gesture) => gesture.op === 'list.archive')) {
            this.state = null;
            this.announce();
            return;
        }
        this.fixReading();
        // Copie affichee alors que le serveur repond (reponse lente): la liste est relue, ou les gestes partent.
        if (copy && !this.offline) this.comeBack();
    },

    // Gestes refuses par le serveur quand ils ont ete envoyes depuis une autre page: affiches ici, une fois.
    async readNotes(list) {
        const notes = await offlineQueue.getMeta('notes:' + list).catch(() => null);
        if (!Array.isArray(notes) || notes.length === 0) return;
        notes.forEach((row) => this.note(row));
        await offlineQueue.setMeta('notes:' + list, []).catch(() => null);
    },

    // Etat de la liste a ne pas prendre: demande avant un geste et arrive apres sa reponse (le compteur « version »
    // avance a chaque changement), d'une autre liste, ou copie gardee sur l'appareil (serveur lent) qui n'apprend rien
    // de plus recent.
    outdated(data, response) {
        if (!this.state || !data.list || data.list.id !== this.state.list.id) return true;
        const known = typeof this.version === 'number' && typeof data.version === 'number';
        return known && (response.headers.has('X-Copie') ? data.version <= this.version : data.version < this.version);
    },

    // La page revient au premier plan (autre application, ecran rallume) ou de la memoire du navigateur
    // (« Précédent »): la liste a pu changer ailleurs. Au plus une relecture toutes les quinze secondes (REREAD_EVERY),
    // l'ouverture de la page comptant pour une: un retour plus rapproche attend la fin de ce delai, et n'en demande
    // qu'une.
    watchReturn() {
        this.rereadAt = Date.now();
        document.addEventListener('visibilitychange', () => this.reread());
        window.addEventListener('pageshow', (event) => { if (event.persisted) this.reread(); });
    },

    reread() {
        if (document.visibilityState !== 'visible' || this.offline || departed() || this.rereadTimer) return;
        const wait = this.rereadAt + REREAD_EVERY - Date.now();
        if (wait > 0) {
            this.rereadTimer = window.setTimeout(() => { this.rereadTimer = null; this.reread(); }, wait);
            return;
        }
        this.rereadAt = Date.now();
        this.comeBack();
    },

    // Le reseau revient: les gestes en attente partent, sinon la liste est relue (elle a pu changer ailleurs).
    async comeBack() {
        if (this.pendingCount > 0) {
            await this.flush();
            return;
        }
        if (this.waiting > 0) return;
        if (!this.state) {
            await this.takeCurrent();
            return;
        }
        const turn = this.readTurn = (this.readTurn || 0) + 1;
        try {
            const response = await fetch(this.listUrl('/state'), { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (sessionExpired(response)) {
                showSessionExpired(false);
                return;
            }
            if (!response.ok) return;
            const data = await response.json();
            // Une reponse qui n'est pas la liste (portail d'un reseau public): l'ecran garde ce qu'il a.
            if (!data || !Array.isArray(data.items)) return;
            // Une autre relecture est partie depuis, ou la reponse est d'avant ce que l'ecran montre deja.
            if (turn !== this.readTurn || this.outdated(data, response)) return;
            if (this.waiting === 0 && this.pendingCount === 0) {
                if (data.list.archived && !this.state.list.archived && this.followsCurrent()) {
                    await this.leaveArchived();
                    return;
                }
                this.state = data;
                this.version = data.version !== undefined ? data.version : this.version;
                this.fixReading();
                this.snapshot();
            }
        } catch (error) { /* Toujours pas de reseau. */ }
    },

    // « Mes courses » et le catalogue montrent la liste en cours; la page d'une liste garde la sienne, meme archivee.
    followsCurrent() {
        return this.view === 'catalogue' || /\/courses\/?$/.test(window.location.pathname);
    },

    // La liste affichee a ete archivee ailleurs: elle quitte l'ecran, qui prend la liste en cours suivante.
    async leaveArchived() {
        const name = this.state.list.name;
        this.state = null;
        this.version = null;
        this.mode = 'prepare';
        this.announce();
        if (this.view !== 'catalogue') await offlineQueue.setMeta('courante', null).catch(() => null);
        this.note({ reason: 'archived', message: 'La liste « ' + name + ' » a été archivée depuis un autre écran : elle n\'est plus affichée ici.' });
        await this.takeCurrent();
    },

    // Ecran sans liste: la liste en cours, creee ailleurs depuis l'ouverture de la page, est prise.
    async takeCurrent() {
        if (this.state || this.offline || this.waiting > 0 || !this.followsCurrent() || departed()) return;
        try {
            const response = await fetch(this.urls.current, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (sessionExpired(response)) {
                showSessionExpired(false);
                return;
            }
            const data = response.ok ? await response.json() : null;
            if (!data || !data.list || !Array.isArray(data.items) || this.state || this.waiting > 0 || this.pendingCount > 0) return;
            this.state = data;
            this.version = data.version !== undefined ? data.version : null;
            this.announce();
            this.remember();
            this.fixReading();
            this.snapshot();
            if (this.view !== 'catalogue' && this.queueReady) await offlineQueue.setMeta('courante', data.list.id).catch(() => null);
        } catch (error) { /* Pas de reseau. */ }
    },

    // Envoie ce qui attend. Vrai quand il ne reste plus rien a envoyer.
    flush() {
        return this.sendAll().then((result) => Boolean(result && result.session !== false && !result.failed && result.left === 0), () => false);
    },

    // Un seul envoi a la fois pour cet ecran (et, par le verrou de lib/courses_sync.js, pour toute l'application).
    sendAll() {
        if (!this.flushing) {
            this.flushing = this.sync().finally(() => { this.flushing = null; });
        }
        return this.flushing;
    },

    // L'envoi de toute la file (lib/courses_sync.js). Rend ce que flushAll() rend.
    async sync() {
        const nothing = { sent: 0, refused: 0, conflicts: 0, left: 0, session: true, failed: false, lists: [] };
        if (!this.queueReady) return nothing;
        if ((await this.recount()) === 0) return nothing;
        this.syncing = true;
        try {
            const result = await flushAll({ tokenUrl: this.urls.token, want: this.state ? [this.state.list.id] : [] });
            if (result.session === false) {
                // Tout reste dans l'appareil: l'envoi reprendra apres la reconnexion.
                showSessionExpired(false);
            } else if (result.failed) {
                if (networkState().online === false) this.offline = true;
                else if (!this.failing) {
                    // L'envoi est retente toutes les quinze secondes: une suite d'echecs n'est dite qu'une fois.
                    this.failing = true;
                    this.say('L\'envoi n\'a pas abouti : vos actions restent sur cet appareil, il sera retenté.', true);
                }
            } else {
                this.failing = false;
                this.offline = false;
                reportNetwork(true);
            }
            return result;
        } catch (error) {
            this.offline = true;
            return { ...nothing, failed: true, left: this.pendingCount };
        } finally {
            this.syncing = false;
        }
    },

    // Apres un envoi (d'ici ou d'un autre ecran de la page): la liste affichee prend l'etat rendu par le serveur,
    // son vrai identifiant si elle avait ete creee sans reseau, et ce qui a ete fait pendant l'envoi y est rejoue.
    async adopt(result) {
        const idMap = result.idMap || {};
        if (result.phase === 'photos') {
            // Les photos de ticket sont parties apres les actions: la liste a deja pris son etat.
            await this.recount();
            if ((result.photoRefused || 0) > 0) this.note({ reason: 'photo', message: 'Une photo de ticket n\'a pas pu être envoyée : elle reste sur cet appareil. Voyez l\'écran « Hors ligne ».' });
            if (this.pendingCount > 0 && result.session !== false && !result.failed) this.scheduleFlush();
            return;
        }
        if (this.state) {
            let list = this.state.list.id;
            if (idMap[list]) {
                list = idMap[list];
                this.state.list.id = list;
                this.remember();
                this.announce();
            }
            // Un geste refuse (ligne retiree ailleurs, liste archivee...): le refus est affiche.
            // Applique, mais pas exactement comme demande (« notes »): dit de meme.
            const refused = [...(result.rejected || []), ...(result.notes || [])].filter((row) => (idMap[row.list] || row.list) === list);
            if (refused.length > 0) {
                refused.forEach((row) => this.note(row));
                offlineQueue.setMeta('notes:' + list, []).catch(() => null);
            }
            const state = (result.states || {})[list];
            if (state) {
                this.state = state;
                this.version = state.version !== undefined ? state.version : this.version;
                // Ce qui a ete fait pendant l'envoi est rejoue sur la liste du serveur.
                const rest = await offlineQueue.pending(list).catch(() => []);
                rest.forEach((gesture) => this.applyLocal(gesture));
            } else {
                // Sans l'etat du serveur, l'ecran garde le sien (ses gestes en attente y sont deja): seuls les
                // identifiants suivent.
                this.state.items.forEach((line) => { if (idMap[line.id]) line.id = idMap[line.id]; });
            }
            if (this.state.list.archived && this.followsCurrent()) await this.leaveArchived();
        }
        await this.recount();
        if (!this.state && this.pendingCount === 0) await this.takeCurrent();
        if ((result.conflicts || 0) > 0 && (result.sent || 0) + (result.refused || 0) > 0) {
            this.note({ reason: 'conflicts', message: 'Une partie de ce que vous avez fait sans réseau attend votre choix ou votre lecture : rien n\'a été écrasé. Ouvrez « Conflits » dans le menu de Courses.' });
        }
        this.fixReading();
        this.snapshot();
        // Le catalogue a pu changer (produits crees ou corriges sans reseau): il est relu.
        if (Object.keys(idMap).length > 0 || (result.sent || 0) > 0) {
            this.loadPriceBook();
            if (typeof this.refreshCatalogue === 'function' && !this.offline) this.refreshCatalogue(Object.values(idMap));
        }
        if (this.pendingCount > 0 && result.session !== false && !result.failed) this.scheduleFlush();
    },

    // Ecran maintenu allume en magasin (sauf option desactivee): relache en quittant le mode.
    async screen() {
        try { window.localStorage.setItem('courses-keep-screen', this.keepScreen ? '1' : '0'); } catch (error) { /* Rien. */ }
        if (this.mode === 'shop' && this.keepScreen) {
            this.awake = await keepAwake();
        } else {
            await releaseScreen();
            this.awake = false;
        }
    },
};
