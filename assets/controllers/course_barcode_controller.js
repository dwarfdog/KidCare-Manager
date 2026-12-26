/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { cleanCode, reasonOf, startScan, support, validCode } from '../lib/barcode';
import { canvasToJpeg, decodeImage, drawScaled } from '../lib/image';
import { sessionExpired, showSessionExpired } from '../lib/session';
import { holdFocus, isTop } from '../lib/dialog';
import { ACTION_HEADER, actionId, answered, canQueue, isNetworkError, isOffline, notKept, queueAction } from '../lib/courses_queue';
import { defaultUntil, lastStore, rememberStore, shelfBody, shelfProblem, today } from '../lib/shelf';

// Code-barres au telephone, fenetre plein ecran ouverte depuis « Mes courses »
// (templates/courses/_scan_dialog.html.twig):
//  viser un produit -> le serveur dit quelle fiche c'est (GET lookup) -> l'ajouter a la liste, ouvrir sa fiche,
//  completer sa contenance ou sa photo. Rien n'est ecrit sans action explicite.
//  - code « sur » (lu sur un ticket): la fiche est donnee d'emblee;
//  - code « propose »: l'ecran demande « Est-ce « … » ? » ou « Est-ce un de ces articles ? » (rapprochement propose,
//    jamais applique);
//  - contenance d'Open Food Facts: proposee, jamais appliquee seule.
// L'ajout a la liste passe par l'evenement « course:scan-add » que recoit l'ecran « Mes courses »: lui seul parle a la
// liste.
export default class extends Controller {
    static targets = ['dialog', 'video', 'status', 'result', 'manualInput', 'torch', 'stage', 'picture'];
    static values = { lookupUrl: String, barcodeSetUrl: String, sizeSetUrl: String, pictureSetUrl: String, tokenUrl: String, engine: String, shelfUrl: String, newProductUrl: String };

    connect() {
        this.session = null;
        this.busy = false;
        this.product = null;
    }

    disconnect() {
        this.stopCamera();
    }

    // Ouverture et fermeture.

    async open() {
        this.dialogTarget.classList.remove('hidden');
        this.dialogTarget.classList.add('flex');
        document.documentElement.classList.add('overflow-hidden');
        if (!this.release) this.release = holdFocus(this.dialogTarget, undefined, () => this.close());
        this.clearResult();
        await this.startCamera();
    }

    close() {
        this.stopCamera();
        this.dialogTarget.classList.add('hidden');
        this.dialogTarget.classList.remove('flex');
        document.documentElement.classList.remove('overflow-hidden');
        if (this.release) this.release();
        this.release = null;
    }

    escape(event) {
        if (event.key === 'Escape' && isTop(this.dialogTarget)) this.close();
    }

    async startCamera() {
        this.stopCamera();
        // Numero de cette ouverture: une fermeture (ou une autre ouverture) pendant que l'appareil photo
        // demarre la perime, et la camera qui arrive ensuite est aussitot rendue.
        const run = this.run;
        this.keepNote = false;
        this.stageTarget.classList.remove('hidden');
        const available = support();
        if (!available.ok) {
            this.stageTarget.classList.add('hidden');
            this.say(available.reason === 'insecure'
                ? 'L\'appareil photo demande une adresse sécurisée (https, ou localhost). Tapez le code ci-dessous, ou photographiez-le.'
                : 'Ce navigateur ne sait pas ouvrir l\'appareil photo. Tapez le code ci-dessous.', true);
            this.manualInputTarget.focus();
            return;
        }
        this.say('Ouverture de l\'appareil photo…');
        try {
            const session = await startScan(this.videoTarget, (code) => this.found(code), { engine: this.engineValue || undefined });
            if (run !== this.run) {
                try { session.stop(); } catch (error) { /* Deja arretee. */ }
                return;
            }
            this.session = session;
            // Un message de saisie refusee, ecrit pendant l'ouverture de la camera, n'est pas efface.
            if (!this.keepNote) this.say('Visez le code-barres de l\'article, bien à plat, dans le cadre.');
            if (this.hasTorchTarget) this.torchTarget.classList.toggle('hidden', !this.session.torch);
        } catch (error) {
            if (run !== this.run) return;
            this.stageTarget.classList.add('hidden');
            const reason = reasonOf(error);
            this.say(reason === 'denied' ? 'L\'accès à l\'appareil photo est refusé : autorisez-le dans les réglages du navigateur, ou tapez le code ci-dessous.'
                : (reason === 'nocamera' ? 'Aucun appareil photo n\'a été trouvé : tapez le code ci-dessous.'
                : (reason === 'busy' ? 'L\'appareil photo est utilisé par une autre application : fermez-la, ou tapez le code ci-dessous.'
                : 'L\'appareil photo ne s\'est pas ouvert : tapez le code ci-dessous.')), true);
        }
    }

