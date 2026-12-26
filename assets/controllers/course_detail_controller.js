/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { buildSearch } from '../lib/search';
import { blocks } from '../lib/variants';
import { sessionExpired, showSessionExpired } from '../lib/session';
import { cameBack, keep, kept, landing, showTouched, takeTouched } from '../lib/return_state';

/*
 * Vue detaillee des produits (templates/courses/products_detail.html.twig): un article par ligne.
 *
 * Toute la liste arrive en donnees legeres avec la page: elle est cherchee pendant la frappe, triee sur toutes ses
 * pages et decoupee ici, sans retour au serveur (donc aussi sans reseau). Seules les lignes de la page montree sont
 * dessinees, a partir du modele que le serveur a ecrit (_products_detail_row.html.twig).
 *
 * Les declinaisons d'un meme produit (row.variant) se suivent toujours sous leur titre. Tri: un groupe se place d'apres
 * son titre pour « Produit » et « Marque et précision », et d'apres sa premiere ligne dans le sens du tri pour les
 * autres colonnes (le plus d'achats, l'achat le plus recent...); ses lignes sont triees entre elles.
 *
 * Recherche, famille, page et tri sont dans l'adresse: elle sert d'adresse de retour a « Modifier », « Nouvel article »
 * et « Supprimer », qui y ajoutent « focus », le produit touche (assets/lib/return_state.js).
 */
const PER_PAGE = 50;
const WAIT = 120;
const PLACE = 'detail';

export default class extends Controller {
    static targets = ['index', 'model', 'heading', 'query', 'family', 'clear', 'count', 'note', 'zone', 'header', 'body', 'empty', 'pager', 'previous', 'position', 'next'];

    connect() {
        this.collator = new Intl.Collator('fr', { numeric: true, sensitivity: 'base' });
        this.load(JSON.parse(this.indexTarget.textContent));
        const touched = takeTouched();
        const params = new URL(window.location.href).searchParams;
        const [sort, direction] = (params.get('tri') || '').split('-');
        this.sort = this.headerTargets.some((header) => header.dataset.key === sort) ? { key: sort, down: direction === 'desc' } : null;
        this.page = Math.max(1, parseInt(params.get('page') || '1', 10) || 1);
        this.pinned = null;
        this.headerTargets.forEach((header) => this.decorate(header));
        const saved = kept(PLACE);
        this.render();
        if (touched.length) this.show(touched, saved ? saved.keys : []);
        else if (saved && cameBack()) window.scrollTo(0, saved.y);
    }

    disconnect() {
        clearTimeout(this.timer);
    }

    load(rows) {
        this.rows = rows;
        this.byId = new Map(rows.map((row) => [row.id, row]));
        this.rank = null;
    }

    // Ce qui est montre.

    get list() {
        const query = this.queryTarget.value;
        const family = this.familyTarget.value;
        let rows = this.rows;
        if (query.trim() !== '') {
            if (!this.rank) this.rank = buildSearch(this.rows.map((row) => ({ key: row.id, name: row.type + ' ' + row.name, extra: [row.marks, row.pack, row.barcode, row.extra], usual: row.usual })));
            const found = this.rank(query);
            if (found) rows = found.map((one) => this.byId.get(one.key));
        }
        if (family !== '') rows = rows.filter((row) => row.family === family);
        const grouped = (list) => blocks(list, (row) => row.variant);
        if (!this.sort) return grouped(rows).flatMap((block) => block.rows);
        // Une case vide reste en bas, dans les deux sens.
        const { key, down } = this.sort;
        const empty = (row) => row[key] === '' || row[key] === null;
        const order = (a, b) => empty(a) - empty(b) || (down ? -1 : 1) * (typeof a[key] === 'number' ? a[key] - b[key] : this.collator.compare(a[key], b[key]));
        const place = (block) => (block.variant && (key === 'name' || key === 'marks') ? { [key]: block.variant.title } : block.rows[0]);
        return grouped([...rows].sort(order)).sort((a, b) => order(place(a), place(b))).flatMap((block) => block.rows);
    }

