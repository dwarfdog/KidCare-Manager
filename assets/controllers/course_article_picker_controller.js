/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { buildSearch } from '../lib/search';
import { holdFocus, isTop } from '../lib/dialog';
import { sessionExpired, showSessionExpired } from '../lib/session';
import { euros, numberText } from '../lib/money-text';

/*
 * Choix de l'article d'une ligne de ticket (relecture d'un ticket, ticket confirme).
 *
 * Une seule fenetre et un seul jeu d'articles pour toutes les lignes de la page: les articles sont charges une
 * fois (a la premiere ouverture, ou quand la page est au repos), et l'index de recherche (assets/lib/search.js)
 * n'est construit qu'a la premiere frappe. Un ticket de 60 lignes ne porte donc ni 60 listes, ni 60 controleurs:
 * tous les gestes passent par ce controleur, pose une fois autour des lignes.
 *
 * Dans la fenetre: d'abord les meilleurs candidats pour cette ligne avec leur raison, puis la recherche tolerante
 * dans tout le catalogue, puis la creation d'un article. Les candidats des lignes a verifier sont ecrits une fois
 * dans la page par le serveur (cible « lines », par rang de ligne); ceux des autres lignes (article reconnu a coup
 * sur, ligne ajoutee a la main, ticket confirme) sont demandes a l'ouverture de leur choix.
 * Une proposition n'est jamais appliquee d'office: elle est ecrite a cote, avec son bouton.
 *
 * Chaque ligne porte un bloc [data-article-field]: le champ cache de l'article ([data-article-input]), ceux d'un
 * nouvel article ([data-article-new="name|create|type|…"], crees ici au besoin) et le resume
 * (templates/courses/_article_summary.html.twig) que ce controleur tient a jour.
 */
const RESULTS = 30;
const DEBOUNCE = 90;
// Champs d'un nouvel article: nom ici -> nom envoye au serveur.
const NEW_FIELDS = { name: 'newProductName', create: 'newCreate', type: 'newType', typeLabel: 'newTypeLabel', typeName: 'newTypeName', brand: 'newBrand', precision: 'newPrecision', count: 'newCount', each: 'newEach', unit: 'newContentUnit' };
const NOTHING = { c: [], h: [] };

const node = (tag, className, text) => {
    const element = document.createElement(tag);
    if (className) element.className = className;
    if (text !== undefined && text !== null) element.textContent = text;
    return element;
};
const priceText = (value) => {
    const amount = parseFloat(numberText(value));
    return Number.isFinite(amount) ? euros(amount) : '';
};

export default class extends Controller {
    static targets = ['dialog', 'line', 'searchPane', 'search', 'status', 'list', 'create', 'sameName', 'typeSearch', 'typeStatus', 'typeList', 'brand', 'precision', 'content', 'hints', 'lines', 'packTemplate'];

    static values = { articlesUrl: String, insightUrl: String, candidatesUrl: String, submit: Boolean };

    connect() {
        this.field = null;
        this.options = [];
        this.active = -1;
        this.type = null;
        this.insightTimers = new WeakMap();
        this.insightRuns = new WeakMap();
        this.fetched = new WeakMap();
        // Les articles sont prepares quand la page est au repos: la premiere ouverture est immediate.
        this.idle = setTimeout(() => this.load().catch(() => {}), 1500);
    }

    disconnect() {
        clearTimeout(this.idle);
        clearTimeout(this.searchTimer);
        if (this.release) this.release();
    }

    // Donnees.

