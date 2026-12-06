/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Formulaire de ventilation: lignes ajoutables et retirables, et reste a ventiler affiche en direct
 * (affichage seulement: la verification de la somme reste faite par le serveur).
 */
export default class extends Controller {
    static targets = ['rows', 'template', 'assigned', 'remaining', 'remainingLabel', 'summary'];
    static values = { total: Number };

    connect() { this.reindex(); this.recompute(); }
    add() { const fragment = this.templateTarget.content.cloneNode(true); this.rowsTarget.appendChild(fragment); this.reindex(); this.recompute(); }
    remove(event) { event.currentTarget.closest('[data-split-row]')?.remove(); this.reindex(); this.recompute(); }
    reindex() {
        this.rowsTarget.querySelectorAll('[data-split-row]').forEach((row, index) => {
            row.querySelector('[data-split-legend]')?.replaceChildren(document.createTextNode(`Ligne de ventilation ${index + 1}`));
            row.querySelectorAll('[name], [data-name]').forEach((input) => {
                const field = input.dataset.name || (input.name.match(/\[([^\]]+)\]$/)?.[1]);
                if (field) input.name = `lines[${index}][${field}]`;
            });
        });
    }

    recompute() {
        if (!this.hasRemainingTarget) {
            return;
        }
        const money = new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'EUR' });
        let assigned = 0;
        this.rowsTarget.querySelectorAll('input[name$="[amount]"]').forEach((input) => {
            const value = parseFloat(String(input.value).replace(',', '.'));
            if (Number.isFinite(value)) {
                assigned += value;
            }
        });
        const remaining = Math.round((this.totalValue - assigned) * 100) / 100;
        this.assignedTarget.textContent = money.format(assigned);
        this.remainingTarget.textContent = money.format(Math.abs(remaining));
        if (this.hasRemainingLabelTarget) {
            this.remainingLabelTarget.textContent = remaining < 0 ? 'Dépassement' : (remaining === 0 ? 'Tout est ventilé' : 'Reste à ventiler');
        }
        this.remainingTarget.classList.toggle('text-rose-700', remaining !== 0);
        this.remainingTarget.classList.toggle('text-emerald-700', remaining === 0);
    }
}