    render() {
        const list = this.list;
        const pages = Math.max(1, Math.ceil(list.length / PER_PAGE));
        this.page = Math.min(this.page, pages);
        const shown = list.slice((this.page - 1) * PER_PAGE, this.page * PER_PAGE);
        const pinned = this.pinned && !list.some((row) => row.id === this.pinned) ? this.byId.get(this.pinned) : null;
        if (pinned) shown.unshift(pinned);
        this.writeUrl();
        const back = window.location.pathname + window.location.search;
        this.bodyTarget.replaceChildren(...shown.flatMap((row, index) => {
            const head = row.variant && (index === 0 || !shown[index - 1].variant || shown[index - 1].variant.id !== row.variant.id);
            return head ? [this.heading(row.variant), this.line(row, back)] : [this.line(row, back)];
        }));
        this.element.querySelectorAll('a[data-edit-link]').forEach((link) => {
            const url = new URL(link.href);
            url.searchParams.set('back', back);
            link.href = url.pathname + url.search;
        });
        const plural = (count) => count + ' article' + (count > 1 ? 's' : '');
        this.countTarget.textContent = plural(list.length) + (list.length !== this.rows.length ? ' sur ' + this.rows.length : '') + (pages > 1 ? ', page ' + this.page + ' sur ' + pages : '');
        this.noteTarget.classList.toggle('hidden', !pinned);
        this.noteTarget.querySelector('span').textContent = pinned ? '« ' + pinned.name + ' » est montré en tête : c\'est le dernier article modifié, il ne correspond pas aux filtres en cours.' : '';
        const filtered = this.queryTarget.value.trim() !== '' || this.familyTarget.value !== '';
        this.clearTarget.classList.toggle('hidden', !filtered);
        this.emptyTarget.classList.toggle('hidden', shown.length > 0);
        this.emptyTarget.textContent = filtered ? 'Aucun article ne correspond à cette recherche.' : 'Aucun article.';
        this.pagerTarget.classList.toggle('hidden', pages < 2);
        this.positionTarget.textContent = 'Page ' + this.page + ' sur ' + pages;
        this.previousTarget.classList.toggle('invisible', this.page < 2);
        this.nextTarget.classList.toggle('invisible', this.page >= pages);
        this.headerTargets.forEach((header) => {
            const active = this.sort && this.sort.key === header.dataset.key;
            header.setAttribute('aria-sort', active ? (this.sort.down ? 'descending' : 'ascending') : 'none');
            header.querySelector('button > i').className = active ? 'fa-solid fa-arrow-' + (this.sort.down ? 'down' : 'up') + ' text-xs text-brand-700' : 'fa-solid fa-sort text-xs text-slate-400';
        });
        this.shownKeys = shown.map((row) => row.id);
    }

    heading(variant) {
        const line = this.headingTarget.content.firstElementChild.cloneNode(true);
        ['title', 'text'].forEach((name) => { line.querySelector('[data-cell="' + name + '"]').textContent = variant[name]; });
        return line;
    }

    line(row, back) {
        const line = this.modelTarget.content.firstElementChild.cloneNode(true);
        line.dataset.rowKey = row.id;
        if (row.variant) line.querySelector('[data-cell="name"]').classList.add('border-l-4', 'border-brand-300', 'pl-8');
        const replace = (element, name) => element.setAttribute(name, element.getAttribute(name).replace('00000000000000000000000000', row.id));
        ['name', 'marks', 'family', 'unit', 'pack', 'barcode', 'purchases'].forEach((name) => {
            line.querySelector('[data-cell="' + name + '"]').textContent = row[name] === '' ? '—' : row[name];
        });
        line.querySelector('[data-cell="last"]').textContent = row.last ? row.last.split('-').reverse().join('/') : '—';
        line.querySelectorAll('[data-card-url]').forEach((link) => {
            const url = link.dataset.cardUrl.replace('g00000000000000000000000000', row.key);
            link.dataset.cardUrl = url;
            link.setAttribute('href', url);
        });
        const type = line.querySelector('[data-cell="type"]');
        if (row.type) type.querySelector('a').textContent = row.type;
        else type.textContent = '—';
        line.querySelectorAll('[aria-label]').forEach((element) => {
            element.setAttribute('aria-label', element.getAttribute('aria-label').trim() + ' ' + row.name);
            if (element.dataset.tippyContent) element.dataset.tippyContent = element.dataset.tippyContent.trim() + ' ' + row.name;
        });
        replace(line.querySelector('a[data-edit-link]'), 'href');
        const form = line.querySelector('form');
        replace(form, 'action');
        form.elements.back.value = back;
        if (row.lines > 0) {
            form.dataset.confirmTitleValue = 'Archiver « ' + row.name + ' » ?';
            form.dataset.confirmTextValue = 'Cet article apparaît sur ' + row.lines + ' ligne' + (row.lines > 1 ? 's' : '') + ' de ticket : il est archivé, pas effacé. Ses tickets et son historique de prix restent ; il se rétablit depuis les Archives.';
            form.dataset.confirmConfirmTextValue = 'Archiver';
        } else {
            form.dataset.confirmTitleValue = 'Supprimer définitivement « ' + row.name + ' » ?';
        }
        return line;
    }

