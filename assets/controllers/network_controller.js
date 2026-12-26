import { Controller } from '@hotwired/stimulus';
import { start, current, check, isOffline, registerOutbox, allOutboxes } from '../lib/network';
import { coursesOutbox } from '../lib/courses_sync';
import { ask, when } from '../lib/device';
import { count as figure, inventory, knownInventory, listen, percent } from '../lib/device_sync';

// Le bandeau d'etat du reseau, sur toutes les pages d'un utilisateur connecte (templates/_shell/_topbar.html.twig):
// hors ligne, de retour en ligne et envoi en cours, actions en attente, session expiree, page affichee depuis sa copie,
// et, quand rien d'autre n'est a dire, le rappel de la synchronisation de l'appareil tant qu'il ne garde pas tout
// (hors ligne, le bandeau « Hors ligne » le dit aussi).
// Il met en route l'etat du reseau (assets/lib/network.js), envoie au retour du reseau les actions faites sans lui
// (files inscrites par registerOutbox), et empeche qu'un formulaire ou un bouton echoue sans message hors ligne.
//
// Lecture seule hors ligne: un formulaire envoye sans reseau est retenu et la page le dit. Un formulaire (ou un de ses
// parents) marque data-offline="queue" passe quand meme: son ecran sait garder l'action pour plus tard.
const TONES = {
    warn: ['border-amber-200', 'bg-amber-100', 'text-amber-900'],
    info: ['border-sky-200', 'bg-sky-100', 'text-sky-900'],
    bad: ['border-rose-200', 'bg-rose-50', 'text-rose-900'],
    good: ['border-emerald-200', 'bg-emerald-50', 'text-emerald-900'],
};
const ALL_TONES = Object.values(TONES).flat();
const plural = (count, one, many) => count + ' ' + (count > 1 ? many : one);
// Rappel de la synchronisation: sans message du service worker pendant ce delai, son etat est redemande; duree du
// message de fin.
const SYNC_SILENCE = 15000;
const SYNC_DONE = 8000;
// Une fois que l'appareil a tout garde: pendant une lecture, l'inventaire est redemande au plus a ce rythme.
const SYNC_RECOUNT = 5000;

export default class extends Controller {
    static targets = ['icon', 'text', 'action', 'link'];
    static values = { pingUrl: String, tokenUrl: String, listUrl: String, readOnly: Boolean, space: String };

    connect() {
        this.pending = 0;
        this.sending = false;
        this.notice = null;
        this.noticeTimer = null;
        this.act = null;
        this.wasOnline = null;
        this.passing = false;

        this.onState = () => this.changed();
        this.onPending = () => this.recount();
        // (La page de la liste dit elle-meme ce qu'elle garde pour plus tard et ce qui demande le reseau.)
        this.onRefusal = () => { if (!window.courseShopSync) this.refused(null); };
        this.onSubmit = (event) => this.guard(event);
        this.onSending = (event) => { this.sending = Boolean(event.detail && event.detail.sending); this.render(); };
        window.addEventListener('reseau:etat', this.onState);
        window.addEventListener('reseau:attente', this.onPending);
        window.addEventListener('reseau:refus', this.onRefusal);
        window.addEventListener('reseau:envoi', this.onSending);
        document.addEventListener('submit', this.onSubmit, true);
        // Le rappel de synchronisation n'a pas le meme texte sur un ecran etroit.
        this.onResize = () => this.render();
        window.addEventListener('resize', this.onResize);
        this.followSync();

        if (this.tokenUrlValue) registerOutbox(coursesOutbox({ tokenUrl: this.tokenUrlValue }));
        start({ pingUrl: this.pingUrlValue });
        this.recount().then(() => this.changed());
        // Un envoi qui a echoue alors que le serveur repond (erreur passagere) est retente sans attendre un changement
        // d'etat.
        this.retry = window.setInterval(() => {
            const state = current();
            if (state.online && state.session && this.pending > 0 && document.visibilityState === 'visible') this.send();
        }, 30000);
    }

    disconnect() {
        window.removeEventListener('reseau:etat', this.onState);
        window.removeEventListener('reseau:attente', this.onPending);
        window.removeEventListener('reseau:refus', this.onRefusal);
        window.removeEventListener('reseau:envoi', this.onSending);
        document.removeEventListener('submit', this.onSubmit, true);
        window.removeEventListener('resize', this.onResize);
        window.clearTimeout(this.noticeTimer);
        window.clearInterval(this.retry);
        this.leaveSync();
    }

