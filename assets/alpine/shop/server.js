import { during, dated } from '../../lib/exchanges';
import { sessionExpired, showSessionExpired } from '../../lib/session';
import * as offlineQueue from '../../lib/offline';
import { ZERO } from './shared';

// « Mes courses », l'envoi au serveur: un geste part en JSON vers App\Controller\CourseShopController, avec le
// jeton de l'ecran (renouvele une fois s'il a expire); la reponse est la liste a jour. Messages a l'ecran (say).
// Une partie du composant Alpine « courseShop » (assets/alpine/course_shop.js): « this » est le composant entier.
export default {
    call(url, body) {
        // L'heure du geste est celle ou il est fait, pas celle ou il part (d'autres peuvent etre en route).
        if (url === this.urls.add || /\/items\/[^/?#]+$/.test(url)) body = { at: new Date().toISOString(), ...body };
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

    // Un geste part au serveur, sauf sans reseau (ou tant que des actions plus anciennes attendent): il est alors
    // applique a l'ecran et garde dans l'appareil, dans l'ordre. Ce qui ne se rejoue pas (terminer, tout decocher,
    // prix du jour...) demande le reseau.
    async dispatch(url, body) {
        // Premier produit ajoute sans reseau, sans liste en cours: la liste est creee sur l'appareil.
        if (!this.state && this.offline && this.queueReady && url === this.urls.add && body && (body.key || body.label)) {
            if (!(await this.createLocalList(''))) return false;
        }
        // Un geste recoit son identifiant avant de partir: si la reponse se perd, il est renvoye (ou garde dans la
        // file) sous le meme identifiant, et le serveur ne l'applique qu'une fois (CourseShopController::add et item).
        if (body && body.at) body = { ...body, at: dated(body.at) };
        if (url === this.urls.add && body && !body.id) body = { ...body, id: this.gestureId() };
        if (body && body.taken) body = await this.wholeGesture(body);
        const gestures = this.toGestures(url, body);
        if (gestures && /\/items\/[^/?#]+$/.test(url)) {
            // La quantite que l'ecran montre: une coche, un retrait ou un changement d'unite vaut pour elle, en ligne comme
            // sans reseau.
            const { shown } = gestures.find((one) => ['check', 'remove', 'unit'].includes(one.op)) || {};
            body = { ...body, ids: Object.fromEntries(gestures.map((one) => [one.op, one.id])), ...(shown ? { shown } : {}) };
        }
        // Le nom de la ligne, pour le message du serveur si elle a ete retiree entre-temps.
        const line = this.listItems.find((row) => url.endsWith('/items/' + row.id));
        if (line && line.name) body = { ...body, label: line.name };
        const added = url === this.urls.add && body && body.key ? this.catalogItem(body.key) : null;
        if (added && added.name) body = { ...body, name: added.name };
        // La part d'un ajout fait sans reseau (« own »): seule la file sait le dire au serveur.
        const waiting = this.offline || this.pendingCount > 0 || Boolean(gestures && line && line.own);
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
        [url, body] = await this.realIds(url, body);
        if (url.includes('/tmp-')) {
            this.say('Votre liste n\'est pas encore enregistrée sur le serveur : réessayez dans un instant.', true);
            return false;
        }
        return this.send(url, body, gestures);
    },

    // L'adresse et le corps d'un geste sont faits au moment du geste: la liste ou la ligne pouvait encore porter son
    // identifiant provisoire, que l'envoi de la file a remplace depuis.
    async realIds(url, body) {
        if (!this.queueReady) return [url, body];
        const ids = await offlineQueue.knownIds().catch(() => ({}));
        const real = (id) => ids[id] || id;
        const changed = Object.fromEntries(['list', 'article', 'with'].filter((name) => body && body[name] && ids[body[name]]).map((name) => [name, real(body[name])]));
        if (body && body.lines) changed.lines = body.lines.map((line) => ({ ...line, id: real(line.id) }));
        return [url.split('/').map(real).join('/'), body ? { ...body, ...changed } : body];
    },

    async post(url, body, headers = {}) {
        const response = await during(() => fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': this.token, 'X-Requested-With': 'XMLHttpRequest', ...headers },
            // « now »: l'heure de l'appareil au depart; le serveur ramene « at » a son horloge.
            body: JSON.stringify(body && body.at ? { ...body, now: new Date().toISOString() } : (body || {})),
            // Mauvais reseau en magasin: sans reponse au bout de vingt secondes, le geste est traite comme sans reseau.
            signal: typeof AbortSignal !== 'undefined' && AbortSignal.timeout ? AbortSignal.timeout(20000) : undefined,
        }));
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
            // 502, 503, 504 sans « error »: seul le serveur web repond (redemarrage), ou la base est occupee et rien n'a
            // ete ecrit (CourseListWriteSubscriber). Traite comme une absence de reseau.
            if (response.status >= 502 && response.status <= 504 && !data.error) throw new Error('Application injoignable');
            this.offline = false;
            // Le geste est rejoue une fois avec un jeton neuf: rien a refaire a la main.
            if (response.status === 403 && data.stale && await this.renewToken()) {
                ({ response, data } = await this.post(url, body));
            }
        } catch (error) {
            // Reseau coupe: le geste est garde dans l'appareil s'il peut se rejouer plus tard.
            this.offline = true;
            // Sans reponse, rien n'indique si le serveur a recu le geste (delai depasse, ou connexion coupee apres
            // l'envoi). Il porte son identifiant: rejoue, le serveur ne l'applique pas une seconde fois. Premier
            // produit, sans liste en cours: le serveur a peut-etre cree la liste. Celle de l'appareil porte
            // l'identifiant de cet ajout (« first »): a l'envoi, elles n'en font qu'une.
            if (!this.state && this.queueReady && url === this.urls.add && body && (body.key || body.label)) {
                if (!(await this.createLocalList('', body.id))) return false;
                gestures = this.toGestures(url, body);
            }
            if (gestures && this.queueReady) return this.enqueue(gestures);
            if (body && body.lines) this.asked = { id: body.id, screen: this.askedScreen(body) };
            this.say('Le serveur ne répond pas : vérifiez la connexion, puis vérifiez votre liste.', true);
            return false;
        }
        // Le serveur a repondu: quoi qu'il arrive ensuite, le geste n'est pas remis en file (il serait fait deux fois).
        if (sessionExpired(response)) {
            showSessionExpired();
            return false;
        }
        if (!response.ok) {
            this.say(data.error || 'Cette action n\'a pas pu être enregistrée. Rechargez la page et réessayez.', true);
            // Refuse: la liste a pu changer ailleurs (archivee...), elle est relue une fois ce geste termine.
            if (response.status === 422) this.queue.then(() => this.comeBack());
            return false;
        }
        if (!data || !Array.isArray(data.items)) {
            this.say('La réponse du serveur n\'a pas pu être lue : rechargez la page pour voir votre liste.', true);
            return false;
        }
        const first = this.state === null;
        // Ligne retiree ailleurs entre-temps, article demande disparu: dit comme pour un geste fait sans reseau.
        const { note, ...state } = data;
        if (note) this.note(note);
        this.state = state;
        this.version = data.version !== undefined ? data.version : this.version;
        this.snapshot();
        // Une case cochee entre-temps, dont la reponse n'est pas encore revenue, reste cochee a l'ecran. Une coche refusee
        // montre la ligne du serveur.
        const refused = (item) => Boolean(note) && note.reason === 'conflict' && url.endsWith('/items/' + item.id);
        for (const item of this.state.items) {
            if (item.id in this.pendingChecks && !refused(item)) item.checked = this.pendingChecks[item.id];
        }
        if (first) this.remember();
        this.fixReading();
        return note ? 'note' : true;
    },

    listUrl(suffix) {
        return this.urls.list.replace(ZERO, this.state.list.id) + (suffix || '');
    },

    say(text, error) {
        window.clearTimeout(this.toastTimer);
        this.toast = { text, error: Boolean(error) };
        this.toastTimer = window.setTimeout(() => { this.toast = null; }, error ? 7000 : 2600);
    },
};
