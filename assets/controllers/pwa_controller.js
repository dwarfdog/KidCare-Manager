import { Controller } from '@hotwired/stimulus';
import { ask, empty as emptyDevice, forgetChoices, PENDING_KEY } from '../lib/device';
import { forgetLost, lostNote, settleAccount } from '../lib/account';
import { tell } from '../lib/confirm';
import { activeWithin } from '../lib/network';
import { showSessionExpired } from '../lib/session';
// La file hors ligne (idb) n'est chargee que lorsqu'elle sert: elle n'alourdit pas chaque page.
const offlineQueue = () => import('../lib/offline');

// Application installable et utilisable sans reseau (template _pwa_body.html.twig, inclus par toutes les pages d'un
// utilisateur connecte): enregistre le service worker (public/sw.js), lui demande de garder l'application en
// arriere-plan (liste d'adresses de /offline/manifest), propose l'installation sur l'ecran d'accueil, et vide
// l'appareil a la deconnexion.
//
// Le service worker et l'installation demandent un contexte sur: https, ou http://localhost et http://127.0.0.1. Une
// adresse du reseau local en http (http://192.168...) ne l'est pas: le navigateur refuse alors, sans que ce code puisse
// le contourner. html[data-pwa] porte l'etat: « ready », « insecure » (adresse non sure), « unsupported » (navigateur
// sans service worker).
const DISMISS_KEY = 'pwa-install-later';
const DISMISS_DAYS = 30;
// Le service worker decide s'il est temps de relire (au plus toutes les 30 minutes): la question ne coute rien.
const WARM_EVERY = 5 * 60000;
// Lecture coupee alors que le serveur repond aux pages (incident d'un instant): reprise apres ce delai.
const WARM_AGAIN = 30000;
// La lecture de fond ne prolonge pas la session: sans action de l'utilisateur depuis ce delai (ou ecran masque), elle
// attend la reprise de l'activite. Une session sans activite expire donc normalement.
const WARM_IF_ACTIVE = 30 * 60000;
// Application fermee: la liste est relue aussi, la ou le navigateur le propose (Periodic
// Background Sync). Meme etiquette que dans public/sw.js. Chrome ne descend pas sous 12 heures et choisit le moment.
const PERIODIC_TAG = 'maisonnee-actualisation';
const PERIODIC_EVERY = 12 * 3600000;

export default class extends Controller {
    static values = { workerUrl: String, courses: Boolean, account: String, listUrl: String };

    connect() {
        this.prompt = null;
        this.accountChecked = this.otherAccount();
        const root = document.documentElement;
        if (!window.isSecureContext) {
            root.dataset.pwa = 'insecure';
        } else if (!('serviceWorker' in navigator)) {
            root.dataset.pwa = 'unsupported';
        } else {
            this.register();
        }
        this.onLost = () => this.showLost();
        window.addEventListener('appareil:efface', this.onLost);
        this.accountChecked.then(this.onLost);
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
        this.onInstalled = () => { this.prompt = null; this.installable(false); this.schedulePeriodic(); };
        window.addEventListener('appinstalled', this.onInstalled);
        this.onInstall = () => this.install();
        window.addEventListener('pwa-install', this.onInstall);
        this.onLater = () => this.later();
        window.addEventListener('pwa-later', this.onLater);
        // Lecture de fond: au retour du reseau, au retour au premier plan, a la demande (« Synchroniser maintenant »),
        // et apres un envoi reussi.
        this.wasOnline = null;
        this.onNetwork = (event) => {
            const online = Boolean(event.detail && event.detail.online && event.detail.session);
            if (online && this.wasOnline === false && this.attended()) this.warm(false);
            this.wasOnline = online;
        };
        window.addEventListener('reseau:etat', this.onNetwork);
        this.onWarm = (event) => this.warm(Boolean(event.detail && event.detail.force));
        window.addEventListener('pwa:rechauffer', this.onWarm);
        this.onSent = () => { if (this.listUrlValue) ask('garder', { urls: [this.listUrlValue] }); };
        window.addEventListener('reseau:envoye', this.onSent);
        this.warmTimer = window.setInterval(() => { if (this.attended()) this.warm(false); }, WARM_EVERY);
        // Retour au premier plan: une lecture interrompue par la mise en veille reprend sans attendre ce delai.
        this.onVisible = () => { if (this.attended()) this.warm(false); };
        document.addEventListener('visibilitychange', this.onVisible);
    }