    stopCamera() {
        this.run = (this.run || 0) + 1;
        try { this.session?.stop(); } catch (error) { /* Deja arrete. */ }
        this.session = null;
        this.torchOn = false;
    }

    async torch() {
        if (!this.session?.torch) return;
        this.torchOn = !this.torchOn;
        try { await this.session.torch(this.torchOn); } catch (error) { this.torchOn = !this.torchOn; }
    }

    // Un code est lu ou tape.

    manualSubmit(event) {
        event.preventDefault();
        const code = cleanCode(this.manualInputTarget.value);
        if (!validCode(code)) {
            this.keepNote = true;
            this.say('Ce code n\'est pas valide (8, 12, 13 ou 14 chiffres, avec une clé de contrôle juste) : vérifiez les chiffres.', true);
            return;
        }
        this.found(code);
    }

    async found(code) {
        if (this.busy) return;
        this.busy = true;
        this.stopCamera();
        this.stageTarget.classList.add('hidden');
        this.say('Code ' + code + ' : recherche de l\'article…');
        this.clearResult();
        try {
            const response = await fetch(this.lookupUrlValue.replace('__CODE__', code), { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
            if (sessionExpired(response)) {
                showSessionExpired(false);
                this.say('Votre session a expiré.', true);
                return;
            }
            const data = await response.json().catch(() => ({}));
            if (!response.ok && !data.found) {
                // Code invalide ou recherche refusee: le message reste affiche, le bouton relance la camera.
                this.say(data.invalid ? 'Code ' + code + ' : ' + (data.error || 'code non valide.') : (data.error || 'La recherche du code a échoué. Réessayez.'), true);
                this.showAgain();
                return;
            }
            this.show(code, data);
        } catch (error) {
            this.say('Le serveur ne répond pas : vérifiez la connexion.', true);
            this.showAgain();
        } finally {
            this.busy = false;
        }
    }

    // Resultat.

    clearResult() {
        this.resultTarget.replaceChildren();
        this.product = null;
    }

    el(tag, className, text) {
        const element = document.createElement(tag);
        if (className) element.className = className;
        if (text !== undefined) element.textContent = text;
        return element;
    }

    button(label, className, handler) {
        const button = this.el('button', 'min-h-[2.75rem] rounded-md px-4 py-2 text-sm font-semibold ' + className, label);
        button.type = 'button';
        button.addEventListener('click', handler);
        return button;
    }

    show(code, data) {
        this.clearResult();
        const card = this.el('div', 'space-y-3 rounded-lg bg-white p-4 text-slate-900');
        const off = data.off || null;
        const product = data.product || null;
        this.product = product;
        this.code = code;
        this.say('Code ' + code);

        if (data.offUnavailable) {
            card.append(this.el('p', 'rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-800', 'Open Food Facts ne répond pas pour le moment : seuls vos articles ont été consultés.'));
        }

        if (product && data.certainty === 'sure') {
            card.append(this.productBlock(product, off));
        } else if (data.certainty === 'proposed' && (data.candidates || []).length > 0) {
            card.append(this.el('p', 'text-base font-semibold', 'Est-ce un de ces articles ?'));
            card.append(this.el('p', 'text-xs text-slate-500', 'Ce code n\'a pas encore été lu sur un de vos tickets : rien n\'est rattaché sans votre accord.'));
            for (const candidate of data.candidates) {
                const row = this.el('div', 'flex items-center justify-between gap-3 rounded-md border border-slate-200 px-3 py-2');
                row.append(this.el('span', 'text-sm font-medium', candidate.name));
                row.append(this.button('C\'est celui-ci', 'bg-brand-700 text-white hover:bg-brand-800', () => this.attach(candidate)));
                card.append(row);
            }
            if (off) card.append(this.offBlock(off));
        } else if (product) {
            // Fiche trouvee sans certitude et sans autre candidat: a confirmer de la meme facon.
            card.append(this.el('p', 'text-base font-semibold', 'Est-ce « ' + product.name + ' » ?'));
            card.append(this.button('C\'est cet article', 'bg-brand-700 text-white hover:bg-brand-800', () => this.attach(product)));
            if (off) card.append(this.offBlock(off));
        } else {
            card.append(this.el('p', 'text-base font-semibold', 'Ce code ne correspond à aucun de vos articles.'));
            if (off) card.append(this.offBlock(off));
            else card.append(this.el('p', 'text-sm text-slate-600', 'Il n\'est pas non plus connu d\'Open Food Facts.'));
            const label = off && off.name ? off.name : 'Code ' + code;
            // Code inconnu partout: deux boutons au choix.
            const choices = this.el('div', 'flex flex-wrap gap-2');
            choices.append(this.button('Ajouter à la liste comme article libre', 'border border-slate-300 hover:bg-slate-50', () => this.addToList({ label }, label)));
            if (this.newProductUrlValue) {
                // Le code est donne a la page de creation (?barcode=): a elle de le preremplir.
                const create = this.el('a', 'inline-flex min-h-[2.75rem] items-center rounded-md border border-slate-300 px-4 py-2 text-sm font-semibold hover:bg-slate-50', 'Créer la fiche de l\'article');
                create.href = this.newProductUrlValue + (this.newProductUrlValue.includes('?') ? '&' : '?') + 'barcode=' + encodeURIComponent(code);
                choices.append(create);
            }
            card.append(choices);
        }

        const footer = this.el('div', 'flex flex-wrap gap-2 pt-1');
        footer.append(this.button('Scanner un autre code', 'bg-slate-800 text-white hover:bg-slate-700', () => this.again()));
        card.append(footer);
        this.resultTarget.append(card);
    }

    // Pas de fiche a montrer: seulement le moyen de viser un autre code.
    showAgain() {
        this.clearResult();
        const card = this.el('div', 'rounded-lg bg-white p-4');
        card.append(this.button('Scanner un autre code', 'bg-slate-800 text-white hover:bg-slate-700', () => this.again()));
        this.resultTarget.append(card);
    }

    offBlock(off) {
        const box = this.el('div', 'rounded-md bg-slate-50 px-3 py-2 text-sm');
        box.append(this.el('p', 'font-medium', off.name || 'Article sans nom'));
        const detail = [off.brand, off.quantity].filter(Boolean).join(' · ');
        if (detail) box.append(this.el('p', 'text-xs text-slate-500', detail + ' (Open Food Facts)'));
        return box;
    }

    productBlock(product, off) {
        const box = this.el('div', 'space-y-3');
        box.append(this.el('p', 'text-base font-semibold', product.name));
        box.append(this.el('p', 'text-xs text-slate-500', [product.family, product.size ? 'Contenu : ' + product.size : 'Contenu non renseigné'].filter(Boolean).join(' · ')));
        const actions = this.el('div', 'flex flex-wrap gap-2');
        actions.append(this.button('Ajouter à la liste', 'bg-brand-700 text-white hover:bg-brand-800', () => this.addToList({ key: product.key }, product.name)));
        if (product.cardUrl) {
            const link = this.el('a', 'inline-flex min-h-[2.75rem] items-center rounded-md border border-slate-300 px-4 py-2 text-sm font-semibold hover:bg-slate-50', 'Ouvrir la fiche');
            link.href = product.cardUrl;
            actions.append(link);
        }
        // Prix vu en rayon (la fiche est trouvee: le code est celui d'un article precis).
        if (product.publicId && this.shelfUrlValue) {
            const shelfBox = this.el('div', 'hidden');
            actions.append(this.button('Prix vu en rayon', 'border border-slate-300 hover:bg-slate-50', () => {
                shelfBox.classList.toggle('hidden');
                if (!shelfBox.classList.contains('hidden')) shelfBox.querySelector('input[type=text]')?.focus();
            }));
            box.append(actions);
            shelfBox.append(this.shelfForm(product, shelfBox));
            box.append(shelfBox);
        } else {
            box.append(actions);
        }
        // Contenance: proposee (jamais appliquee seule), quand la fiche n'en a pas et qu'Open Food Facts en donne une
        // exploitable.
        if (product.sizeMissing && off && off.sizeValue && off.sizeUnit) {
            const text = off.sizeText || off.quantity;
            const proposal = this.el('div', 'flex flex-wrap items-center gap-2 rounded-md bg-amber-50 px-3 py-2 text-sm text-amber-900');
            proposal.append(this.el('span', '', 'Open Food Facts indique ' + (off.quantity || text) + '.'));
            proposal.append(this.button('Utiliser ' + text + ' comme contenu', 'border border-amber-400 bg-white hover:bg-amber-100', () => this.applySize(product, off)));
            box.append(proposal);
        }
        if (!product.hasPicture) {
            const picture = this.el('div', 'flex flex-wrap items-center gap-2 rounded-md bg-slate-50 px-3 py-2 text-sm');
            picture.append(this.el('span', '', 'Cette fiche n\'a pas de photo.'));
            picture.append(this.button('Photographier l\'article', 'border border-slate-300 bg-white hover:bg-slate-100', () => this.pictureTarget.click()));
            box.append(picture);
        }
        return box;
    }

    // Prix vu en rayon. Hors mode « En magasin » (le lecteur n'est pas ouvert dans ce mode): l'ecran fait choisir le
    // magasin parmi ceux de la page.
    stores() {
        try { return JSON.parse(document.getElementById('course-shop-config').textContent).stores || []; } catch (error) { return []; }
    }

    shelfForm(product, host) {
        const form = this.el('form', 'mt-3 space-y-3 rounded-md bg-slate-50 p-3 text-sm');
        form.noValidate = true;
        const label = (text, field) => {
            const wrap = this.el('label', 'block');
            wrap.append(this.el('span', 'mb-0.5 block text-slate-600', text), field);
            return wrap;
        };
        const stores = this.stores();
        const store = this.el('select', 'w-full rounded-md border border-slate-300 bg-white px-2 py-2 text-base');
        store.append(new Option('Choisir le magasin…', ''));
        stores.forEach((row) => store.append(new Option(row.name, row.id)));
        const last = lastStore();
        store.value = stores.some((row) => row.id === last) ? last : '';
        const price = this.el('input', 'w-full rounded-md border border-slate-300 bg-white px-2 py-2 text-base tabular-nums');
        price.type = 'text';
        price.inputMode = 'decimal';
        price.autocomplete = 'off';
        price.placeholder = '1,89';
        const unit = this.el('select', 'w-full rounded-md border border-slate-300 bg-white px-2 py-2 text-base');
        [['', 'Unité de la fiche'], ['piece', 'la pièce'], ['kg', 'kg'], ['l', 'litre']].forEach(([value, text]) => unit.append(new Option(text, value)));
        const row = this.el('div', 'flex gap-2');
        const priceWrap = label('Prix vu', price);
        priceWrap.className = 'block min-w-0 flex-1';
        const unitWrap = label('Prix au', unit);
        unitWrap.className = 'block w-36 shrink-0';
        row.append(priceWrap, unitWrap);
        const promo = this.el('input', 'h-5 w-5 shrink-0');
        promo.type = 'checkbox';
        const promoWrap = this.el('label', 'flex min-h-[2.75rem] items-center gap-2');
        promoWrap.append(promo, this.el('span', '', 'C\'est une promotion'));
        const until = this.el('input', 'w-full rounded-md border border-slate-300 bg-white px-2 py-2 text-base');
        until.type = 'date';
        until.min = today();
        const untilWrap = label('Promotion valable jusqu\'au', until);
        untilWrap.classList.add('hidden');
        untilWrap.append(this.el('span', 'mt-0.5 block text-xs text-slate-500', 'Une promotion est rangée avec vos offres.'));
        promo.addEventListener('change', () => {
            untilWrap.classList.toggle('hidden', !promo.checked);
            until.value = promo.checked ? (until.value || defaultUntil()) : '';
        });
        const note = this.el('p', 'hidden rounded-md px-3 py-2');
        note.setAttribute('role', 'alert');
        const showNote = (text, bad) => {
            note.textContent = text;
            note.className = 'rounded-md px-3 py-2 ' + (bad ? 'bg-rose-50 text-rose-800' : 'bg-brand-50 text-brand-900');
        };
        const save = this.button('Enregistrer', 'bg-brand-700 text-white hover:bg-brand-800 disabled:opacity-40', () => {});
        save.type = 'submit';
        // « Photographier l'étiquette » (assets/controllers/course_label_controller.js) trouve les champs par leur nom.
        store.name = 'store';
        price.name = 'price';
        unit.name = 'unit';
        let content = null;
        const labelBox = this.el('div');
        const freshLabel = () => {
            content = null;
            const photo = this.el('div');
            photo.dataset.courseLabelUrlValue = this.tokenUrlValue;
            photo.dataset.courseLabelArticleValue = product.publicId;
            photo.dataset.courseLabelNameValue = product.label || product.name;
            photo.dataset.controller = 'course-label';
            labelBox.replaceChildren(photo);
        };
        labelBox.addEventListener('label-content', (event) => { content = event.detail; });
        freshLabel();
        // Reseau perdu depuis la lecture du code: le prix attend sur l'appareil, date de maintenant.
        const keep = async (values, id = null) => {
            if (!(await canQueue())) return showNote('Un prix vu en rayon demande le réseau : réessayez dès que la connexion est revenue.', true);
            await queueAction({ op: 'shelf.price', product: product.publicId, label: product.label || product.name, ...shelfBody(values), ...(id ? { id } : {}) });
            rememberStore(values.store);
            // Un autre prix ecrit pendant l'enregistrement reste dans le champ.
            if (price.value === values.price) price.value = '';
            freshLabel();
            showNote('Prix gardé sur cet appareil : il sera envoyé au retour du réseau, daté de maintenant.', false);
        };
        form.append(
            this.el('p', 'text-slate-700', 'Prix vu en rayon pour « ' + (product.label || product.name) + ' »'),
            label('Magasin', store), labelBox, row, promoWrap, untilWrap,
            this.el('p', 'text-xs text-slate-500', 'Saisi par erreur ? Un prix vu en rayon se retire depuis la fiche de l\'article.'),
            note, save,
        );
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const values = { store: store.value, price: price.value, unit: unit.value, promo: promo.checked, until: until.value, content };
            const problem = shelfProblem(values);
            if (problem) return showNote(problem, true);
            save.disabled = true;
            const lost = async (failure) => showNote(await notKept('Ce prix n\'a pas pu être gardé sur cet appareil', failure), true);
            const [url, body] = [this.shelfUrlValue.replace('__ID__', product.publicId), shelfBody(values)];
            try {
                if (isOffline()) return await keep(values).catch(lost);
                const result = await this.post(url, body, false, { [ACTION_HEADER]: actionId(url, body) });
                if (!result) return;
                if (!result.failed) answered(url, body);
                if (!result.ok) return showNote(result.data.error || 'Le prix n\'a pas pu être enregistré.', true);
                rememberStore(values.store);
                showNote(result.data.message || 'Prix enregistré.', false);
                if (price.value === values.price) price.value = '';
                freshLabel();
                window.dispatchEvent(new CustomEvent('course:shelf-saved'));
            } catch (error) {
                if (isNetworkError(error)) return await keep(values, actionId(url, body)).then(() => answered(url, body)).catch(lost);
                showNote('Le serveur ne répond pas : vérifiez la connexion, puis réessayez.', true);
            } finally {
                save.disabled = false;
            }
        });
        return form;
    }

