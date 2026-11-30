import { Controller } from '@hotwired/stimulus';

/*
 * Verifie une operation en un clic, sans fenetre ni rechargement. Un message reste affiche quelques
 * secondes avec un bouton "Annuler". Sans JavaScript, le formulaire s'envoie normalement.
 */
const UNDO_DELAY = 7000;
let toast = null;
let toastTimer = null;

function showToast(message, onUndo) {
    toast?.remove();
    window.clearTimeout(toastTimer);
    toast = document.createElement('div');
    toast.setAttribute('role', 'status');
    toast.className = 'bank-toast fixed bottom-5 left-1/2 z-50 flex -translate-x-1/2 items-center gap-4 rounded-lg bg-slate-900 px-4 py-3 text-sm text-white shadow-lg';
    const text = document.createElement('span');
    text.textContent = message;
    toast.append(text);
    if (onUndo) {
        const undo = document.createElement('button');
        undo.type = 'button';
        undo.className = 'rounded border border-white/40 px-2 py-1 text-xs font-semibold uppercase tracking-wide hover:bg-white/10';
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
        await this.send(true);
    }

    async send(verified) {
        this.busy = true;
        const data = new FormData(this.element);
        data.set('verified', verified ? '1' : '0');
        try {
            const response = await fetch(this.element.action, {
                method: 'POST',
                body: data,
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok) {
                showToast(payload.error || 'La vérification a échoué. Recharge la page et réessaie.', null);
                return;
            }
            this.paint(payload.verified === true);
            if (payload.verified) {
                showToast('Opération vérifiée.', () => this.send(false));
            } else {
                showToast('Vérification annulée.', null);
            }
            this.dispatch('changed', { detail: { verified: payload.verified === true }, bubbles: true });
        } catch (error) {
            // Reseau coupe ou reponse inattendue: l'envoi classique du formulaire prend le relais.
            this.element.submit();
        } finally {
            this.busy = false;
        }
    }

    paint(verified) {
        const button = this.buttonTarget;
        button.disabled = verified;
        button.classList.toggle('bg-amber-50', !verified);
        button.classList.toggle('text-amber-700', !verified);
        button.classList.toggle('ring-amber-600/20', !verified);
        button.classList.toggle('hover:bg-amber-100', !verified);
        button.classList.toggle('bg-emerald-50', verified);
        button.classList.toggle('text-emerald-700', verified);
        button.classList.toggle('ring-emerald-600/20', verified);
        button.setAttribute('aria-label', verified ? 'Vérifiée' : 'Non vérifiée : cliquer pour vérifier');
        button.innerHTML = verified ? '<i class="fa-solid fa-lock text-[10px]"></i>' : '<i class="fa-regular fa-square text-xs"></i>';
        this.element.closest('[data-bank-batch-target="row"]')?.setAttribute('data-verified', verified ? '1' : '0');
    }
}