    load() {
        if (!this.loading) {
            this.loading = fetch(this.articlesUrlValue, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
                .then(async (response) => {
                    if (sessionExpired(response)) {
                        showSessionExpired(false);
                        throw new Error('session');
                    }
                    if (!response.ok || !(response.headers.get('content-type') || '').includes('json')) throw new Error('articles');
                    const loaded = await response.json();
                    this.articles = loaded.articles || [];
                    this.types = loaded.types || [];
                    this.byId = new Map(this.articles.map((article) => [article.id, article]));
                })
                .catch((error) => {
                    // Un echec n'est pas garde: la prochaine ouverture reessaie.
                    this.loading = null;
                    throw error;
                });
        }
        return this.loading;
    }

    // Index de recherche des articles, construit a la premiere frappe: le type et l'article d'abord, puis la marque,
    // le nom allemand, les enseignes et les libelles des tickets.
    rank(query) {
        if (!this.articleSearch) {
            this.articleSearch = buildSearch(this.articles.map((article) => ({
                key: article.id,
                name: [article.type, article.name].filter(Boolean).join(' '),
                aliases: [article.ticket, article.german, article.family, ...(article.labels || []).map((label) => label.l), ...(article.chains || []).map((chain) => chain.n)].filter(Boolean),
                usual: article.usual,
            })));
        }
        const found = this.articleSearch(query);
        return found === null ? null : found.map((item) => this.byId.get(item.key)).filter(Boolean);
    }

    rankTypes(query) {
        if (!this.typeSearchIndex) {
            this.typeSearchIndex = buildSearch(this.types.map((type) => ({ key: type.id, name: type.name, aliases: [type.family].filter(Boolean), usual: type.usual })));
            this.typeById = new Map(this.types.map((type) => [type.id, type]));
        }
        const found = this.typeSearchIndex(query);
        return found === null ? [] : found.map((item) => this.typeById.get(item.key)).filter(Boolean);
    }

    // La ligne.

    fieldOf(element) {
        return element.closest('[data-article-field]');
    }

    labelOf(field) {
        const input = field.closest('[data-review-row]')?.querySelector('[name$="[rawLabel]"]');
        return (input ? input.value : field.dataset.label || '').trim();
    }

    priceOf(field) {
        const input = field.closest('[data-review-row]')?.querySelector('[data-review-amount]');
        return priceText(input ? input.value : field.dataset.price);
    }

    input(field) {
        return field.querySelector('[data-article-input]');
    }

    newField(field, name) {
        return field.querySelector('[data-article-new="' + name + '"]');
    }

    // Pose un champ du nouvel article; le champ cache est cree a la premiere valeur.
    setNew(field, name, value) {
        let hidden = this.newField(field, name);
        if (!hidden) {
            if (value === '') return;
            const product = this.input(field);
            hidden = document.createElement('input');
            hidden.type = 'hidden';
            hidden.dataset.articleNew = name;
            if (field.closest('[data-review-row]')) {
                // Ligne de la relecture: « lines[3][newType] », renumerote avec la ligne
                // (course_receipt_review_controller.js).
                hidden.dataset.name = NEW_FIELDS[name];
                hidden.name = product.name.replace(/\[[^\]]+\]$/, '[' + NEW_FIELDS[name] + ']');
            } else {
                hidden.name = NEW_FIELDS[name];
            }
            product.after(hidden);
        }
        hidden.value = value;
    }

    // Candidats (« c ») et propositions pour un nouvel article (« h ») d'une ligne: ceux de la page, sinon ceux
    // qui ont ete demandes pour ce libelle.
    dataFor(field) {
        if (!this.pageData) {
            this.pageData = {};
            if (this.hasLinesTarget) {
                try {
                    this.pageData = JSON.parse(this.linesTarget.textContent || '{}') || {};
                } catch (error) { /* Donnees illisibles: le choix reste utilisable par la recherche. */ }
            }
        }
        const key = field.dataset.articleKey;
        const fetched = this.fetched.get(field);
        const known = (key !== undefined ? this.pageData[key] : null) || (fetched && fetched.label === this.labelOf(field) ? fetched.answer : null) || NOTHING;
        return { c: Array.isArray(known.c) ? known.c : [], h: Array.isArray(known.h) ? known.h : [], loading: !!(fetched && fetched.label === this.labelOf(field) && fetched.answer === null) };
    }

