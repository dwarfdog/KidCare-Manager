/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Consigne d'un article (templates/courses/_deposit_field.html.twig): « Reprendre » recopie dans le champ le montant vu
 * sur un ticket, « Pas de consigne » y ecrit 0. Rien n'est enregistre avant « Enregistrer ».
 */
export default class extends Controller {
    static targets = ['amount'];

    take(event) {
        this.amountTarget.value = event.currentTarget.dataset.amount;
        this.amountTarget.dispatchEvent(new Event('input', { bubbles: true }));
        this.amountTarget.dispatchEvent(new Event('change', { bubbles: true }));
        this.amountTarget.focus();
    }
}
