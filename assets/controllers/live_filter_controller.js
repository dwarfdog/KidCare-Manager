/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { sessionExpired, showSessionExpired } from '../lib/session';

/*
 * Recherche faite par le serveur (longue liste en pages), pendant la frappe: la page repondue est lue, et seules ses
 * zones data-live-region sont remplacees. Le champ n'est jamais redessine ni la page rechargee: il garde le focus, son
 * curseur et ce qui a ete tape entre-temps.
 *
 *   <form method="get" data-live-filter-target="form"> <input data-live-filter-target="input" data-action="input->live-filter#typed">
 *   <section data-live-region="liste">...</section>
 */
const WAIT = 350;

export default class extends Controller {
    static targets = ['form', 'input'];

    disconnect() {
        clearTimeout(this.timer);
        if (this.request) this.request.abort();
    }

    typed() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.load(), WAIT);
    }

    // Entree dans le champ: tout de suite, et sur place. Le bouton « Appliquer les filtres » envoie le formulaire
    // normalement.
    submit(event) {
        if (document.activeElement !== this.inputTarget) return;
        event.preventDefault();
        clearTimeout(this.timer);
        this.load();
    }

    async load() {
        // Seule la derniere demande compte.
        if (this.request) this.request.abort();
        const request = this.request = new AbortController();
        const url = new URL(this.formTarget.action, window.location.href);
        url.search = new URLSearchParams([...new FormData(this.formTarget)].filter(([, value]) => value !== '')).toString();
        try {
            const response = await fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, signal: request.signal });
            if (sessionExpired(response)) {
                showSessionExpired(false);
                return;
            }
            if (!response.ok) throw new Error(String(response.status));
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            if (request.signal.aborted) return;
            this.element.querySelectorAll('[data-live-region]').forEach((zone) => {
                const fresh = page.querySelector('[data-live-region="' + zone.dataset.liveRegion + '"]');
                if (fresh) zone.replaceWith(document.importNode(fresh, true));
            });
            window.history.replaceState(window.history.state, '', url.pathname + url.search);
            this.dispatch('loaded');
        } catch (error) {
            if (error.name === 'AbortError') return;
            const status = this.element.querySelector('[data-live-status]');
            if (status) status.textContent = 'La recherche n\'a pas pu être faite : vérifiez la connexion, puis réessayez.';
            return;
        }
        const status = this.element.querySelector('[data-live-status]');
        if (status) status.textContent = '';
    }
}