    // Rappel de la synchronisation de l'appareil (lecture de fond du service worker, suivie en entier sur l'ecran
    // « Hors ligne »). Rien sur cet ecran, rien sans service worker, rien tant que l'appareil garde tout.
    //
    // Premiere synchronisation (l'appareil n'a encore jamais tout garde): les nombres sont ceux de la lecture en cours,
    // les memes que sur l'ecran « Hors ligne ». Ensuite: une remise a jour des copies ne se dit pas; le rappel revient
    // quand l'inventaire dit qu'il manque des copies (adresse nouvelle pas encore copiee, copie retiree par le
    // navigateur), avec les nombres de l'inventaire.

    followSync() {
        this.sync = null;
        this.syncOnce = false;
        if (document.querySelector('[data-controller~="offline-page"]')) return;
        if (!window.isSecureContext || !('serviceWorker' in navigator)) return;
        const known = knownInventory();
        this.syncOnce = Boolean(known && (known.once || known.complete));
        // Le dernier inventaire note est montre sans attendre, des que le service worker tient la page.
        if (known && !known.complete && known.total > 0 && navigator.serviceWorker.controller) this.sync = { done: known.kept, total: known.total, running: false };
        this.stopSync = listen((message) => this.syncHeard(message));
        this.onSyncVisible = () => { if (document.visibilityState === 'visible') this.syncCheck(); };
        document.addEventListener('visibilitychange', this.onSyncVisible);
        this.syncCheck();
    }

    leaveSync() {
        if (this.stopSync) this.stopSync();
        this.stopSync = null;
        if (this.onSyncVisible) document.removeEventListener('visibilitychange', this.onSyncVisible);
        this.onSyncVisible = null;
        window.clearTimeout(this.syncSilence);
        window.clearTimeout(this.syncEnd);
    }

    // Message « rechauffage » du service worker: progression (au plus un par seconde), fin de tranche, arret, fin.
    syncHeard(message) {
        if ((message.state === 'cours' || message.state === 'pause') && message.run && message.run.total > 0) {
            if (this.syncOnce) {
                // L'appareil a deja tout garde: seul l'inventaire dit s'il manque des copies.
                if (Date.now() - (this.syncCounted || 0) >= SYNC_RECOUNT) this.syncCheck();
                return;
            }
            this.sync = { done: message.run.done, total: message.run.total, running: true };
            window.clearTimeout(this.syncSilence);
            this.syncSilence = window.setTimeout(() => this.syncCheck(), SYNC_SILENCE);
            this.render();
        } else if (message.state === 'arret' || message.state === 'fin') {
            this.syncCheck();
        }
    }

    // Ou en est l'appareil: l'inventaire dit ce qu'il garde, l'etat dit si une lecture est en cours.
    async syncCheck() {
        this.syncAsked = (this.syncAsked || 0) + 1;
        this.syncCounted = Date.now();
        const asked = this.syncAsked;
        const [state, kept] = await Promise.all([ask('etat', {}, 8000), inventory()]);
        if (asked !== this.syncAsked || !this.stopSync) return;
        window.clearTimeout(this.syncSilence);
        const running = Boolean(state && state.running === true);
        if (running) this.syncSilence = window.setTimeout(() => this.syncCheck(), SYNC_SILENCE);
        if (kept && kept.complete) {
            // L'appareil garde tout. Si le rappel etait affiche, il le dit quelques secondes, puis plus rien.
            const shown = this.sync !== null && !this.sync.complete;
            this.syncOnce = true;
            if (shown) {
                window.clearTimeout(this.syncEnd);
                this.sync = { complete: true };
                this.syncEnd = window.setTimeout(() => { this.sync = null; this.render(); }, SYNC_DONE);
            } else if (!this.sync || !this.sync.complete) {
                this.sync = null;
            }
            this.render();
            return;
        }
        window.clearTimeout(this.syncEnd);
        const run = running && state.status ? state.status.run : null;
        if (!this.syncOnce && run && run.total > 0) this.sync = { done: run.done || 0, total: run.total, running: true };
        else this.sync = kept && kept.total > 0 ? { done: kept.kept, total: kept.total, running } : null;
        this.render();
    }

    // Ce qu'il manque a l'appareil, ou null: { done, total } tant qu'il ne garde pas tout.
    syncMissing() {
        const sync = this.sync;
        return sync && !sync.complete && sync.total > 0 ? sync : null;
    }

