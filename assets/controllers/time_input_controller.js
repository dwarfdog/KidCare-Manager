/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Champ d'heure rapide, pose sur un <input type="text">.
 *
 * - Saisie libre: "645", "6h45", "6:45", "6.45" ou "6 45" donnent 06:45; "18" ou "18h" donnent 18:00.
 * - Raccourcis: les horaires les plus utilises, en un clic.
 * - Boutons -5 / +5 minutes (et fleches haut / bas au clavier).
 * - Grille: un clic sur l'heure, un clic sur les minutes.
 *
 * Mode compact (data-time-input-compact-value="true"): les outils n'apparaissent que pendant la saisie, dans une
 * bulle sous le champ, pour les tableaux ou la place est comptee.
 *
 * L'heure est remise au format HH:MM en quittant le champ; une saisie illisible est signalee et laissee
 * telle quelle. Les evenements "input" et "change" sont emis pour les formulaires qui les ecoutent.
 */
export function parseTime(raw) {
    const text = String(raw ?? '').trim().toLowerCase();
    if (text === '') {
        return null;
    }
    let hours;
    let minutes;
    const separated = text.match(/^(\d{1,2})\s*(?:h|:|\.|,|\s)\s*(\d{1,2})?$/);
    if (separated) {
        hours = Number.parseInt(separated[1], 10);
        minutes = separated[2] === undefined ? 0 : Number.parseInt(separated[2], 10);
    } else if (/^\d{1,4}$/.test(text)) {
        if (text.length <= 2) {
            hours = Number.parseInt(text, 10);
            minutes = 0;
        } else {
            hours = Number.parseInt(text.slice(0, text.length - 2), 10);
            minutes = Number.parseInt(text.slice(-2), 10);
        }
    } else {
        return null;
    }
    if (hours > 23 || minutes > 59) {
        return null;
    }

    return String(hours).padStart(2, '0') + ':' + String(minutes).padStart(2, '0');
}

const TOOL = 'rounded border border-slate-300 px-1.5 py-0.5 text-xs font-medium text-slate-700 hover:bg-slate-100';
const CELL = 'rounded px-1 py-1 text-center text-xs tabular-nums text-slate-700 hover:bg-slate-100';
const CELL_ON = 'rounded px-1 py-1 text-center text-xs font-semibold tabular-nums bg-brand-700 text-white';

export default class extends Controller {
    static values = { suggestions: Array, compact: Boolean };

    connect() {
        const field = this.element;
        field.setAttribute('inputmode', 'numeric');
        field.setAttribute('autocomplete', 'off');
        field.setAttribute('maxlength', '5');
        if (!field.getAttribute('placeholder')) {
            field.setAttribute('placeholder', 'hh:mm');
        }
        this.onBlur = () => {
            this.normalize();
            if (this.compactValue) {
                this.tools.classList.add('hidden');
                this.grid.classList.add('hidden');
            }
        };
        this.onFocus = () => {
            if (this.compactValue) {
                this.tools.classList.remove('hidden');
            }
        };
        this.onKey = (event) => {
            if (event.key === 'ArrowUp' || event.key === 'ArrowDown') {
                event.preventDefault();
                this.step(event.key === 'ArrowUp' ? 5 : -5);
            } else if (event.key === 'Enter') {
                this.normalize();
            }
        };
        field.addEventListener('blur', this.onBlur);
        field.addEventListener('focus', this.onFocus);
        field.addEventListener('keydown', this.onKey);

        this.tools = document.createElement('div');
        this.tools.className = this.compactValue ? 'absolute left-0 top-full z-30 mt-1 hidden w-64 rounded-md border border-slate-200 bg-white p-2 shadow-lg' : 'mt-1';
        if (this.compactValue && field.parentElement) {
            field.parentElement.classList.add('relative');
        }
        const row = document.createElement('div');
        row.className = 'flex flex-wrap items-center gap-1';
        row.appendChild(this.button('−5', 'Cinq minutes plus tôt', () => this.step(-5)));
        row.appendChild(this.button('+5', 'Cinq minutes plus tard', () => this.step(5)));
        const gridButton = this.button('', 'Choisir l\'heure dans une grille', () => this.toggleGrid());
        gridButton.innerHTML = '<i class="fa-regular fa-clock"></i>';
        row.appendChild(gridButton);
        (this.suggestionsValue || []).slice(0, 8).forEach((time) => {
            row.appendChild(this.button(time, 'Mettre ' + time, () => this.set(time)));
        });
        this.tools.appendChild(row);
        this.grid = document.createElement('div');
        this.grid.className = 'mt-1 hidden rounded-md border border-slate-200 bg-white p-2';
        this.tools.appendChild(this.grid);
        field.insertAdjacentElement('afterend', this.tools);
    }

