import { sessionExpired, showSessionExpired } from '../../lib/session';
import * as offlineQueue from '../../lib/offline';
import { keepAwake, release as releaseScreen } from '../../lib/wakelock';
import { QUANTITY } from './shared';

// « Mes courses » sans reseau (proposition A): les gestes sont appliques a l'ecran, gardes dans l'appareil
// (lib/offline.js) et envoyes dans l'ordre au retour du reseau; l'ecran reste allume en magasin.
// Une partie du composant Alpine « courseShop » (assets/alpine/course_shop.js): « this » est le composant entier.
export default {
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

    // Meme ecriture que le serveur (CourseUnits::quantity): « 3 » pour des pieces, « 0,5 kg » pour un poids.
    quantityText(value, unit) {
        const number = QUANTITY.format(Math.round(value * 1000) / 1000).replace(/\s/g, ' ');
        return !unit || unit === 'piece' ? number : number + ' ' + unit;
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
                same.qtyText = this.quantityText(same.qty, same.unit);
            } else {
                const family = catalog && catalog.family !== null ? (this.families.find((one) => one.id === catalog.family) || {}).name : null;
                const line = {
                    id: gesture.tempId, key: gesture.key, name: catalog ? catalog.name : gesture.label, detail: '', free: !catalog,
                    qty: gesture.quantity, unit: gesture.unit, qtyText: this.quantityText(gesture.quantity, gesture.unit), checked: false, image: catalog ? (catalog.image || null) : null,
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
            else if (gesture.op === 'qty') { line.qty = gesture.quantity; line.qtyText = this.quantityText(gesture.quantity, line.unit); }
            else if (gesture.op === 'unit') { line.unit = gesture.unit; line.qtyText = this.quantityText(line.qty, line.unit); }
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
            // Une reponse qui n'est pas la liste (portail d'un reseau public): l'ecran garde ce qu'il a.
            if (!data || !Array.isArray(data.items)) return;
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
};
