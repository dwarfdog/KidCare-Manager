/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { sessionExpired, showSessionExpired } from '../lib/session';
import { ACTION_HEADER, actionId, answered, isNetworkError, isOffline, sendNow } from '../lib/courses_queue';
import { keepCardForm, overlayCard } from '../lib/courses_card_queue';

// Fiche d'un produit en page complete: ses formulaires (photo, contenance, nom, unite) sont envoyes sans
// quitter la page, qui est relue ensuite. Meme contrat que la fenetre (course_card_controller.js).
export default class extends Controller {
    connect() {
        // Ce qui a ete modifie sans reseau et attend l'envoi est montre dans la fiche, marque comme tel.
        overlayCard(this.element);
    }

    // Garde l'envoi d'un formulaire pour le retour du reseau (assets/lib/courses_card_queue.js). Faux: ce formulaire
    // demande le reseau.
    async keep(form, message, id = null) {
        const kept = await keepCardForm(form, this.element, id);
        if (!kept) return false;
        const zone = kept.error ? message : (this.element.querySelector('[data-card-notice]') || message);
        if (message) message.hidden = true;
        if (zone && !(kept.kept && zone.dataset.pendingNotice !== undefined)) {
            zone.textContent = kept.text;
            zone.hidden = false;
        }
        if (kept.kept && !isOffline()) sendNow().then(() => window.location.reload(), () => null);
        return true;
    }

    async submit(event) {
        const form = event.target.closest('form[data-card-form]');
        // Un formulaire qui demande d'abord une confirmation (suppression) a deja arrete cet envoi: il le
        // relancera une fois la question acceptee.
        if (!form || event.defaultPrevented) return;
        event.preventDefault();
        const message = this.element.querySelector('[data-card-message]');
        if (isOffline() && await this.keep(form, message)) return;
        // « flash »: la page est relue ensuite, le serveur y affichera ce qu'il a fait (article archive ou supprime).
        const body = new FormData(form);
        body.append('flash', '1');
        try {
            const response = await fetch(form.action, { method: 'POST', body, headers: { 'X-Requested-With': 'XMLHttpRequest', [ACTION_HEADER]: actionId(form.action, body) } });
            if (response.status < 500) answered(form.action, body);
            const data = await response.json().catch(() => ({}));
            if (sessionExpired(response)) showSessionExpired();
            if (!response.ok) {
                if (message) {
                    message.textContent = data.error || 'Cet enregistrement a échoué.';
                    message.hidden = false;
                }
                return;
            }
            if (data.gone && data.redirect) {
                window.location.href = data.redirect;
                return;
            }
            if (data.key && form.dataset.cardKey && data.key !== form.dataset.cardKey) {
                window.location.href = window.location.href.replace(form.dataset.cardKey, data.key);
                return;
            }
            window.location.reload();
        } catch (error) {
            if (isNetworkError(error) && await this.keep(form, message, actionId(form.action, body))) {
                answered(form.action, body);
                return;
            }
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