    disconnect() {
        this.element.removeEventListener('blur', this.onBlur);
        this.element.removeEventListener('focus', this.onFocus);
        this.element.removeEventListener('keydown', this.onKey);
        if (this.tools) {
            this.tools.remove();
        }
    }

    button(label, title, action) {
        const node = document.createElement('button');
        node.type = 'button';
        node.className = TOOL;
        node.textContent = label;
        node.setAttribute('aria-label', title);
        node.title = title;
        // Le clic ne doit pas faire perdre la saisie en cours avant d'agir.
        node.addEventListener('mousedown', (event) => event.preventDefault());
        node.addEventListener('click', action);
        return node;
    }

    current() {
        return parseTime(this.element.value);
    }

    normalize() {
        const raw = this.element.value.trim();
        if (raw === '') {
            this.element.removeAttribute('aria-invalid');
            return;
        }
        const time = parseTime(raw);
        if (time === null) {
            this.element.setAttribute('aria-invalid', 'true');
            return;
        }
        this.set(time);
    }

    set(time) {
        const changed = this.element.value !== time;
        this.element.value = time;
        this.element.removeAttribute('aria-invalid');
        if (changed) {
            this.element.dispatchEvent(new Event('input', { bubbles: true }));
            this.element.dispatchEvent(new Event('change', { bubbles: true }));
        }
        if (!this.grid.classList.contains('hidden')) {
            this.renderGrid();
        }
    }

    step(delta) {
        const time = this.current() || '08:00';
        const [hours, minutes] = time.split(':').map((part) => Number.parseInt(part, 10));
        // Les minutes restent des multiples de cinq: 06:47 + 5 donne 06:50, puis 06:55.
        let total = hours * 60 + minutes;
        total = delta > 0 ? Math.floor(total / 5) * 5 + 5 : Math.ceil(total / 5) * 5 - 5;
        total = ((total % 1440) + 1440) % 1440;
        this.set(String(Math.floor(total / 60)).padStart(2, '0') + ':' + String(total % 60).padStart(2, '0'));
    }

    toggleGrid() {
        this.grid.classList.toggle('hidden');
        if (!this.grid.classList.contains('hidden')) {
            this.renderGrid();
        }
    }

    renderGrid() {
        const [hours, minutes] = (this.current() || '08:00').split(':').map((part) => Number.parseInt(part, 10));
        this.grid.innerHTML = '';
        const hourTitle = document.createElement('p');
        hourTitle.className = 'mb-1 text-xs font-medium text-slate-500';
        hourTitle.textContent = 'Heure';
        const hourGrid = document.createElement('div');
        hourGrid.className = 'grid grid-cols-8 gap-0.5';
        for (let hour = 0; hour < 24; hour += 1) {
            const cell = document.createElement('button');
            cell.type = 'button';
            cell.className = hour === hours ? CELL_ON : CELL;
            cell.textContent = String(hour).padStart(2, '0');
            cell.addEventListener('mousedown', (event) => event.preventDefault());
            cell.addEventListener('click', () => this.set(String(hour).padStart(2, '0') + ':' + String(minutes).padStart(2, '0')));
            hourGrid.appendChild(cell);
        }
        const minuteTitle = document.createElement('p');
        minuteTitle.className = 'mb-1 mt-2 text-xs font-medium text-slate-500';
        minuteTitle.textContent = 'Minutes';
        const minuteGrid = document.createElement('div');
        minuteGrid.className = 'grid grid-cols-6 gap-0.5';
        for (let minute = 0; minute < 60; minute += 5) {
            const cell = document.createElement('button');
            cell.type = 'button';
            cell.className = minute === minutes ? CELL_ON : CELL;
            cell.textContent = String(minute).padStart(2, '0');
            cell.addEventListener('mousedown', (event) => event.preventDefault());
            cell.addEventListener('click', () => {
                this.set(String(hours).padStart(2, '0') + ':' + String(minute).padStart(2, '0'));
                this.grid.classList.add('hidden');
            });
            minuteGrid.appendChild(cell);
        }
        this.grid.append(hourTitle, hourGrid, minuteTitle, minuteGrid);
    }
}
