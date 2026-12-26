/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { newId } from '../lib/offline';
import { KEPT, canQueue, formChanges, isOffline, notKept, pendingBadge, pendingFor, queueAction } from '../lib/courses_queue';
import { setControl } from '../lib/courses_card_queue';

// Formulaire d'un produit (templates/courses/product_form.html.twig) sans reseau: creer un produit, corriger un
// article, le supprimer. L'envoi est garde sur l'appareil (assets/lib/offline.js) et part au retour du reseau:
// une creation avec tous ses champs, une correction avec seulement ce qui a change et ce que l'ecran montrait
// avant (le serveur fusionne champ par champ et n'ecrase rien: ecran « Conflits »). En ligne, ce controleur ne
// fait rien: le formulaire part comme d'habitude. Ce qui appelle Claude (recherche) ou fusionne demande le reseau.
// A l'ouverture, ce qui attend deja pour cet article est montre dans les champs (la page gardee date d'avant): c'est
// la valeur « d'avant » de la modification suivante, sinon deux corrections de suite se contrediraient a l'envoi.
const FIELDS = ['name', 'usualName', 'brand', 'precision', 'category', 'subcategory', 'defaultUnit', 'unitCount', 'unitQuantity', 'contentUnit', 'barcode', 'germanName'];
const GROUPS = [['category', 'subcategory'], ['unitCount', 'unitQuantity', 'contentUnit']];

export default class extends Controller {
    static targets = ['status'];
    static values = { product: String, back: String, card: String };

    connect() {
        this.onSubmit = (event) => this.submit(event);
        this.element.addEventListener('submit', this.onSubmit);
        this.shown = this.overlay();
    }

    disconnect() {
        this.element.removeEventListener('submit', this.onSubmit);
    }

    // Champs du formulaire Symfony (« course_product[name] ») => champs de l'action.
    names(form) {
        const prefix = form.getAttribute('name') || 'course_product';
        return Object.fromEntries(FIELDS.map((field) => [prefix + '[' + field + ']', field]));
    }

    mainForm() {
        return [...this.element.querySelectorAll('form')].find((form) => form.querySelector('[name$="[name]"]')) || null;
    }

    // Les modifications en attente pour cet article (faites ici, ou sur sa fiche) passent dans les champs, valeur
    // affichee et valeur « d'avant »; une suppression en attente ferme le formulaire.
    async overlay() {
        const main = this.mainForm();
        if (!this.productValue || !main) return;
        let pending = [];
        try {
            pending = await pendingFor(this.cardValue, [this.productValue]);
        } catch (error) {
            return;
        }
        const controls = Object.fromEntries(Object.entries(this.names(main)).map(([name, field]) => [field, name]));
        const has = (name) => [...main.elements].some((control) => control.name === name);
        let edits = 0;
        let removed = false;
        for (const action of pending) {
            const fields = action.fields || {};
            if (action.op === 'product.edit' && action.target === this.productValue) {
                for (const [field, value] of Object.entries(fields)) {
                    if (controls[field] && has(controls[field])) setControl(main, controls[field], String(value));
                }
                // Les sous-categories proposees suivent la famille gardee.
                if ('category' in fields && has(controls.category)) {
                    main.elements[controls.category].dispatchEvent(new Event('change', { bubbles: true }));
                    if ('subcategory' in fields) setControl(main, controls.subcategory, String(fields.subcategory));
                }
                edits += 1;
            } else if (action.op === 'type.edit' && this.cardValue && action.target === this.cardValue && 'name' in fields && this.cardValue[0] === 'g') {
                // Son type a ete renomme sur la fiche: c'est le type que ce formulaire montre.
                if (has(controls.usualName)) setControl(main, controls.usualName, String(fields.name));
                edits += 1;
            } else if (action.op === 'product.delete' && action.target === this.productValue) {
                removed = true;
            }
        }
        if (edits === 0 && !removed) return;
        if (removed) {
            [...this.element.querySelectorAll('form button, form input, form select, form textarea')].forEach((control) => { if (control.type !== 'hidden') control.disabled = true; });
        }
        const button = main.querySelector('button[type="submit"], button:not([type])');
        if (button && !main.querySelector('[data-pending]')) button.after(pendingBadge(removed ? 'suppression en attente d\'envoi' : 'en attente d\'envoi'));
        this.say(removed
            ? 'La suppression de cet article est gardée sur cet appareil : elle partira au retour du réseau.'
            : (edits > 1 ? edits + ' modifications de cet article sont gardées' : 'Une modification de cet article est gardée') + ' sur cet appareil, en attente d\'envoi : les champs montrent ce qui partira.');
    }

