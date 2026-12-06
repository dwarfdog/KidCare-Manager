/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { ask } from '../lib/confirm';

// Journal de Claude, un lot de propositions en attente (templates/courses/journal.html.twig). Sans case cochee,
// « Accepter » ou « Refuser » vaut pour tout le lot: la question est posee avant l'envoi, parce qu'un refus est
// definitif.
export default class extends Controller {
    static values = { count: Number };

    connect() {
        this.confirmed = false;
    }

    async submit(event) {
        if (this.confirmed || this.element.querySelector('input[name="ids[]"]:checked')) {
            return;
        }
        const button = event.submitter;
        const refuse = !!button && button.value === 'refuse';
        event.preventDefault();
        const many = this.countValue > 1;
        const title = (refuse ? 'Refuser ' : 'Accepter ') + (many ? 'les ' + this.countValue + ' propositions de ce lot ?' : 'cette proposition ?');
        const text = 'Rien n\'est coché.' + (refuse ? ' Une proposition refusée ne vous sera plus présentée.' : '');
        if (await ask(title, text, refuse ? (many ? 'Tout refuser' : 'Refuser') : (many ? 'Tout accepter' : 'Accepter'))) {
            this.confirmed = true;
            // Le bouton choisi part avec le formulaire: c'est lui qui dit « accepter » ou « refuser ».
            this.element.requestSubmit(button || undefined);
        }
    }
}
