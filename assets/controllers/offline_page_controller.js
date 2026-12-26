import { Controller } from '@hotwired/stimulus';
import { ask, empty, forgetChoices, keptPages, when, PENDING_KEY } from '../lib/device';
import { count, inventory as readInventory, listen, percent } from '../lib/device_sync';
import { ask as confirmAsk } from '../lib/confirm';
import { current } from '../lib/network';

// L'ecran « Hors ligne » (templates/offline/index.html.twig). Deux usages:
//  - ouvert par son adresse: le suivi de la synchronisation de l'appareil (etat, progression en direct, groupe en
//    cours, detail par groupe), « Synchroniser maintenant », « Vider cet appareil »;
//  - montre par le service worker a la place d'une page qui n'est pas gardee (<html data-repli>): il le dit, propose de
//    revenir en arriere, et ne liste que ce qui s'ouvre sans reseau.
// Dans les deux cas: les tickets de caisse photographies sans reseau (combien attendent, en prendre un, en retirer un).
// Une photo attend sur l'appareil jusqu'a son envoi (assets/lib/courses_sync.js), puis en est retiree.
//
// Le suivi vient du service worker (public/sw.js): ses messages « rechauffage » pendant la lecture (au plus un par
// seconde), sa reponse « etat », et l'inventaire de ce que l'appareil garde (demande a l'ouverture, a la fin de chaque
// tranche et a la fin). Cinq etats: en cours, complete, incomplete, arretee, jamais.
const number = count;
const queue = () => import('../lib/offline');
// Meme etiquette que dans public/sw.js et assets/controllers/pwa_controller.js.
const PERIODIC_TAG = 'maisonnee-actualisation';
// Sans message du service worker pendant ce delai alors qu'une lecture est dite en cours, son etat est redemande.
const SILENCE = 10000;
// Au retour au premier plan: une lecture sans progres depuis ce delai a ete interrompue.
const STALLED = 20000;
// Temps restant: estime a partir de ce nombre d'adresses passees sous les yeux de cet ecran.
const ESTIMATE_FROM = 10;
// Temps restant: rythme observe par cet ecran sur cette duree au plus, des qu'il l'a observe pendant PACE_MIN.
const PACE_WINDOW = 20000;
const PACE_MIN = 5000;
const TONES = {
    info: ['border-sky-200', 'bg-sky-100', 'text-sky-900'],
    good: ['border-emerald-200', 'bg-emerald-50', 'text-emerald-900'],
    warn: ['border-amber-200', 'bg-amber-100', 'text-amber-900'],
};
const ALL_TONES = Object.values(TONES).flat();
const GROUP_STATES = {
    complet: ['complet', 'bg-emerald-50 text-emerald-800 ring-emerald-600/20'],
    cours: ['en cours', 'bg-sky-50 text-sky-800 ring-sky-600/20'],
    attente: ['en attente', 'bg-slate-100 text-slate-600 ring-slate-500/20'],
    incomplet: ['incomplet', 'bg-amber-50 text-amber-800 ring-amber-600/20'],
};
// Ce qu'un groupe incomplet change sans reseau (cles des groupes: App\Service\OfflineManifest::GROUPS).
const CONSEQUENCES = {
    files: 'Sans tous ses fichiers, l\'application peut ne pas s\'afficher sans réseau.',
    base: 'Les pages pas encore copiées de ce groupe ne s\'ouvrent pas sans réseau.',
    courses: 'Les écrans de Courses pas encore copiés ne s\'ouvrent pas sans réseau.',
    cards: 'Les fiches produit pas encore copiées ne s\'ouvrent pas sans réseau.',
    images: 'Sans réseau, une photo pas encore copiée est remplacée par une image grise.',
    bank: 'Les écrans de la Banque pas encore copiés ne s\'ouvrent pas sans réseau.',
    nanny: 'Les écrans de la Nounou pas encore copiés ne s\'ouvrent pas sans réseau.',
};
const KEPT = ' Ce qui est déjà copié le reste.';
const HOW = 'appuyez sur « Synchroniser maintenant », l\'appareil étant sur le réseau de la maison, et gardez l\'application ouverte jusqu\'à « Synchronisation complète ».';

export default class extends Controller {
    static targets = ['title', 'intro', 'missing', 'settings', 'unsupported', 'sync', 'state', 'stateIcon', 'stateTitle', 'stateText', 'announce', 'gauge', 'gaugeLabel', 'gaugeText', 'bar', 'barFill', 'now', 'detail', 'groups', 'pending', 'size', 'note', 'refresh', 'emptyButton', 'link', 'never', 'space', 'none', 'periodic', 'photoCount', 'photoList', 'photoInput', 'photoStatus', 'labelCount', 'labelList'];

