/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { sessionExpired, showSessionExpired } from '../lib/session';
import { holdFocus, isTop } from '../lib/dialog';
import { ACTION_HEADER, actionId, answered, isNetworkError, isOffline, sendNow } from '../lib/courses_queue';
import { keepCardForm, overlayCard } from '../lib/courses_card_queue';

// Fenetre de la fiche d'un produit (App\Controller\CourseCardController). Elle est posee une fois par
// page (templates/courses/_card_modal.html.twig) et s'ouvre depuis n'importe quel lien portant
// data-card-url: la fiche est demandee au serveur et affichee par-dessus la page, sans la quitter.
// Sans JavaScript, ou avec Ctrl+clic, le meme lien ouvre la fiche en page complete.
// Les formulaires de la fiche marques data-card-form sont envoyes d'ici, puis la fiche est relue.
export default class extends Controller {
    static targets = ['dialog', 'body'];

    connect() {
        this.changed = false;
        // Ce qui a ete touche dans la fiche (« article » et cle de la fiche): la page y revient a la fermeture.
        this.touched = [];
        this.isOpen = false;
        this.onClick = (event) => {
            const link = event.target.closest('[data-card-url]');
            if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.button === 1) return;
            event.preventDefault();
            this.open(link.dataset.cardUrl, link.dataset.cardLine);
        };
        this.onKey = (event) => {
            if (event.key === 'Escape' && this.isOpen && isTop(this.dialogTarget)) this.close();
        };
        document.addEventListener('click', this.onClick);
        document.addEventListener('keydown', this.onKey);
    }

    disconnect() {
        document.removeEventListener('click', this.onClick);
        document.removeEventListener('keydown', this.onKey);
    }

    // line: ce que la liste sait de la ligne touchee (JSON de lineFacts, assets/alpine/shop/pricing.js), montre en tete
    // de la fiche.
    async open(url, line = '') {
        this.url = url;
        this.line = line;
        // Une fiche ouverte depuis une autre fiche: le focus reviendra a l'element d'origine, hors de la fenetre.
        if (!this.release) this.release = holdFocus(this.dialogTarget, null, () => this.close());
        this.isOpen = true;
        this.dialogTarget.classList.remove('hidden');
        this.dialogTarget.classList.add('flex');
        document.documentElement.classList.add('overflow-hidden');
        this.bodyTarget.innerHTML = '<div class="p-10 text-center text-sm text-slate-500"><i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> Chargement…</div>';
        await this.load();
        const close = this.dialogTarget.querySelector('[data-card-close]');
        if (close) close.focus();
    }

    async load() {
        // Seule la derniere fiche demandee s'affiche: la reponse plus lente d'une fiche precedente est ignoree.
        this.run = (this.run || 0) + 1;
        const run = this.run;
        try {
            const response = await fetch(this.url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (run !== this.run) return;
            if (sessionExpired(response)) showSessionExpired(false);
            if (!response.ok) throw new Error(String(response.status));
            const html = await response.text();
            if (run !== this.run) return;
            // « Réglages de ce type » ouvert avant un enregistrement le reste apres.
            const settings = this.bodyTarget.querySelector('[data-card-settings][open]') !== null;
            this.bodyTarget.innerHTML = html;
            if (settings) this.bodyTarget.querySelector('[data-card-settings]')?.setAttribute('open', '');
            // Ce qui a ete modifie sans reseau et attend l'envoi est montre dans la fiche, marque comme tel.
            await overlayCard(this.bodyTarget);
        } catch (error) {
            if (run !== this.run) return;
            // Un echec de reseau (TypeError de fetch) ou un appareil hors ligne: la cause est affichee au lieu d'une
            // erreur generique.
            const offline = !window.navigator.onLine || error instanceof TypeError;
            // Sans reseau, la fiche ne s'ouvre que si la synchronisation de l'appareil l'a deja copiee
            // (public/sw.js): l'ecran « Hors ligne » dit ou elle en est.
            const message = offline
                ? 'Cette fiche n\'est pas encore copiée sur cet appareil, et le serveur ne répond pas. Elle s\'ouvrira sans réseau une fois la synchronisation complète. La liste, elle, reste utilisable.'
                : 'Cette fiche n\'a pas pu être chargée.';
            this.bodyTarget.innerHTML = '<div class="p-10 text-center"><p class="text-sm text-rose-700" role="alert"></p>'
                + '<div class="mt-4 flex flex-wrap justify-center gap-2">'
                + '<button type="button" data-action="click->course-card#retry" class="btn btn-secondary min-h-[44px]">Réessayer</button>'
                + '<button type="button" data-action="click->course-card#close" data-card-close class="btn btn-secondary min-h-[44px]">Fermer</button>'
                + (offline ? '<a href="/offline" data-card-sync class="btn btn-secondary min-h-[44px]">Voir la synchronisation</a>' : '')
                + '</div></div>';
            this.bodyTarget.querySelector('[role="alert"]').textContent = message;
        }
        this.showLine();
    }

    // Pose apres chaque lecture de la fiche, et au-dessus du message quand elle n'a pas pu etre lue.
    showLine() {
        if (!this.line) return;
        const facts = JSON.parse(this.line);
        const block = document.createElement('section');
        block.dataset.cardLineFacts = '';
        block.className = 'border-b border-slate-200 bg-slate-50 px-5 py-3 text-sm sm:px-6';
        const add = (tag, className, text) => {
            const element = document.createElement(tag);
            element.className = className;
            element.textContent = text;
            block.append(element);
        };
        add('h2', 'font-semibold text-slate-900', facts.title);
        if (facts.store) add('p', 'text-slate-600', facts.store);
        facts.rows.forEach((row) => add('p', row.warn ? 'text-amber-800' : 'text-slate-700', row.text));
        // Sous la barre qui porte « Fermer »: elle reste la premiere, collee en haut.
        const bar = this.bodyTarget.querySelector('[data-card-bar]');
        if (bar) bar.after(block);
        else this.bodyTarget.prepend(block);
    }

    async retry() {
        this.bodyTarget.innerHTML = '<div class="p-10 text-center text-sm text-slate-500"><i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> Chargement…</div>';
        await this.load();
    }

    close() {
        this.isOpen = false;
        this.dialogTarget.classList.add('hidden');
        this.dialogTarget.classList.remove('flex');
        this.bodyTarget.innerHTML = '';
        document.documentElement.classList.remove('overflow-hidden');
        if (this.release) this.release();
        this.release = null;
        if (this.changed) {
            this.changed = false;
            window.dispatchEvent(new CustomEvent('course:changed', { detail: { touched: this.touched } }));
            this.touched = [];
        }
    }

    backdrop(event) {
        if (event.target === this.dialogTarget) this.close();
    }

    // Envoi d'un formulaire de la fiche (photo, contenance, nom, unite), puis relecture de la fiche.
    async submit(event) {
        const form = event.target.closest('form[data-card-form]');
        // Un formulaire qui demande d'abord une confirmation (suppression) a deja arrete cet envoi: il le
        // relancera une fois la question acceptee.
        if (!form || event.defaultPrevented) return;
        event.preventDefault();
        const message = form.querySelector('[data-card-message]') || this.bodyTarget.querySelector('[data-card-message]');
        const button = form.querySelector('button[type="submit"]');
        // Sans reseau: ce que la fiche sait garder (reglages, article, suppression, prix vu en rayon) attend sur
        // l'appareil.
        if (isOffline() && await this.keep(form, message)) return;
        if (button) button.disabled = true;
        const body = new FormData(form);
        try {
            const response = await fetch(form.action, { method: 'POST', body, headers: { 'X-Requested-With': 'XMLHttpRequest', [ACTION_HEADER]: actionId(form.action, body) } });
            if (response.status < 500) answered(form.action, body);
            const data = await response.json().catch(() => ({}));
            if (sessionExpired(response)) showSessionExpired();
            if (!response.ok) {
                if (message) {
                    message.textContent = data.error || 'Cet enregistrement a échoué.';
                    message.hidden = false;
                }
                return;
            }
            this.changed = true;
            const article = form.action.match(/\/(?:article|products)\/([0-9A-HJKMNP-TV-Z]{26})/);
            this.touched = [article ? article[1] : null, data.key, form.dataset.cardKey].filter(Boolean);
            // La fiche n'existe plus (son dernier article vient d'etre supprime): l'action effectuee est affichee.
            if (data.gone) {
                this.bodyTarget.innerHTML = '<div class="p-10 text-center"><p class="text-sm text-slate-700" role="status"></p>'
                    + '<div class="mt-4"><button type="button" data-action="click->course-card#close" data-card-close class="btn btn-secondary">Fermer</button></div></div>';
                this.bodyTarget.querySelector('[role="status"]').textContent = data.message || 'Cette fiche n\'existe plus.';
                this.bodyTarget.querySelector('[data-card-close]').focus();
                return;
            }
            // Un type de produit change peut avoir change de fiche: la nouvelle adresse est suivie.
            if (data.key && form.dataset.cardKey && data.key !== form.dataset.cardKey) {
                this.url = this.url.replace(form.dataset.cardKey, data.key);
            }
            await this.load();
            const notice = this.bodyTarget.querySelector('[data-card-notice]');
            if (notice && data.message) {
                notice.textContent = data.message;
                notice.hidden = false;
            }
        } catch (error) {
            // Reseau coupe en plein envoi: garde sur l'appareil quand la fiche sait le faire.
            if (isNetworkError(error) && await this.keep(form, message, actionId(form.action, body))) {
                answered(form.action, body);
                return;
            }
            if (message) {
                message.textContent = 'Le serveur ne répond pas : vérifiez la connexion.';
                message.hidden = false;
            }
        } finally {
            if (button) button.disabled = false;
        }
    }

    // Garde l'envoi d'un formulaire pour le retour du reseau (assets/lib/courses_card_queue.js). Faux: ce formulaire
    // demande le reseau, l'envoi normal continue (et dira son echec).
    async keep(form, message, id = null) {
        const kept = await keepCardForm(form, this.bodyTarget, id);
        if (!kept) return false;
        const zone = kept.error ? message : (this.bodyTarget.querySelector('[data-card-notice]') || message);
        if (message) message.hidden = true;
        if (zone && !(kept.kept && zone.dataset.pendingNotice !== undefined)) {
            zone.textContent = kept.text;
            zone.hidden = false;
        }
        if (kept.kept) {
            this.changed = true;
            this.touched = [form.dataset.cardKey].filter(Boolean);
            // Le reseau est peut-etre deja revenu: l'envoi est tente, sans attendre.
            if (!isOffline()) sendNow().then(() => { if (this.isOpen) this.load(); }, () => null);
        }
        return true;
    }

    // Un fichier choisi est envoye aussitot, sans bouton "Envoyer".
    autoSubmit(event) {
        const form = event.target.closest('form');
        if (form && event.target.files && event.target.files.length) form.requestSubmit();
    }

    // Ajout a la liste en cours depuis la fiche.
    async add(event) {
        const button = event.currentTarget;
        button.disabled = true;
        try {
            // Reponse perdue, puis bouton touche a nouveau: le meme ajout, compte une seule fois.
            const body = { key: button.dataset.key, article: button.dataset.article || '', quantity: 1, unit: button.dataset.unit || 'piece' };
            const response = await fetch(button.dataset.url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': button.dataset.token, 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ ...body, id: actionId(button.dataset.url, body) }),
            });
            if (response.status < 500) answered(button.dataset.url, body);
            if (sessionExpired(response)) showSessionExpired();
            if (!response.ok) throw new Error(String(response.status));
            this.changed = true;
            if (this.touched.length === 0) this.touched = [button.dataset.article, button.dataset.key].filter(Boolean);
            button.innerHTML = '<i class="fa-solid fa-check"></i> Ajouté à ma liste';
            // La ligne n'est pas exactement celle demandee (article disparu, quantite la plus grande atteinte).
            const { note } = await response.json().catch(() => ({}));
            const notice = this.bodyTarget.querySelector('[data-card-notice]');
            if (note && notice) {
                notice.textContent = note.message;
                notice.hidden = false;
            }
        } catch (error) {
            button.innerHTML = 'Ajout impossible';
        } finally {
            window.setTimeout(() => { button.disabled = false; }, 900);
        }
    }
}
