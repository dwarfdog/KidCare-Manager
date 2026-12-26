/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { captureLabel } from '../lib/label_capture';
import { isNetworkError, isOffline } from '../lib/courses_queue';
import { sessionExpired, showSessionExpired } from '../lib/session';

// « Photographier l'étiquette » (templates/courses/_label_photo.html.twig), pose dans un formulaire de prix vu en
// rayon: fenetre de la liste, fiche d'un produit, lecteur de code-barres; et, sans bouton, sur l'ecran « Prix
// d'étiquettes à valider » avec une lecture deja faite (reading) et, si aucun prix n'a ete lu, une photo gardee par le
// serveur: kept est l'adresse de « Demander à Claude » pour elle, claude ce que coute la demande. Les champs du
// formulaire se trouvent par leur nom (store, price, unit). rien n'y est rempli automatiquement: chaque valeur lue est
// montree, et prise par son bouton « Reprendre ». La photo n'est gardee qu'en memoire, le temps de l'ecran (pour
// « Demander à Claude »); prise sans reseau, elle attend dans l'appareil (assets/lib/offline.js, magasin
// « etiquettes »). « Pour ce prix seulement » remplit les champs contentCount, contentEach et contentUnit du formulaire
// s'il en a, et emet « label-content » (detail: { count, each, unit, text }, ou null) pour les ecrans qui tiennent leur
// saisie autrement.
const ZERO = '00000000000000000000000000';
const ULID = /^[0-9A-HJKMNP-TV-Z]{26}$/;

export default class extends Controller {
    static values = { url: String, article: String, name: String, reading: Object, kept: String, claude: Object };

    connect() {
        this.photo = null;
        this.element.replaceChildren();
        if (this.hasReadingValue && this.readingValue.prices) {
            this.panel = this.el('div');
            this.status = this.el('p', 'mt-1 text-sm text-slate-600');
            this.status.setAttribute('role', 'status');
            this.status.dataset.labelStatus = '';
            this.element.append(this.panel, this.status);
            this.show(this.readingValue, this.hasKeptValue && this.hasClaudeValue ? this.claudeValue : null);
            return;
        }
        this.take = this.button('Photographier l\'étiquette', 'btn btn-secondary', () => this.capture(), 'fa-camera');
        this.take.dataset.labelTake = '';
        this.status = this.el('p', 'mt-1 text-sm text-slate-600');
        this.status.setAttribute('role', 'status');
        this.status.dataset.labelStatus = '';
        this.panel = this.el('div', 'mt-2');
        this.element.append(this.take, this.status, this.panel);
    }

    disconnect() {
        this.photo = null;
    }

    el(tag, className = '', text) {
        const element = document.createElement(tag);
        if (className) element.className = className;
        if (text !== undefined) element.textContent = text;
        return element;
    }

    button(text, className, run, icon) {
        const button = this.el('button', className + ' min-h-[2.75rem]');
        button.type = 'button';
        if (icon) {
            const mark = this.el('i', 'fa-solid ' + icon);
            mark.setAttribute('aria-hidden', 'true');
            button.append(mark, ' ');
        }
        button.append(text);
        button.addEventListener('click', run);
        return button;
    }

    form() {
        return this.element.closest('form');
    }

    field(name) {
        const form = this.form();
        return form ? form.querySelector('[name="' + name + '"]') : null;
    }

    say(text, bad = false) {
        this.status.textContent = text;
        this.status.className = 'mt-1 text-sm ' + (bad ? 'text-rose-700' : 'text-slate-600');
    }

    // Prise de vue.

    async capture() {
        const store = this.field('store');
        if (!store || !store.value) {
            this.say('Choisissez d\'abord le magasin : la langue de lecture dépend de son pays.', true);
            if (store) store.focus();
            return;
        }
        const photo = await captureLabel();
        if (!photo || !this.element.isConnected) return;
        const taken = new Date();
        this.photo = photo;
        this.panel.replaceChildren();
        this.priceOnly(null);
        // Un article cree sans reseau n'existe pas encore sur le serveur: sa photo attend avec lui.
        if (isOffline() || !ULID.test(this.articleValue)) {
            await this.keep(photo, taken);
            return;
        }
        await this.send('labels/read', 'Lecture de l\'étiquette…', () => this.keep(photo, taken));
    }

    /** L'adresse du jeton (/courses/shop/token) donne les autres. */
    address(path) {
        return this.urlValue.replace(/shop\/token$/, path);
    }

