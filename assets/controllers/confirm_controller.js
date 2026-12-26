import { Controller } from '@hotwired/stimulus';
import { ask } from '../lib/confirm';

export default class extends Controller {
    static values = {
        title: String,
        text: String,
        confirmText: String,
    };

    connect() {
        this.confirmed = false;
        // Un envoi arrete ne vaut plus confirmation (templates/_early_submit.html.twig).
        this.release = () => { this.confirmed = false; };
        window.addEventListener('submit:released', this.release);
    }

    disconnect() {
        window.removeEventListener('submit:released', this.release);
    }

    async submit(event) {
        if (this.confirmed) {
            return;
        }

        event.preventDefault();
        if (await ask(this.titleValue || 'Confirmer', this.textValue || '', this.confirmTextValue || 'Confirmer')) {
            this.confirmed = true;
            this.element.requestSubmit();
        }
    }
}
