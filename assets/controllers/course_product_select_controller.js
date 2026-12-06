/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Liste des produits partagee par toutes les lignes d'un ticket. Chaque ligne n'affiche d'abord que son
 * produit; la liste complete, ecrite une seule fois dans la page, n'y est versee qu'au moment ou la liste
 * est ouverte. Ecrite dans chaque ligne, elle peserait plusieurs megaoctets sur un long ticket.
 */
export default class extends Controller {
    static targets = ['options'];

    fill(event) {
        const select = event.currentTarget;
        if (select.dataset.filled === '1' || !this.hasOptionsTarget) {
            return;
        }
        select.dataset.filled = '1';
        const current = select.value;
        const kept = Array.from(select.options).find((option) => option.value === current);
        select.replaceChildren(this.optionsTarget.content.cloneNode(true));
        // Le produit de la ligne reste propose meme s'il n'est plus dans la liste (produit archive).
        if (kept && !Array.from(select.options).some((option) => option.value === current)) {
            select.prepend(kept);
        }
        select.value = current;
    }

    // Le produit vient d'etre choisi a la main: la mention « rapprochement approche, a verifier » n'a plus lieu d'etre.
    chosen(event) {
        const row = event.currentTarget.closest('[data-review-row]');
        const note = row ? row.querySelector('[data-review-approximate]') : null;
        if (note) {
            note.remove();
        }
    }
}
