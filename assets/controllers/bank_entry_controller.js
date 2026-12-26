/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { EUROS } from '../lib/money-text';

/*
 * Aide a la saisie d'une operation: en tapant le libelle, propose les libelles deja utilises. Choisir une proposition
 * reprend la categorie, le sens, la nature et la personne de la derniere fois, et le compte tant qu'il n'a pas ete
 * choisi a la main. Le montant n'est jamais repris: il est seulement rappele dans la proposition.
 */
export default class extends Controller {
    static targets = ['label', 'list', 'type', 'category', 'account', 'nature', 'member', 'amount'];
    static values = { suggestions: Array, keepAccount: Boolean };

    connect() {
        this.matches = [];
        this.active = -1;
        this.accountTouched = this.keepAccountValue;
    }

    accountChosen() {
        this.accountTouched = true;
    }

    search() {
        const needle = this.normalize(this.labelTarget.value);
        if (needle.length < 2) {
            this.hide();
            return;
        }
        const starts = [];
        const contains = [];
        for (const suggestion of this.suggestionsValue) {
            const position = suggestion.key.indexOf(needle);
            if (position === 0) {
                starts.push(suggestion);
            } else if (position > 0) {
                contains.push(suggestion);
            }
        }
        this.matches = starts.concat(contains).slice(0, 8);
        this.active = -1;
        this.render();
    }

    navigate(event) {
        if (!this.hasListTarget || this.listTarget.hidden) {
            return;
        }
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const step = event.key === 'ArrowDown' ? 1 : -1;
            this.active = (this.active + step + this.matches.length) % this.matches.length;
            this.render();
        } else if (event.key === 'Enter' && this.active >= 0) {
            event.preventDefault();
            this.apply(this.matches[this.active]);
        } else if (event.key === 'Escape') {
            this.hide();
        }
    }

    pick(event) {
        // Mousedown plutot que click: le champ ne doit pas perdre le focus avant le choix.
        event.preventDefault();
        this.apply(this.matches[Number(event.currentTarget.dataset.index)]);
    }

    close() {
        window.setTimeout(() => this.hide(), 120);
    }

    apply(suggestion) {
        if (!suggestion) {
            return;
        }
        this.labelTarget.value = suggestion.label;
        if (this.hasTypeTarget && this.typeTarget.value !== suggestion.type) {
            this.typeTarget.value = suggestion.type;
            this.typeTarget.dispatchEvent(new Event('change', { bubbles: true }));
        }
        // La nature passe avant la categorie: elle decide des categories proposees pour une entree.
        this.select(this.hasNatureTarget ? this.natureTarget : null, suggestion.nature);
        if (this.hasNatureTarget) {
            this.natureTarget.dispatchEvent(new Event('change', { bubbles: true }));
        }
        this.select(this.hasCategoryTarget ? this.categoryTarget : null, suggestion.category);
        this.select(this.hasMemberTarget ? this.memberTarget : null, suggestion.member);
        if (!this.accountTouched && this.hasAccountTarget) {
            this.select(this.accountTarget, suggestion.account);
        }
        this.hide();
        if (this.hasAmountTarget) {
            this.amountTarget.focus();
        }
    }

    /* Choisit l'option dont la valeur ou l'identifiant public correspond; sans correspondance, rien ne change. */
    select(element, value) {
        if (!element || value === null || value === undefined) {
            return;
        }
        const option = Array.from(element.options).find((candidate) => candidate.dataset.publicId === value || candidate.value === value);
        if (option && !option.disabled) {
            element.value = option.value;
        }
    }

    render() {
        if (!this.hasListTarget) {
            return;
        }
        if (this.matches.length === 0) {
            this.hide();
            return;
        }
        const money = EUROS;
        this.listTarget.replaceChildren(...this.matches.map((suggestion, index) => {
            const item = document.createElement('li');
            item.setAttribute('role', 'option');
            item.setAttribute('aria-selected', String(index === this.active));
            item.dataset.index = String(index);
            item.dataset.action = 'mousedown->bank-entry#pick';
            item.className = 'flex cursor-pointer items-center justify-between gap-3 px-3 py-2 ' + (index === this.active ? 'bg-brand-50' : 'hover:bg-slate-50');
            const label = document.createElement('span');
            label.className = 'min-w-0 truncate font-medium text-slate-900';
            label.textContent = suggestion.label;
            const hint = document.createElement('span');
            hint.className = 'shrink-0 text-xs text-slate-500';
            hint.textContent = (suggestion.type === 'income' ? 'Entrée' : 'Dépense') + ' · ' + suggestion.count + ' fois · dernier ' + money.format(suggestion.amount);
            item.append(label, hint);
            return item;
        }));
        this.listTarget.hidden = false;
    }

    hide() {
        if (this.hasListTarget) {
            this.listTarget.hidden = true;
        }
    }

    normalize(text) {
        return text.toLowerCase().normalize('NFD').replace(/\p{Diacritic}/gu, '').replace(/œ/g, 'oe').replace(/\s+/g, ' ').trim();
    }
}
