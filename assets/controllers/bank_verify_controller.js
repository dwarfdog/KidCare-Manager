/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { ask } from '../lib/confirm';

/*
 * Verifie une operation en un clic, sans fenetre ni rechargement. Un message reste affiche quelques
 * secondes avec un bouton "Annuler". Sans JavaScript, le formulaire s'envoie normalement.
 */
const UNDO_DELAY = 7000;
// Telephone (ecran tactile etroit): la pastille peut etre touchee en faisant defiler la liste, une confirmation est
// donc demandee. Sur ordinateur, le clic reste direct.
const PHONE = '(max-width: 63.99em) and (pointer: coarse)';
let toast = null;
let toastTimer = null;

function showToast(message, onUndo) {
    toast?.remove();
    window.clearTimeout(toastTimer);
    toast = document.createElement('div');
    toast.setAttribute('role', 'status');
    toast.className = 'bank-toast fixed bottom-20 left-1/2 lg:bottom-5 z-50 flex -translate-x-1/2 items-center gap-4 rounded-lg bg-slate-900 px-4 py-3 text-sm text-white shadow-lg';
    const text = document.createElement('span');
    text.textContent = message;
    toast.append(text);
    if (onUndo) {
        const undo = document.createElement('button');
        undo.type = 'button';
        undo.className = 'min-h-[36px] rounded border border-white/50 px-3 py-1 text-sm font-semibold hover:bg-white/10';
        undo.textContent = 'Annuler';
        undo.addEventListener('click', () => {
            toast?.remove();
            onUndo();
        });
        toast.append(undo);
    }
    document.body.append(toast);
    toastTimer = window.setTimeout(() => toast?.remove(), UNDO_DELAY);
}

export default class extends Controller {
    static targets = ['button'];

    async verify(event) {
        event.preventDefault();
        if (this.busy) {
            return;
        }
        if (window.matchMedia(PHONE).matches && !(await ask('Marquer cette opération comme vérifiée ?', 'Son compte, sa date et son montant seront verrouillés. Vous pourrez retirer la vérification plus tard.', 'Marquer vérifiée'))) {
            return;
        }
        await this.send(true);
    }

    async send(verified) {
        this.busy = true;
        const form = this.form || this.element;
        const data = new FormData(form);
        data.set('verified', verified ? '1' : '0');
        try {
            const response = await fetch(form.action, {
                method: 'POST',
                body: data,
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok) {
                showToast(payload.error || 'La vérification a échoué. Rechargez la page et réessayez.', null);
                return;
            }
            this.refresh(payload, form);
            if (payload.verified) {
                showToast('Opération vérifiée.', () => this.send(false));
            } else {
                showToast('Vérification annulée.', null);
            }
            this.dispatch('changed', { detail: { verified: payload.verified === true }, bubbles: true });
        } catch (error) {
            // Reseau coupe ou reponse inattendue: l'envoi classique du formulaire prend le relais.
            (this.form || this.element).submit();
        } finally {
            this.busy = false;
        }
    }

    /**
     * Remplace la pastille par celle que le serveur vient de rendre (verifiee: confirmation pour la retirer).
     * Sur la page d'edition, des champs se verrouillent: la page est rechargee.
     */
    refresh(payload, form) {
        if (form.querySelector('input[name="return_context"]')?.value === 'edit') {
            window.location.reload();
            return;
        }
        const row = form.closest('[data-bank-batch-target="row"]');
        const holder = document.createElement('div');
        holder.innerHTML = (payload.html || '').trim();
        const replacement = holder.firstElementChild;
        if (replacement) {
            form.replaceWith(replacement);
            this.form = replacement;
        }
        row?.setAttribute('data-verified', payload.verified ? '1' : '0');
    }
}
