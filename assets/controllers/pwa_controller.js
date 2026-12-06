import { Controller } from '@hotwired/stimulus';
// La file hors ligne (idb) n'est chargee que lorsqu'elle sert: elle n'alourdit pas chaque page.
const offlineQueue = () => import('../lib/offline');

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
// Compte dont les donnees sont gardees dans cet appareil (pages de la liste, gestes en attente).
const ACCOUNT_KEY = 'pwa-account';

export default class extends Controller {
    static values = { workerUrl: String, courses: Boolean, account: String };

    connect() {
        this.prompt = null;
        this.otherAccount();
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
        // Ecoute apres les autres: la demande de confirmation annule le premier envoi du formulaire, et seul
        // l'envoi confirme arrive ici sans etre annule.
        this.onPurge = (event) => this.purgeThenSubmit(event);
        document.addEventListener('submit', this.onPurge);
        this.onPrompt = (event) => {
            event.preventDefault();
            this.prompt = event;
            this.installable(true);
        };
        window.addEventListener('beforeinstallprompt', this.onPrompt);
        this.onInstalled = () => { this.prompt = null; this.installable(false); };
        window.addEventListener('appinstalled', this.onInstalled);
        this.onInstall = () => this.install();
        window.addEventListener('pwa-install', this.onInstall);
        this.onLater = () => this.later();
        window.addEventListener('pwa-later', this.onLater);
    }

    disconnect() {
        document.removeEventListener('click', this.onLogout, true);
        document.removeEventListener('submit', this.onLogout, true);
        document.removeEventListener('submit', this.onPurge);
        window.removeEventListener('beforeinstallprompt', this.onPrompt);
        window.removeEventListener('appinstalled', this.onInstalled);
        window.removeEventListener('pwa-install', this.onInstall);
        window.removeEventListener('pwa-later', this.onLater);
    }

    // Un autre compte s'est connecte sur cet appareil sans que le precedent soit passe par « Deconnexion »
    // (session expiree, puis autre connexion): rien du compte precedent ne doit rester, ni la page gardee de
    // sa liste, ni ses gestes en attente.
    async otherAccount() {
        if (!this.accountValue) return;
        let previous = null;
        try {
            previous = window.localStorage.getItem(ACCOUNT_KEY);
            window.localStorage.setItem(ACCOUNT_KEY, this.accountValue);
        } catch (error) {
            return;
        }
        if (previous === null || previous === this.accountValue) return;
        try { window.localStorage.removeItem('courses-shop'); } catch (error) { /* rien */ }
        try { await (await offlineQueue()).clear(); } catch (error) { /* rien */ }
        try {
            // Les fichiers compiles ne sont a personne: seules les pages et le fichier partage sont retires.
            if (window.caches) await Promise.all((await caches.keys()).filter((name) => !name.startsWith('courses-statique-')).map((name) => caches.delete(name)));
        } catch (error) { /* rien */ }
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
        try { waiting = await (await offlineQueue()).count(); } catch (error) { /* file illisible: rien a perdre de connu */ }
        if (waiting > 0 && !window.confirm(waiting + (waiting > 1 ? ' gestes faits' : ' geste fait') + ' sans réseau n\'' + (waiting > 1 ? 'ont' : 'a') + ' pas encore été envoyé' + (waiting > 1 ? 's' : '') + '. Se déconnecter maintenant les perdra. Se déconnecter quand même ?')) {
            return;
        }
        this.leaving = true;
        await this.empty();
        if (found.element.tagName === 'FORM') found.element.submit();
        else window.location.href = found.url.href;
    }

    // Suppression du compte (formulaire marque data-pwa-purge): comme a la deconnexion, ni les pages gardees
    // ni les gestes en attente de ce compte ne restent dans l'appareil.
    async purgeThenSubmit(event) {
        const form = event.target;
        if (!form || !form.matches || !form.matches('form[data-pwa-purge]') || event.defaultPrevented || this.leaving) return;
        event.preventDefault();
        this.leaving = true;
        try { window.localStorage.removeItem('courses-shop'); } catch (error) { /* rien */ }
        await this.empty();
        form.submit();
    }

    async empty() {
        try { await (await offlineQueue()).clear(); } catch (error) { /* rien */ }
        try {
            const registration = await navigator.serviceWorker?.getRegistration();
            registration?.active?.postMessage({ type: 'purge' });
            // Le message part, mais la page change tout de suite: on vide aussi d'ici, ce qui ne depend de personne.
            if (window.caches) await Promise.all((await caches.keys()).map((name) => caches.delete(name)));
        } catch (error) { /* rien */ }
    }

    // --- Installation ---
    // Pas de bandeau: quand le navigateur propose l'installation (pages Courses), une pastille apparait dans « A voir »
    // de Mes courses (masquable 30 jours); les elements marques data-pwa-install-entry s'affichent aussi.

    installable(on) {
        if (!this.coursesValue) return;
        let recentlyHidden = false;
        try {
            recentlyHidden = Date.now() - Number(window.localStorage.getItem(DISMISS_KEY) || 0) < DISMISS_DAYS * 86400000;
        } catch (error) { /* stockage indisponible */ }
        const chip = on && !recentlyHidden;
        document.documentElement.dataset.pwaChip = chip ? '1' : '0';
        window.dispatchEvent(new CustomEvent('pwa-chip', { detail: { show: chip } }));
        document.querySelectorAll('[data-pwa-install-entry]').forEach((entry) => {
            entry.classList.toggle('hidden', !on);
            entry.classList.toggle('flex', on);
        });
    }

    async install() {
        if (!this.prompt) return;
        const prompt = this.prompt;
        this.prompt = null;
        prompt.prompt();
        const choice = await prompt.userChoice.catch(() => null);
        // Refusee: le navigateur la reproposera plus tard (nouvel evenement beforeinstallprompt).
        this.installable(false);
        if (choice && choice.outcome === 'accepted') document.documentElement.dataset.pwaChip = '0';
    }

    later() {
        try { window.localStorage.setItem(DISMISS_KEY, String(Date.now())); } catch (error) { /* rien */ }
        document.documentElement.dataset.pwaChip = '0';
        window.dispatchEvent(new CustomEvent('pwa-chip', { detail: { show: false } }));
    }
}