    disconnect() {
        window.removeEventListener('appareil:efface', this.onLost);
        document.removeEventListener('click', this.onLogout, true);
        document.removeEventListener('submit', this.onLogout, true);
        document.removeEventListener('submit', this.onPurge);
        window.removeEventListener('beforeinstallprompt', this.onPrompt);
        window.removeEventListener('appinstalled', this.onInstalled);
        window.removeEventListener('pwa-install', this.onInstall);
        window.removeEventListener('pwa-later', this.onLater);
        window.removeEventListener('reseau:etat', this.onNetwork);
        window.removeEventListener('pwa:rechauffer', this.onWarm);
        window.removeEventListener('reseau:envoye', this.onSent);
        document.removeEventListener('visibilitychange', this.onVisible);
        window.clearInterval(this.warmTimer);
        window.clearTimeout(this.warmAgain);
    }

    // Un autre compte s'est connecte sur cet appareil sans que le precedent soit passe par « Déconnexion » (session
    // expiree, puis autre connexion): rien du compte precedent ne doit rester, ni la page gardee de sa liste, ni ses
    // gestes en attente. Le vidage lui-meme est dans assets/lib/account.js (l'envoi des actions l'attend): la file
    // d'abord, sans dependre du service worker; l'inscription de la relecture ensuite.
    async otherAccount() {
        if (!this.accountValue) return;
        const { changed } = await settleAccount();
        if (changed) await this.stopPeriodic();
    }

    // Ce qui a ete efface d'un compte precedent (assets/lib/account.js, noteLost): dit jusqu'a ce que ce soit lu.
    async showLost() {
        const text = lostNote();
        if (!text || this.telling) return;
        this.telling = true;
        try {
            if (await tell('Des éléments non enregistrés ont été effacés', 'Cet appareil gardait, pour le compte connecté avant celui-ci, ce que le serveur n\'avait pas : ' + text + '. Au changement de compte, tout a été effacé de l\'appareil : ces éléments ne seront pas enregistrés.')) forgetLost();
        } finally {
            this.telling = false;
        }
    }

    async register() {
        // Indique si la page est deja passee par le service worker. Sinon, c'est la premiere visite sur cet appareil.
        const controlled = Boolean(navigator.serviceWorker.controller);
        try {
            await navigator.serviceWorker.register(this.workerUrlValue, { scope: '/' });
            document.documentElement.dataset.pwa = 'ready';
            await navigator.serviceWorker.ready;
        } catch (error) {
            document.documentElement.dataset.pwa = 'unsupported';
            return;
        }
        // Une page demandee avant que le service worker soit en service, et arrivee apres, lui echappe (« claim » ne
        // prend que les pages deja la): elle resterait sans lui jusqu'a la suivante. Il lui est demande de la prendre
        // en charge.
        if (!navigator.serviceWorker.controller) await ask('prendre', {}, 5000);
        // Premiere visite: les fichiers deja arrives ne sont pas passes par le service worker, ils lui sont transmis
        // avec la page.
        if (!controlled) {
            const urls = performance.getEntriesByType('resource').map((entry) => entry.name).filter((name) => name.includes('/build/'));
            urls.push(window.location.href);
            await ask('garder', { urls }, 30000);
        }
        this.settle();
        this.warm(false);
        this.schedulePeriodic();
    }

    // Inscrit la relecture application fermee. Sans le support ou sans la permission (accordee par Chrome a
    // l'application installee), rien: les pages sont relues quand l'application est ouverte.
    async schedulePeriodic() {
        try {
            // Apres le retrait eventuel de l'inscription du compte precedent.
            await this.accountChecked;
            const registration = await navigator.serviceWorker.ready;
            if (!('periodicSync' in registration)) return;
            const permission = await navigator.permissions.query({ name: 'periodic-background-sync' });
            if (permission.state !== 'granted' || this.leaving) return;
            if (!(await registration.periodicSync.getTags()).includes(PERIODIC_TAG)) {
                await registration.periodicSync.register(PERIODIC_TAG, { minInterval: PERIODIC_EVERY });
            }
        } catch (error) { /* Non propose par ce navigateur. */ }
    }

