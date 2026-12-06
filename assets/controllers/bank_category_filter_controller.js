/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Filtre le selecteur de categories selon le sens de l'operation: une depense ne propose que les
 * categories de depense et les neutres, un revenu que les revenus et les neutres. La categorie deja
 * choisie reste toujours visible.
 */
export default class extends Controller {
    static targets = ['type', 'category'];

    static groups = {
        expense: ['Dépenses', 'Neutres'],
        income: ['Revenus', 'Neutres'],
        internal_transfer: ['Virements'],
    };

    connect() {
        this.refresh();
    }

    refresh() {
        if (!this.hasTypeTarget || !this.hasCategoryTarget) {
            return;
        }
        const allowed = this.constructor.groups[this.typeTarget.value] || null;
        this.categoryTarget.querySelectorAll('optgroup').forEach((group) => {
            const keepsSelection = Array.from(group.children).some((option) => option.selected);
            const visible = allowed === null || allowed.includes(group.label) || keepsSelection;
            group.hidden = !visible;
            group.disabled = !visible;
        });
    }
}