    writeUrl() {
        const url = new URL(window.location.href);
        const set = (name, value) => (value ? url.searchParams.set(name, value) : url.searchParams.delete(name));
        set('q', this.queryTarget.value.trim());
        set('cat', this.familyTarget.value);
        set('page', this.page > 1 ? String(this.page) : '');
        set('tri', this.sort ? this.sort.key + (this.sort.down ? '-desc' : '') : '');
        window.history.replaceState(window.history.state, '', url.pathname + url.search);
    }

    // Gestes.

    typed() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.filter(), WAIT);
    }

    filter() {
        clearTimeout(this.timer);
        this.page = 1;
        this.pinned = null;
        this.render();
    }

    now(event) {
        event.preventDefault();
        this.filter();
    }

    clear(event) {
        event.preventDefault();
        this.queryTarget.value = '';
        this.familyTarget.value = '';
        this.familyTarget.dispatchEvent(new Event('family-tabs:refresh'));
        this.filter();
        this.queryTarget.focus();
    }

    previous(event) {
        this.turn(event, -1);
    }

    next(event) {
        this.turn(event, 1);
    }

    turn(event, step) {
        event.preventDefault();
        this.page += step;
        this.pinned = null;
        this.render();
        this.zoneTarget.closest('section').scrollIntoView({ block: 'start' });
    }

    // Clic sur un en-tete: croissant, puis decroissant, puis l'ordre d'origine (ou celui de la recherche).
    decorate(header) {
        if (header.querySelector('button')) return;
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'inline-flex items-center gap-1 rounded font-semibold uppercase hover:text-slate-900 touch:min-h-[2.75rem] touch:min-w-[2.75rem]' + (header.classList.contains('text-right') ? ' flex-row-reverse' : '');
        button.append(...header.childNodes);
        const icon = document.createElement('i');
        icon.setAttribute('aria-hidden', 'true');
        button.append(icon);
        header.append(button);
        button.addEventListener('click', () => {
            const key = header.dataset.key;
            if (!this.sort || this.sort.key !== key) this.sort = { key, down: false };
            else this.sort = this.sort.down ? null : { key, down: true };
            this.page = 1;
            this.render();
        });
    }

    // Retour au meme endroit.

    keepPlace() {
        keep(PLACE, { y: window.scrollY, keys: this.shownKeys });
    }

    // Le produit touche (ou celui qui a pris sa place) revient a l'ecran, sur sa page; hors des filtres, il est montre
    // en tete.
    show(touched, before) {
        const id = landing(touched, before, this.rows.map((row) => row.id));
        if (id === null) return;
        const place = this.list.findIndex((row) => row.id === id);
        this.pinned = place === -1 ? id : null;
        this.page = place === -1 ? this.page : Math.floor(place / PER_PAGE) + 1;
        this.render();
        const line = this.bodyTarget.querySelector('[data-row-key="' + id + '"]');
        showTouched(line, line && line.querySelector('a[data-edit-link]'));
    }

    // Une fiche modifiee dans la fenetre: la liste est relue sur place, sans recharger la page.
    async refresh(event) {
        const touched = (event.detail && event.detail.touched) || [];
        const before = this.shownKeys;
        try {
            const response = await fetch(window.location.pathname, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, cache: 'no-store' });
            if (sessionExpired(response)) {
                showSessionExpired(false);
                return;
            }
            if (!response.ok || response.headers.has('X-Copie')) return;
            const index = new DOMParser().parseFromString(await response.text(), 'text/html').querySelector('[data-course-detail-target="index"]');
            if (!index) return;
            this.load(JSON.parse(index.textContent));
        } catch (error) {
            return;
        }
        this.render();
        // La fiche d'un type touche tous ses articles: retour au premier d'entre eux dans la liste.
        const ids = touched.filter((id) => /^[gp]/.test(id) === false);
        const same = this.shownKeys.find((id) => touched.includes(this.byId.get(id).key));
        if (document.activeElement !== this.queryTarget) this.show(ids.length ? ids : [same].filter(Boolean), before);
    }
}
