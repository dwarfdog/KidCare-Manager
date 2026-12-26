/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * Une paire de « Rapprochements proposés » (templates/courses/_suggestion_pair.html.twig). Le contenu d'une des deux
 * fiches se corrige sur place: l'enregistrement part sans quitter la page, puis la paire entiere est remise a jour
 * la ou elle est (message sur les contenus, dernier prix dans l'unite de comparaison, confirmation de la reunion).
 * Sans ce script, le formulaire part normalement et la page revient sur la meme paire.
 */
const FAILED = 'L\'enregistrement n\'a pas abouti : vérifiez la connexion, puis réessayez. Rien n\'a été changé.';

export default class extends Controller {
    async save(event) {
        event.preventDefault();
        const form = event.target;
        if (this.sending) return;
        const button = form.querySelector('button:not([type="button"])');
        const error = form.querySelector('[data-suggestion-error]');
        this.sending = true;
        if (button) button.disabled = true;
        if (error) error.hidden = true;
        try {
            const response = await fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'text/html, application/json' },
                credentials: 'same-origin',
            });
            // Refus dit en clair par le serveur: saisie qui n'est pas un nombre (422), page qui n'est plus a jour
            // (403).
            if (!response.ok && (response.headers.get('Content-Type') || '').includes('json')) {
                throw new Error((await response.json()).error || FAILED);
            }
            const fresh = response.ok ? new DOMParser().parseFromString(await response.text(), 'text/html').querySelector('[data-suggestion="' + this.element.dataset.suggestion + '"]') : null;
            if (!fresh) throw new Error(FAILED);
            // La paire est remplacee la ou elle est. Le message du haut peut changer de hauteur: la page est recalee
            // pour que le formulaire envoye garde exactement sa position a l'ecran.
            const side = form.closest('[data-suggestion-content]');
            const top = form.getBoundingClientRect().top;
            this.element.replaceWith(fresh);
            const same = side ? fresh.querySelector('[data-suggestion-content="' + side.dataset.suggestionContent + '"] form') : null;
            if (same) this.pin(fresh, same, top);
            const saved = fresh.querySelector('[data-suggestion-saved]');
            if (saved) saved.focus({ preventScroll: true });
        } catch (failure) {
            if (error) {
                error.textContent = failure instanceof TypeError ? FAILED : failure.message || FAILED;
                error.hidden = false;
            }
            if (button) button.disabled = false;
        } finally {
            this.sending = false;
        }
    }

    // Garde le formulaire a la meme hauteur d'ecran, y compris pendant l'instant ou la paire neuve finit de se mettre
    // en place (un champ de contenu qui s'ajuste change encore sa hauteur). S'arrete des que la page est defilee a la
    // main.
    pin(section, form, top) {
        const hold = () => {
            const moved = form.getBoundingClientRect().top - top;
            if (Math.abs(moved) >= 1) window.scrollBy(0, moved);
        };
        hold();
        if (typeof ResizeObserver !== 'function') return;
        const observer = new ResizeObserver(hold);
        const stop = () => {
            observer.disconnect();
            ['wheel', 'touchstart', 'keydown', 'pointerdown'].forEach((type) => window.removeEventListener(type, stop));
        };
        observer.observe(section);
        ['wheel', 'touchstart', 'keydown', 'pointerdown'].forEach((type) => window.addEventListener(type, stop, { passive: true }));
        window.setTimeout(stop, 1000);
    }
}
