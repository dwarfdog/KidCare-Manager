/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

// Tri d'un tableau par clic sur l'en-tete de colonne, sur les lignes affichees (sans rechargement, rien n'est retenu).
//
//   <div data-controller="table-sort">
//     <table> ... <th data-table-sort-target="header" data-sort="number" data-sort-key="amount">Montant</th> ...
//       <tbody data-table-sort-target="body"> <tr>...</tr> </tbody>
//     </table>
//     <ul data-table-sort-target="cards" class="md:hidden"> <li data-sort-amount="12.5">...</li> </ul>
//   </div>
//
// data-sort: "text", "number" ou "date" (jj/mm/aaaa, mm/aaaa, ou valeur ISO). La valeur d'une cellule est son
// data-sort-value s'il existe, sinon son texte. Une ligne peut porter data-sort-<cle> (prioritaire), et les cartes du
// telephone doivent le porter. Une ligne data-sort-fixed (total) reste en bas; une ligne data-sort-attached (detail
// depliable) suit la ligne qui la precede. Clic: croissant, puis decroissant, puis ordre d'origine. Avec des cartes (ou
// data-table-sort-select-value="true"), un selecteur « Trier par » est ajoute au-dessus (telephone).
const DIRECTIONS = ['ascending', 'descending'];
const MINUS = '−';

export default class extends Controller {
    static targets = ['header', 'body', 'cards'];
    // select: ajoute le selecteur « Trier par » meme sans cartes (lignes affichees en blocs sur telephone).
    // url: le tri choisi est garde dans l'adresse (« tri »), pour etre retrouve au retour dans la liste.
    // selectHidden: classe qui cache ce selecteur quand le tableau a ses colonnes.
    static values = { select: Boolean, selectHidden: { type: String, default: 'md:hidden' }, url: Boolean };

    connect() {
        this.state = { index: null, direction: null };
        this.collator = new Intl.Collator('fr', { numeric: true, sensitivity: 'base' });
        [...this.bodyTargets, ...this.cardsTargets].forEach((container) => {
            [...container.children].forEach((item, position) => { item.dataset.sortOrigin = String(position); });
        });
        this.headerTargets.forEach((header, index) => this.decorate(header, index));
        if (this.hasCardsTarget || this.selectValue) this.addSelect();
        if (this.urlValue) {
            const [index, direction] = (new URL(window.location.href).searchParams.get('tri') || '').split('-');
            const known = { asc: 'ascending', desc: 'descending' }[direction];
            if (known && this.headerTargets[Number(index)]) this.apply(Number(index), known);
        }
    }

    decorate(header, index) {
        if (header.querySelector('button[data-sort-button]')) return;
        const button = document.createElement('button');
        button.type = 'button';
        button.dataset.sortButton = '';
        // Sur telephone, cible tactile de 44 px, meme pour un intitule court.
        button.className = 'inline-flex items-center gap-1 rounded text-left font-semibold hover:text-slate-900 touch:min-h-[2.75rem] touch:min-w-[2.75rem]';
        // Un element interactif de l'en-tete (bulle d'aide, lien) reste a cote du bouton, jamais dedans.
        const interactive = 'a, button, input, select, textarea, [tabindex]';
        const kept = [];
        [...header.childNodes].forEach((node) => {
            const element = node.nodeType === Node.ELEMENT_NODE ? node : null;
            if (element && (element.matches(interactive) || element.querySelector(interactive))) {
                kept.push(node);
            } else {
                button.append(node);
            }
        });
        const icon = document.createElement('i');
        icon.className = 'fa-solid fa-sort text-xs text-slate-400';
        icon.setAttribute('aria-hidden', 'true');
        button.append(icon);
        header.append(button, ...kept);
        if (header.classList.contains('text-right')) button.classList.add('flex-row-reverse');
        button.addEventListener('click', () => this.cycle(index));
        header.setAttribute('aria-sort', 'none');
    }

    label(header) {
        return (header.dataset.sortLabel || header.textContent).replace(/\s+/g, ' ').trim();
    }

    addSelect() {
        const first = this.hasCardsTarget ? this.cardsTargets[0] : this.element;
        const wrapper = document.createElement('label');
        wrapper.className = 'mb-2 flex items-center gap-2 text-sm ' + this.selectHiddenValue;
        const text = document.createElement('span');
        text.className = 'shrink-0 text-slate-600';
        text.textContent = 'Trier par';
        const select = document.createElement('select');
        select.className = 'field min-h-[2.75rem] min-w-0 flex-1';
        select.add(new Option('Ordre par défaut', ''));
        this.headerTargets.forEach((header, index) => {
            if (this.hasCardsTarget && !header.dataset.sortKey) return;
            const name = this.label(header);
            // Meme type par defaut que le tri lui-meme (texte).
            const type = header.dataset.sort || 'text';
            const words = { text: [' (A à Z)', ' (Z à A)'], date: [" (plus ancien d'abord)", " (plus récent d'abord)"], number: [' (croissant)', ' (décroissant)'] }[type] || [' (A à Z)', ' (Z à A)'];
            select.add(new Option(name + words[0], index + ':ascending'));
            select.add(new Option(name + words[1], index + ':descending'));
        });
        select.addEventListener('change', () => {
            const [index, direction] = select.value.split(':');
            this.apply(select.value === '' ? null : Number(index), select.value === '' ? null : direction);
        });
        wrapper.append(text, select);
        first.before(wrapper);
        this.select = select;
    }

