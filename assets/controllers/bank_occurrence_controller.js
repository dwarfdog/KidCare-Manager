/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Saisie d'une entree: propose de remplacer l'occurrence d'un revenu recurrent (salaire verse plus tot ou d'un autre
 * montant) au lieu de creer un doublon. Case cochee d'office; occurrence prevue a 10 jours au
 * plus, deja reelle (pas encore confirmee par la banque) a 4 jours au plus; une entree prevue ne deplace qu'une
 * occurrence prevue. Le serveur refait toutes ces verifications (BankIncomeOccurrenceMatcher).
 */
const PLANNED_WINDOW_DAYS = 10;
const REAL_WINDOW_DAYS = 4;
const money = new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'EUR' });

export default class extends Controller {
    static targets = ['box', 'checkbox', 'text'];
    static values = { candidates: Array, prefix: String };

    connect() {
        this.declined = new Set();
        this.current = null;
        this.refresh();
    }

    refresh(event) {
        if (!this.hasBoxTarget) {
            return;
        }
        // La case elle-meme: on retient seulement le choix pour cette occurrence.
        if (event && event.target === this.checkboxTarget) {
            if (this.current) {
                if (this.checkboxTarget.checked) {
                    this.declined.delete(this.current.id);
                } else {
                    this.declined.add(this.current.id);
                }
            }
            return;
        }
        const planned = this.field('status')?.value === 'planned';
        const candidate = this.find(planned);
        this.current = candidate;
        if (!candidate) {
            this.boxTarget.hidden = true;
            this.checkboxTarget.disabled = true;
            this.checkboxTarget.value = '';
            return;
        }
        this.checkboxTarget.value = candidate.id;
        this.checkboxTarget.disabled = false;
        this.checkboxTarget.checked = !this.declined.has(candidate.id);
        this.textTarget.textContent = this.describe(candidate, planned);
        this.boxTarget.hidden = false;
    }

    find(planned) {
        const account = this.field('account');
        const date = this.day(this.field('date')?.value);
        if (this.field('type')?.value !== 'income' || !account || date === null) {
            return null;
        }
        const accountId = account.selectedOptions[0]?.dataset.publicId;
        let best = null;
        let bestGap = null;
        for (const candidate of this.candidatesValue) {
            if (candidate.account !== accountId || (planned && candidate.status !== 'planned')) {
                continue;
            }
            const gap = Math.abs(this.day(candidate.date) - date);
            const window = candidate.status === 'real' ? REAL_WINDOW_DAYS : PLANNED_WINDOW_DAYS;
            if (gap <= window && (bestGap === null || gap < bestGap)) {
                best = candidate;
                bestGap = gap;
            }
        }

        return best;
    }

    describe(candidate, planned) {
        const what = `« ${candidate.label} » du ${this.frenchDate(candidate.date)} (${money.format(candidate.amount)})`;
        if (planned) {
            return `Déplacer l'occurrence prévue ${what} : elle prend la date et le montant saisis et reste prévue.`;
        }
        if (candidate.status === 'real') {
            return `Remplacer ${what}, déjà réelle mais pas encore confirmée par la banque : elle prend la date et le montant saisis.`;
        }

        return `Remplacer l'occurrence prévue ${what} : elle prend la date et le montant saisis et devient réelle.`;
    }

    field(name) {
        return this.element.querySelector(`[name="${this.prefixValue}[${name}]"]`);
    }

    day(value) {
        const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value || '');

        return match ? Date.UTC(Number(match[1]), Number(match[2]) - 1, Number(match[3])) / 86400000 : null;
    }

    frenchDate(value) {
        const [year, month, day] = value.split('-');

        return `${day}/${month}/${year}`;
    }
}
