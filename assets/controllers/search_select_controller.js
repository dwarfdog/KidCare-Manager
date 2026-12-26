/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { buildSearch } from '../lib/search';

/*
 * Longue liste deroulante avec recherche a la frappe (assets/lib/search.js). La liste <select> reste dans le formulaire
 * et porte la valeur; sans JavaScript elle s'utilise telle quelle.
 *
 *   <span data-controller="search-select" data-search-select-placeholder-value="Chercher un produit">
 *     <select data-search-select-target="select" ...><option value="..." data-search="autres textes" data-note="libelle">Nom</option>
 *
 * data-note: montre en petit sous le nom dans la liste, et dans le champ quand un autre choix porte le meme nom.
 */
const RESULTS = 40;

export default class extends Controller {
    static targets = ['select'];
    static values = { placeholder: { type: String, default: 'Chercher' } };

    connect() {
        const select = this.selectTarget;
        this.options = [...select.options].filter((option) => option.value !== '').map((option) => ({ key: option.value, name: option.text.trim(), extra: option.dataset.search || '', note: option.dataset.note || '' }));
        const input = this.input = document.createElement('input');
        input.type = 'text';
        input.className = select.className;
        input.placeholder = this.placeholderValue;
        input.autocomplete = 'off';
        input.setAttribute('autocapitalize', 'off');
        input.setAttribute('spellcheck', 'false');
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-expanded', 'false');
        this.required = select.required;
        select.required = false;
        // Le libelle du champ designe maintenant la recherche.
        if (select.id) {
            input.id = select.id;
            select.removeAttribute('id');
        }
        const list = this.list = document.createElement('ul');
        list.id = 'recherche-' + Math.random().toString(36).slice(2);
        list.setAttribute('role', 'listbox');
        list.className = 'absolute inset-x-0 top-full z-30 mt-1 hidden max-h-80 overflow-y-auto rounded-md border border-slate-200 bg-white py-1 text-sm font-normal shadow-pop';
        input.setAttribute('aria-controls', list.id);
        this.element.classList.add('relative', 'block');
        select.classList.add('hidden');
        this.element.prepend(input);
        this.element.append(list);
        this.pick(select.value, false);
        input.addEventListener('focus', () => input.select());
        input.addEventListener('click', () => this.open());
        input.addEventListener('input', () => this.typed());
        input.addEventListener('keydown', (event) => this.key(event));
        input.addEventListener('blur', () => this.leave());
        // Le doigt ou la souris sur la liste ne retire pas le focus du champ.
        list.addEventListener('mousedown', (event) => event.preventDefault());
        list.addEventListener('click', (event) => {
            event.preventDefault();
            const row = event.target.closest('[data-value]');
            if (row) this.pick(row.dataset.value);
        });
    }

    disconnect() {
        const select = this.selectTarget;
        if (this.input.id) select.id = this.input.id;
        select.required = this.required;
        select.classList.remove('hidden');
        this.input.remove();
        this.list.remove();
    }

    typed() {
        // Un texte modifie n'est plus un choix: rien n'est retenu tant qu'une ligne n'est pas choisie.
        this.value(this.input.value.trim() === '' ? '' : null);
        this.open();
    }

    open() {
        if (!this.rank) this.rank = buildSearch(this.options);
        const chosen = this.selectTarget.value !== '' && this.input.value === this.label;
        const found = (chosen ? null : this.rank(this.input.value)) || this.options;
        this.active = -1;
        this.list.replaceChildren(...found.slice(0, RESULTS).map((option, index) => {
            const row = document.createElement('li');
            row.id = this.list.id + '-' + index;
            row.setAttribute('role', 'option');
            row.setAttribute('aria-selected', String(option.key === this.selectTarget.value));
            row.dataset.value = option.key;
            row.className = 'flex min-h-[2.75rem] cursor-pointer items-center px-3 py-1.5 text-slate-800 hover:bg-slate-50 sm:min-h-[2.25rem]';
            const text = document.createElement('span');
            text.className = 'min-w-0';
            text.textContent = option.name;
            if (option.note) {
                const note = document.createElement('span');
                note.className = 'block text-xs text-slate-500';
                note.textContent = 'Libellé : ' + option.note;
                text.append(note);
            }
            row.append(text);
            return row;
        }));
        if (found.length === 0 || found.length > RESULTS) {
            const note = document.createElement('li');
            note.setAttribute('role', 'presentation');
            note.className = 'px-3 py-2 text-slate-500';
            note.textContent = found.length === 0 ? 'Aucun résultat.' : 'Et ' + (found.length - RESULTS) + ' autres : tapez quelques lettres.';
            this.list.append(note);
        }
        this.list.classList.remove('hidden');
        this.input.setAttribute('aria-expanded', 'true');
        this.input.removeAttribute('aria-activedescendant');
    }

    close() {
        this.list.classList.add('hidden');
        this.input.setAttribute('aria-expanded', 'false');
        this.input.removeAttribute('aria-activedescendant');
    }

    key(event) {
        const shown = this.input.getAttribute('aria-expanded') === 'true';
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            if (!shown) this.open();
            this.move(event.key === 'ArrowDown' ? 1 : -1);
        } else if (event.key === 'Enter' && shown) {
            // Entree choisit la ligne; elle n'envoie pas le formulaire.
            event.preventDefault();
            const rows = this.rows;
            const row = rows[this.active] || (rows.length === 1 ? rows[0] : null);
            if (row) this.pick(row.dataset.value);
        } else if (event.key === 'Escape' && shown) {
            event.stopPropagation();
            this.close();
        }
    }

    get rows() {
        return [...this.list.querySelectorAll('[data-value]')];
    }

    move(step) {
        const rows = this.rows;
        if (rows.length === 0) return;
        this.active = (this.active + step + rows.length + (this.active < 0 && step < 0 ? 1 : 0)) % rows.length;
        rows.forEach((row, index) => row.classList.toggle('bg-slate-100', index === this.active));
        rows[this.active].scrollIntoView({ block: 'nearest' });
        this.input.setAttribute('aria-activedescendant', rows[this.active].id);
    }

    pick(value, tell = true) {
        const option = this.options.find((one) => one.key === value);
        const twin = option && option.note && this.options.some((one) => one !== option && one.name === option.name);
        this.label = option ? option.name + (twin ? ' (' + option.note + ')' : '') : '';
        this.input.value = this.label;
        this.value(option ? value : '');
        this.close();
        if (tell) this.selectTarget.dispatchEvent(new Event('change', { bubbles: true }));
    }

    // null: un texte est tape mais rien n'est choisi.
    value(value) {
        this.selectTarget.value = value || '';
        this.input.setCustomValidity(value === null || (value === '' && this.required) ? 'Choisissez une ligne de la liste.' : '');
    }

    leave() {
        this.close();
    }
}