    connect() {
        this.fallback = document.documentElement.dataset.repli === '1';
        if (this.fallback) {
            document.title = 'Page non gardée sur cet appareil';
            this.titleTarget.textContent = 'Cette page n\'a pas été gardée sur cet appareil';
            if (this.hasIntroTarget) this.introTarget.textContent = 'Sans réseau, seules les pages déjà gardées s\'ouvrent. Voici celles qui sont disponibles.';
            this.missingTarget.classList.remove('hidden');
            this.missingTarget.classList.add('flex');
            this.settingsTarget.classList.add('hidden');
        }
        // Suivi: reponse « etat » (status), inventaire, lecture en cours (running, run), arret connu de cette page seule
        // (stopped), demande faite par le bouton (busy).
        this.supported = false;
        this.status = {};
        this.inventory = null;
        this.running = false;
        this.run = null;
        this.stopped = null;
        this.busy = false;
        this.asked = 0;
        this.known = false;
        this.onWarmed = (event) => this.progress(event.detail);
        this.onNetwork = () => { this.buttons(); this.render(); this.photos(); this.labels(); };
        this.onVisible = () => this.returned();
        window.addEventListener('pwa:rechauffe', this.onWarmed);
        window.addEventListener('reseau:etat', this.onNetwork);
        window.addEventListener('reseau:attente', this.onNetwork);
        document.addEventListener('visibilitychange', this.onVisible);
        this.stopListening = listen((message) => this.heard(message));
        this.refreshAll();
        this.periodicStatus();
        this.photos();
        this.labels();
    }

    disconnect() {
        window.removeEventListener('pwa:rechauffe', this.onWarmed);
        window.removeEventListener('reseau:etat', this.onNetwork);
        window.removeEventListener('reseau:attente', this.onNetwork);
        document.removeEventListener('visibilitychange', this.onVisible);
        if (this.stopListening) this.stopListening();
        window.clearTimeout(this.silence);
    }

    async refreshAll() {
        await Promise.all([this.read(), this.links()]);
        this.buttons();
    }

    // Suivi de la synchronisation.

