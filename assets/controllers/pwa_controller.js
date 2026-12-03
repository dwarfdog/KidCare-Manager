import { Controller } from '@hotwired/stimulus';
import { count, clear } from '../lib/offline';

// Application installable et utilisable sans reseau (template _pwa_body.html.twig, inclus par toutes les pages
// d'un utilisateur connecte): enregistre le service worker (public/sw.js), propose l'installation sur l'ecran
// d'accueil, et vide l'appareil a la deconnexion.
//
// Le service worker et l'installation demandent un contexte sur: https, ou http://localhost et http://127.0.0.1.
// Une adresse du reseau local en http (http://192.168...) ne l'est pas: le navigateur refuse alors, sans que ce
// code puisse le contourner. html[data-pwa] dit ce qu'il en est: « ready », « insecure » (adresse non sure),
// « unsupported » (navigateur sans service worker).
const DISMISS_KEY = 'pwa-install-later';
const DISMISS_DAYS = 30;

export default class extends Controller {
    static values = { workerUrl: String, courses: Boolean };

    connect() {
        this.prompt = null;
        const root = document.documentElement;
        if (!window.isSecureContext) {
            root.dataset.pwa = 'insecure';
        } else if (!('serviceWorker' in navigator)) {
            root.dataset.pwa = 'unsupported';
        } else {
            this.register();
        }
        this.onLogout = (event) => this.logout(event);
        document.addEventListener('click', this.onLogout, true);
        document.addEventListener('submit', this.onLogout, true);
        this.onPrompt = (event) => {
            event.preventDefault();
            this.prompt = event;
            this.offerInstall();
        };
        window.addEventListener('beforeinstallprompt', this.onPrompt);
        window.addEventListener('appinstalled', () => this.dismissBanner());
    }

    disconnect() {
        document.removeEventListener('click', this.onLogout, true);
        document.removeEventListener('submit', this.onLogout, true);
        window.removeEventListener('beforeinstallprompt', this.onPrompt);
    }

    async register() {
        try {
            const registration = await navigator.serviceWorker.register(this.workerUrlValue, { scope: '/' });
            document.documentElement.dataset.pwa = 'ready';
            await navigator.serviceWorker.ready;
            // Premiere visite: les fichiers deja arrives ne sont pas passes par le service worker, on les lui confie.
            if (this.coursesValue) this.precache(registration);
        } catch (error) {
            document.documentElement.dataset.pwa = 'unsupported';
        }
    }

    precache(registration) {
        const worker = registration.active || navigator.serviceWorker.controller;
        if (!worker) return;
        const urls = performance.getEntriesByType('resource').map((entry) => entry.name).filter((name) => name.includes('/build/'));
        urls.push(window.location.href);
        worker.postMessage({ type: 'precache', urls });
    }

    // --- Deconnexion: l'appareil est vide, sans perdre en silence des gestes pas encore envoyes ---

    isLogout(target) {
        const element = target.closest ? target.closest('a[href], form[action]') : null;
        if (!element) return null;
        const url = new URL(element.getAttribute('href') || element.getAttribute('action'), window.location.href);
        return url.origin === window.location.origin && /\/logout\/?$/.test(url.pathname) ? { element, url } : null;
    }

    async logout(event) {
        const found = this.isLogout(event.target);
        if (!found || event.defaultPrevented || this.leaving) return;
        event.preventDefault();
        event.stopPropagation();
        let waiting = 0;
        try { waiting = await count(); } catch (error) { /* file illisible: rien a perdre de connu */ }
        if (waiting > 0 && !window.confirm(waiting + (waiting > 1 ? ' gestes faits' : ' geste fait') + ' sans réseau n\'' + (waiting > 1 ? 'ont' : 'a') + ' pas encore été envoyé' + (waiting > 1 ? 's' : '') + '. Se déconnecter maintenant les perdra. Se déconnecter quand même ?')) {
            return;
        }
        this.leaving = true;
        try { await clear(); } catch (error) { /* rien */ }
        try {
            const registration = await navigator.serviceWorker?.getRegistration();
            registration?.active?.postMessage({ type: 'purge' });
            // Le message part, mais la page change tout de suite: on vide aussi d'ici, ce qui ne depend de personne.
            if (window.caches) await Promise.all((await caches.keys()).map((name) => caches.delete(name)));
        } catch (error) { /* rien */ }
        if (found.element.tagName === 'FORM') found.element.submit();
        else window.location.href = found.url.href;
    }

    // --- Installation ---

    offerInstall() {
        if (!this.coursesValue || document.getElementById('pwa-install')) return;
        try {
            const later = Number(window.localStorage.getItem(DISMISS_KEY) || 0);
            if (Date.now() - later < DISMISS_DAYS * 86400000) return;
        } catch (error) { /* stockage indisponible */ }
        const banner = document.createElement('div');
        banner.id = 'pwa-install';
        banner.setAttribute('role', 'region');
        banner.setAttribute('aria-label', 'Installer l\'application');
        // En haut: en bas, la barre de developpement de Symfony le recouvrirait.
        banner.className = 'fixed inset-x-0 top-0 z-[60] flex flex-wrap items-center justify-center gap-3 border-b border-teal-300 bg-teal-50 px-4 py-3 text-sm text-teal-900 shadow-lg';
        const text = document.createElement('span');
        text.textContent = 'Installez Courses sur l\'écran d\'accueil : la liste s\'ouvre aussi sans réseau.';
        const install = document.createElement('button');
        install.type = 'button';
        install.className = 'min-h-[2.5rem] rounded-md bg-teal-700 px-4 py-2 font-semibold text-white hover:bg-teal-800';
        install.textContent = 'Installer';
        install.addEventListener('click', async () => {
            this.dismissBanner();
            if (!this.prompt) return;
            this.prompt.prompt();
            await this.prompt.userChoice.catch(() => null);
            this.prompt = null;
        });
        const later = document.createElement('button');
        later.type = 'button';
        later.className = 'min-h-[2.5rem] rounded-md border border-teal-300 px-3 py-2 hover:bg-teal-100';
        later.textContent = 'Plus tard';
        later.addEventListener('click', () => {
            try { window.localStorage.setItem(DISMISS_KEY, String(Date.now())); } catch (error) { /* rien */ }
            this.dismissBanner();
        });
        banner.append(text, install, later);
        document.body.append(banner);
    }

    dismissBanner() {
        document.getElementById('pwa-install')?.remove();
    }
}