    async submit(event) {
        const form = event.target;
        // Un formulaire qui demande d'abord une confirmation (suppression) a deja arrete cet envoi: il le relancera.
        if (!(form instanceof HTMLFormElement) || event.defaultPrevented || !isOffline()) return;
        event.preventDefault();
        // Les valeurs en attente sont d'abord dans les champs: elles sont la base de ce qui part maintenant.
        await this.shown;
        const main = this.mainForm();
        const removal = /\/delete\/?$/.test(new URL(form.action, window.location.href).pathname);
        if ((form !== main && !removal) || !(await canQueue())) {
            window.dispatchEvent(new CustomEvent('reseau:refus'));
            return;
        }
        let action;
        if (removal) {
            // Ce que la page montrait de l'article: modifie ailleurs entre-temps, il n'est pas supprime (ecran
            // « Conflits »).
            const shown = main ? formChanges(main, this.names(main)).base : {};
            const base = {};
            if (main) {
                for (const [name, field] of Object.entries(this.names(main))) {
                    const control = main.elements[name];
                    if (control && typeof control.defaultValue === 'string' && control.tagName === 'INPUT' && control.type !== 'radio') base[field] = control.defaultValue.trim();
                }
            }
            action = { op: 'product.delete', target: this.productValue, base: { ...base, ...shown }, label: base.name || '' };
        } else if (this.productValue) {
            if (!form.reportValidity()) return;
            const { fields, base } = formChanges(form, this.names(form), GROUPS);
            if (Object.keys(fields).length === 0) {
                this.say('Rien n\'a changé dans ce formulaire.');
                return;
            }
            const name = form.elements[(form.getAttribute('name') || 'course_product') + '[name]'];
            action = { op: 'product.edit', target: this.productValue, fields, base, label: name ? name.defaultValue : '' };
        } else {
            if (!form.reportValidity()) return;
            const fields = {};
            for (const [name, field] of Object.entries(this.names(form))) {
                const controls = [...form.elements].filter((control) => control.name === name);
                if (controls.length === 0) continue;
                const chosen = controls[0].type === 'radio' ? controls.find((control) => control.checked) : controls[0];
                fields[field] = chosen ? String(chosen.value).trim() : '';
            }
            action = { op: 'product.create', tempId: newId(), fields, label: fields.name || '' };
        }
        try {
            await queueAction(action);
        } catch (error) {
            this.say(await notKept('Cette action n\'a pas pu être gardée sur cet appareil', error), true);
            return;
        }
        [...form.querySelectorAll('button[type="submit"], button:not([type])')].forEach((button) => { button.disabled = true; });
        this.say(KEPT, false, true);
    }

    say(text, error = false, done = false) {
        if (!this.hasStatusTarget) return;
        const zone = this.statusTarget;
        zone.textContent = text;
        zone.classList.toggle('text-rose-700', error);
        if (done && this.backValue) {
            const link = document.createElement('a');
            link.href = this.backValue;
            link.className = 'ml-2 font-semibold text-brand-800 underline';
            link.textContent = 'Revenir';
            zone.append(' ', link);
        }
        zone.hidden = false;
        zone.scrollIntoView({ block: 'nearest' });
    }
}
