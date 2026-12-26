import { Controller } from '@hotwired/stimulus';

// Notyf ecrit le message tel quel dans la page (innerHTML). Un message peut citer un nom venu d'ailleurs
// (produit d'Open Food Facts, enseigne, nom saisi): il est donc toujours traite comme du texte.
const ESCAPES = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
export const escapeHtml = (text) => String(text ?? '').replace(/[&<>"']/g, (character) => ESCAPES[character]);

export default class extends Controller {
    async connect() {
        this.flashesValue = JSON.parse(this.element.dataset.flashes || "{}");
        if (!this.hasFlashes()) {
            return;
        }

        const { Notyf } = await import('notyf');
        this.notyf = new Notyf({
            // Un succes se lit vite; une erreur ou un avertissement reste le temps d'etre lu (pause au survol).
            duration: 4000,
            position: {
                x: 'right',
                y: 'bottom',
            },
            types: [
                {
                    type: 'info',
                    background: '#4f44c9',
                    icon: '<i class="fa-solid fa-circle-info" aria-hidden="true"></i>',
                    className: 'notyf-custom-info',
                },
                {
                    type: 'warning',
                    background: '#fbbf24',
                    duration: 8000,
                    icon: '<i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>',
                    className: 'notyf-custom-warning',
                },
                {
                    type: 'success',
                    background: '#047857',
                    icon: '<i class="fa-solid fa-circle-check" aria-hidden="true"></i>',
                    className: 'notyf-custom-success',
                },
                {
                    type: 'error',
                    background: '#be123c',
                    duration: 10000,
                    icon: '<i class="fa-solid fa-circle-xmark" aria-hidden="true"></i>',
                    className: 'notyf-custom-error',
                },
            ],
            dismissible: true,
        });
        this.labelDismissButtons();
        this.displayFlashes();
    }

    // Le bouton de fermeture de Notyf n'a pas de nom: un nom lui est donne pour les lecteurs d'ecran.
    labelDismissButtons() {
        const container = document.querySelector('.notyf');
        if (!container) {
            return;
        }
        const label = () => container.querySelectorAll('.notyf__dismiss-btn:not([aria-label])').forEach((button) => {
            button.setAttribute('aria-label', 'Fermer le message');
            button.setAttribute('type', 'button');
        });
        new MutationObserver(label).observe(container, { childList: true, subtree: true });
    }
    displayFlashes() {
        if (!this.hasFlashes()) return;
        for (const [type, messages] of Object.entries(this.flashesValue)) {
            if (Array.isArray(messages)) {
                messages.forEach((message) => {
                    if (["info", "warning", "success", "error"].includes(type)) {
                        this.notyf.open({ type, message: escapeHtml(message) });
                    } else {
                        console.warn(`Type de notification inconnu : ${type}`);
                    }
                });
            }
        }
    }

    hasFlashes() {
        return this.flashesValue && Object.values(this.flashesValue).some((messages) => Array.isArray(messages) && messages.length > 0);
    }
}