    async token() {
        const response = await fetch(this.urlValue, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, cache: 'no-store' });
        if (sessionExpired(response)) {
            showSessionExpired(false);
            return null;
        }
        return response.ok ? (await response.json().catch(() => ({}))).token || null : null;
    }

    /** Envoie un formulaire avec un jeton frais; null si la session est perdue. */
    async post(path, fields) {
        const token = await this.token();
        if (!token) return null;
        const form = new FormData();
        Object.entries(fields).forEach(([name, value]) => (value instanceof Blob ? form.append(name, value, 'etiquette.jpg') : form.append(name, value)));
        const response = await fetch(this.address(path), { method: 'POST', headers: { 'X-CSRF-Token': token, 'X-Requested-With': 'XMLHttpRequest' }, body: form });
        if (sessionExpired(response)) {
            showSessionExpired(false);
            return null;
        }
        return { ok: response.ok, data: await response.json().catch(() => ({})) };
    }

    async send(path, wait, offline) {
        this.busy(true);
        this.say(wait);
        try {
            const answer = await this.post(path, { file: this.photo, product: this.articleValue, store: this.field('store').value });
            if (!answer) {
                this.say('L\'étiquette n\'a pas été lue : reconnectez-vous, puis reprenez la photo.', true);
            } else if (!answer.ok || !answer.data.reading) {
                this.say(answer.data.error || 'L\'étiquette n\'a pas pu être lue : tapez le prix à la main.', true);
            } else {
                this.say('');
                this.show(answer.data.reading, answer.data.claude);
            }
        } catch (error) {
            if (isNetworkError(error) && offline) await offline();
            else this.say('Le serveur ne répond pas : vérifiez la connexion, puis réessayez.', true);
        } finally {
            this.busy(false);
        }
    }

    /** « Demander à Claude » sur la photo gardee par le serveur: elle y est supprimee des que Claude a repondu. */
    async askKept() {
        this.busy(true);
        this.say('Claude relit l\'étiquette…');
        try {
            const answer = await this.post(this.keptValue, {});
            if (!answer) {
                this.say('L\'étiquette n\'a pas été relue : reconnectez-vous, puis réessayez.', true);
            } else if (!answer.ok || !answer.data.reading) {
                this.say(answer.data.error || 'L\'étiquette n\'a pas pu être relue : tapez le prix à la main.', true);
            } else {
                this.show(answer.data.reading, null);
                this.say('Claude a répondu.');
                const row = this.element.closest('[data-label-row]');
                const note = row ? row.querySelector('[data-label-photo-note]') : null;
                if (note) note.textContent = 'La photo est effacée du serveur. Elle reste affichée ici jusqu\'à ce que vous quittiez la page.';
            }
        } catch (error) {
            this.say('Le serveur ne répond pas : vérifiez la connexion, puis rechargez la page.', true);
        } finally {
            this.busy(false);
        }
    }

    busy(on) {
        this.element.querySelectorAll('button').forEach((button) => { button.disabled = on; });
    }

    // Sans reseau: la photo attend sur l'appareil, avec l'heure de la prise de vue.
    async keep(photo, taken) {
        const store = this.field('store');
        let offline = null;
        try {
            offline = await import('../lib/offline');
            if (!(await offline.available())) throw new Error('stockage');
            await offline.addLabel(photo, { at: taken.toISOString(), product: this.articleValue, store: store.value, label: this.nameValue, storeName: store.selectedOptions ? store.selectedOptions[0].textContent.trim() : '' });
        } catch (error) {
            const what = 'Sans réseau, cette photo n\'a pas pu être gardée sur cet appareil';
            this.say((offline ? await offline.notKept(what, error) : what + '.') + ' Tapez le prix à la main.', true);
            return;
        }
        this.photo = null;
        this.say('Photo gardée sur cet appareil. Au retour du réseau, elle sera envoyée et lue, et le prix lu vous attendra dans « Prix d\'étiquettes à valider ». Elle est effacée une fois lue ; si aucun prix n\'y est lu, elle y reste jusqu\'à votre décision. Aucun prix n\'est enregistré avant votre validation.');
    }

    // Ce qui a ete lu.

    show(reading, claude) {
        const panel = this.panel || this.element;
        const box = this.el('div', 'space-y-3 rounded-md border border-slate-200 bg-white p-3 text-sm text-slate-800');
        box.dataset.labelReading = '';
        const head = this.el('div');
        head.append(this.el('p', 'font-semibold text-slate-900', 'Lu sur l\'étiquette'), this.el('p', 'text-xs text-slate-600', reading.by + '. Rien n\'est rempli sans votre geste.'));
        box.append(head);

        if (reading.empty) {
            const kept = this.hasKeptValue;
            const none = this.el('p', '', 'Aucun prix n\'a été lu : tapez-le à la main' + ((this.photo || kept) && claude && claude.available ? ', ou demandez à Claude de relire la photo.' : '.'));
            none.dataset.labelEmpty = '';
            box.append(none);
            if ((this.photo || kept) && claude) {
                const ask = this.el('div', 'space-y-1');
                if (claude.available) {
                    const button = this.button('Demander à Claude', 'btn btn-secondary', () => (kept ? this.askKept() : this.send('labels/ask', 'Claude relit l\'étiquette…', null)), 'fa-wand-magic-sparkles');
                    button.dataset.labelAsk = '';
                    ask.append(button);
                }
                ask.append(this.el('p', 'text-xs text-slate-600', claude.text));
                box.append(ask);
            }
        }
        const list = this.el('ul', 'divide-y divide-slate-100');
        reading.prices.forEach((price) => {
            const row = this.el('li', 'flex items-center justify-between gap-3 py-2');
            row.dataset.labelPrice = price.value;
            const text = this.el('div', 'min-w-0');
            text.append(this.el('p', 'text-base font-semibold tabular-nums text-slate-900', price.text), this.el('p', 'text-slate-700', price.says));
            if (price.check) text.append(this.el('p', 'text-xs ' + (price.agrees === true ? 'text-slate-600' : 'text-amber-800'), price.check));
            const button = this.button('Reprendre', 'btn btn-secondary shrink-0', () => this.usePrice(price));
            button.setAttribute('aria-label', 'Reprendre ' + price.text + ', ' + price.says);
            row.append(text, button);
            list.append(row);
        });
        if (reading.prices.length > 0) box.append(list);
        if (reading.warning) {
            const warning = this.el('p', 'rounded-md bg-amber-50 px-3 py-2 text-amber-900', reading.warning);
            warning.dataset.labelWarning = '';
            box.append(warning);
        }
        if (reading.promo) box.append(this.el('p', 'text-slate-700', 'L\'étiquette parle d\'une promotion ou d\'une remise : si le prix que vous reprenez en est une, cochez « C\'est une promotion ».'));
        if (reading.deposit) box.append(this.el('p', 'text-slate-700', 'Consigne lue : ' + reading.deposit + ', payée en plus. Elle n\'est pas proposée comme prix.'));
        if (reading.base) box.append(this.el('p', 'text-slate-700', 'Prix de base lu : ' + reading.base + '. Il sert seulement à contrôler le prix.'));
        box.append(this.contentBlock(reading));
        panel.replaceChildren(box);
    }

    setField(name, value) {
        const field = this.field(name);
        if (!field) return;
        field.value = value;
        // Alpine (x-model) et les ecouteurs des formulaires suivent ces evenements.
        field.dispatchEvent(new Event(field.tagName === 'SELECT' ? 'change' : 'input', { bubbles: true }));
    }

    usePrice(price) {
        this.setField('price', price.value);
        this.setField('unit', price.unit);
        const field = this.field('price');
        if (field) field.focus();
    }

    contentBlock(reading) {
        const block = this.el('div', 'space-y-2 border-t border-slate-100 pt-3');
        block.dataset.labelContent = reading.contentState || '';
        const content = reading.content;
        if (!content) {
            block.append(this.el('p', 'text-slate-600', 'Contenu du paquet : non lu.'));
            return block;
        }
        const line = this.el('p', '', 'Contenu lu : ');
        line.append(this.el('span', 'font-semibold text-slate-900', content.text));
        block.append(line);
        const note = this.el('p', 'text-slate-700');
        note.setAttribute('role', 'status');
        note.dataset.labelContentNote = '';
        if (reading.contentState === 'same') line.append(', comme sur la fiche de l\'article (' + reading.article + ').');
        if (reading.contentState === 'missing') {
            line.append('. La fiche de l\'article n\'a pas de contenu.');
            block.append(this.button('Reprendre pour compléter la fiche', 'btn btn-secondary', (event) => this.fixArticle(content, note, event.currentTarget)));
        }
        if (reading.contentState === 'different') {
            line.append('. La fiche de l\'article indique : ' + reading.article + '.');
            const choices = this.el('div', 'flex flex-wrap gap-2');
            choices.append(
                this.button('Pour ce prix seulement', 'btn btn-secondary', () => {
                    this.priceOnly(content);
                    note.replaceChildren('Le prix sera enregistré pour ' + content.text + ' ; la fiche garde ' + reading.article + '. ', this.button('Annuler ce choix', 'font-medium text-brand-800 underline', () => {
                        this.priceOnly(null);
                        note.textContent = '';
                    }));
                }),
                this.button('Corriger la fiche', 'btn btn-secondary', (event) => this.fixArticle(content, note, event.currentTarget)),
            );
            block.append(choices);
        }
        block.append(note);
        return block;
    }

    priceOnly(content) {
        this.setField('contentCount', content ? content.count : '');
        this.setField('contentEach', content ? content.each : '');
        this.setField('contentUnit', content ? content.unit : '');
        this.element.dispatchEvent(new CustomEvent('label-content', { bubbles: true, detail: content }));
    }

    // Le contenu de l'article change: demande le reseau.
    async fixArticle(content, note, button) {
        if (isOffline()) {
            note.textContent = 'Corriger la fiche demande le réseau : rien n\'a été changé.';
            return;
        }
        button.disabled = true;
        try {
            const answer = await this.post('products/' + (this.articleValue || ZERO) + '/label-content', { count: content.count, each: content.each, unit: content.unit });
            if (answer && answer.ok) {
                this.priceOnly(null);
                note.textContent = 'La fiche de l\'article indique maintenant : ' + content.text + '.';
                note.closest('[data-label-content]').querySelectorAll('button').forEach((one) => { one.disabled = true; });
                return;
            }
            note.textContent = (answer && answer.data.error) || 'La fiche n\'a pas été changée.';
        } catch (error) {
            note.textContent = 'Le serveur ne répond pas : la fiche n\'a pas été changée.';
        }
        button.disabled = false;
    }
}
