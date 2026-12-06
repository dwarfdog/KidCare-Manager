import { Controller } from '@hotwired/stimulus';

// Message d'attente pour une action longue (recherche dans un service exterieur): au clic ou a l'envoi,
// le message s'affiche et les boutons de la zone se desactivent, jusqu'au chargement de la page suivante.
export default class extends Controller {
    static targets = ['message'];

    show(event) {
        if (event.type === 'submit' && !event.target.checkValidity()) return;
        this.messageTargets.forEach((element) => element.classList.remove('hidden'));
        // Apres le depart de la demande: un bouton desactive trop tot n'enverrait pas le formulaire.
        setTimeout(() => this.element.querySelectorAll('button').forEach((button) => { button.disabled = true; }), 0);
    }
}
