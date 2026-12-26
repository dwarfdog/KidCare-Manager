/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { isTyping } from '../lib/return_state';

// Recharge la page a intervalle regulier tant que l'element est present (un ticket en cours de lecture). Jamais pendant
// une saisie: le champ perdrait le focus et ce qui vient d'y etre tape. Le rechargement a lieu au tour suivant.
export default class extends Controller {
    static values = { seconds: { type: Number, default: 5 } };

    connect() {
        this.timer = setTimeout(() => (isTyping() ? this.connect() : window.location.reload()), Math.max(2, this.secondsValue) * 1000);
    }

    disconnect() {
        clearTimeout(this.timer);
    }
}
