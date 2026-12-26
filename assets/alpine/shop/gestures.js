import { dayText } from '../../lib/days';
import * as offlineQueue from '../../lib/offline';
import { MAX_QUANTITY, TOO_MANY } from './shared';

// « Mes courses », les gestes sur la liste: ajouter, changer une quantite ou une unite, cocher, retirer, noter.
// Une partie du composant Alpine « courseShop » (assets/alpine/course_shop.js): « this » est le composant entier.
export default {
    get listItems() {
        return this.state ? this.state.items : [];
    },

    inList(key) {
        return this.listItems.filter((item) => item.key === key && !item.checked).reduce((sum, item) => sum + item.qty, 0);
    },

    lineOf(key) {
        return this.listItems.find((item) => item.key === key && !item.checked) || null;
    },

    async add(item, quantity) {
        const ok = await this.call(this.urls.add, {
            list: this.state ? this.state.list.id : '',
            key: item.key,
            quantity: quantity || 1,
            unit: item.weighed ? item.unitCode : 'piece',
        });
        // « note »: l'ajout differe de ce qui etait demande, et la page le dit.
        if (ok && ok !== 'note' && this.view === 'catalogue') this.say('« ' + item.name + ' » ajouté à votre liste.');
        return ok;
    },

    // « given »: un texte qui ne vient pas du champ libre (recherche, lecteur de code-barres).
    // Le champ est vide des l'appui: un second appui n'ajoute rien, et ce qui est ecrit pendant l'envoi y reste.
    async addFree(given = null) {
        const label = (given === null ? this.freeLabel : given).trim();
        if (label === '') return false;
        if (given === null) this.freeLabel = '';
        const ok = await this.call(this.urls.add, { list: this.state ? this.state.list.id : '', label });
        // Pas ajoute: le texte revient, sauf si un autre est deja ecrit.
        if (!ok && this.freeLabel === '') this.freeLabel = label;
        return ok;
    },

    step(line) {
        return line.unit === 'kg' || line.unit === 'l' ? 0.25 : (line.unit === 'g' || line.unit === 'ml' ? 50 : 1);
    },

    // « + » et « − » envoient la difference, pas la quantite obtenue: elle s'ajoute a ce qui a change ailleurs.
    bump(line, direction) {
        const next = Math.round((line.qty + direction * this.step(line)) * 1000) / 1000;
        if (next > MAX_QUANTITY) {
            this.say(TOO_MANY, true);
            return false;
        }
        return next <= 0 ? this.remove(line, { quantity: line.qty, unit: line.unit }) : this.call(this.listUrl('/items/' + line.id), { step: direction * this.step(line), stepUnit: line.unit, stepChecked: Boolean(line.checked) });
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

    // Ligne dont le type a ete reparti entre plusieurs: le type est demande a l'utilisateur, sans valeur par defaut.
    setType(line, type) {
        return this.call(this.listUrl('/items/' + line.id), { type });
    },

    // Vrai: le meme produit est aussi a prendre sur cette liste dans une autre unite.
    inOtherUnit(line) {
        if (!line.key) return Boolean(line.otherUnit);
        return !line.checked && this.listItems.some((row) => row.key === line.key && (row.article || null) === (line.article || null) && !row.checked && row.unit !== line.unit);
    },

    // `store`: identifiant du magasin dont le bloc contient la ligne (mode « En magasin » seulement).
    async toggle(line, store) {
        const wanted = !line.checked;
        const id = line.id;
        line.checked = wanted;
        if (wanted) line.tickedOn = dayText();
        this.pendingChecks[id] = wanted;
        const body = { checked: wanted, at: new Date().toISOString() };
        if (store && this.mode === 'shop') body.store = store;
        // Decochee alors que l'ecran montre aussi ce produit a prendre: les deux lignes n'en font plus qu'une.
        // Reunies a l'ecran tout de suite: un geste fait avant la reponse porte sur la ligne reunie.
        const twin = wanted ? null : this.twinOf(line);
        const alone = { qty: line.qty, qtyText: line.qtyText };
        if (twin) {
            body.with = twin.id;
            this.joinLines(line, twin);
        }
        const ok = await this.call(this.listUrl('/items/' + id), body);
        const latest = this.pendingChecks[id] === wanted;
        if (latest) delete this.pendingChecks[id];
        if (!ok && latest) {
            // Non enregistre: la case revient a son etat d'avant, pour que l'ecran corresponde a l'etat enregistre.
            const current = this.listItems.find((row) => row.id === id);
            if (current) current.checked = !wanted;
            if (current && twin && !this.listItems.some((row) => row.id === twin.id)) {
                Object.assign(current, alone);
                this.listItems.splice(this.listItems.indexOf(current) + 1, 0, twin);
            }
        }
        return ok;
    },

    // La quantite retiree est celle de l'ecran: ce qu'un autre appareil a ajoute demeure. « shown »: celle de l'appui sur
    // « − »; sans elle, celle de l'ecran au depart du geste (offline.js, toGestures()).
    remove(line, shown = null) {
        return this.call(this.listUrl('/items/' + line.id), { remove: true, ...(shown ? { shown } : {}), stepChecked: Boolean(line.checked) });
    },

    // Terminer, tout decocher ou retirer les lignes prises ne vaut que pour ce que l'ecran montre a l'appui (« taken »:
    // les lignes prises; wholeGesture()).
    update(body) {
        const whole = body.removeChecked || body.uncheckAll || body.completed;
        return this.call(this.listUrl(''), whole ? { ...body, taken: this.listItems.filter((line) => line.checked).map((line) => line.id) } : body);
    },

    // Le corps d'un geste sur toute la liste, au moment ou il part: chaque ligne de l'ecran, prise seulement si elle l'etait
    // deja a l'appui. Sans reponse du serveur la fois d'avant, le meme geste garde son identifiant (asked).
    async wholeGesture({ taken, ...body }) {
        const ids = this.queueReady ? await offlineQueue.knownIds().catch(() => ({})) : {};
        const pressed = new Set(taken.flatMap((id) => [id, ids[id] || id]));
        const lines = this.listItems.map((line) => ({ id: line.id, quantity: line.qty, unit: line.unit, checked: Boolean(line.checked) && pressed.has(line.id) }));
        const again = this.asked && this.asked.screen === this.askedScreen(body);
        return { ...body, id: again ? this.asked.id : this.gestureId(), lines };
    },

    // Ce qui fait reconnaitre un geste refait sur le meme ecran.
    askedScreen(body) {
        return JSON.stringify([this.version, Boolean(body.removeChecked), Boolean(body.uncheckAll), Boolean(body.completed), this.listItems.map((line) => [line.id, line.qty, line.unit, Boolean(line.checked)])]);
    },

    // Un geste refuse par le serveur (invalid, archived, missing, conflict): le message du serveur est affiche.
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

    // Le scanner de code-barres demande d'ajouter un produit (ou un article libre).
    scanAdd(detail) {
        if (detail.key) return this.add(this.catalogItem(detail.key) || { key: detail.key, name: '' });
        return detail.label ? this.addFree(detail.label) : false;
    },
};