    syncView() {
        const sync = this.sync;
        if (!sync) return null;
        // Ecran etroit (telephone): le rappel tient en peu de mots.
        const subject = window.matchMedia('(max-width: 639px)').matches ? 'Synchronisation' : 'Synchronisation de cet appareil';
        if (sync.complete) return { tone: 'good', icon: 'fa-circle-check', text: subject + ' complète : tout s\'ouvre sans réseau.' };
        const numbers = figure(sync.done) + ' sur ' + figure(sync.total);
        // Les nombres changent chaque seconde: ils ne sont pas annonces un a un aux lecteurs d'ecran.
        if (sync.running) return { tone: 'info', icon: 'fa-rotate fa-spin', text: subject + ' : ' + numbers + ' (' + percent(sync.done, sync.total) + ' %)', link: true, quiet: true };
        return { tone: 'info', icon: 'fa-cloud-arrow-down', text: subject + ' incomplète : ' + numbers, link: true };
    }

    async recount() {
        let total = 0;
        for (const outbox of allOutboxes()) {
            try { total += await outbox.count(); } catch (error) { /* File illisible. */ }
        }
        this.pending = total;
        this.render();
    }

    changed() {
        const state = current();
        // Le reseau est la (de nouveau): ce qui attendait part.
        if (state.online && state.session && this.pending > 0) this.send();
        this.wasOnline = state.online;
        this.render();
        // Le bandeau de session d'un ecran (assets/lib/session.js) arrive juste apres la reponse qui l'annonce.
        if (state.online && !state.session) window.setTimeout(() => this.render(), 400);
    }

    // Envoi des actions en attente.

    async send() {
        if (this.sending || this.flushing) return;
        this.flushing = true;
        this.sending = true;
        this.render();
        let sent = 0;
        let refused = 0;
        let photos = 0;
        let labelsRead = 0;
        let labelsKept = 0;
        let labelsUrl = null;
        let conflicts = 0;
        let conflictsUrl = null;
        let lists = [];
        try {
            for (const outbox of allOutboxes()) {
                if ((await outbox.count()) === 0) continue;
                const result = (await outbox.flush()) || {};
                sent += result.sent || 0;
                refused += result.refused || 0;
                photos += result.photoRefused || 0;
                labelsRead += result.labelsRead || 0;
                labelsKept += result.labelsKept || 0;
                labelsUrl = outbox.labelsUrl || labelsUrl;
                // Conflits et refus notes sur le serveur (ecran « Conflits » de Courses): rien n'a ete ecrase.
                if ((result.conflicts || 0) > 0) {
                    conflicts += result.conflicts;
                    conflictsUrl = outbox.conflictsUrl || conflictsUrl;
                }
                lists = lists.concat(result.lists || []);
                if (result.session === false) {
                    check();
                    break;
                }
            }
        } catch (error) {
            // Envoi interrompu: les actions restent sur l'appareil, l'etat du reseau est reverifie.
            check();
        } finally {
            this.flushing = false;
            this.sending = false;
        }
        await this.recount();
        if (conflicts > 0 && conflictsUrl) {
            const target = conflictsUrl;
            this.say('warn', 'fa-code-compare', plural(conflicts, 'action faite sans réseau attend votre choix ou votre lecture', 'actions faites sans réseau attendent votre choix ou votre lecture') + ' : rien n\'a été écrasé.', { label: 'Voir les conflits', run: () => { window.location.href = target; } }, 30000);
            window.dispatchEvent(new CustomEvent('reseau:envoye', { detail: { sent } }));
        } else if (labelsKept > 0) {
            // Le serveur n'a pas pu lire l'etiquette (langue absente...): la photo reste ici, avec la raison.
            this.say('warn', 'fa-triangle-exclamation', plural(labelsKept, 'étiquette photographiée n\'a pas pu être lue', 'étiquettes photographiées n\'ont pas pu être lues') + ' : voyez l\'écran « Hors ligne ».', { label: 'Voir', run: () => { window.location.href = '/offline'; } }, 20000);
        } else if (photos > 0 && photos === refused) {
            // Photo de ticket que le serveur ne prend pas (trop lourde pour lui): elle reste sur l'appareil, visible
            // sur « Hors ligne ».
            this.say('warn', 'fa-triangle-exclamation', plural(photos, 'photo de ticket n\'a pas pu être envoyée', 'photos de ticket n\'ont pas pu être envoyées') + ' : voyez l\'écran « Hors ligne ».', { label: 'Voir', run: () => { window.location.href = '/offline'; } }, 20000);
        } else if (refused > 0) {
            const target = lists.length > 0 && this.listUrlValue ? this.listUrlValue.replace('00000000000000000000000000', lists[0]) : null;
            this.say('warn', 'fa-triangle-exclamation', plural(refused, 'geste fait sans réseau n\'a pas pu être appliqué', 'gestes faits sans réseau n\'ont pas pu être appliqués') + ' à votre liste de courses.', target ? { label: 'Voir la liste', run: () => { window.location.href = target; } } : null, 20000);
        } else if (labelsRead > 0 && labelsUrl) {
            const target = labelsUrl;
            this.say('good', 'fa-tag', plural(labelsRead, 'étiquette de rayon envoyée attend votre validation', 'étiquettes de rayon envoyées attendent votre validation') + '.', { label: 'Valider', run: () => { window.location.href = target; } }, 20000);
            window.dispatchEvent(new CustomEvent('reseau:envoye', { detail: { sent: sent + labelsRead } }));
        } else if (sent > 0) {
            this.say('good', 'fa-circle-check', plural(sent, 'action faite sans réseau a été envoyée', 'actions faites sans réseau ont été envoyées') + '.', null, 5000);
            // Les pages gardees de la liste ne sont plus a jour: l'appareil les relit
            // (assets/controllers/pwa_controller.js).
            window.dispatchEvent(new CustomEvent('reseau:envoye', { detail: { sent } }));
        }
    }

