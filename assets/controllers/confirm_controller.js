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
