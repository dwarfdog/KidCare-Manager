import { MAX_QUANTITY, QUANTITY, TOO_MANY, ZERO } from './shared';
import { sessionExpired, showSessionExpired } from '../../lib/session';
import * as offlineQueue from '../../lib/offline';
import { current as networkState } from '../../lib/network';
import { numberText } from '../../lib/money-text';
import { dayOf, dayText, frenchDay, today } from '../../lib/days';

// « Mes courses », le bloc « À racheter bientôt »: les types dont le rythme d'achat dit qu'ils vont manquer. Le rythme
// et la date du dernier achat viennent avec la page (App\Service\Course\CourseRebuy); « aujourd'hui » est celui de
// l'appareil, pour qu'une page gardee hors reseau dise encore vrai. Un ajout suit le chemin des autres ajouts (garde
// sans reseau); « Ne plus proposer » demande le reseau.
// Une partie du composant Alpine « courseShop » (assets/alpine/course_shop.js): « this » est le composant entier.
const TINY = 1e-9;
const unitWord = (unit, quantity) => (unit === 'kg' || unit === 'g' ? unit : (unit === 'l' ? 'litre' : 'pièce') + (quantity >= 2 ? 's' : ''));

const plural = (count, word) => count + ' ' + word + (count > 1 ? 's' : '');

