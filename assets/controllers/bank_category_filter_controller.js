/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Filtre le selecteur de categories selon le sens de l'operation et, pour une entree, sa nature. Les groupes proposes
 * viennent du serveur (BankChoiceProvider), qui controle aussi l'enregistrement. Hors de ces groupes, seule la
 * categorie choisie ou deja portee par l'element reste visible: elle n'est jamais remplacee sans action.
 */
export default class extends Controller {
    static targets = ['type', 'category', 'nature'];
    static values = { groups: Object };

    connect() {
        this.refresh();
    }

    refresh() {
        if (!this.hasTypeTarget || !this.hasCategoryTarget) {
            return;
        }
        const type = this.typeTarget.value;
        const nature = type === 'income' && this.hasNatureTarget ? this.natureTarget.value : '';
        const allowed = this.groupsValue[nature] || this.groupsValue[type] || null;
        this.categoryTarget.querySelectorAll('optgroup').forEach((group) => {
            const offered = allowed === null || allowed.includes(group.label);
            let visible = offered;
            Array.from(group.children).forEach((option) => {
                const kept = offered || option.selected || option.defaultSelected;
                option.hidden = !kept;
                option.disabled = !kept;
                visible = visible || kept;
            });
            group.hidden = !visible;
            group.disabled = !visible;
        });
    }
}
