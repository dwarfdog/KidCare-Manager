/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Famille et sous-categorie choisies ensemble (fiche d'un type de produit, formulaire d'un article sans type):
 * la liste des sous-categories ne propose que celles de la famille choisie (option data-family). Changer de
 * famille remet la sous-categorie sur « À ranger ».
 */
export default class extends Controller {
    static targets = ['family', 'sub'];

    connect() {
        this.filter(null);
    }

    filter(event) {
        if (!this.hasFamilyTarget || !this.hasSubTarget) return;
        const family = this.familyTarget.value;
        Array.from(this.subTarget.options).forEach((option) => {
            const show = option.value === '' || option.dataset.family === family;
            option.hidden = !show;
            option.disabled = !show;
        });
        // Une sous-categorie d'une autre famille ne peut pas rester choisie.
        const selected = this.subTarget.selectedOptions[0];
        if (event || (selected && selected.disabled)) this.subTarget.value = '';
    }
}
