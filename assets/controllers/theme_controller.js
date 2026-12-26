import { Controller } from '@hotwired/stimulus';

/*
 * Choix du theme de l'application: "system" (celui de l'appareil, par defaut), "light" ou "dark".
 * Le choix est garde dans le navigateur. Un script en tete de page applique le theme avant
 * l'affichage (pas d'eclair blanc); ce controleur gere le bouton et previent les graphiques.
 * Plusieurs boutons peuvent coexister (barre du haut, menu du telephone): ils restent synchronises.
 */
const KEY = 'app-theme';
const LEGACY_KEY = 'bank-theme'; // Cle de stockage du theme des pages Bank, lue a defaut de la cle courante.
const ORDER = ['system', 'light', 'dark'];
const LABELS = { system: 'Thème : celui de l\'appareil', light: 'Thème : clair', dark: 'Thème : sombre' };
const ICONS = { system: 'fa-circle-half-stroke', light: 'fa-sun', dark: 'fa-moon' };
let fallback = null;

export default class extends Controller {
    static targets = ['icon', 'label'];

    connect() {
        this.media = window.matchMedia('(prefers-color-scheme: dark)');
        this.refresh = () => this.apply();
        this.media.addEventListener('change', this.refresh);
        window.addEventListener('theme:preference', this.refresh);
        this.apply();
    }

    disconnect() {
        this.media.removeEventListener('change', this.refresh);
        window.removeEventListener('theme:preference', this.refresh);
    }

    cycle() {
        const next = ORDER[(ORDER.indexOf(this.preference()) + 1) % ORDER.length];
        try {
            window.localStorage.setItem(KEY, next);
        } catch (error) {
            // Stockage indisponible (navigation privee stricte): le choix vaut pour la page seulement.
            fallback = next;
        }
        window.dispatchEvent(new CustomEvent('theme:preference'));
    }

    preference() {
        let stored = fallback;
        try {
            stored = stored || window.localStorage.getItem(KEY) || window.localStorage.getItem(LEGACY_KEY);
        } catch (error) {
            stored = stored || null;
        }
        return ORDER.includes(stored) ? stored : 'system';
    }

    apply() {
        const preference = this.preference();
        const dark = preference === 'dark' || (preference === 'system' && this.media.matches);
        const root = document.documentElement;
        const changed = (root.dataset.theme === 'dark') !== dark;
        if (dark) {
            root.dataset.theme = 'dark';
        } else {
            delete root.dataset.theme;
        }
        this.element.setAttribute('aria-label', LABELS[preference] + '. Cliquer pour changer.');
        this.element.setAttribute('title', LABELS[preference]);
        if (this.hasIconTarget) {
            this.iconTarget.classList.remove(...Object.values(ICONS));
            this.iconTarget.classList.add(ICONS[preference]);
        }
        if (this.hasLabelTarget) {
            this.labelTarget.textContent = LABELS[preference];
        }
        if (changed) {
            window.dispatchEvent(new CustomEvent('theme:change', { detail: { dark } }));
        }
    }
}