    // Les candidats que la page ne porte pas sont demandes a l'ouverture du choix, une fois par libelle.
    fetchCandidates(field) {
        const label = this.labelOf(field);
        const key = field.dataset.articleKey;
        if (!this.candidatesUrlValue || label === '' || (key !== undefined && this.dataFor(field).c.length + this.dataFor(field).h.length > 0)) return;
        if (this.fetched.get(field)?.label === label) return;
        const asked = { label, answer: null };
        this.fetched.set(field, asked);
        const barcode = field.closest('[data-review-row]')?.querySelector('[name$="[barcode]"]')?.value || field.dataset.barcode || '';
        const done = () => {
            if (this.field !== field || this.fetched.get(field) !== asked) return;
            if (this.createTarget.classList.contains('hidden')) this.render();
            else this.renderHints(this.dataFor(field).h);
        };
        fetch(this.candidatesUrlValue + '?' + new URLSearchParams({ label, barcode }), { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then((response) => (response.ok && (response.headers.get('content-type') || '').includes('json') ? response.json() : NOTHING))
            .then((answer) => {
                asked.answer = answer || NOTHING;
                done();
            })
            .catch(() => {
                // Reseau coupe: pas de candidats cette fois, la recherche reste utilisable; la prochaine ouverture
                // redemande.
                if (this.fetched.get(field) === asked) this.fetched.delete(field);
                asked.answer = NOTHING;
                done();
            });
    }

    // Fenetre.

    open(event) {
        const field = this.fieldOf(event.currentTarget);
        if (!field) return;
        this.field = field;
        const label = this.labelOf(field);
        const price = this.priceOf(field);
        this.lineTarget.textContent = 'Libellé du ticket : « ' + (label || 'ligne sans libellé') + ' »' + (price ? ' · ' + price : '');
        this.searchTarget.value = '';
        this.showSearch(false);
        this.dialogTarget.classList.remove('hidden');
        this.dialogTarget.classList.add('flex');
        if (this.release) this.release();
        this.release = holdFocus(this.dialogTarget, this.searchTarget, () => this.close());
        this.fetchCandidates(field);
        this.render();
        if (!this.byId) {
            this.statusTarget.textContent = 'Chargement du catalogue…';
            this.load().then(() => {
                if (this.field === field) this.render();
            }).catch(() => {
                this.statusTarget.textContent = 'Le catalogue n\'a pas pu être chargé (réseau ou serveur). Fermez cette fenêtre et rouvrez-la pour réessayer ; les candidats ci-dessous restent utilisables.';
            });
        }
    }

    close() {
        if (this.dialogTarget.classList.contains('hidden')) return;
        this.dialogTarget.classList.add('hidden');
        this.dialogTarget.classList.remove('flex');
        this.field = null;
        if (this.release) {
            this.release();
            this.release = null;
        }
    }

    backdrop(event) {
        if (event.target === this.dialogTarget) this.close();
    }

    // Ecoute sur la fenetre du navigateur: Echap agit aussi quand l'element qui avait le focus a ete redessine.
    key(event) {
        if (this.dialogTarget.classList.contains('hidden')) return;
        if (event.key === 'Escape') {
            if (!isTop(this.dialogTarget)) return;
            event.preventDefault();
            // Depuis la creation, Echap revient a la recherche; depuis la recherche, il ferme.
            if (!this.createTarget.classList.contains('hidden')) this.showSearch();
            else this.close();
            return;
        }
        // Dans le champ du type, Entree prend le premier type propose.
        if (event.target === this.typeSearchTarget && event.key === 'Enter') {
            event.preventDefault();
            this.typeListTarget.querySelector('[role="option"]')?.click();
            return;
        }
        if (event.target !== this.searchTarget) return;
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            this.activate(this.active + (event.key === 'ArrowDown' ? 1 : -1));
        } else if (event.key === 'Enter') {
            event.preventDefault();
            if (this.options[this.active]) this.pick(this.options[this.active].dataset.id);
        }
    }

    activate(index) {
        if (this.options.length === 0) {
            this.active = -1;
            this.searchTarget.removeAttribute('aria-activedescendant');
            return;
        }
        this.active = Math.max(0, Math.min(this.options.length - 1, index));
        this.options.forEach((option, position) => {
            const on = position === this.active;
            option.setAttribute('aria-selected', on ? 'true' : 'false');
            option.classList.toggle('ring-2', on);
            option.classList.toggle('ring-brand-500', on);
        });
        const current = this.options[this.active];
        this.searchTarget.setAttribute('aria-activedescendant', current.id);
        current.scrollIntoView({ block: 'nearest' });
    }

    // La frappe ne redessine que la liste: le champ garde le curseur.
    search() {
        clearTimeout(this.searchTimer);
        this.searchTimer = setTimeout(() => this.render(), DEBOUNCE);
    }

    render() {
        if (!this.field) return;
        const query = this.searchTarget.value.trim();
        const current = this.input(this.field)?.value || '';
        const known = this.dataFor(this.field);
        const candidates = known.c;
        const groups = [];
        if (candidates.length > 0 && query === '') {
            groups.push({
                title: 'Meilleurs candidats pour cette ligne',
                items: candidates.map((candidate) => ({ article: this.byId?.get(candidate.id) || { id: candidate.id, type: candidate.type, name: candidate.name }, reason: candidate.reason, trust: candidate.trust })),
            });
        }
        let status = '';
        if (query !== '' && this.byId) {
            const found = this.rank(query) || [];
            const reasons = new Map(candidates.map((candidate) => [candidate.id, candidate]));
            groups.push({
                title: found.length > 0 ? 'Dans tout le catalogue' : '',
                items: found.slice(0, RESULTS).map((article) => ({ article, reason: reasons.get(article.id)?.reason, trust: reasons.get(article.id)?.trust })),
            });
            status = found.length === 0 ? 'Aucun article du catalogue ne correspond à « ' + query + ' ». Vérifiez l\'orthographe, ou créez un nouvel article.'
                : (found.length > RESULTS ? RESULTS + ' premiers articles sur ' + found.length + ' : précisez la recherche pour en voir moins.' : found.length + ' article' + (found.length > 1 ? 's' : '') + ' trouvé' + (found.length > 1 ? 's' : '') + '.');
        } else if (query !== '') {
            status = 'Chargement du catalogue…';
        } else if (this.byId) {
            status = (known.loading ? 'Recherche des meilleurs candidats pour cette ligne… ' : (candidates.length > 0 ? '' : 'Aucun candidat pour cette ligne. ')) + 'Tapez pour chercher parmi les ' + this.articles.length + ' articles du catalogue.';
        }
        this.statusTarget.textContent = status;

        this.options = [];
        const fragment = document.createDocumentFragment();
        groups.forEach((group) => {
            if (group.items.length === 0) return;
            const section = node('div', 'space-y-1.5');
            if (group.title) section.append(node('p', 'text-xs font-semibold uppercase tracking-wide text-slate-500', group.title));
            group.items.forEach((item) => {
                const option = this.option(item.article, item.reason, item.trust, item.article.id === current);
                option.id = 'article-picker-option-' + this.options.length;
                this.options.push(option);
                section.append(option);
            });
            fragment.append(section);
        });
        this.listTarget.replaceChildren(fragment);
        this.active = -1;
        this.searchTarget.removeAttribute('aria-activedescendant');
        // Pendant une recherche, le premier resultat est pret pour Entree.
        if (query !== '' && this.options.length > 0) this.activate(0);
    }

    // Une proposition: le type de produit en clair, puis l'article, puis en petit les enseignes et leur dernier prix;
    // les libelles des tickets ne viennent qu'en dernier.
    option(article, reason, trust, selected) {
        const option = node('button', 'flex w-full min-h-[2.75rem] items-start gap-3 rounded-md border border-slate-200 bg-white p-2 text-left hover:border-brand-400 hover:bg-brand-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500');
        option.type = 'button';
        option.setAttribute('role', 'option');
        option.setAttribute('aria-selected', 'false');
        option.dataset.id = article.id;
        option.dataset.action = 'course-article-picker#choose';
        if (article.image) {
            const image = node('img', 'h-12 w-12 shrink-0 rounded-md border border-slate-200 bg-white object-contain');
            image.src = article.image;
            image.alt = '';
            image.loading = 'lazy';
            image.width = 48;
            image.height = 48;
            option.append(image);
        } else {
            const blank = node('span', 'flex h-12 w-12 shrink-0 items-center justify-center rounded-md border border-dashed border-slate-200 text-slate-300');
            blank.setAttribute('aria-hidden', 'true');
            blank.append(node('i', 'fa-solid fa-basket-shopping'));
            option.append(blank);
        }
        const text = node('span', 'min-w-0 flex-1');
        const title = node('span', 'block text-sm font-semibold text-slate-900', article.type || 'Sans type de produit');
        if (selected) title.append(node('span', 'ml-2 rounded-full bg-brand-100 px-2 py-0.5 text-xs font-medium text-brand-800', 'article actuel de la ligne'));
        text.append(title);
        text.append(node('span', 'block text-sm text-slate-800', article.name || ''));
        const chains = (article.chains || []).slice(0, 4).map((chain) => chain.n + ' ' + chain.p + ' (le ' + chain.d + ')');
        text.append(node('span', 'block text-xs text-slate-600', chains.length > 0 ? 'Acheté chez ' + chains.join(' · ') : (this.byId ? 'Jamais acheté jusqu\'ici' : '')));
        const labels = (article.labels || []).slice(0, 3).map((label) => '« ' + label.l + ' »');
        if (labels.length > 0) text.append(node('span', 'block truncate text-xs text-slate-500', 'Sur les tickets : ' + labels.join(', ')));
        if (reason) {
            text.append(node('span', 'mt-0.5 block text-xs font-medium ' + (trust === 'sure' ? 'text-emerald-800' : 'text-amber-800'), (trust === 'sure' ? 'Reconnu : ' : (trust === 'check' ? 'À vérifier : ' : 'Proposé : ')) + reason));
        }
        option.append(text);
        return option;
    }

    choose(event) {
        this.pick(event.currentTarget.dataset.id);
    }

    // Bouton ecrit sur la ligne elle-meme (autre candidat, « ce prix correspond plutôt à… »).
    take(event) {
        const field = this.fieldOf(event.currentTarget);
        const id = event.currentTarget.dataset.id;
        if (!field || !id) return;
        this.field = field;
        this.pick(id);
    }

    // Choix d'un article existant.

    pick(id) {
        const field = this.field;
        if (!field || !id) return;
        const candidate = this.dataFor(field).c.find((one) => one.id === id);
        const article = this.byId?.get(id) || candidate || { id };
        this.input(field).value = id;
        Object.keys(NEW_FIELDS).forEach((name) => this.setNew(field, name, ''));
        delete field.dataset.followLabel;
        this.close();
        if (this.submitValue) {
            // Ticket confirme: le choix est enregistre tout de suite.
            field.closest('form')?.requestSubmit();
            return;
        }
        this.summary(field, { type: article.type || 'aucun', name: article.name || '', tracking: 'Suivi du prix de : ' + (article.name || 'cet article'), open: 'Changer' });
        this.clearNotes(field);
        // L'alerte de prix de la ligne se recalcule avec le nouvel article (course_receipt_viewer_controller.js).
        this.input(field).dispatchEvent(new Event('change', { bubbles: true }));
        this.insight(field);
        field.querySelector('[data-action~="course-article-picker#open"]')?.focus();
    }

    summary(field, parts) {
        const set = (selector, text) => {
            const element = field.querySelector(selector);
            if (element && text !== undefined) element.textContent = text;
        };
        set('[data-article-type]', parts.type);
        set('[data-article-name]', parts.name);
        set('[data-article-tracking]', parts.tracking);
        set('[data-article-open-text]', parts.open);
    }

    // L'article vient d'etre choisi a la main: « à vérifier », « ce prix correspond plutôt à… » et les autres
    // candidats ecrits sous la ligne n'ont plus lieu d'etre (les candidats restent en tete du choix).
    clearNotes(field) {
        field.querySelector('[data-article-trust]')?.remove();
        field.querySelector('[data-article-suggestions]')?.remove();
        field.querySelector('[data-article-hint]')?.remove();
        field.querySelector('[data-article-unknown]')?.remove();
        this.pack(field, null);
    }

    pack(field, hint) {
        let block = field.querySelector('[data-article-pack]');
        if (!hint) {
            block?.remove();
            return;
        }
        if (!block) {
            if (!this.hasPackTemplateTarget) return;
            block = this.packTemplateTarget.content.firstElementChild.cloneNode(true);
            field.append(block);
        }
        block.querySelector('[data-article-pack-text]').textContent = hint.text;
        const button = block.querySelector('[data-article-pack-button]');
        if (button) {
            button.dataset.id = hint.id;
            button.textContent = 'Choisir « ' + hint.article + ' »';
        }
    }

    // Ce que la ligne devient (rattachement, suivi de prix, bouteille ou pack).

    // Un prix, une quantite ou le contenu de la ligne a change: la phrase « Suivi du prix de… » est recalculee.
    refresh(event) {
        if (!this.insightUrlValue || !(event.target instanceof Element)) return;
        if (!event.target.matches('[data-review-unit-price], [data-review-amount], [data-review-discount], [name$="[unit]"], [name$="[quantity]"], [name$="[contentQuantity]"], [name$="[contentUnit]"], [name$="[rawLabel]"]')) return;
        const field = event.target.closest('[data-review-row]')?.querySelector('[data-article-field]');
        if (!field || !this.input(field)?.value) return;
        clearTimeout(this.insightTimers.get(field));
        this.insightTimers.set(field, setTimeout(() => this.insight(field), 350));
    }

    async insight(field) {
        const product = this.input(field)?.value || '';
        const row = field.closest('[data-review-row]');
        if (!this.insightUrlValue || !row || product === '') return;
        const value = (selector) => row.querySelector(selector)?.value || '';
        const query = new URLSearchParams({
            product,
            label: value('[name$="[rawLabel]"]'),
            unit: value('[name$="[unit]"]') || 'piece',
            quantity: value('[name$="[quantity]"]') || '1',
            unitPrice: value('[data-review-unit-price]'),
            lineTotal: value('[data-review-amount]'),
            discount: value('[data-review-discount]'),
            contentQuantity: value('[name$="[contentQuantity]"]'),
            contentUnit: value('[name$="[contentUnit]"]'),
        });
        // Seule la derniere reponse compte.
        const run = (this.insightRuns.get(field) || 0) + 1;
        this.insightRuns.set(field, run);
        try {
            const response = await fetch(this.insightUrlValue + '?' + query, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
            if (sessionExpired(response)) {
                showSessionExpired(false);
                return;
            }
            if (!response.ok || !(response.headers.get('content-type') || '').includes('json')) return;
            const answer = await response.json();
            if (this.insightRuns.get(field) !== run || !answer.article || this.input(field).value !== answer.article.id) return;
            this.summary(field, { type: answer.article.type || 'aucun', name: answer.article.article, tracking: answer.article.tracking });
            this.pack(field, answer.article.pack || null);
        } catch (error) { /* Reseau coupe: le resume d'avant reste, la relecture n'est pas bloquee. */ }
    }

    // Nouvel article.

    // Tant que le nouvel article est nomme d'apres le libelle, il suit la saisie du libelle.
    labelTyped(event) {
        if (!(event.target instanceof Element) || !event.target.matches('[name$="[rawLabel]"]')) return;
        const field = event.target.closest('[data-review-row]')?.querySelector('[data-article-field]');
        if (!field || field.dataset.followLabel !== '1' || this.input(field).value !== '') return;
        this.setNew(field, 'name', event.target.value.trim());
    }

    showSearch(focus = true) {
        this.createTarget.classList.add('hidden');
        this.searchPaneTarget.classList.remove('hidden');
        if (focus) this.searchTarget.focus();
    }

    showCreate() {
        const field = this.field;
        if (!field) return;
        this.searchPaneTarget.classList.add('hidden');
        this.createTarget.classList.remove('hidden');
        // Les champs repartent de ce que la ligne dit deja de son nouvel article (jamais d'une proposition).
        const stored = (name) => this.newField(field, name)?.value || '';
        this.type = stored('type') ? { id: stored('type'), name: stored('typeLabel') } : null;
        this.family = null;
        this.typeSearchTarget.value = this.type ? this.type.name : stored('typeName');
        this.brandTarget.value = stored('brand');
        this.precisionTarget.value = stored('precision');
        this.contentInput('count').value = stored('count');
        this.contentInput('each').value = stored('each');
        if (stored('unit')) this.contentInput('unit').value = stored('unit');
        this.contentInput('each').dispatchEvent(new Event('input', { bubbles: true }));
        this.typeListTarget.replaceChildren();
        this.typeNote();
        this.renderHints(this.dataFor(field).h);
        this.sameNameNote(field);
        // Le catalogue peut encore etre en route (fenetre ouverte des l'arrivee sur la page): la mention suit son
        // arrivee.
        if (!this.articles) {
            this.load().then(() => {
                if (this.field === field && !this.createTarget.classList.contains('hidden')) this.sameNameNote(field);
            }).catch(() => {});
        }
        this.typeSearchTarget.focus();
    }

    // Un article porte deja ce libelle: le signaler, pour que le nouveau s'en distingue (le pack et la bouteille).
    sameNameNote(field) {
        const label = this.labelOf(field).toLocaleLowerCase('fr');
        const same = label === '' ? [] : (this.articles || []).filter((article) => (article.ticket || '').toLocaleLowerCase('fr') === label);
        this.sameNameTarget.classList.toggle('hidden', same.length === 0);
        this.sameNameTarget.textContent = same.length === 0 ? '' : 'Un article du catalogue porte déjà ce libellé : « ' + [same[0].type, same[0].name].filter(Boolean).join(' — ') + ' ». Le nouvel article sera suivi à part : indiquez ce qui l\'en distingue (précision, contenu), ou revenez à la recherche pour choisir l\'article existant.';
    }

    contentInput(name) {
        return this.contentTarget.querySelector('[data-course-content-target="' + name + '"]');
    }

    typeTyped() {
        const query = this.typeSearchTarget.value.trim();
        // Le texte ne correspond plus au type choisi: il redevient un nom libre.
        if (this.type && query !== this.type.name) this.type = null;
        const show = () => {
            const found = query === '' || !this.byId ? [] : this.rankTypes(query).slice(0, 8);
            this.typeListTarget.replaceChildren(...found.map((type) => {
                const option = node('button', 'flex w-full min-h-[2.75rem] items-center justify-between gap-3 rounded-md border border-slate-200 bg-white px-3 py-2 text-left text-sm hover:border-brand-400 hover:bg-brand-50');
                option.type = 'button';
                option.setAttribute('role', 'option');
                option.dataset.action = 'course-article-picker#chooseType';
                option.dataset.id = type.id;
                option.append(node('span', 'font-semibold text-slate-900', type.name), node('span', 'shrink-0 text-xs text-slate-600', [type.family, type.count + ' article' + (type.count > 1 ? 's' : '')].filter(Boolean).join(' · ')));
                return option;
            }));
            this.typeSearchTarget.setAttribute('aria-expanded', found.length > 0 ? 'true' : 'false');
            this.typeNote();
        };
        if (this.byId) show();
        else this.load().then(show).catch(() => this.typeNote());
    }

    chooseType(event) {
        const type = (this.types || []).find((one) => one.id === event.currentTarget.dataset.id);
        if (!type) return;
        this.setType(type);
    }

    setType(type) {
        this.type = { id: type.id, name: type.name };
        this.typeSearchTarget.value = type.name;
        this.typeListTarget.replaceChildren();
        this.typeSearchTarget.setAttribute('aria-expanded', 'false');
        this.typeNote();
        this.brandTarget.focus();
    }

    // Dit ce que le champ du type va donner: un type existant, un nouveau type, ou aucun.
    typeNote() {
        const typed = this.typeSearchTarget.value.trim();
        const same = (this.types || []).find((type) => type.name.toLocaleLowerCase('fr') === typed.toLocaleLowerCase('fr'));
        if (!this.type && same) this.type = { id: same.id, name: same.name };
        this.typeStatusTarget.textContent = this.type ? 'Type existant : « ' + this.type.name + ' ». L\'article en prendra la famille et l\'unité de comparaison.'
            : (typed !== '' ? 'Nouveau type : « ' + typed + ' » sera créé avec cet article. Choisissez-le dans la liste s\'il existe déjà.' : 'Sans type : l\'article restera seul, vous pourrez le ranger plus tard.');
    }

    // Les propositions pour un nouvel article sont ecrites a cote des champs; « Reprendre » les y recopie.
    renderHints(hints) {
        const items = [];
        hints.forEach((hint) => {
            const parts = [];
            if (hint.type || hint.typeName) parts.push({ text: 'type « ' + (hint.type ? hint.type.name : hint.typeName) + ' »', apply: () => { if (hint.type) this.setType(hint.type); else this.freeType(hint.typeName); } });
            // La famille range la ligne (son champ « Catégorie »): elle n'y est posee qu'a la creation de l'article.
            if (hint.family && !this.submitValue) parts.push({ text: 'famille « ' + hint.family.name + ' »', apply: () => { this.family = hint.family; return 'Reprise : la ligne sera rangée dans cette famille.'; } });
            if (hint.brand) parts.push({ text: 'marque « ' + hint.brand + ' »', apply: () => { this.brandTarget.value = hint.brand; } });
            if (hint.precision) parts.push({ text: 'précision « ' + hint.precision + ' »', apply: () => { this.precisionTarget.value = hint.precision; } });
            if (hint.content && hint.content.text) parts.push({ text: 'contenu ' + hint.content.text, apply: () => this.fillContent(hint.content) });
            parts.forEach((part) => {
                const item = node('li', 'flex flex-wrap items-center gap-x-2 gap-y-1');
                const text = node('span');
                const icon = node('i', hint.source === 'claude' ? 'fa-solid fa-wand-magic-sparkles' : 'fa-regular fa-lightbulb');
                icon.setAttribute('aria-hidden', 'true');
                text.append(icon, ' Proposé : ', node('strong', 'font-semibold', part.text), ' (' + hint.reason + ')');
                const button = node('button', 'btn btn-secondary btn-sm touch:min-h-[2.75rem]', 'Reprendre');
                button.type = 'button';
                button.setAttribute('aria-label', 'Reprendre la proposition : ' + part.text);
                button.addEventListener('click', () => {
                    const note = part.apply();
                    if (typeof note === 'string') button.replaceWith(node('span', 'font-medium text-emerald-800', note));
                });
                item.append(text, button);
                items.push(item);
            });
        });
        this.hintsTarget.replaceChildren(...items);
    }

    freeType(name) {
        this.type = null;
        this.typeSearchTarget.value = name;
        this.typeNote();
    }

    fillContent(content) {
        const text = (value) => (value === null || value === undefined ? '' : String(value).replace('.', ','));
        this.contentInput('count').value = text(content.count);
        this.contentInput('each').value = text(content.each);
        if (content.unit) this.contentInput('unit').value = content.unit;
        this.contentInput('each').dispatchEvent(new Event('input', { bubbles: true }));
    }

    createArticle() {
        const field = this.field;
        if (!field) return;
        const typed = this.typeSearchTarget.value.trim();
        this.typeNote();
        const count = this.contentInput('count').value.trim();
        const each = this.contentInput('each').value.trim();
        this.applyNew(field, {
            name: this.labelOf(field),
            // Creation demandee: un article du meme nom n'est pas repris a la place.
            create: '1',
            type: this.type ? this.type.id : '',
            typeLabel: this.type ? this.type.name : '',
            typeName: this.type ? '' : typed,
            brand: this.brandTarget.value.trim(),
            precision: this.precisionTarget.value.trim(),
            count,
            each,
            unit: each !== '' ? this.contentInput('unit').value : '',
        }, this.family);
    }

    // « Redemander à Claude » sous une ligne dont il n'avait pas reconnu le libelle: ce seul libelle repart, par le
    // formulaire de la page (hors du formulaire du ticket), qui demande confirmation avant d'envoyer.
    reask(event) {
        const form = document.getElementById('review-reask-claude');
        const label = event.currentTarget.dataset.label || '';
        if (!form || label === '') return;
        form.querySelector('input[name="label"]').value = label;
        form.requestSubmit();
    }

    // « Reprendre » sous une ligne: toute la proposition de Claude decrit le nouvel article de cette ligne, d'un clic.
    takeHint(event) {
        const field = this.fieldOf(event.currentTarget);
        const hint = field ? this.dataFor(field).h[Number(event.currentTarget.dataset.hint)] : null;
        if (!field || !hint) return;
        const content = hint.content || {};
        const text = (value) => (value === null || value === undefined ? '' : String(value).replace('.', ','));
        const each = text(content.each);
        this.applyNew(field, {
            name: this.labelOf(field),
            create: '1',
            type: hint.type ? hint.type.id : '',
            typeLabel: hint.type ? hint.type.name : '',
            typeName: hint.type ? '' : (hint.typeName || ''),
            brand: hint.brand || '',
            precision: hint.precision || '',
            count: text(content.count),
            each,
            unit: each !== '' ? (content.unit || '') : '',
        }, hint.family || null);
    }

    // Le nouvel article d'une ligne: ses champs caches, son resume, et la famille de la ligne quand elle est reprise.
    applyNew(field, values, family) {
        this.input(field).value = '';
        Object.entries(values).forEach(([name, value]) => this.setNew(field, name, value));
        field.dataset.followLabel = '1';
        this.close();
        if (this.submitValue) {
            field.closest('form')?.requestSubmit();
            return;
        }
        const category = family ? field.closest('[data-review-row]')?.querySelector('select[name$="[category]"]') : null;
        if (category && [...category.options].some((option) => option.value === family.id)) {
            category.value = family.id;
            category.dispatchEvent(new Event('change', { bubbles: true }));
        }
        const content = values.each !== '' ? (values.count !== '' ? values.count + ' × ' : '') + values.each + ' ' + values.unit : (values.count !== '' ? values.count + ' unité(s)' : '');
        const details = [values.brand, values.precision, content].filter((part) => part !== '');
        this.summary(field, {
            type: values.typeLabel || (values.typeName ? values.typeName + ' (nouveau type)' : 'aucun pour l\'instant'),
            name: details.length > 0 ? 'Nouvel article : ' + details.join(' · ') : 'Nouvel article, nommé d\'après le libellé du ticket',
            tracking: 'Créé à la confirmation du ticket : son prix sera suivi à part des autres articles. S\'il est déjà au catalogue, choisissez-le.',
            open: 'Choisir',
        });
        this.clearNotes(field);
        this.input(field).dispatchEvent(new Event('change', { bubbles: true }));
        field.querySelector('[data-action~="course-article-picker#open"]')?.focus();
    }
}