    // Gestes.

    // L'ecran « Mes courses » fait l'ajout et rend sa promesse dans detail.result: le message dit ce qui s'est
    // reellement passe (son propre message d'erreur est cache derriere cette fenetre).
    async addToList(detail, name) {
        window.dispatchEvent(new CustomEvent('course:scan-add', { detail }));
        let added = false;
        try { added = await detail.result; } catch (error) { added = false; }
        if (typeof added === 'string') {
            this.say(added, true);
        } else if (added) {
            this.say('« ' + name + ' » ajouté à la liste.');
            this.flash('Ajouté à la liste');
        } else {
            this.say('« ' + name + ' » n\'a pas été ajouté à la liste : vérifiez la connexion, ou fermez cette fenêtre et rechargez la page.', true);
            this.flash('Non ajouté à la liste', true);
        }
    }

    flash(text, bad = false) {
        const note = this.el('p', 'rounded-md px-3 py-2 text-sm ' + (bad ? 'bg-rose-50 text-rose-800' : 'bg-brand-50 text-brand-900'), text);
        if (bad) note.setAttribute('role', 'alert');
        this.resultTarget.querySelector('div')?.prepend(note);
        window.setTimeout(() => note.remove(), 2500);
    }

    async token() {
        const config = document.getElementById('course-shop-config');
        try { return JSON.parse(config.textContent).token || ''; } catch (error) { return ''; }
    }

