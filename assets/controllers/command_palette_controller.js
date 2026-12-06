/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Recherche rapide (Ctrl+K, ou le bouton « Rechercher » de la barre du haut).
 * Elle cherche dans les pages de l'application, les actions de creation, puis, a la premiere ouverture, dans les
 * elements du compte (comptes bancaires, nounous, magasins, produits) fournis par /search/index. Ces noms restent
 * en memoire le temps de la page: rien n'est garde dans le navigateur.
 * Les libelles viennent des donnees de l'utilisateur: ils sont toujours ecrits comme du texte.
 */
const fold = (text) => String(text ?? '').normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
const PER_GROUP = 6;

export default class extends Controller {
    static targets = ['input', 'list', 'status'];
    static values = { pages: Array, indexUrl: String };

    connect() {
        this.entries = this.pagesValue.map((entry) => this.prepare(entry));
        this.remote = null;
        this.loading = null;
        this.active = 0;
        this.results = [];
        this.onKey = (event) => {
            if ((event.ctrlKey || event.metaKey) && !event.altKey && event.key.toLowerCase() === 'k') {
                event.preventDefault();
                if (this.element.open) {
                    this.close();
                } else {
                    this.open();
                }
            }
        };
        this.onOpen = () => this.open();
        window.addEventListener('keydown', this.onKey);
        window.addEventListener('palette:open', this.onOpen);
    }

    disconnect() {
        window.removeEventListener('keydown', this.onKey);
        window.removeEventListener('palette:open', this.onOpen);
    }

    prepare(entry) {
        return { ...entry, haystack: fold([entry.label, entry.group, entry.keywords].filter(Boolean).join(' ')), name: fold(entry.label) };
    }

    open() {
        if (this.element.open) {
            this.inputTarget.focus();
            return;
        }
        this.inputTarget.value = '';
        this.element.showModal();
        this.inputTarget.focus();
        this.filter();
        this.load();
    }

    close() {
        this.element.close();
    }

    backdrop(event) {
        if (event.target === this.element) {
            this.close();
        }
    }

    load() {
        if (this.remote || this.loading || !this.indexUrlValue) {
            return;
        }
        this.loading = fetch(this.indexUrlValue, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then((response) => (response.ok ? response.json() : { entries: [] }))
            .then((data) => {
                this.remote = (data.entries || []).map((entry) => this.prepare(entry));
            })
            .catch(() => {
                this.remote = [];
            })
            .finally(() => {
                this.loading = null;
                if (this.element.open) {
                    this.filter();
                }
            });
    }

    filter() {
        const query = fold(this.inputTarget.value).trim();
        const terms = query.split(/\s+/).filter(Boolean);
        const pool = this.remote ? this.entries.concat(this.remote) : this.entries;
        let matches;
        if (terms.length === 0) {
            // Sans saisie: les actions de creation puis les rubriques de l'espace ouvert.
            matches = this.entries.filter((entry) => entry.suggested).map((entry) => ({ entry, score: 0 }));
        } else {
            matches = [];
            for (const entry of pool) {
                if (!terms.every((term) => entry.haystack.includes(term))) {
                    continue;
                }
                let score = 0;
                if (entry.name.startsWith(query)) {
                    score += 6;
                } else if (entry.name.includes(query)) {
                    score += 3;
                }
                const words = entry.name.split(/[\s'’-]+/);
                for (const term of terms) {
                    if (words.some((word) => word.startsWith(term))) {
                        score += 2;
                    }
                }
                score += entry.weight || 0;
                matches.push({ entry, score });
            }
            matches.sort((a, b) => b.score - a.score || a.entry.label.localeCompare(b.entry.label, 'fr'));
        }
        const groups = new Map();
        for (const { entry } of matches) {
            const list = groups.get(entry.group) || [];
            if (list.length < PER_GROUP) {
                list.push(entry);
                groups.set(entry.group, list);
            }
        }
        this.results = [];
        this.listTarget.replaceChildren();
        for (const [group, list] of groups) {
            const heading = document.createElement('li');
            heading.setAttribute('role', 'presentation');
            heading.className = 'px-3 pb-1 pt-3 text-xs font-semibold uppercase tracking-wide text-slate-500';
            heading.textContent = group;
            this.listTarget.append(heading);
            for (const entry of list) {
                const index = this.results.length;
                const item = document.createElement('li');
                item.id = 'palette-option-' + index;
                item.setAttribute('role', 'option');
                item.className = 'palette-option flex cursor-pointer items-center gap-3 rounded-md px-3 py-2.5 text-sm text-slate-700';
                item.dataset.index = String(index);
                const icon = document.createElement('i');
                icon.className = 'fa-solid fa-' + (entry.icon || 'arrow-right') + ' w-5 text-center text-slate-400';
                icon.setAttribute('aria-hidden', 'true');
                const label = document.createElement('span');
                label.className = 'min-w-0 flex-1 truncate';
                label.textContent = entry.label;
                item.append(icon, label);
                if (entry.hint) {
                    const hint = document.createElement('span');
                    hint.className = 'hidden truncate text-xs text-slate-500 sm:block';
                    hint.textContent = entry.hint;
                    item.append(hint);
                }
                item.addEventListener('mousemove', () => this.highlight(index));
                item.addEventListener('click', () => this.go(index));
                this.listTarget.append(item);
                this.results.push(entry);
            }
        }
        if (this.results.length === 0) {
            const empty = document.createElement('li');
            empty.className = 'px-3 py-8 text-center text-sm text-slate-500';
            empty.textContent = this.loading ? 'Recherche dans vos comptes, nounous, magasins et produits…' : 'Aucun résultat pour « ' + this.inputTarget.value.trim() + ' ».';
            this.listTarget.append(empty);
        }
        const count = this.results.length;
        this.statusTarget.textContent = count + ' résultat' + (count > 1 ? 's' : '') + (this.loading ? ' (recherche en cours)' : '');
        this.highlight(0);
    }

    highlight(index) {
        this.active = Math.max(0, Math.min(index, this.results.length - 1));
        this.listTarget.querySelectorAll('[role="option"]').forEach((option) => {
            const on = Number(option.dataset.index) === this.active;
            option.setAttribute('aria-selected', on ? 'true' : 'false');
            option.classList.toggle('is-active', on);
            if (on) {
                option.scrollIntoView({ block: 'nearest' });
            }
        });
        if (this.results.length > 0) {
            this.inputTarget.setAttribute('aria-activedescendant', 'palette-option-' + this.active);
        } else {
            this.inputTarget.removeAttribute('aria-activedescendant');
        }
    }

    navigate(event) {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            this.highlight(this.active + 1 >= this.results.length ? 0 : this.active + 1);
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            this.highlight(this.active - 1 < 0 ? this.results.length - 1 : this.active - 1);
        } else if (event.key === 'Enter') {
            event.preventDefault();
            this.go(this.active);
        }
    }

    go(index) {
        const entry = this.results[index];
        if (!entry) {
            return;
        }
        this.close();
        window.location.assign(entry.url);
    }
}
