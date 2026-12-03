import { Controller } from '@hotwired/stimulus';

// Infobulles Tippy sur tous les elements [data-tippy-content] de la portee du controleur (le <body>).
// Par delegation: l'infobulle est creee au premier survol, ou a la premiere prise de focus au clavier.
// Les elements ajoutes apres le chargement de la page en ont donc une aussi (fiche d'un produit ouverte
// dans une fenetre, listes rendues par Alpine), ce que l'initialisation « une fois pour toutes » manquait.
export default class extends Controller {
    async connect() {
        this.connected = true;
        const [{ delegate }] = await Promise.all([
            import('tippy.js'),
            import('tippy.js/dist/tippy.css'),
            import('tippy.js/animations/shift-away.css'),
        ]);
        if (!this.connected) return;

        this.instance = delegate(this.element, {
            target: '[data-tippy-content]',
            animation: 'shift-away',
            theme: 'light-border',
            delay: [120, 0],
            allowHTML: false,
            // Le texte est relu a chaque affichage: il peut avoir change depuis la creation de l'infobulle.
            onShow(instance) {
                const content = instance.reference.getAttribute('data-tippy-content') || '';
                if (content === '') return false;
                instance.setContent(content);
                return undefined;
            },
        });
    }

    disconnect() {
        this.connected = false;
        if (this.instance) {
            this.instance.destroy();
            this.instance = null;
        }
    }
}
