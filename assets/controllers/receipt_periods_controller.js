import { Controller } from '@hotwired/stimulus';

// Charge avec la page (pas de « lazy »): la recherche de la liste l'appelle des son arrivee (row-search:searched), et
// un appel a un controleur encore en route est une erreur dans la console.

// En-tetes de periode de paie dans l'historique des tickets (templates/courses/receipts.html.twig). Ils accompagnent
// l'ordre d'origine et le tri par date (dans les deux sens). Pendant une recherche ou un autre tri, les tickets d'une
// periode ne se suivent plus, et le total de l'en-tete ne serait pas celui des lignes montrees: la liste est a plat.
export default class extends Controller {
    static targets = ['head'];

    connect() {
        this.type = this.type || null;
        this.refresh();
    }

    sorted(event) {
        this.type = event.detail.type;
        this.refresh();
    }

    refresh() {
        const input = this.element.querySelector('[data-row-search-target="input"]');
        const flat = (input && input.value.trim() !== '') || !(this.type === null || this.type === undefined || this.type === 'date');
        this.headTargets.forEach((head) => {
            head.classList.toggle('hidden', flat);
            const first = head.parentElement.querySelector('[data-row-key][data-period="' + head.dataset.period + '"]');
            if (first && !flat) first.before(head);
        });
    }
}
