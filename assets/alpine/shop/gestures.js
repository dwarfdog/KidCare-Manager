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
        if (ok && this.view === 'catalogue') this.say('« ' + item.name + ' » ajouté à votre liste.');
        return ok;
    },

    async addFree() {
        const label = this.freeLabel.trim();
        if (label === '') return false;
        const ok = await this.call(this.urls.add, { list: this.state ? this.state.list.id : '', label });
        if (ok) this.freeLabel = '';
        return ok;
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

    // Le scanner de code-barres demande d'ajouter un produit (ou un article libre).
    scanAdd(detail) {
        if (detail.key) return this.add(this.catalogItem(detail.key) || { key: detail.key, name: '' });
        if (detail.label) {
            this.freeLabel = detail.label;
            return this.addFree();
        }
        return false;
    },
};
