import { sessionExpired, showSessionExpired } from '../../lib/session';
import { ZERO } from './shared';

// « Mes courses », l'envoi au serveur: un geste part en JSON vers App\Controller\CourseShopController, avec le
// jeton de l'ecran (renouvele une fois s'il a expire); la reponse est la liste a jour. Messages a l'ecran (say).
// Une partie du composant Alpine « courseShop » (assets/alpine/course_shop.js): « this » est le composant entier.
export default {
    call(url, body) {
        this.waiting += 1;
        this.busy = true;
        const run = () => this.dispatch(url, body).finally(() => {
            this.waiting -= 1;
            this.busy = this.waiting > 0;
        });
        const result = this.queue.then(run, run);
        this.queue = result.then(() => null, () => null);
        return result;
    },

    // Un geste part au serveur, sauf sans reseau (ou tant que des gestes plus anciens attendent): il est alors
    // applique a l'ecran et garde dans l'appareil, dans l'ordre. Ce qui ne se rejoue pas (renommer, terminer,
    // prix du jour...) demande le reseau.
    async dispatch(url, body) {
        const gestures = this.toGestures(url, body);
        const waiting = this.offline || this.pendingCount > 0;
        if (gestures && this.queueReady && waiting) {
            return this.enqueue(gestures);
        }
        if (waiting && this.queueReady) {
            // Les gestes plus anciens partent d'abord: sinon celui-ci passerait avant eux.
            if (this.offline || !(await this.flush())) {
                this.say('Cette action demande le réseau : elle sera possible à la reconnexion.', true);
                return false;
            }
        }
        return this.send(url, body, gestures);
    },

    async post(url, body) {
        const response = await fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': this.token, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(body || {}),
            // Mauvais reseau en magasin: sans reponse au bout de vingt secondes, le geste est traite comme sans reseau.
            signal: typeof AbortSignal !== 'undefined' && AbortSignal.timeout ? AbortSignal.timeout(20000) : undefined,
        });
        return { response, data: await response.json().catch(() => ({})) };
    },

    // Jeton de securite neuf, quand celui de la page n'a plus cours (session renouvelee entre-temps).
    async renewToken() {
        try {
            const response = await fetch(this.urls.token, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (sessionExpired(response)) showSessionExpired();
            if (!response.ok) return false;
            const data = await response.json();
            if (!data.token) return false;
            this.token = data.token;
            return true;
        } catch (error) {
            return false;
        }
    },

    async send(url, body, gestures) {
        let response;
        let data;
        try {
            ({ response, data } = await this.post(url, body));
            this.offline = false;
            // Le geste est rejoue une fois avec un jeton neuf: rien a refaire a la main.
            if (response.status === 403 && data.stale && await this.renewToken()) {
                ({ response, data } = await this.post(url, body));
            }
        } catch (error) {
            // Reseau coupe: le geste est garde dans l'appareil s'il peut se rejouer plus tard.
            this.offline = true;
            // Sans reponse (delai depasse), on ne sait pas si le serveur a recu l'ajout: le rejouer pourrait le doubler.
            const unknown = error && (error.name === 'TimeoutError' || error.name === 'AbortError');
            if (gestures && this.queueReady && !(unknown && gestures.some((one) => one.op === 'add'))) return this.enqueue(gestures);
            this.say(gestures ? 'Le serveur ne répond pas : vérifiez la connexion, puis vérifiez votre liste.' : 'Cette action demande le réseau : elle sera possible à la reconnexion.', true);
            return false;
        }
        // Le serveur a repondu: quoi qu'il arrive ensuite, le geste n'est pas remis en file (il serait fait deux fois).
        if (sessionExpired(response)) {
            showSessionExpired();
            return false;
        }
        if (!response.ok) {
            this.say(data.error || 'Cette action n\'a pas pu être enregistrée. Rechargez la page et réessayez.', true);
            return false;
        }
        if (!data || !Array.isArray(data.items)) {
            this.say('La réponse du serveur n\'a pas pu être lue : rechargez la page pour voir votre liste.', true);
            return false;
        }
        const first = this.state === null;
        this.state = data;
        this.version = data.version !== undefined ? data.version : this.version;
        this.snapshot();
        // Une case cochee entre-temps, dont la reponse n'est pas encore revenue, reste cochee a l'ecran.
        for (const item of this.state.items) {
            if (item.id in this.pendingChecks) item.checked = this.pendingChecks[item.id];
        }
        if (first) this.remember();
        this.fixReading();
        return true;
    },

    listUrl(suffix) {
        return this.urls.list.replace(ZERO, this.state.list.id) + (suffix || '');
    },

    // Adresse de synchronisation (config.urls.sync), l'identifiant de la liste remplaçant l'identifiant nul.
    syncUrl() {
        return this.urls.sync ? this.urls.sync.replace(ZERO, this.state.list.id) : this.listUrl('/sync');
    },

    say(text, error) {
        window.clearTimeout(this.toastTimer);
        this.toast = { text, error: Boolean(error) };
        this.toastTimer = window.setTimeout(() => { this.toast = null; }, error ? 7000 : 2600);
    },
};