    // Lecture seule hors ligne.

    async guard(event) {
        const form = event.target;
        if (this.passing || !isOffline() || !(form instanceof HTMLFormElement)) return;
        const method = (form.getAttribute('method') || 'get').toLowerCase();
        if (method !== 'post' || form.closest('[data-offline="queue"]')) return;
        // La deconnexion reste possible sans reseau (assets/controllers/pwa_controller.js vide l'appareil).
        try {
            if (/\/logout\/?$/.test(new URL(form.action, window.location.href).pathname)) return;
        } catch (error) { /* Adresse illisible: le formulaire est retenu. */ }
        event.preventDefault();
        event.stopImmediatePropagation();
        const submitter = event.submitter || null;
        // Le reseau est peut-etre revenu a l'instant: une verification, et l'envoi repart de lui-meme.
        const state = await check();
        if (state.online && state.session) {
            this.passing = true;
            try {
                if (form.requestSubmit) form.requestSubmit(submitter && submitter.form === form ? submitter : undefined);
                else form.submit();
            } finally {
                this.passing = false;
            }
            return;
        }
        this.refused(submitter);
    }

    refused(submitter) {
        const label = submitter ? (submitter.textContent || submitter.value || '').replace(/\s+/g, ' ').trim() : '';
        const what = label !== '' && label.length <= 40 ? '« ' + label + ' » n\'a pas été envoyé' : 'cette action n\'a pas été envoyée';
        const why = this.readOnlyValue ? ' Sans réseau, cet écran est en lecture seule.' : ' Elle sera possible au retour du réseau.';
        this.say('bad', 'fa-ban', 'Hors ligne : ' + what + '.' + why, null, 8000, true);
        if (isOffline()) check();
    }

    // Affichage.

    // Message passager (envoi fait, action refusee): il prend la place de l'etat le temps d'etre lu.
    say(tone, icon, text, action, duration, urgent) {
        window.clearTimeout(this.noticeTimer);
        this.notice = { tone, icon, text, action: action || null, urgent: Boolean(urgent) };
        this.noticeTimer = window.setTimeout(() => { this.notice = null; this.render(); }, duration);
        this.render();
    }