    // Deconnexion ou autre compte: plus de relecture application fermee (la page suivante la reinscrit).
    async stopPeriodic() {
        try {
            const registration = await navigator.serviceWorker.getRegistration();
            if (registration && registration.periodicSync) await registration.periodicSync.unregister(PERIODIC_TAG);
        } catch (error) { /* Rien d'inscrit. */ }
    }

    // Ce que l'appareil garde ne doit pas etre efface par le navigateur quand la place manque (gestes en attente
    // compris).
    async settle() {
        try {
            if (navigator.storage && navigator.storage.persist && !(await navigator.storage.persisted())) await navigator.storage.persist();
        } catch (error) { /* Le navigateur decide seul. */ }
    }

    // Application en cours d'utilisation: ecran visible et action recente (ou page ouverte recemment).
    attended() {
        return document.visibilityState === 'visible' && activeWithin(WARM_IF_ACTIVE);
    }

    // Lecture de fond des pages a garder (public/sw.js): par tranches, une seule page de l'application a la fois.
    // « force »: sans attendre le delai entre deux lectures (« Synchroniser maintenant »).
    async warm(force) {
        if (document.documentElement.dataset.pwa !== 'ready') return;
        if (!force && document.documentElement.dataset.reseau === 'hors-ligne') return;
        if (this.warming) {
            // Une tranche attend peut-etre la reponse d'un service worker que le navigateur a arrete (application en
            // arriere-plan, ecran eteint): quand il dit ne rien lire, cette attente est abandonnee et la lecture
            // reprend.
            if (this.probing) return;
            this.probing = true;
            let state = null;
            try { state = await ask('etat', {}, 5000); } finally { this.probing = false; }
            if (this.warming) {
                if (!state || state.running !== false) return;
                if (this.giveUp) this.giveUp();
                await this.warmed;
            }
            if (this.warming) return;
        }
        this.warming = true;
        window.clearTimeout(this.warmAgain);
        this.warmed = this.read(force).catch(() => null).finally(() => { this.warming = false; });
        await this.warmed;
    }

    async read(force) {
        const abandoned = {};
        const abandon = new Promise((resolve) => { this.giveUp = () => resolve(abandoned); });
        const run = async () => {
            let result = null;
            for (let turn = 0; turn < 60; turn += 1) {
                result = await Promise.race([ask('rechauffer', { force: force && turn === 0 }, 120000), abandon]);
                if (result === abandoned) return null;
                window.dispatchEvent(new CustomEvent('pwa:rechauffe', { detail: result }));
                if (!result || !result.more) break;
            }
            // Sans reseau, rien n'est retente ici: son retour relance la lecture (onNetwork).
            if (result && result.error === 'reseau') this.warmAgain = window.setTimeout(() => { if (this.attended()) this.warm(false); }, WARM_AGAIN);
            return result;
        };
        // La prochaine page reprendra une lecture que celle-ci n'a pas pu mener.
        if (navigator.locks && navigator.locks.request) await navigator.locks.request('maisonnee-rechauffage', { ifAvailable: !force }, (lock) => (lock ? run() : null));
        else await run();
    }

