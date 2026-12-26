import { sessionExpired, showSessionExpired } from '../../lib/session';
import { defaultUntil, lastStore, rememberStore, shelfBody, shelfProblem, today } from '../../lib/shelf';
import { ACTION_HEADER, actionId, answered, isNetworkError, notKept, queueAction } from '../../lib/courses_queue';
import { ZERO } from './shared';

// « Mes courses », le prix vu en rayon: un article precis, un magasin, un prix, une promotion eventuelle.
// Une partie du composant Alpine « courseShop » (assets/alpine/course_shop.js): « this » est le composant entier.
export default {
    // Saisie en deux gestes depuis une ligne de la liste en mode « En magasin »: le bouton « Prix vu en rayon » (icone
    // d'etiquette) de la ligne, puis le prix. Un prix vu en rayon porte sur un article precis et un magasin (le magasin
    // du bloc). Une ligne n'ayant qu'un nom usuel fait d'abord choisir l'article; une ligne hors catalogue ne propose
    // pas la saisie.
    canShelf(line) {
        return Boolean(line && line.key && !line.free && this.shelfUrl !== '');
    },

    // Articles parmi lesquels choisir pour une ligne: celui qui est fixe, sinon ceux du nom usuel (catalogue de la
    // config).
    shelfArticles(line) {
        const item = this.catalogItem(line.key);
        const all = item ? item.articles : [];
        return line.article ? all.filter((article) => article.id === line.article) : all;
    },

    openShelf(line, store) {
        if (!this.canShelf(line)) return;
        let articles = this.shelfArticles(line);
        if (articles.length === 0 && line.article) articles = [{ id: line.article, name: line.name }];
        if (articles.length === 0) {
            this.say('Cette ligne n\'a pas d\'article précis auquel rattacher un prix : ouvrez sa fiche.', true);
            return;
        }
        const known = store ? this.stores.some((row) => row.id === store) : false;
        const last = lastStore();
        this.shelf = {
            open: true, busy: false, error: '',
            step: articles.length > 1 ? 'article' : 'form',
            choices: articles,
            article: articles.length === 1 ? articles[0].id : '',
            articleName: articles.length === 1 ? (articles[0].name || line.name) : '',
            stores: this.stores,
            store: known ? store : (this.stores.some((row) => row.id === last) ? last : ''),
            fixedStore: known,
            price: '', unit: '', promo: false, until: '',
            // Contenu lu sur l'etiquette, choisi « Pour ce prix seulement » ({ count, each, unit, text }), ou null.
            content: null,
        };
    },

    chooseShelfArticle(article) {
        this.shelf.article = article.id;
        this.shelf.articleName = article.name;
        this.shelf.step = 'form';
    },

    closeShelf() {
        this.shelf.open = false;
    },

    // Cocher « promotion » propose la fin: aujourd'hui + 7 jours.
    shelfPromo() {
        this.shelf.until = this.shelf.promo ? (this.shelf.until || defaultUntil()) : '';
    },

    shelfToday() {
        return today();
    },

    async saveShelf() {
        const shelf = this.shelf;
        // Un second appui pendant l'enregistrement ne note pas deux prix.
        if (shelf.busy) return;
        const problem = shelfProblem(shelf);
        if (problem) {
            shelf.error = problem;
            return;
        }
        // Sans reseau (ou tant que des actions plus anciennes attendent): le prix est garde sur l'appareil, date de
        // l'instant ou il est note, et part au retour du reseau.
        if (this.queueReady && (this.offline || this.pendingCount > 0)) {
            shelf.busy = true;
            await this.keepShelf();
            shelf.busy = false;
            return;
        }
        if (this.offline) {
            shelf.error = 'Un prix vu en rayon demande le réseau : réessayez dès que la connexion est revenue.';
            return;
        }
        shelf.busy = true;
        shelf.error = '';
        const url = this.shelfUrl.replace(ZERO, shelf.article);
        const body = shelfBody(shelf);
        const id = actionId(url, body);
        try {
            let { response, data } = await this.post(url, body, { [ACTION_HEADER]: id });
            if (response.status === 403 && await this.renewToken()) {
                ({ response, data } = await this.post(url, body, { [ACTION_HEADER]: id }));
            }
            if (response.status < 500) answered(url, body);
            if (sessionExpired(response)) {
                showSessionExpired();
                return;
            }
            if (!response.ok) {
                shelf.error = response.status === 404 ? 'Cet article n\'existe plus : rechargez la page.'
                    : (response.status === 403 ? 'Jeton de sécurité périmé : rechargez la page.' : (data.error || 'Le prix n\'a pas pu être enregistré.'));
                return;
            }
            rememberStore(shelf.store);
            this.say(data.message || 'Prix enregistré.');
            shelf.open = false;
            // Les prix ont change: la liste est relue.
            await this.comeBack();
        } catch (error) {
            this.offline = !window.navigator.onLine;
            // Reseau coupe, ou reponse perdue: garde sous le meme identifiant, le prix n'est pas enregistre deux fois.
            if (this.queueReady && isNetworkError(error)) {
                this.offline = true;
                answered(url, body);
                await this.keepShelf(id);
                return;
            }
            shelf.error = 'Le serveur ne répond pas : vérifiez la connexion, puis réessayez.';
        } finally {
            shelf.busy = false;
        }
    },

    // Le prix saisi est garde dans la file de l'appareil (assets/lib/offline.js), avec l'heure du geste.
    async keepShelf(id = null) {
        const shelf = this.shelf;
        try {
            await queueAction({ op: 'shelf.price', product: shelf.article, label: shelf.articleName || '', ...shelfBody(shelf), ...(id ? { id } : {}) });
        } catch (error) {
            shelf.error = await notKept('Ce prix n\'a pas pu être gardé sur cet appareil', error);
            return;
        }
        rememberStore(shelf.store);
        shelf.open = false;
        await this.recount();
        this.say('Prix gardé sur cet appareil : il sera envoyé au retour du réseau, daté de maintenant.');
        if (!this.offline) this.scheduleFlush();
    },
};