    view() {
        if (this.notice) return this.notice;
        const state = current();
        const waiting = this.pending > 0 ? plural(this.pending, 'action en attente d\'envoi', 'actions en attente d\'envoi') : '';
        if (state.online === false) {
            const parts = ['Hors ligne'];
            // La liste de courses affichee est celle que l'appareil tient a jour a chaque geste, pas une copie datee.
            if (window.courseShopSync) parts.push('vos gestes partiront au retour du réseau, les totaux sont recalculés sur cet appareil');
            // Dans Courses, ce qui se fait sans reseau est garde sur l'appareil et envoye ensuite, dans l'ordre.
            else if (!this.readOnlyValue) parts.push('ce que vous faites dans Courses est gardé sur cet appareil et partira au retour du réseau');
            else if (state.copy !== null && !state.fallback && state.copy > 0) parts.push('copie gardée ' + when(state.copy));
            if (this.readOnlyValue) parts.push('lecture seule');
            if (waiting) parts.push(waiting);
            // Ce qui n'est pas encore copie ne s'ouvrira pas: le lien « Voir » mene au detail.
            const missing = this.syncMissing();
            if (missing) parts.push('synchronisation incomplète : ' + figure(missing.done) + ' sur ' + figure(missing.total));
            return { tone: 'warn', icon: 'fa-plane-circle-xmark', text: parts.join(' · '), link: missing !== null };
        }
        if (state.online && !state.session) {
            // Un ecran a deja pose le bandeau de session expiree (assets/lib/session.js): pas deux fois la meme
            // demande.
            if (document.getElementById('session-expired')) {
                return this.pending > 0 ? { tone: 'warn', icon: 'fa-user-lock', text: plural(this.pending, 'action en attente partira', 'actions en attente partiront') + ' après la reconnexion : rien n\'est perdu.' } : null;
            }
            return {
                tone: 'warn', icon: 'fa-user-lock',
                text: 'Votre session a expiré.' + (this.pending > 0 ? ' Reconnectez-vous : ' + (this.pending > 1 ? 'vos ' + this.pending + ' actions en attente partiront' : 'votre action en attente partira') + ' ensuite, rien n\'est perdu.' : ' Reconnectez-vous pour retrouver des données à jour.'),
                action: { label: 'Se reconnecter', run: () => window.location.reload() },
            };
        }
        if (state.online && this.sending) {
            return { tone: 'info', icon: 'fa-rotate fa-spin', text: 'De retour en ligne : envoi ' + (this.pending > 0 ? 'de ' + plural(this.pending, 'action faite', 'actions faites') + ' sans réseau…' : 'en cours…') };
        }
        if (state.online && this.pending > 0) {
            return { tone: 'info', icon: 'fa-cloud-arrow-up', text: plural(this.pending, 'action faite sans réseau attend d\'être envoyée', 'actions faites sans réseau attendent d\'être envoyées') + '.', action: { label: 'Envoyer maintenant', run: () => this.send() } };
        }
        if (state.online && state.copy !== null && !window.courseShopSync) {
            // La page affichee date d'avant: le serveur repond de nouveau, elle peut etre relue.
            return {
                tone: 'info', icon: 'fa-wifi',
                text: state.fallback ? 'Le réseau est revenu.' : 'Le réseau est revenu : cette page est une copie' + (state.copy > 0 ? ' gardée ' + when(state.copy) : '') + '.',
                action: { label: state.fallback ? 'Ouvrir la page' : 'Actualiser la page', run: () => window.location.reload() },
            };
        }
        // Rien d'autre a dire: le rappel de la synchronisation de l'appareil.
        return state.online ? this.syncView() : null;
    }

    render() {
        const view = this.view();
        this.element.classList.toggle('hidden', view === null);
        this.element.classList.toggle('flex', view !== null);
        // Le lien « Voir » du rappel de synchronisation repond sur tout le bandeau, haut de 44 px au moins.
        const link = view !== null && view.link === true;
        this.element.classList.toggle('min-h-[44px]', link);
        if (this.hasLinkTarget) this.linkTarget.classList.toggle('hidden', !link);
        if (view === null) {
            this.act = null;
            this.measure();
            return;
        }
        this.element.classList.remove(...ALL_TONES);
        this.element.classList.add(...TONES[view.tone]);
        this.element.setAttribute('aria-live', view.urgent ? 'assertive' : (view.quiet ? 'off' : 'polite'));
        this.iconTarget.className = 'fa-solid ' + view.icon + ' shrink-0';
        if (this.textTarget.textContent !== view.text) this.textTarget.textContent = view.text;
        this.act = view.action ? view.action.run : null;
        this.actionTarget.classList.toggle('hidden', !view.action);
        if (view.action) this.actionTarget.textContent = view.action.label;
        this.measure();
    }

    // La barre du haut grandit avec le bandeau: ce qui colle juste dessous (rangee du mode « en magasin », filtres
    // des operations) descend d'autant (--app-banner, lu par assets/styles/app.css).
    measure() {
        document.documentElement.style.setProperty('--app-banner', this.element.offsetHeight + 'px');
    }

    run() {
        if (this.act) this.act();
    }
}