    // Demande au service worker ou il en est et ce que l'appareil garde, puis affiche. Seule la derniere demande compte.
    async read() {
        this.asked += 1;
        const asked = this.asked;
        const [answer, inventory] = await Promise.all([ask('etat', {}, 8000), readInventory()]);
        if (asked !== this.asked) return;
        this.known = true;
        this.supported = answer !== null && !answer.error;
        this.unsupportedTarget.classList.toggle('hidden', this.supported);
        if (!this.supported) {
            const insecure = document.documentElement.dataset.pwa === 'insecure';
            this.unsupportedTarget.textContent = insecure
                ? 'Cet appareil ne peut rien garder : l\'adresse de l\'application n\'est pas sécurisée (il faut HTTPS, ou l\'adresse 127.0.0.1 sur ce poste).'
                : 'Cet appareil ne garde rien pour l\'instant : le navigateur n\'a pas (encore) installé ce qui permet d\'ouvrir l\'application sans réseau. Rechargez la page dans un instant.';
        }
        this.status = this.supported ? (answer.status || {}) : {};
        this.inventory = this.supported ? inventory : null;
        this.running = this.supported && answer.running === true;
        // Une demande du bouton restee sans suite (service worker pas encore pret) ne reste pas « en cours ».
        if (this.busy && !this.running && Date.now() - this.busyAt > SILENCE) this.busy = false;
        const saved = this.status.run || null;
        if (!this.running) this.run = null;
        else if (saved && (!this.run || (saved.at || 0) >= (this.run.at || 0))) this.run = saved;
        this.render();
        let size = 'inconnue';
        try {
            if (navigator.storage && navigator.storage.estimate) {
                const estimate = await navigator.storage.estimate();
                if (estimate && estimate.usage !== undefined) size = new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 1 }).format(estimate.usage / 1048576) + ' Mo';
            }
        } catch (error) { /* Estimation refusee. */ }
        this.sizeTarget.textContent = size;
    }

    // Message « rechauffage » du service worker: progression (au plus un par seconde), fin de tranche, arret, fin.
    heard(message) {
        if (message.state === 'cours' || message.state === 'pause') {
            this.running = true;
            this.stopped = null;
            if (message.run) this.run = message.run;
            this.buttons();
            if (message.state === 'pause') this.refreshAll();
            else this.render();
            return;
        }
        this.running = false;
        this.busy = false;
        this.run = null;
        this.refreshAll();
    }

    // Reponse du service worker a chaque tranche demandee par cette page (assets/controllers/pwa_controller.js). Sans
    // reponse: il a ete arrete pendant la tranche (application en arriere-plan, ecran eteint).
    progress(result) {
        if (!result) {
            this.busy = false;
            this.stopped = 'silence';
        } else if (result.error) {
            this.busy = false;
            this.stopped = result.error;
        } else if (!result.more) {
            this.busy = false;
            this.stopped = null;
        }
        this.refreshAll();
    }

    // Retour au premier plan: une lecture restee sans progres a ete interrompue par la mise en veille. L'ecran le dit,
    // et la relance.
    async returned() {
        if (document.visibilityState !== 'visible' || this.fallback) return;
        const answer = await ask('etat', {}, 8000);
        const status = (answer && answer.status) || {};
        const interrupted = Boolean(status.run) && !status.error && (answer.running !== true || Date.now() - (status.run.at || 0) > STALLED);
        if (interrupted && current().online !== false) {
            this.say('La synchronisation avait été interrompue : elle reprend.');
            this.stopped = null;
            window.dispatchEvent(new CustomEvent('pwa:rechauffer', { detail: { force: false } }));
        }
        this.refreshAll();
    }

    // L'etat en clair: { kind, tone, icon, title, text }.
    view() {
        const status = this.status || {};
        const inventory = this.inventory;
        const last = status.last || null;
        const error = this.stopped || status.error || null;
        const offline = current().online === false;
        const numbers = inventory ? ' : ' + number(inventory.kept) + ' sur ' + number(inventory.total) : '';
        const complete = Boolean(inventory && inventory.complete);
        if (this.running || this.busy) {
            const run = this.run;
            return {
                kind: 'cours', tone: 'info', icon: 'fa-rotate fa-spin',
                title: run && run.total > 0 ? 'Synchronisation en cours : ' + number(run.done) + ' sur ' + number(run.total) + ' (' + percent(run.done, run.total) + ' %)' : 'Synchronisation en cours…',
                text: complete
                    ? 'Les copies de cet appareil sont remises à jour. Tout ce qui est déjà copié reste utilisable sans réseau pendant ce temps.'
                    : 'Gardez l\'application ouverte, l\'appareil étant sur le réseau de la maison, jusqu\'à « Synchronisation complète ».',
            };
        }
        const stops = {
            session: 'Votre session a expiré. Reconnectez-vous, puis appuyez sur « Synchroniser maintenant ».' + KEPT,
            place: 'Il n\'y a plus assez de place sur cet appareil pour tout garder.' + KEPT + ' Libérez de la place, puis appuyez sur « Synchroniser maintenant ».',
            serveur: 'Le serveur a répondu par des erreurs.' + KEPT,
            // Arrets qui ne viennent pas du serveur (public/sw.js, slice()).
            echec: 'Elle s\'est arrêtée sur cet appareil avant la fin.' + KEPT + ' Appuyez sur « Synchroniser maintenant » pour la reprendre.',
            vide: 'L\'appareil a été vidé pendant ce temps (bouton « Vider », déconnexion ou autre compte).',
        };
        if (error && stops[error]) return { kind: 'arret', tone: 'warn', icon: 'fa-circle-pause', title: 'Synchronisation arrêtée' + numbers, text: stops[error] };
        if (complete) {
            let text = 'Tout s\'ouvre sans réseau sur cet appareil : ' + number(inventory.kept) + ' adresses copiées sur ' + number(inventory.total) + '.';
            if (last && !last.emptied) text += ' Dernière synchronisation complète : ' + when(last.finishedAt) + '.';
            if (error === 'reseau') text += ' La dernière remise à jour des copies n\'a pas pu se faire : le serveur ne répondait pas. Elle reprendra d\'elle-même.';
            else if (status.run) text += ' Une remise à jour des copies a été interrompue : elle reprendra d\'elle-même.';
            return { kind: 'complet', tone: 'good', icon: 'fa-circle-check', title: 'Synchronisation complète', text };
        }
        if (error === 'reseau' && !offline) {
            return { kind: 'arret', tone: 'warn', icon: 'fa-circle-pause', title: 'Synchronisation arrêtée' + numbers, text: 'Le serveur ne répondait plus. Elle reprendra d\'elle-même.' + KEPT };
        }
        const away = 'Le serveur ne répond pas : cet appareil n\'est pas sur le réseau de la maison, ou le serveur est arrêté.';
        if (!inventory && !last && !status.run) {
            return {
                kind: 'jamais', tone: 'info', icon: 'fa-circle-info', title: 'Jamais synchronisé',
                text: 'Aucune synchronisation n\'a encore eu lieu sur cet appareil : sans réseau, seules les pages déjà ouvertes ici s\'affichent. ' + (offline ? away + ' La synchronisation commencera d\'elle-même dès qu\'il répondra.' : 'Pour tout copier : ' + HOW),
            };
        }
        let text;
        if (offline || error === 'reseau') text = away + ' La synchronisation reprendra d\'elle-même dès qu\'il répondra. D\'ici là, ce qui n\'est pas encore copié ne s\'ouvre pas.';
        else if (status.run || error === 'silence') text = 'La synchronisation a été interrompue avant la fin : application quittée ou passée en arrière-plan, ou écran éteint. Pour la terminer : ' + HOW;
        else if (last && last.emptied) text = 'Cet appareil a été vidé ' + when(last.finishedAt) + '. Pour tout copier de nouveau : ' + HOW;
        else if (last && last.failed > 0) text = 'La dernière synchronisation, ' + when(last.finishedAt) + ', est allée au bout de la liste, mais le serveur n\'a pas fourni ' + number(last.failed) + (last.failed > 1 ? ' adresses' : ' adresse') + ' sur ' + number(last.total) + ' : sans réseau, ' + (last.failed > 1 ? 'elles ne s\'ouvrent pas' : 'elle ne s\'ouvre pas') + '. Appuyez sur « Synchroniser maintenant » pour les redemander.';
        else if (!last) text = 'Aucune synchronisation n\'est encore allée jusqu\'au bout sur cet appareil. Pour tout copier : ' + HOW;
        else text = 'Des copies manquent depuis la dernière synchronisation terminée, ' + when(last.finishedAt) + '. Pour tout copier : ' + HOW;
        return { kind: 'incomplet', tone: 'warn', icon: 'fa-hourglass-half', title: 'Synchronisation incomplète' + numbers, text };
    }

    // Temps restant: une estimation, dite comme telle. D'apres le rythme que cet ecran vient d'observer, chaque groupe
    // ayant le sien (une fiche produit demande plus de temps qu'une page). Les fichiers de l'application, bien plus
    // rapides que le reste, n'entrent pas dans ce rythme. Rien n'est dit avant PACE_MIN d'observation.
    remaining(run) {
        if (!run || !run.group || run.group === 'files') return '';
        const seen = (run.done || 0) + (run.failed || 0);
        const left = Math.max(0, (run.total || 0) - seen);
        const at = Date.now();
        this.pace = (this.pace || []).filter((point) => at - point.at <= PACE_WINDOW && point.seen <= seen);
        const latest = this.pace[this.pace.length - 1];
        if (!latest || at - latest.at >= 1000) this.pace.push({ at, seen });
        if (left === 0) return '';
        const first = this.pace[0];
        if (at - first.at < PACE_MIN || seen - first.seen < ESTIMATE_FROM) return '';
        const ms = left * ((at - first.at) / (seen - first.seen));
        return ' Temps restant estimé : ' + (ms < 60000 ? 'moins d\'une minute.' : 'environ ' + number(Math.round(ms / 60000)) + ' min.');
    }

    render() {
        // Avant la premiere reponse du service worker, le gabarit dit que la verification est en cours.
        if (!this.hasSyncTarget || !this.known) return;
        this.syncTarget.classList.toggle('hidden', !this.supported);
        if (!this.supported) return;
        const view = this.view();
        const live = view.kind === 'cours' ? this.run : null;
        const changed = this.syncTarget.dataset.state !== view.kind;
        this.syncTarget.dataset.state = view.kind;
        this.stateTarget.classList.remove(...ALL_TONES);
        this.stateTarget.classList.add(...TONES[view.tone]);
        this.stateIconTarget.className = 'fa-solid ' + view.icon + ' mt-1 shrink-0';
        if (this.stateTitleTarget.textContent !== view.title) this.stateTitleTarget.textContent = view.title;
        if (this.stateTextTarget.textContent !== view.text) this.stateTextTarget.textContent = view.text;
        // Les lecteurs d'ecran entendent les changements d'etat, pas chaque nombre.
        if (changed) this.announceTarget.textContent = view.kind === 'cours' ? 'Synchronisation en cours' : view.title;

        // Barre: adresses a jour de la lecture en cours, sinon adresses copiees d'apres l'inventaire.
        const inventory = this.inventory;
        const done = live && live.total > 0 ? live.done : (inventory ? inventory.kept : 0);
        const total = live && live.total > 0 ? live.total : (inventory ? inventory.total : 0);
        this.gaugeTarget.classList.toggle('hidden', total === 0);
        if (total > 0) {
            this.gaugeLabelTarget.textContent = live && inventory && inventory.complete ? 'Adresses remises à jour sur cet appareil' : 'Adresses copiées sur cet appareil';
            this.gaugeTextTarget.textContent = number(done) + ' sur ' + number(total);
            this.barTarget.setAttribute('aria-valuemax', String(total));
            this.barTarget.setAttribute('aria-valuenow', String(done));
            this.barTarget.setAttribute('aria-valuetext', number(done) + ' sur ' + number(total));
            this.barFillTarget.style.width = (done >= total ? 100 : (done * 100) / total) + '%';
        }
        let now = '';
        if (view.kind === 'cours') {
            const group = live ? (live.groups || []).find((one) => one.k === live.group) : null;
            if (group) now = 'En ce moment : ' + group.label + ', ' + number(group.done) + ' sur ' + number(group.total) + '.';
            else if (live && live.total > 0 && live.done + live.failed >= live.total) now = 'En ce moment : dernières vérifications.';
            else if (!live || !(live.total > 0)) now = 'En ce moment : la liste des adresses est demandée au serveur.';
            now += this.remaining(live);
        }
        if (this.nowTarget.textContent !== now) this.nowTarget.textContent = now;
        this.nowTarget.classList.toggle('hidden', now === '');
        this.groups(live);
        // Tant qu'une lecture est dite en cours, un silence du service worker fait redemander son etat.
        window.clearTimeout(this.silence);
        if (view.kind === 'cours') this.silence = window.setTimeout(() => this.refreshAll(), SILENCE);
    }

    // Detail par groupe: pendant une lecture, ce qu'elle a mis a jour; sinon ce que l'appareil garde.
    groups(live) {
        const kept = new Map(((this.inventory && this.inventory.groups) || []).map((group) => [group.k, group]));
        let rows = [];
        if (live && Array.isArray(live.groups) && live.groups.length > 0) {
            const over = live.done + live.failed >= live.total;
            let at = live.groups.findIndex((group) => group.k === live.group);
            if (at < 0) at = over ? live.groups.length : -1;
            rows = live.groups.map((group, index) => {
                const have = kept.get(group.k);
                const state = group.done >= group.total ? 'complet' : (index === at ? 'cours' : (index < at ? 'incomplet' : 'attente'));
                return { k: group.k, label: group.label, done: group.done, total: group.total, state, missing: !have || have.kept < have.total };
            });
        } else if (this.inventory) {
            rows = this.inventory.groups.map((group) => ({ k: group.k, label: group.label, done: group.kept, total: group.total, state: group.kept >= group.total ? 'complet' : 'incomplet', missing: group.kept < group.total }));
        }
        this.detailTarget.classList.toggle('hidden', rows.length === 0);
        const signature = JSON.stringify(rows);
        if (signature === this.shownGroups) return;
        this.shownGroups = signature;
        this.groupsTarget.replaceChildren(...rows.map((row) => {
            const item = document.createElement('li');
            item.className = 'py-2';
            item.dataset.group = row.k;
            item.dataset.groupState = row.state;
            const line = document.createElement('div');
            line.className = 'flex flex-wrap items-center justify-between gap-x-3 gap-y-1';
            const label = document.createElement('span');
            label.className = 'min-w-0 font-medium text-slate-900';
            label.textContent = row.label;
            const figures = document.createElement('span');
            figures.className = 'flex flex-wrap items-center gap-2';
            const numbers = document.createElement('span');
            numbers.className = 'tabular-nums text-slate-700';
            numbers.dataset.groupNumbers = '';
            numbers.textContent = number(row.done) + ' sur ' + number(row.total);
            const badge = document.createElement('span');
            badge.className = 'badge ' + GROUP_STATES[row.state][1];
            badge.textContent = GROUP_STATES[row.state][0];
            figures.append(numbers, badge);
            line.append(label, figures);
            item.append(line);
            if (row.state !== 'complet' && row.missing) {
                const consequence = document.createElement('p');
                consequence.className = 'mt-1 text-slate-600';
                consequence.textContent = CONSEQUENCES[row.k] || 'Ce qui n\'est pas encore copié dans ce groupe ne s\'ouvre pas sans réseau.';
                item.append(consequence);
            }
            return item;
        }));
    }

    // Les rubriques du menu: celles qui s'ouvrent sans reseau, et les autres (masquees sur l'ecran de repli).
    async links() {
        const kept = await keptPages(this.linkTargets.map((link) => link.href));
        let available = 0;
        this.linkTargets.forEach((link) => {
            const at = kept.get(link.href);
            const here = at !== null && at !== undefined;
            if (here) available += 1;
            ['border-dashed', 'text-slate-600'].forEach((name) => link.classList.toggle(name, !here));
            ['bg-white', 'text-slate-800'].forEach((name) => link.classList.toggle(name, here));
            link.closest('li').classList.toggle('hidden', this.fallback && !here);
            const note = link.querySelector('[data-note]');
            if (note) note.textContent = here ? '' : ' (pas encore gardée)';
        });
        // Sur l'ecran de repli, seules les rubriques qui s'ouvrent sont montrees.
        this.neverTargets.forEach((item) => item.classList.toggle('hidden', this.fallback));
        this.spaceTargets.forEach((space) => {
            space.classList.toggle('hidden', this.fallback && space.querySelectorAll('li:not(.hidden)').length === 0);
        });
        if (this.hasNoneTarget) this.noneTarget.classList.toggle('hidden', available > 0);
    }

    buttons() {
        const offline = current().online === false;
        this.refreshTarget.disabled = offline || this.busy === true;
        this.refreshTarget.title = offline ? 'Sans réseau, l\'appareil ne peut rien copier.' : '';
        let pending = 0;
        try { pending = Number(window.localStorage.getItem(PENDING_KEY) || 0); } catch (error) { /* Stockage indisponible. */ }
        this.pendingTarget.textContent = number(pending);
    }

    say(text) {
        this.noteTarget.textContent = text;
    }

    // Tickets photographies sans reseau.

    async photos() {
        if (!this.hasPhotoCountTarget) return;
        let list = [];
        try {
            const offline = await queue();
            list = (await offline.available()) ? await offline.photos() : [];
        } catch (error) { /* Stockage indisponible: rien a montrer. */ }
        // Une photo que le serveur a refusee (trop lourde pour lui) n'attend plus d'envoi: elle est montree avec la
        // raison.
        const waiting = list.filter((photo) => !photo.refused).length;
        const refused = list.length - waiting;
        this.photoCountTarget.textContent = (waiting === 0
            ? 'Aucune photo de ticket n\'attend sur cet appareil.'
            : (waiting === 1 ? '1 photo de ticket attend' : number(waiting) + ' photos de ticket attendent') + ' sur cet appareil : envoi au retour du réseau, puis retrait de l\'appareil.')
            + (refused > 0 ? ' ' + (refused === 1 ? '1 photo n\'a pas pu être envoyée' : number(refused) + ' photos n\'ont pas pu être envoyées') + ' : à retirer ci-dessous.' : '');
        this.photoListTarget.replaceChildren(...list.map((photo) => {
            const row = document.createElement('li');
            row.className = 'flex flex-wrap items-center justify-between gap-2 py-2';
            row.dataset.photo = photo.id;
            const label = document.createElement('span');
            label.textContent = 'Photo prise ' + when(Date.parse(photo.at)) + (photo.size ? ' (' + new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 1 }).format(photo.size / 1048576) + ' Mo)' : '');
            if (photo.refused) {
                row.dataset.photoRefused = '';
                const reason = document.createElement('span');
                reason.className = 'block text-sm text-rose-700';
                reason.textContent = photo.refused;
                label.append(reason);
            }
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-danger-outline min-h-[44px]';
            button.dataset.action = 'offline-page#removePhoto';
            button.dataset.id = photo.id;
            button.innerHTML = '<i class="fa-solid fa-trash-can" aria-hidden="true"></i> Retirer cette photo';
            row.append(label, button);
            return row;
        }));
    }

    takePhoto() {
        this.photoInputTarget.click();
    }

    // La photo est reduite comme a l'envoi en ligne (assets/lib/image.js), puis gardee jusqu'a son envoi.
    async photoPicked(event) {
        const picked = event.currentTarget.files && event.currentTarget.files[0];
        event.currentTarget.value = '';
        if (!picked) return;
        this.photoSay('Préparation de la photo…');
        let file = picked;
        try {
            const image = await import('../lib/image');
            if (image.isImageFile(picked)) {
                const decoded = await image.decodeImage(picked);
                // Un ticket trop haut pour rester lisible une fois reduit est garde tel quel.
                const canvas = image.isTooTallToReduce(decoded.width, decoded.height) ? null : image.drawScaled(decoded, image.receiptSize(decoded.width, decoded.height));
                if (decoded.source && decoded.source.close) decoded.source.close();
                if (canvas) {
                    const { blob } = await image.canvasToJpeg(canvas);
                    file = new File([blob], image.jpegName(), { type: 'image/jpeg', lastModified: Date.now() });
                }
            }
        } catch (error) { /* Format que le navigateur ne sait pas lire: la photo est gardee telle quelle. */ }
        try {
            await (await queue()).addPhoto(file);
            this.photoSay('Photo gardée sur cet appareil : elle partira au retour du réseau, puis sera retirée de l\'appareil.');
        } catch (error) {
            this.photoSay(error && error.code === 'trop-lourd'
                ? 'Ce fichier dépasse 20 Mo : le serveur le refuserait, il n\'a pas été gardé. Reprenez le ticket en photo.'
                : await (await queue()).notKept('Cette photo n\'a pas pu être gardée sur cet appareil', error, ' : le navigateur ne le permet pas (navigation privée ?).'));
        }
        await this.photos();
        this.buttons();
        // Le reseau est peut-etre la: l'envoi est tente tout de suite (le bandeau le fait aussi a son retour).
        if (current().online !== false) window.dispatchEvent(new CustomEvent('reseau:attente'));
    }

    async removePhoto(event) {
        const id = event.currentTarget.dataset.id;
        if (!(await confirmAsk('Retirer cette photo ?', 'Elle n\'a pas été envoyée : le ticket ne sera pas enregistré.', 'Retirer'))) return;
        try { await (await queue()).removePhoto(id); } catch (error) { /* Deja partie. */ }
        this.photoSay('Photo retirée de cet appareil : elle ne sera pas envoyée.');
        await this.photos();
        this.buttons();
    }

    // Etiquettes de rayon photographiees sans reseau (assets/controllers/course_label_controller.js).

    async labels() {
        if (!this.hasLabelCountTarget) return;
        let list = [];
        try {
            const offline = await queue();
            list = (await offline.available()) ? await offline.labels() : [];
        } catch (error) { /* Stockage indisponible: rien a montrer. */ }
        const waiting = list.filter((label) => !label.refused).length;
        const refused = list.length - waiting;
        this.labelCountTarget.textContent = (waiting === 0 ? 'Aucune photo d\'étiquette n\'attend l\'envoi sur cet appareil.' : (waiting === 1 ? '1 photo d\'étiquette attend' : number(waiting) + ' photos d\'étiquette attendent') + ' l\'envoi sur cet appareil.')
            + (refused > 0 ? ' ' + (refused === 1 ? '1 photo n\'a pas pu être lue' : number(refused) + ' photos n\'ont pas pu être lues') + ' par le serveur : la raison est donnée ci-dessous.' : '');
        this.labelListTarget.replaceChildren(...list.map((label) => {
            const row = document.createElement('li');
            row.className = 'flex flex-wrap items-center justify-between gap-2 py-2';
            row.dataset.label = label.id;
            const text = document.createElement('span');
            text.className = 'min-w-0';
            text.textContent = (label.label || 'Article') + (label.storeName ? ', ' + label.storeName : '') + ' : photo prise ' + when(Date.parse(label.at));
            if (label.refused) {
                const reason = document.createElement('span');
                reason.className = 'block text-sm text-rose-700';
                reason.textContent = label.refused;
                text.append(reason);
            }
            const actions = document.createElement('span');
            actions.className = 'flex flex-wrap gap-2';
            const add = (caption, action, tone) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'btn ' + tone + ' min-h-[44px]';
                button.dataset.action = 'offline-page#' + action;
                button.dataset.id = label.id;
                button.textContent = caption;
                actions.append(button);
            };
            if (label.refused) add('Réessayer l\'envoi', 'retryLabel', 'btn-secondary');
            add('Retirer cette photo', 'removeLabel', 'btn-danger-outline');
            row.append(text, actions);
            return row;
        }));
    }

    async retryLabel(event) {
        try { await (await queue()).refuseLabel(event.currentTarget.dataset.id, ''); } catch (error) { return; }
        if (current().online !== false) (await import('../lib/courses_queue')).sendNow().then(() => this.labels(), () => null);
    }

    async removeLabel(event) {
        const id = event.currentTarget.dataset.id;
        if (!(await confirmAsk('Retirer cette photo ?', 'Elle n\'a pas été lue : aucun prix ne sera proposé.', 'Retirer'))) return;
        try { await (await queue()).removeLabel(id); } catch (error) { /* Deja partie. */ }
        this.labels();
    }

    photoSay(text) {
        if (this.hasPhotoStatusTarget) this.photoStatusTarget.textContent = text;
    }

    // Synchronisation application fermee.

    async periodicStatus() {
        if (!this.hasPeriodicTarget) return;
        let active = false;
        try {
            if (window.isSecureContext && 'serviceWorker' in navigator) {
                // La page qui inscrit (pwa_controller) travaille en meme temps: un delai lui est laisse.
                for (let turn = 0; turn < 4 && !active; turn += 1) {
                    if (turn > 0) await new Promise((resolve) => window.setTimeout(resolve, 1000));
                    const registration = await navigator.serviceWorker.getRegistration();
                    if (!registration || !registration.periodicSync) continue;
                    const permission = await navigator.permissions.query({ name: 'periodic-background-sync' });
                    active = permission.state === 'granted' && (await registration.periodicSync.getTags()).includes(PERIODIC_TAG);
                }
            }
        } catch (error) { /* Non propose par ce navigateur. */ }
        let text = 'Synchronisation quand l\'application est fermée : non active sur cet appareil. Il faut l\'application installée et un navigateur qui le permet (Chrome sur Android). Elle se fait quand vous ouvrez l\'application.';
        if (active) {
            text = 'Synchronisation quand l\'application est fermée : active sur cet appareil. Le téléphone choisit le moment, au plus une fois toutes les 12 heures environ.';
            const answer = await ask('etat', {}, 8000);
            const last = answer && answer.periodic;
            if (last) {
                text += ' Dernier passage ' + when(last.at);
                text += last.error === 'session' ? ' : rien n\'a été copié, la session avait expiré.' : (last.error === 'place' ? ' : il n\'y avait plus assez de place sur cet appareil.' : (last.error ? ' : il n\'a pas pu aller jusqu\'au bout.' : '.'));
            }
            if (this.periodicTarget.dataset.remembered !== '1') text += ' Attention : sans la case « Se souvenir de moi sur cet appareil » cochée à la connexion, elle s\'arrête quand votre session expire.';
        }
        this.periodicTarget.textContent = text;
    }

    // Actions.

    refresh() {
        if (current().online === false) {
            this.say('Sans réseau, l\'appareil ne peut rien copier : réessayez quand le serveur répondra.');
            return;
        }
        this.busy = true;
        this.busyAt = Date.now();
        this.stopped = null;
        this.say('');
        this.buttons();
        this.render();
        window.dispatchEvent(new CustomEvent('pwa:rechauffer', { detail: { force: true } }));
    }

    async wipe() {
        const confirmed = window.confirm('Vider cet appareil ? Les pages, les fiches et les photos d\'articles gardées ici, la liste ouverte et le dernier magasin choisi pour un prix vu en rayon seront effacés : sans réseau, l\'application ne s\'ouvrira plus tant que cet appareil n\'aura pas été synchronisé de nouveau. Vos actions en attente d\'envoi et les photos de ticket pas encore envoyées sont conservées, et rien ne change sur le serveur.');
        if (!confirmed) return;
        this.emptyButtonTarget.disabled = true;
        // Les copies des listes vont avec les pages; les gestes en attente, eux, restent jusqu'a leur envoi.
        try { await (await queue()).clearCopies(); } catch (error) { /* Rien a retirer. */ }
        forgetChoices(false);
        await ask('vider', {}, 15000);
        await empty(false);
        this.emptyButtonTarget.disabled = false;
        this.stopped = null;
        this.say('Appareil vidé. Les pages seront copiées de nouveau à la prochaine synchronisation, ou au fur et à mesure que vous les ouvrez.');
        this.refreshAll();
    }

    back() {
        if (window.history.length > 1) window.history.back();
        else window.location.href = '/';
    }

    retry() {
        window.location.reload();
    }
}