    cycle(index) {
        let direction = 'ascending';
        if (this.state.index === index) {
            const next = DIRECTIONS.indexOf(this.state.direction) + 1;
            direction = next < DIRECTIONS.length ? DIRECTIONS[next] : null;
        }
        this.apply(direction ? index : null, direction);
    }

    apply(index, direction) {
        this.state = { index, direction };
        this.headerTargets.forEach((header, position) => {
            const active = position === index;
            header.setAttribute('aria-sort', active ? direction : 'none');
            const icon = header.querySelector('button[data-sort-button] > i:last-child');
            if (icon) {
                icon.className = active
                    ? 'fa-solid fa-arrow-' + (direction === 'ascending' ? 'up' : 'down') + ' text-xs text-brand-700'
                    : 'fa-solid fa-sort text-xs text-slate-400';
            }
        });
        if (this.select) this.select.value = index === null ? '' : index + ':' + direction;
        if (this.urlValue) {
            const url = new URL(window.location.href);
            if (index === null) url.searchParams.delete('tri');
            else url.searchParams.set('tri', index + '-' + (direction === 'ascending' ? 'asc' : 'desc'));
            window.history.replaceState(window.history.state, '', url.pathname + url.search);
        }
        this.bodyTargets.forEach((body) => this.sortContainer(body, index, direction, true));
        this.cardsTargets.forEach((cards) => this.sortContainer(cards, index, direction, false));
        // Pour une liste a en-tetes de groupe (receipt_periods_controller.js).
        this.dispatch('sorted', { detail: { type: index === null ? null : (this.headerTargets[index].dataset.sort || 'text') } });
    }

    // Des lignes ont ete ajoutees (row_search_controller.js, qui leur donne leur rang d'origine): l'ordre choisi est
    // refait.
    again() {
        this.apply(this.state.index, this.state.direction);
    }

    sortContainer(container, index, direction, isTable) {
        // Blocs: une ligne et les lignes de detail qui la suivent; les lignes fixes (totaux) restent a la fin.
        const blocks = [];
        const fixed = [];
        [...container.children].forEach((item) => {
            if (item.hasAttribute('data-sort-fixed')) fixed.push(item);
            else if (item.hasAttribute('data-sort-attached') && blocks.length) blocks[blocks.length - 1].push(item);
            else blocks.push([item]);
        });
        const header = index === null ? null : this.headerTargets[index];
        const type = header ? (header.dataset.sort || 'text') : null;
        const keyed = blocks.map((block) => ({ block, origin: Number(block[0].dataset.sortOrigin || 0), value: header ? this.value(block[0], header, type, isTable) : null }));
        const sign = direction === 'descending' ? -1 : 1;
        keyed.sort((left, right) => {
            if (!header) return left.origin - right.origin;
            if (left.value === null && right.value === null) return left.origin - right.origin;
            if (left.value === null) return 1;
            if (right.value === null) return -1;
            const result = type === 'text' ? this.collator.compare(left.value, right.value) : left.value - right.value;
            return result !== 0 ? sign * result : left.origin - right.origin;
        });
        keyed.forEach(({ block }) => block.forEach((item) => container.append(item)));
        fixed.forEach((item) => container.append(item));
    }

    value(item, header, type, isTable) {
        const key = header.dataset.sortKey;
        let raw = null;
        if (key) {
            const attribute = 'sort' + key.charAt(0).toUpperCase() + key.slice(1);
            if (item.dataset[attribute] !== undefined) raw = item.dataset[attribute];
        }
        if (raw === null && isTable) {
            const cell = this.cellAt(item, header);
            if (cell) raw = cell.dataset.sortValue !== undefined ? cell.dataset.sortValue : cell.textContent;
        }
        return this.parse(raw, type);
    }

    // La cellule de la ligne sous l'en-tete, en tenant compte des colspan.
    cellAt(row, header) {
        let column = 0;
        for (const cell of header.parentElement.children) {
            if (cell === header) break;
            column += cell.colSpan || 1;
        }
        let position = 0;
        for (const cell of row.children) {
            if (position === column) return cell;
            position += cell.colSpan || 1;
            if (position > column) return null;
        }
        return null;
    }

    parse(raw, type) {
        if (raw === null || raw === undefined) return null;
        const text = String(raw).replace(/\s+/g, ' ').trim();
        if (text === '' || text === '—' || text === '-') return null;
        if (type === 'number') {
            const match = text.replace(/\s/g, '').split(MINUS).join('-').match(/[-+]?\d+(?:[.,]\d+)?/);
            return match ? Number(match[0].replace(',', '.')) : null;
        }
        if (type === 'date') {
            const french = text.match(/(\d{2})\/(\d{2})\/(\d{4})/);
            if (french) return Number(french[3] + french[2] + french[1]);
            const month = text.match(/(\d{2})\/(\d{4})/);
            if (month) return Number(month[2] + month[1] + '00');
            const iso = text.match(/(\d{4})-(\d{2})(?:-(\d{2}))?/);
            if (iso) return Number(iso[1] + iso[2] + (iso[3] || '01'));
            return null;
        }
        return text;
    }
}
