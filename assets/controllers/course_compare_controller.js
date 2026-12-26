/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { countedPrice, countPhrase, plural } from '../lib/count-phrase';

/*
 * Bloc « Prix et unités » de la fiche d'un type de produit: l'exemple du choix « À l'unité » suit le nom d'unite saisi
 * (« 3,00 € les 12 œufs → 0,25 € / œuf »). Sans nom d'unite, c'est « pièce », et un paquet sans nombre d'unites compte
 * pour 1; avec un nom, le nombre doit etre connu: rien n'est suppose.
 */
export default class extends Controller {
    static targets = ['label', 'example'];

    connect() {
        this.show();
    }

    show() {
        if (!this.hasExampleTarget || !this.hasLabelTarget) return;
        const example = this.exampleTarget;
        const price = parseFloat(example.dataset.price || '0');
        if (!(price > 0)) return;
        const typed = this.labelTarget.value.trim();
        const named = typed !== '' && !/^pi[eè]ces?$/i.test(typed);
        const name = named ? typed : 'pièce';
        const count = parseFloat(example.dataset.count || '');
        const known = Number.isFinite(count) && count > 0;
        let text;
        if (!known && named) {
            text = example.dataset.sold + ' : il manque le nombre de ' + plural(name, 2) + ' du paquet (à saisir sur l\'article).';
        } else {
            const units = known ? count : 1;
            text = example.dataset.sold + (units > 1 ? ' ' + countPhrase(units, name) : '') + ' → ' + countedPrice(price, units, name);
        }
        example.classList.toggle('text-amber-800', !known && named);
        example.classList.toggle('text-slate-700', known || !named);
        example.replaceChildren();
        const lead = document.createElement('span');
        lead.className = 'font-medium';
        lead.textContent = 'Exemple avec un dernier prix :';
        example.append(lead, ' ' + text);
    }
}
