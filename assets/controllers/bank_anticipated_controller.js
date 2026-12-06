/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Charge anticipee dans le formulaire d'une operation. Pendant la saisie d'une depense, propose les charges de meme
 * categorie ou de libelle proche, attendues dans la periode de paie de la date et sans depense deja rattachee
 * (BankAnticipatedChargeReader::suggestions). Rien n'est rattache sans un clic: la proposition remplit seulement la
 * liste « Charge anticipée », et le rattachement se fait a l'enregistrement.
 */
export default class extends Controller {
    static targets = ['select', 'hint'];
    static values = { url: String, exclude: String };

    connect() {
        this.form = this.element.closest('form');
        this.timer = null;
        this.request = 0;
        this.onChange = (event) => {
            if (event.target !== this.selectTarget) {
                this.schedule();
            }
        };
        this.form?.addEventListener('input', this.onChange);
        this.form?.addEventListener('change', this.onChange);
        this.schedule();
    }

    disconnect() {
        this.form?.removeEventListener('input', this.onChange);
        this.form?.removeEventListener('change', this.onChange);
        window.clearTimeout(this.timer);
    }

    refresh() {
        this.schedule();
    }

    schedule() {
        window.clearTimeout(this.timer);
        this.timer = window.setTimeout(() => this.load(), 350);
    }

    field(name) {
        return this.form ? this.form.querySelector('[name$="[' + name + ']"]') : null;
    }

    selected(select) {
        if (!select || select.selectedIndex < 0) {
            return '';
        }
        return select.options[select.selectedIndex]?.dataset.publicId ?? '';
    }

    async load() {
        const type = this.field('type');
        if (!this.form || (type && type.value !== 'expense') || this.selectTarget.value !== '') {
            this.clear();
            return;
        }
        const label = (this.field('label')?.value ?? '').trim();
        const category = this.selected(this.field('category'));
        if (label.length < 3 && category === '') {
            this.clear();
            return;
        }
        const params = new URLSearchParams({
            label,
            category,
            account: this.selected(this.field('account')),
            date: this.field('date')?.value ?? '',
            exclude: this.excludeValue,
        });
        const request = ++this.request;
        try {
            const response = await fetch(this.urlValue + '?' + params.toString(), { headers: { Accept: 'application/json' } });
            if (!response.ok || request !== this.request) {
                return;
            }
            const data = await response.json();
            this.render(Array.isArray(data.suggestions) ? data.suggestions : []);
        } catch {
            // Sans reponse: pas de proposition, la liste reste utilisable a la main.
        }
    }

    render(suggestions) {
        const money = new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'EUR' });
        const items = suggestions.map((suggestion) => {
            const row = document.createElement('div');
            row.className = 'flex flex-wrap items-center justify-between gap-2 rounded-md border border-brand-200 bg-brand-50/60 px-3 py-2 text-sm text-brand-900';
            const text = document.createElement('span');
            text.className = 'min-w-0';
            const strong = document.createElement('strong');
            strong.textContent = '« ' + suggestion.label + ' » (' + money.format(suggestion.amount) + ')';
            text.append('Charge anticipée ', strong, ' attendue sur la période ' + suggestion.period + ' · ' + suggestion.reasons.join(', ') + '.');
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-secondary btn-sm';
            button.textContent = 'Rattacher';
            button.addEventListener('click', () => this.choose(suggestion.id));
            row.append(text, button);
            return row;
        });
        this.hintTarget.replaceChildren(...items);
        this.hintTarget.hidden = items.length === 0;
    }

    choose(id) {
        const option = Array.from(this.selectTarget.options).find((candidate) => candidate.dataset.publicId === id);
        if (option) {
            this.selectTarget.value = option.value;
            this.selectTarget.dispatchEvent(new Event('change', { bubbles: true }));
        }
        this.clear();
    }

    clear() {
        if (this.hasHintTarget) {
            this.hintTarget.replaceChildren();
            this.hintTarget.hidden = true;
        }
    }
}
