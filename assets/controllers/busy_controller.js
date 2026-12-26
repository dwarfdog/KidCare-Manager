import { Controller } from '@hotwired/stimulus';

// Message d'attente pour une action longue (recherche dans un service exterieur): au clic ou a l'envoi,
// le message s'affiche et les boutons de la zone se desactivent, jusqu'au chargement de la page suivante. Un envoi arrete ou
// une page retrouvee par « Précédent » (evenement « submit:released », templates/_early_submit.html.twig) les rend.
export default class extends Controller {
    static targets = ['message'];

    connect() {
        this.stopped = [];
        this.shown = [];
        this.release = this.release.bind(this);
        window.addEventListener('submit:released', this.release);
    }

    disconnect() {
        window.removeEventListener('submit:released', this.release);
    }

    show(event) {
        // Un envoi retenu (confirmation demandee d'abord: confirm_controller.js) n'est pas encore parti.
        if (event.type === 'submit' && (event.defaultPrevented || (!event.target.noValidate && !event.target.checkValidity()))) return;
        this.messageTargets.filter((element) => element.classList.contains('hidden')).forEach((element) => {
            element.classList.remove('hidden');
            this.shown.push(element);
        });
        // Apres le depart de la demande: un bouton desactive trop tot n'enverrait pas le formulaire.
        this.timer = setTimeout(() => {
            this.element.querySelectorAll('button:not(:disabled)').forEach((button) => {
                button.disabled = true;
                this.stopped.push(button);
            });
        }, 0);
    }

    // Seuls les boutons desactives ici sont rendus.
    release() {
        clearTimeout(this.timer);
        this.stopped.forEach((button) => { button.disabled = false; });
        this.stopped = [];
        this.shown.forEach((element) => element.classList.add('hidden'));
        this.shown = [];
    }
}