    async renew() {
        try {
            const response = await fetch(this.tokenUrlValue, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (!response.ok) return null;
            return (await response.json()).token || null;
        } catch (error) {
            return null;
        }
    }

    // POST avec le jeton de la page, redemande une fois s'il est perime (meme mecanisme que la liste).
    async post(url, body, isForm, headers = {}) {
        let token = this.fresh || await this.token();
        const send = () => fetch(url, {
            method: 'POST',
            headers: Object.assign({ 'X-CSRF-Token': token, 'X-Requested-With': 'XMLHttpRequest', ...headers }, isForm ? {} : { 'Content-Type': 'application/json' }),
            body: isForm ? body : JSON.stringify(body),
        });
        let response = await send();
        if (response.status === 403) {
            const renewed = await this.renew();
            if (renewed) {
                token = renewed;
                this.fresh = renewed;
                response = await send();
            }
        }
        if (sessionExpired(response)) {
            showSessionExpired();
            return null;
        }
        const data = await response.json().catch(() => ({}));
        return { ok: response.ok, failed: response.status >= 500, data };
    }

    async attach(candidate) {
        let result = await this.post(this.barcodeSetUrlValue.replace('__ID__', candidate.publicId), { barcode: this.code });
        if (!result) return;
        // La fiche porte deja un autre code: son remplacement demande une confirmation.
        if (!result.ok && result.data.canReplace) {
            if (!window.confirm((result.data.error || 'Cette fiche porte déjà un autre code.') + '\n\nLe remplacer par ' + this.code + ' ?')) return;
            result = await this.post(this.barcodeSetUrlValue.replace('__ID__', candidate.publicId), { barcode: this.code, replace: true });
            if (!result) return;
        }
        if (!result.ok) {
            // Une autre fiche porte deja ce code (jamais reunies d'office), ou le code est refuse: le serveur dit
            // pourquoi.
            this.say(result.data.error || 'Le code n\'a pas pu être rattaché.', true);
            return;
        }
        this.say('Code rattaché à « ' + candidate.name + ' ».');
        this.show(this.code, { found: true, certainty: 'sure', product: result.data.product || candidate, off: null });
    }

    async applySize(product, off) {
        const result = await this.post(this.sizeSetUrlValue.replace('__ID__', product.publicId), { quantity: off.sizeValue, unit: off.sizeUnit });
        if (!result) return;
        if (!result.ok) {
            this.say(result.data.error || 'Le contenu n\'a pas pu être enregistré.', true);
            return;
        }
        this.say('Contenu enregistré : ' + (off.sizeText || off.quantity) + '.');
        this.show(this.code, { found: true, certainty: 'sure', product: result.data.product || { ...product, size: off.sizeText || off.quantity, sizeMissing: false }, off: null });
    }

    // Photo du produit: reduite dans le navigateur avant l'envoi, comme celle d'un ticket.
    async pictured(event) {
        const file = event.currentTarget.files?.[0];
        event.currentTarget.value = '';
        if (!file || !this.product) return;
        this.say('Préparation de la photo…');
        try {
            const decoded = await decodeImage(file);
            const { blob } = await canvasToJpeg(drawScaled(decoded, 1000), 1000, 0.85);
            decoded.source.close?.();
            const form = new FormData();
            form.append('image', blob, 'produit.jpg');
            const result = await this.post(this.pictureSetUrlValue.replace('__ID__', this.product.publicId), form, true);
            if (!result) return;
            if (!result.ok) {
                this.say(result.data.error || 'La photo n\'a pas pu être enregistrée.', true);
                return;
            }
            this.say('Photo enregistrée.');
            this.show(this.code, { found: true, certainty: 'sure', product: result.data.product || { ...this.product, hasPicture: true }, off: null });
        } catch (error) {
            this.say('Cette photo n\'a pas pu être lue : essayez-en une autre.', true);
        }
    }

    async again() {
        this.clearResult();
        this.manualInputTarget.value = '';
        await this.startCamera();
    }

    say(text, warning = false) {
        this.statusTarget.textContent = text;
        this.statusTarget.classList.toggle('text-[#fcd34d]', warning);
        this.statusTarget.classList.toggle('text-[#f8fafc]', !warning);
    }
}