    // Deconnexion: l'appareil est vide, apres un avertissement si des gestes ne sont pas encore envoyes.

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
        const lost = await this.atStake();
        if (lost && !window.confirm('Cet appareil garde ce que le serveur n\'a pas : ' + lost + '. Se déconnecter maintenant l\'effacera de l\'appareil, sans l\'enregistrer. Se déconnecter quand même ?')) {
            return;
        }
        this.leaving = true;
        await this.empty();
        if (found.element.tagName === 'FORM') found.element.submit();
        else window.location.href = found.url.href;
    }

    // Ce que l'appareil est seul a avoir (actions, photos de ticket et d'etiquette, refusees comprises), en une phrase;
    // vide sinon.
    async atStake() {
        try {
            return await (await offlineQueue()).atStake();
        } catch (error) {
            // File illisible: le compteur tenu hors d'elle dit s'il y a quelque chose.
            let known = 0;
            try { known = Number(window.localStorage.getItem(PENDING_KEY)) || 0; } catch (unreadable) { /* Rien de connu. */ }
            return known > 0 ? known + (known > 1 ? ' actions ou photos pas encore envoyées' : ' action ou photo pas encore envoyée') : '';
        }
    }

    // Suppression du compte (formulaire marque data-pwa-purge): comme a la deconnexion, rien de ce compte ne reste dans
    // l'appareil, mais seulement une fois la suppression confirmee par le serveur. Mot de passe refuse, session expiree
    // ou serveur sans reponse: rien n'est efface, et la raison est dite dans le formulaire.
    async purgeThenSubmit(event) {
        const form = event.target;
        if (!form || !form.matches || !form.matches('form[data-pwa-purge]') || event.defaultPrevented || this.leaving) return;
        event.preventDefault();
        if (this.deleting) return;
        this.deleting = true;
        const button = form.querySelector('button:not([type="button"])');
        try {
            this.purgeSay(form, '');
            const lost = await this.atStake();
            if (lost && !window.confirm('Cet appareil garde ce que le serveur n\'a pas : ' + lost + '. Une fois le compte supprimé, ce sera effacé de l\'appareil aussi. Supprimer le compte quand même ?')) return;
            const body = new FormData(form);
            if (button) button.disabled = true;
            const response = await fetch(form.action, { method: 'POST', body, headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }, cache: 'no-store' });
            const answer = await response.json().catch(() => null);
            if (response.status === 401) {
                showSessionExpired(false);
                this.purgeSay(form, 'Votre session a expiré : le compte n\'a pas été supprimé par cette demande, et rien n\'a été effacé de cet appareil.');
            } else if (answer && answer.deleted === true) {
                this.leaving = true;
                await this.empty();
                window.location.href = answer.redirect || '/';
            } else if (answer && answer.message) {
                this.purgeSay(form, answer.message + ' Le compte n\'a pas été supprimé, et rien n\'a été effacé de cet appareil.');
            } else throw new Error('reponse inconnue');
        } catch (error) {
            this.purgeSay(form, 'Le serveur n\'a pas confirmé la suppression : rien n\'a été effacé de cet appareil. Rechargez la page pour savoir si le compte existe encore.');
        } finally {
            this.deleting = false;
            if (button && !this.leaving) button.disabled = false;
            // La confirmation est redemandee a l'essai suivant (assets/controllers/confirm_controller.js).
            const confirmation = this.application.getControllerForElementAndIdentifier(form, 'confirm');
            if (confirmation) confirmation.confirmed = false;
        }
    }

    purgeSay(form, text) {
        const zone = form.querySelector('[data-pwa-purge-message]');
        if (!zone) return;
        zone.textContent = text;
        zone.classList.toggle('hidden', text === '');
    }

    async empty() {
        await this.stopPeriodic();
        try { await (await offlineQueue()).clear(); } catch (error) { /* Rien. */ }
        forgetChoices();
        forgetLost();
        await emptyDevice(true);
    }

    // Installation, sans bandeau: quand le navigateur propose l'installation (pages Courses), une pastille apparait
    // dans « À voir » de Mes courses (masquable 30 jours); les elements marques data-pwa-install-entry s'affichent
    // aussi.

    installable(on) {
        if (!this.coursesValue) return;
        let recentlyHidden = false;
        try {
            recentlyHidden = Date.now() - Number(window.localStorage.getItem(DISMISS_KEY) || 0) < DISMISS_DAYS * 86400000;
        } catch (error) { /* Stockage indisponible. */ }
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
        try { window.localStorage.setItem(DISMISS_KEY, String(Date.now())); } catch (error) { /* Rien. */ }
        document.documentElement.dataset.pwaChip = '0';
        window.dispatchEvent(new CustomEvent('pwa-chip', { detail: { show: false } }));
    }
}