export default {
    // « ticked »: types coches dans chaque liste ni terminee ni archivee (identifiant => { version, days: { type: jour
    // de la coche } }).
    rebuy: { from: 0, until: 0, untyped: 0, receipts: 0, rows: [], tickDays: 7, ticked: {} },
    // Quantites changees a l'ecran avant l'ajout (cle du type => nombre).
    rebuyTyped: {},
    rebuySaving: false,

    loadRebuy(data) {
        if (data) this.rebuy = { tickDays: 7, ticked: {}, ...data };
        this.panelDay = today();
    },

    // Une coche cache le type pendant tickDays jours, comptes sur l'appareil. Sans jour connu, elle vient d'etre faite.
    rebuyFresh(day) {
        return !day || this.panelDay - dayOf(day) <= this.rebuy.tickDays;
    },

    // Pris en magasin: coche depuis peu dans la liste affichee (telle qu'a l'ecran), ou dans une autre liste ouverte.
    rebuyTicked(key) {
        const list = this.state ? this.state.list : null;
        if (list && !list.completed && !list.archived && this.state.items.some((item) => item.checked && item.key === key && this.rebuyFresh(item.tickedOn))) return true;
        return Object.entries(this.rebuy.ticked).some(([id, one]) => !(list && list.id === id) && key in (one.days || {}) && this.rebuyFresh(one.days[key]));
    },

    // Ce que cette copie d'une liste dit de ses coches: garde pour quand une autre liste sera affichee.
    rebuyKeep(state, version) {
        const open = !state.list.completed && !state.list.archived;
        const days = {};
        for (const item of open ? state.items : []) {
            if (item.checked && item.key) days[item.key] = [days[item.key] || '', item.tickedOn || dayText()].sort()[1];
        }
        this.rebuy.ticked[state.list.id] = { version: version || 0, days };
    },

    // A l'ouverture sans reseau, ou avec des gestes pas encore envoyes: les copies des autres listes, gardees sur
    // l'appareil, sont plus recentes que la page.
    async rebuyCopies() {
        if (!this.queueReady || this.view === 'catalogue' || (!this.offline && this.pendingCount === 0 && networkState().copy === null)) return;
        try {
            for (const id of new Set([...Object.keys(this.rebuy.ticked), ...await offlineQueue.lists()])) {
                const saved = await offlineQueue.getMeta('state:' + id);
                const known = this.rebuy.ticked[id];
                if (saved && saved.state && (!known || (saved.version || 0) >= known.version)) this.rebuyKeep(saved.state, saved.version);
            }
        } catch (error) { /* Copies illisibles: ce que la page dit reste vrai a sa date. */ }
    },

    // Les lignes a montrer: rythme atteint aujourd'hui, ni a prendre ni pris depuis peu dans une liste ouverte; les
    // plus avancees dans leur rythme d'abord.
    get rebuyRows() {
        if (this.state && this.state.list.archived) return [];
        const rows = [];
        for (const row of this.rebuy.rows) {
            const elapsed = this.panelDay - dayOf(row.last);
            if (elapsed < this.rebuy.from * row.every - TINY || elapsed > this.rebuy.until * row.every + TINY || this.lineOf(row.key) || this.rebuyTicked(row.key)) continue;
            const item = this.catalogItem(row.key);
            if (!item) continue;
            const every = Math.round(row.every);
            const unit = row.unit || (item.weighed ? item.unitCode : 'piece');
            rows.push({
                key: row.key,
                name: item.name,
                image: item.image,
                order: elapsed / row.every,
                unit,
                unitWord: unitWord(unit, this.rebuyTyped[row.key] || row.qty || 1),
                quantity: this.rebuyTyped[row.key] || row.qty || 1,
                facts: 'acheté ' + (every > 1 ? 'tous les ' + every + ' jours' : 'tous les jours') + ' environ · dernier achat il y a ' + plural(elapsed, 'jour') + ' (' + frenchDay(row.last) + ')',
                habit: row.qty ? 'Quantité habituelle par jour d\'achat : ' + QUANTITY.format(row.qty) + ' ' + unitWord(unit, row.qty) : 'Quantité habituelle inconnue (achats dans des unités différentes)',
            });
        }
        return rows.sort((a, b) => b.order - a.order || a.name.localeCompare(b.name, 'fr'));
    },

    get rebuyNotes() {
        const notes = [];
        const { receipts, untyped } = this.rebuy;
        if (receipts > 0) notes.push(plural(receipts, 'ticket') + ' à relire ' + (receipts > 1 ? 'ne sont pas comptés.' : 'n\'est pas compté.'));
        if (untyped > 0) notes.push(plural(untyped, 'article') + (untyped > 1 ? ' achetés au moins 3 jours différents n\'ont pas de type de produit : ils ne sont pas proposés ici.' : ' acheté au moins 3 jours différents n\'a pas de type de produit : il n\'est pas proposé ici.'));
        return notes;
    },

    rebuyText(row) {
        return QUANTITY.format(row.quantity).replace(/\s/g, '');
    },

    // Quantite tapee: ce qui n'est pas un nombre plus grand que zero est refuse, l'ancienne revient dans le champ.
    rebuyType(row, input) {
        const typed = Math.round(Number(numberText(input.value)) * 1000) / 1000;
        if (typed > 0 && typed <= MAX_QUANTITY) {
            this.rebuyTyped[row.key] = typed;
            input.value = QUANTITY.format(typed).replace(/\s/g, '');
        } else {
            input.value = this.rebuyText(row);
            this.say(typed > MAX_QUANTITY ? TOO_MANY : 'Indiquez une quantité plus grande que zéro.', true);
        }
    },

    rebuyStep(row, direction) {
        const next = Math.round((row.quantity + direction * this.step(row)) * 1000) / 1000;
        if (next > MAX_QUANTITY) this.say(TOO_MANY, true);
        else if (next > 0) this.rebuyTyped[row.key] = next;
    },

    async rebuyAdd(row, quiet) {
        const ok = await this.call(this.urls.add, { list: this.state ? this.state.list.id : '', key: row.key, quantity: row.quantity, unit: row.unit });
        if (!ok) return false;
        delete this.rebuyTyped[row.key];
        if (!quiet) {
            if (ok !== 'note') this.say('« ' + row.name + ' » ajouté à votre liste.');
            this.panelFocus('rebuy');
        }
        return ok;
    },

    // Toutes les lignes proposees, celles que « Voir tout » montrerait comprises. Un echec arrete la: ce qui reste est
    // toujours a l'ecran.
    async rebuyAddAll() {
        const rows = this.rebuyRows;
        this.rebuySaving = true;
        let added = 0;
        let noted = false;
        for (const row of rows) {
            const ok = await this.rebuyAdd(row, true);
            if (!ok) break;
            noted = noted || ok === 'note';
            added += 1;
        }
        this.rebuySaving = false;
        if (added === rows.length && !noted) this.say(plural(added, 'ligne') + (added > 1 ? ' ajoutées' : ' ajoutée') + ' à votre liste.');
        this.panelFocus('rebuy');
    },

    async rebuyHide(row) {
        if (this.offline) {
            this.say('« Ne plus proposer » demande le réseau : ce sera possible à la reconnexion.', true);
            return;
        }
        this.rebuySaving = true;
        try {
            const url = this.urls.rebuy.replace('g' + ZERO, row.key);
            let { response, data } = await this.post(url, { hidden: true });
            if (response.status === 403 && data.stale && await this.renewToken()) ({ response, data } = await this.post(url, { hidden: true }));
            if (sessionExpired(response)) {
                showSessionExpired();
                return;
            }
            if (!response.ok) {
                this.say(data.error || 'Ce choix n\'a pas pu être enregistré. Rechargez la page et réessayez.', true);
                return;
            }
            this.rebuy.rows = this.rebuy.rows.filter((one) => one.key !== row.key);
            this.say('« ' + row.name + ' » ne sera plus proposé ici. Pour le remettre : sa fiche, dans le catalogue.');
            this.panelFocus('rebuy');
        } catch (error) {
            this.say('Le serveur ne répond pas : « ' + row.name + ' » reste proposé. Réessayez à la reconnexion.', true);
        } finally {
            this.rebuySaving = false;
        }
    },
};
