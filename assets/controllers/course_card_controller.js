/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { sessionExpired, showSessionExpired } from '../lib/session';
import { holdFocus } from '../lib/dialog';

// Fenetre de la fiche d'un produit (App\Controller\CourseCardController). Elle est posee une fois par
// page (templates/courses/_card_modal.html.twig) et s'ouvre depuis n'importe quel lien portant
// data-card-url: la fiche est demandee au serveur et affichee par-dessus la page, sans la quitter.
// Sans JavaScript, ou avec Ctrl+clic, le meme lien ouvre la fiche en page complete.
// Les formulaires de la fiche marques data-card-form sont envoyes d'ici, puis la fiche est relue.
export default class extends Controller {
    static targets = ['dialog', 'body'];

    connect() {
        this.changed = false;
        this.isOpen = false;
        this.onClick = (event) => {
            const link = event.target.closest('[data-card-url]');
            if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.button === 1) return;
            event.preventDefault();
            this.open(link.dataset.cardUrl);
        };
        this.onKey = (event) => {
            if (event.key === 'Escape' && this.isOpen) this.close();
        };
        document.addEventListener('click', this.onClick);
        document.addEventListener('keydown', this.onKey);
    }

    disconnect() {
        document.removeEventListener('click', this.onClick);
        document.removeEventListener('keydown', this.onKey);
    }

    async open(url) {
        this.url = url;
        // Une fiche ouverte depuis une autre fiche: le focus reviendra a l'element d'origine, hors de la fenetre.
        if (!this.release) this.release = holdFocus(this.dialogTarget, null);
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
        try {
            const response = await fetch(this.url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (sessionExpired(response)) showSessionExpired(false);
            if (!response.ok) throw new Error(String(response.status));
            this.bodyTarget.innerHTML = await response.text();
        } catch (error) {
            // Un echec de reseau (TypeError de fetch) ou un appareil hors ligne: le dire, plutot qu'une erreur vague.
            const offline = !window.navigator.onLine || error instanceof TypeError;
            const message = offline
                ? 'Vous êtes hors réseau : cette fiche a besoin de la connexion. Elle sera disponible dès son retour ; la liste, elle, reste utilisable.'
                : 'Cette fiche n\'a pas pu être chargée.';
            this.bodyTarget.innerHTML = '<div class="p-10 text-center"><p class="text-sm text-rose-700" role="alert"></p>'
                + '<div class="mt-4 flex justify-center gap-2">'
                + '<button type="button" data-action="click->course-card#retry" class="btn btn-secondary">Réessayer</button>'
                + '<button type="button" data-action="click->course-card#close" data-card-close class="btn btn-secondary">Fermer</button></div></div>';
            this.bodyTarget.querySelector('[role="alert"]').textContent = message;
        }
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
            window.dispatchEvent(new CustomEvent('course:changed'));
        }
    }

    backdrop(event) {
        if (event.target === this.dialogTarget) this.close();
    }

    // Envoi d'un formulaire de la fiche (photo, contenance, nom, unite), puis relecture de la fiche.
    async submit(event) {
        const form = event.target.closest('form[data-card-form]');
        if (!form) return;
        event.preventDefault();
        const message = form.querySelector('[data-card-message]') || this.bodyTarget.querySelector('[data-card-message]');
        const button = form.querySelector('button[type="submit"]');
        if (button) button.disabled = true;
        try {
            const response = await fetch(form.action, { method: 'POST', body: new FormData(form), headers: { 'X-Requested-With': 'XMLHttpRequest' } });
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
            // Un nom usuel change peut avoir change de fiche: on suit la nouvelle adresse.
            if (data.key && form.dataset.cardKey && data.key !== form.dataset.cardKey) {
                this.url = this.url.replace(form.dataset.cardKey, data.key);
            }
            await this.load();
        } catch (error) {
            if (message) {
                message.textContent = 'Le serveur ne répond pas : vérifiez la connexion.';
                message.hidden = false;
            }
        } finally {
            if (button) button.disabled = false;
        }
    }

    // Un fichier choisi part aussitot: pas de bouton "Envoyer" a chercher.
    autoSubmit(event) {
        const form = event.target.closest('form');
        if (form && event.target.files && event.target.files.length) form.requestSubmit();
    }

    // Ajout a la liste en cours depuis la fiche.
    async add(event) {
        const button = event.currentTarget;
        button.disabled = true;
        try {
            const response = await fetch(button.dataset.url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': button.dataset.token, 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ key: button.dataset.key, article: button.dataset.article || '', quantity: 1, unit: button.dataset.unit || 'piece' }),
            });
            if (sessionExpired(response)) showSessionExpired();
            if (!response.ok) throw new Error(String(response.status));
            this.changed = true;
            button.innerHTML = '<i class="fa-solid fa-check"></i> Ajouté à ma liste';
        } catch (error) {
            button.innerHTML = 'Ajout impossible';
        } finally {
            window.setTimeout(() => { button.disabled = false; }, 900);
        }
    }
}
