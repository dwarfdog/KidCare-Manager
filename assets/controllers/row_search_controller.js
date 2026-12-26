/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { buildSearch } from '../lib/search';
import { sessionExpired, showSessionExpired } from '../lib/session';
import { cameBack, keep, kept, landing, showTouched, takeTouched } from '../lib/return_state';

/*
 * Recherche pendant la frappe dans une liste ecrite par le serveur (assets/lib/search.js): les lignes qui ne
 * correspondent pas sont cachees, le champ n'est jamais redessine.
 *
 *   <div data-controller="row-search" data-row-search-place-value="a-completer">
 *     <input type="search" data-row-search-target="input" data-action="input->row-search#typed">
 *     <p data-row-search-target="count"></p>
 *     <tbody data-row-search-target="body">
 *       <tr data-row-search-target="row" data-row-key="..." data-search-name="Lait" data-search="LAIT 1/2 ECR Milbona">
 *
 * Liste en plusieurs pages: `index` (script JSON [{key, name, extra}]) porte toutes les lignes, et `rowsUrl` rend
 * celles qui ne sont pas sur la page (?ids=a,b). La page en ajoute alors `limit` au plus.
 *
 * Filtre par famille, facultatif: un <select data-row-search-target="family"> (celui des onglets,
 * family_tabs_controller.js); chaque ligne de l'index dit alors sa famille (« family »). Il s'ajoute a la recherche et
 * porte aussi sur toutes les pages; « more » montre la suite quand il y a plus de `limit` lignes. Il est dans l'adresse
 * (« famille »).
 *
 * La recherche est dans l'adresse (« q »), que les formulaires de la liste reprennent: apres un enregistrement, la page
 * revient sur la meme recherche et sur la derniere ligne touchee, ou celle qui a pris sa place si elle a quitte la
 * liste.
 */
const WAIT = 120;

export default class extends Controller {
    static targets = ['input', 'row', 'count', 'empty', 'index', 'body', 'pager', 'note', 'total', 'family', 'more'];
    static values = { place: String, rowsUrl: String, limit: { type: Number, default: 40 }, one: { type: String, default: 'ligne' }, many: { type: String, default: 'lignes' } };

    connect() {
        this.rank = null;
        this.touched = [];
        this.pageKeys = new Set(this.rowTargets.map((row) => row.dataset.rowKey));
        const touched = takeTouched();
        const saved = this.placeValue ? kept(this.placeValue) : null;
        const { searchParams } = new URL(window.location.href);
        // Un texte tape avant l'arrivee de ce script est garde.
        this.inputTarget.value = this.inputTarget.value || searchParams.get('q') || '';
        this.room = this.limitValue;
        // Une famille ou il n'y a plus rien a completer n'est plus dans la liste: retour a « Tout ».
        if (this.hasFamilyTarget) {
            const wanted = searchParams.get('famille') || '';
            this.familyTarget.value = [...this.familyTarget.options].some((option) => option.value === wanted) ? wanted : '';
            this.familyTarget.dispatchEvent(new CustomEvent('family-tabs:refresh'));
        }
        this.onHide = () => this.keepPlace();
        window.addEventListener('pagehide', this.onHide);
        this.search().then(() => {
            const last = touched.length ? touched : ((saved && saved.touched) || []);
            // Une question posee avant l'enregistrement passe devant la derniere ligne touchee, retenue pour le retour
            // suivant.
            const question = this.element.querySelector('[data-family-question]');
            if (question) {
                [this.last] = last;
                question.scrollIntoView({ block: 'center' });
                question.focus({ preventScroll: true });
            } else if (last.length) this.show(last, saved ? saved.keys : []);
            else if (saved && cameBack()) window.scrollTo(0, saved.y);
        });
    }

    disconnect() {
        clearTimeout(this.timer);
        window.removeEventListener('pagehide', this.onHide);
    }

