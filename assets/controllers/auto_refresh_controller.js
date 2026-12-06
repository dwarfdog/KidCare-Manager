/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

// Recharge la page a intervalle regulier tant que l'element est present (un ticket en cours de lecture).
export default class extends Controller {
    static values = { seconds: { type: Number, default: 5 } };

    connect() {
        this.timer = setTimeout(() => window.location.reload(), Math.max(2, this.secondsValue) * 1000);
    }

    disconnect() {
        clearTimeout(this.timer);
    }
}
