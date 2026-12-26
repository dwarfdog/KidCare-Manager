import { Controller } from '@hotwired/stimulus';

// Fleche « Retour » en haut a gauche, sur telephone (templates/_shell/_topbar.html.twig).
// Elle ramene a l'ecran precedent quand il y en a un dans l'application; sinon a l'ecran parent (le lien de retour de
// l'en-tete de page, marque data-page-back par templates/components/_page_header.html.twig); sinon a l'accueil de
// l'espace en cours (l'adresse du lien lui-meme), puis a l'Accueil. Sans reseau, la page d'arrivee vient de sa copie.
// Sur l'Accueil sans ecran precedent, il n'y a nulle part ou revenir: la fleche s'efface.
const ENTRY = /^\/(login|2fa|register)/;

export default class extends Controller {
    static values = { home: String };

    connect() {
        this.onShow = () => this.refresh();
        window.addEventListener('pageshow', this.onShow);
        this.refresh();
    }

    disconnect() {
        window.removeEventListener('pageshow', this.onShow);
    }

    // Un ecran precedent dans l'application (meme site), qui n'est pas l'ecran de connexion.
    previous() {
        const navigation = window.navigation;
        if (navigation && navigation.currentEntry && typeof navigation.entries === 'function') {
            const before = navigation.entries()[navigation.currentEntry.index - 1];
            if (!before || !before.url) return false;
            try {
                return !ENTRY.test(new URL(before.url).pathname);
            } catch (error) {
                return false;
            }
        }
        // Navigateur sans l'API de navigation: verifie que la page precedente appartient a l'application.
        try {
            const from = document.referrer ? new URL(document.referrer) : null;
            return window.history.length > 1 && from !== null && from.origin === window.location.origin && !ENTRY.test(from.pathname);
        } catch (error) {
            return false;
        }
    }

    // Ecran parent, puis accueil de l'espace, puis Accueil; null quand la page affichee est deja celle-la.
    fallback() {
        const here = window.location.pathname.replace(/\/+$/, '') || '/';
        const candidates = [];
        const parent = document.querySelector('a[data-page-back][href]');
        if (parent) candidates.push(parent.getAttribute('href'));
        candidates.push(this.element.getAttribute('href'), this.homeValue || '/');
        for (const candidate of candidates) {
            if (!candidate) continue;
            try {
                const url = new URL(candidate, window.location.href);
                if (url.origin === window.location.origin && (url.pathname.replace(/\/+$/, '') || '/') !== here) return url.href;
            } catch (error) { /* Adresse illisible. */ }
        }
        return null;
    }

    refresh() {
        const somewhere = this.previous() || this.fallback() !== null;
        this.element.classList.toggle('invisible', !somewhere);
        this.element.setAttribute('aria-hidden', somewhere ? 'false' : 'true');
        this.element.tabIndex = somewhere ? 0 : -1;
    }

    go(event) {
        event.preventDefault();
        if (this.previous()) {
            window.history.back();
            return;
        }
        const target = this.fallback();
        if (target) window.location.href = target;
    }
}