    typed() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.filter(), WAIT);
    }

    // Entree dans le champ: chercher tout de suite, sans envoyer le formulaire de la page.
    now(event) {
        event.preventDefault();
        clearTimeout(this.timer);
        this.filter();
    }

    // Une autre recherche ou une autre famille: la liste repart de son debut.
    filter() {
        this.room = this.limitValue;
        this.search();
    }

    more() {
        this.room += this.limitValue;
        this.search();
    }

    get family() {
        return this.hasFamilyTarget ? this.familyTarget.value : '';
    }

    get entries() {
        if (this.hasIndexTarget) return JSON.parse(this.indexTarget.textContent);
        return this.rowTargets.map((row) => ({ key: row.dataset.rowKey, name: row.dataset.searchName || '', extra: row.dataset.search || '' }));
    }

    async search() {
        const query = this.inputTarget.value.trim();
        const turn = this.turn = (this.turn || 0) + 1;
        const url = new URL(window.location.href);
        if (query) url.searchParams.set('q', query); else url.searchParams.delete('q');
        const { family } = this;
        if (family) url.searchParams.set('famille', family); else url.searchParams.delete('famille');
        window.history.replaceState(window.history.state, '', url.pathname + url.search);
        this.dispatch('searched', { detail: { query } });
        if (query && !this.rank) this.rank = buildSearch(this.entries);
        let found = query ? this.rank(query) : null;
        if (family) found = (found || this.entries).filter((one) => one.family === family);
        if (this.hasPagerTarget) this.pagerTarget.classList.toggle('hidden', found !== null);
        if (found === null) {
            // Sans recherche: la page telle qu'elle etait. Une ligne venue d'une autre page ne reste que si elle est
            // remplie.
            this.rowTargets.forEach((row) => {
                const own = this.pageKeys.has(row.dataset.rowKey);
                if (!own && !this.filled(row)) row.remove();
                else row.classList.remove('hidden');
            });
            this.say(null, 0, false);
            return;
        }
        const keys = found.map((one) => one.key);
        const paint = () => {
            const wanted = new Set(keys);
            let shown = 0;
            this.rowTargets.forEach((row) => {
                const match = wanted.has(row.dataset.rowKey);
                row.classList.toggle('hidden', !match);
                shown += match ? 1 : 0;
            });
            return shown;
        };
        let shown = paint();
        this.say(keys.length, shown, false);
        const here = new Set(this.rowTargets.map((row) => row.dataset.rowKey));
        const missing = keys.filter((key) => !here.has(key)).slice(0, Math.max(0, this.room - shown));
        if (!this.rowsUrlValue || missing.length === 0) return;
        // Le serveur en rend 40 au plus par demande.
        let failed = false;
        for (let from = 0; from < missing.length && !failed; from += 40) {
            failed = !(await this.fetchRows(missing.slice(from, from + 40), turn));
            if (turn !== this.turn) return;
        }
        shown = paint();
        this.say(keys.length, shown, failed);
    }

    async fetchRows(ids, turn) {
        try {
            const url = new URL(this.rowsUrlValue, window.location.href);
            url.searchParams.set('ids', ids.join(','));
            const response = await fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (sessionExpired(response)) {
                showSessionExpired(false);
                return false;
            }
            if (!response.ok) return false;
            const html = await response.text();
            if (turn !== this.turn) return true;
            const box = document.createElement('template');
            box.innerHTML = html;
            const here = new Set(this.rowTargets.map((row) => row.dataset.rowKey));
            // Leur rang dans toute la liste, compte depuis la premiere ligne de la page: l'ordre par defaut reste le
            // bon.
            const order = new Map(this.entries.map((one, place) => [one.key, place]));
            const first = Math.min(...[...this.pageKeys].map((key) => order.get(key) ?? Infinity));
            box.content.querySelectorAll('[data-row-key]').forEach((row) => {
                if (here.has(row.dataset.rowKey)) return;
                row.dataset.sortOrigin = String((order.get(row.dataset.rowKey) ?? 0) - (Number.isFinite(first) ? first : 0));
                this.bodyTarget.append(row);
            });
            this.dispatch('added', { target: this.bodyTarget });
            return true;
        } catch (error) {
            return false;
        }
    }

    say(total, shown, failed) {
        if (this.hasEmptyTarget) this.emptyTarget.classList.toggle('hidden', total !== 0);
        if (this.hasMoreTarget) this.moreTarget.classList.toggle('hidden', total === null || shown >= total || failed);
        if (!this.hasCountTarget) return;
        this.countTarget.classList.toggle('hidden', total === null);
        if (total === null) return;
        const query = this.inputTarget.value.trim();
        const family = this.family ? this.familyTarget.selectedOptions[0].dataset.name : '';
        let text = total + ' ' + (total > 1 ? this.manyValue : this.oneValue) + (query ? ' pour « ' + query + ' »' : '') + (family ? ' dans « ' + family + ' »' : '');
        if (failed) text += ' ; celles des autres pages n\'ont pas pu être chargées';
        else if (shown < total) text += ', ' + shown + ' à l\'écran' + (this.hasMoreTarget ? '' : ' : précisez la recherche pour voir les autres');
        const aside = this.rowTargets.filter((row) => row.classList.contains('hidden') && this.filled(row)).length;
        if (aside) text += '. ' + aside + ' ligne' + (aside > 1 ? 's déjà remplies' : ' déjà remplie') + (family ? ' hors de ce filtre : ' : ' hors de cette recherche : ') + (aside > 1 ? 'elles seront enregistrées' : 'elle sera enregistrée') + ' aussi';
        this.countTarget.textContent = text + '.';
    }

    filled(row) {
        return [...row.querySelectorAll('input:not([type="hidden"]), textarea')].some((field) => field.value !== field.defaultValue)
            || [...row.querySelectorAll('select')].some((select) => [...select.options].some((option) => option.selected !== option.defaultSelected && (option.selected ? option.index > 0 : option.defaultSelected)));
    }

    // Un bouton qui sort sa ligne de la liste (« Ce prix est juste »): envoye sur place, le reste de la page (cases
    // deja remplies, recherche) ne bouge pas. Sans JavaScript, le bouton envoie son propre formulaire.
    async dismiss(event) {
        event.preventDefault();
        const button = event.currentTarget;
        const row = button.closest('[data-row-key]');
        if (this.filled(row)) {
            this.tell('Vous avez saisi un contenu sur cette ligne : enregistrez-le, ou effacez-le avant de confirmer le prix.');
            return;
        }
        button.disabled = true;
        try {
            const response = await fetch(button.formAction, { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: new FormData(button.form) });
            if (sessionExpired(response)) {
                button.disabled = false;
                showSessionExpired(false);
                return;
            }
            if (!response.ok) throw new Error('refus');
        } catch (error) {
            button.disabled = false;
            this.tell('Le prix n\'a pas pu être confirmé : vérifiez la connexion, puis réessayez.');
            return;
        }
        const shown = this.rowTargets.filter((one) => !one.classList.contains('hidden'));
        const place = shown.indexOf(row);
        const next = shown[place + 1] || shown[place - 1];
        row.remove();
        this.rank = null;
        this.totalTargets.forEach((total) => { total.textContent = String(Math.max(0, Number(total.textContent) - 1)); });
        if (this.element.querySelector('[data-row-key]') === null) {
            window.location.reload();
            return;
        }
        await this.search();
        this.tell('Prix confirmé : l\'article a quitté la liste.');
        if (next && next.isConnected) showTouched(next, next.querySelector('button[form]'));
    }

    tell(text) {
        if (!this.hasNoteTarget) return;
        this.noteTarget.textContent = text;
        this.noteTarget.classList.remove('hidden');
    }

    // Retour au meme endroit.

    // Une saisie dans une ligne: c'est elle, la derniere touchee.
    edited(event) {
        const row = event.target.closest('[data-row-key]');
        if (row) this.last = row.dataset.rowKey;
    }

    // L'enregistrement revient sur cette adresse-ci (page, recherche, tri).
    submitted(event) {
        event.target.action = window.location.pathname + window.location.search;
        this.touched = this.last ? [this.last] : [];
    }

    keepPlace() {
        if (!this.placeValue) return;
        keep(this.placeValue, { y: window.scrollY, touched: this.touched, keys: this.rowTargets.filter((row) => !row.classList.contains('hidden')).map((row) => row.dataset.rowKey) });
    }

    show(touched, before) {
        const rows = this.rowTargets.filter((row) => !row.classList.contains('hidden'));
        // La fiche d'un type (g...) touche tous ses articles: retour au premier d'entre eux.
        const ofCard = rows.find((row) => touched.includes(row.dataset.rowCard));
        const key = landing(touched, before, rows.map((row) => row.dataset.rowKey)) || (ofCard && ofCard.dataset.rowKey);
        const row = rows.find((one) => one.dataset.rowKey === key);
        if (row) showTouched(row, row.querySelector('input:not([type="hidden"]), select'));
    }

    // Une fiche modifiee dans la fenetre: la page est relue, sauf si des lignes sont deja remplies (elles seraient
    // perdues).
    changed(event) {
        if (this.rowTargets.some((row) => this.filled(row))) return;
        this.touched = (event.detail && event.detail.touched) || [];
        window.location.reload();
    }
}
