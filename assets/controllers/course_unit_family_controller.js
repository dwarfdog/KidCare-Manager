/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Fiche d'un article : prévient, sans bloquer, quand l'unité de comparaison et la contenance ne vont pas ensemble
 * (comparaison au litre avec une contenance en grammes, au kilo avec des millilitres). Le prix ne peut alors pas
 * être ramené au kilo ou au litre.
 *
 * Cibles : « compare » (unité de comparaison ; la valeur « keep » reprend l'unité du nom usuel, data-keep-unit)
 * et « content » (unité de la contenance). Le message est placé sous la contenance et lu par les lecteurs d'écran.
 */
const FAMILY = { kg: 'mass', g: 'mass', l: 'volume', ml: 'volume' };
const COMPARE_TEXT = { mass: 'Comparaison au kilo', volume: 'Comparaison au litre' };
const CONTENT_TEXT = { g: 'en grammes', kg: 'en kilos', ml: 'en millilitres', l: 'en litres' };

export default class extends Controller {
    static targets = ['compare', 'content'];

    connect() {
        this.message = document.createElement('p');
        this.message.className = 'mt-1 text-sm text-amber-800';
        this.message.setAttribute('role', 'status');
        this.message.hidden = true;
        this.contentTarget.insertAdjacentElement('afterend', this.message);
        this.check();
    }

    disconnect() {
        this.message?.remove();
    }

    check() {
        let compare = this.compareTarget.value;
        if (compare === 'keep') {
            compare = this.compareTarget.dataset.keepUnit || '';
        }
        const content = this.contentTarget.value;
        const compareFamily = FAMILY[compare];
        const contentFamily = FAMILY[content];
        const mismatch = compareFamily && contentFamily && compareFamily !== contentFamily;
        this.message.hidden = !mismatch;
        this.message.textContent = mismatch
            ? COMPARE_TEXT[compareFamily] + ' : une contenance ' + CONTENT_TEXT[content] + ' ne permet pas de ramener le prix.'
            : '';
    }
}
