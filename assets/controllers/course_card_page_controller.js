/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { sessionExpired, showSessionExpired } from '../lib/session';

// Fiche d'un produit en page complete: ses formulaires (photo, contenance, nom, unite) sont envoyes sans
// quitter la page, qui est relue ensuite. Meme contrat que la fenetre (course_card_controller.js).
export default class extends Controller {
    async submit(event) {
        const form = event.target.closest('form[data-card-form]');
        if (!form) return;
        event.preventDefault();
        const message = this.element.querySelector('[data-card-message]');
        try {
            const response = await fetch(form.action, { method: 'POST', body: new FormData(form), headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            const data = await response.json().catch(() => ({}));
            if (sessionExpired(response)) showSessionExpired();
            if (!response.ok) {
                if (message) {
                    message.textContent = data.error || 'Cet enregistrement a échoué.';
                    message.hidden = false;
                }
                return;
            }
            if (data.key && form.dataset.cardKey && data.key !== form.dataset.cardKey) {
                window.location.href = window.location.href.replace(form.dataset.cardKey, data.key);
                return;
            }
            window.location.reload();
        } catch (error) {
            if (message) {
                message.textContent = 'Le serveur ne répond pas : vérifiez la connexion.';
                message.hidden = false;
            }
        }
    }

    autoSubmit(event) {
        const form = event.target.closest('form');
        if (form && event.target.files && event.target.files.length) form.requestSubmit();
    }
}
