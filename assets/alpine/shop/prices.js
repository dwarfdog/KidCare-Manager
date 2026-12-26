import { sessionExpired, showSessionExpired } from '../../lib/session';
import { today as isoToday } from '../../lib/shelf';
import { decimalText, withSymbol } from '../../lib/money-text';

// « Mes courses », les prix du jour cherches par Claude (mode avance des reglages): choix des magasins, suivi de la
// recherche, resultat et reponse de l'utilisateur. Rien ne compte dans la liste avant sa reponse, et un prix accepte
// ne vaut que le jour meme (App\Service\Course\CourseDayPriceResult).
// Une partie du composant Alpine « courseShop » (assets/alpine/course_shop.js): « this » est le composant entier.
/**
 * Les prix joints par le serveur pour apres la fin des offres (« later »: [{ from: premier jour, prices... }], du plus
 * proche au plus lointain, App\Service\Course\CourseOfferEnds): ceux qui valent ce jour-la (now, ou null), et ceux qui
 * viendront encore.
 */
export const pricesOn = (later, day) => ({ now: (later || []).filter((one) => one.from <= day).pop() || null, later: (later || []).filter((one) => one.from > day) });

export default {
    // Ce que la recherche demanderait (magasins, lignes, estimation haute du cout), ou null tant qu'il n'est pas lu.
    priceOffer: null,
    resultDialog: false,
    priceResult: null,
    // Prix coches dans le resultat (identifiants), et l'avant / apres recalcule pour eux.
    priceKept: [],
    priceEffectBusy: false,
    priceEffectAsked: 0,
    priceEffectTimer: null,

    dollars(value) {
        // Un maximum s'arrondit au-dessus.
        return withSymbol(decimalText(Math.ceil(Number((value * 100).toFixed(4))) / 100), '$');
    },

    async readPrices(suffix) {
        if (this.offline) {
            this.say('Hors ligne : les prix du jour demandent le réseau. Ils seront accessibles à son retour.', true);
            return null;
        }
        try {
            const response = await fetch(this.listUrl(suffix), { headers: { 'X-Requested-With': 'XMLHttpRequest' }, cache: 'no-store' });
            if (sessionExpired(response)) {
                showSessionExpired(false);
                return null;
            }
            const data = await response.json();
            if (response.ok) return data;
            this.say(data.error || 'Les prix du jour n\'ont pas pu être lus.', true);
        } catch (error) {
            this.say('Le serveur ne répond pas : les prix du jour demandent le réseau.', true);
        }
        return null;
    },

    async openPrices() {
        // Une liste creee ou changee sans reseau part d'abord: la recherche porte sur la liste du serveur.
        if (!this.offline && this.pendingCount > 0) await this.flush();
        const offer = await this.readPrices('/prices');
        if (!offer) return;
        this.priceOffer = offer;
        // Coches au depart: les seuls magasins du parcours conseille. La recherche se paie par magasin; les autres se
        // cochent a la main.
        const advised = this.plan.routes[this.plan.advised - 1];
        const route = advised ? advised.stores.map((store) => store.id) : [];
        this.priceStores = offer.shops.filter((shop) => route.includes(shop.id)).slice(0, offer.most).map((shop) => shop.id);
        this.priceDialog = true;
    },

    get priceShops() {
        return this.priceOffer ? this.priceOffer.shops.filter((shop) => this.priceStores.includes(shop.id)) : [];
    },

    get priceMax() {
        return this.priceShops.reduce((sum, shop) => sum + shop.max, 0);
    },

    // Lignes connues dans aucune des enseignes cochees: nommees, pas demandees.
    get priceLeft() {
        const asked = new Set(this.priceShops.flatMap((shop) => shop.lines));
        return this.priceOffer ? this.priceOffer.lines.filter((line) => !asked.has(line.id)).map((line) => line.name) : [];
    },

    get priceLeftText() {
        const count = this.priceLeft.length;
        return count + ' article' + (count > 1 ? 's ne sont connus' : ' n\'est connu') + ' dans aucune de ces enseignes : ' + (count > 1 ? 'ils ne sont pas demandés' : 'il n\'est pas demandé') + ' (' + this.priceLeft.join(', ') + ').';
    },

    get priceFreeText() {
        const free = this.priceOffer ? this.priceOffer.free : [];
        return free.length + ' article' + (free.length > 1 ? 's' : '') + ' hors catalogue, non demandé' + (free.length > 1 ? 's' : '') + ' (' + free.join(', ') + ').';
    },

    // Le budget du mois: chaque demande reserve son estimation haute et n'est pas lancee s'il n'en reste pas assez.
    get priceBudgetText() {
        if (!this.priceOffer) return '';
        if (this.priceOffer.limit === null) return 'Aucun budget Claude n\'est actif sur ce compte : la recherche ne sera pas lancée.';
        return this.priceMax > this.priceOffer.remaining
            ? 'Il reste ' + this.dollars(this.priceOffer.remaining) + ' sur votre budget Claude du mois : les magasins dont l\'estimation haute le dépasse ne seront pas interrogés.' : '';
    },

    async launchPrices() {
        this.priceDialog = false;
        if (await this.call(this.listUrl('/prices'), { stores: this.priceStores })) {
            this.poll();
        }
    },

    poll() {
        window.clearInterval(this.poller);
        this.poller = window.setInterval(async () => {
            try {
                const response = await fetch(this.listUrl('/state'), { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                if (sessionExpired(response)) {
                    window.clearInterval(this.poller);
                    showSessionExpired(false);
                }
                if (!response.ok) return;
                const data = await response.json();
                if (!data.list || data.list.refreshing || response.headers.has('X-Copie')) return;
                window.clearInterval(this.poller);
                // Aucun prix de la liste n'a change: seul le compte rendu de la recherche est repris.
                if (this.state && this.state.list.id === data.list.id) {
                    ['refreshing', 'refreshedAt', 'note', 'dayPrices'].forEach((key) => { this.state.list[key] = data.list[key]; });
                }
                if (data.list.dayPrices && this.mode === 'prepare' && !this.shelf.open) this.openResult();
            } catch (error) { /* Nouvel essai au prochain tour. */ }
        }, 6000);
    },

    async openResult() {
        const result = await this.readPrices('/prices/result');
        if (!result) return;
        this.priceResult = result;
        window.clearTimeout(this.priceEffectTimer);
        this.priceEffectAsked += 1;
        this.priceEffectBusy = false;
        this.priceKept = result.shops.flatMap((shop) => shop.found.filter((row) => row.kept).map((row) => row.id));
        this.resultDialog = true;
    },

    // Un prix coche ou decoche: l'avant / apres est refait par le serveur, avec les seuls prix coches.
    keepPrice(id, keep) {
        this.priceKept = keep ? [...this.priceKept, id] : this.priceKept.filter((one) => one !== id);
        window.clearTimeout(this.priceEffectTimer);
        this.priceEffectBusy = true;
        this.priceEffectAsked += 1;
        const asked = this.priceEffectAsked;
        this.priceEffectTimer = window.setTimeout(async () => {
            const result = await this.readPrices('/prices/result?kept=' + this.priceKept.join(','));
            // Une autre case a change entre-temps, ou une autre recherche a remplace celle-ci.
            if (asked !== this.priceEffectAsked) return;
            this.priceEffectBusy = false;
            if (result && result.search !== this.priceResult.search) {
                this.openResult();
                return;
            }
            this.priceResult.effect = result ? result.effect : null;
            this.priceResult.effectFailed = !result;
        }, 300);
    },

    // Reponse deja donnee, et cases inchangees depuis: rien a enregistrer.
    get priceSame() {
        if (!this.priceResult || this.priceResult.status === 'waiting') return false;
        const saved = this.priceResult.shops.flatMap((shop) => shop.found.filter((row) => row.kept).map((row) => row.id));
        return saved.length === this.priceKept.length && saved.every((id) => this.priceKept.includes(id));
    },

    // keep: les prix retenus; les autres sont gardes comme refuses. La reponse se change jusqu'au soir.
    async decidePrices(keep) {
        const accept = keep.length > 0;
        // Des prix retenus auparavant ne comptent plus: la liste et le catalogue changent aussi.
        const changes = accept || this.priceResult.status === 'accepted';
        const done = await this.call(this.listUrl('/prices/decision'), { search: this.priceResult.search, keep: [...keep] });
        if (!done) return;
        this.resultDialog = false;
        // La liste ajustee est celle que la fenetre annoncait: le parcours conseille avec ces prix.
        if (changes) this.reading = this.advisedReading();
        this.say(accept ? (keep.length > 1 ? 'Les ' + keep.length + ' prix cochés comptent' : 'Le prix coché compte') + ' dans votre liste, aujourd\'hui seulement.' : 'Aucun de ces prix ne compte' + (changes ? ' plus' : '') + ' dans votre liste.');
        // Le catalogue montre les memes prix que la liste.
        if (changes) this.refreshCatalogue();
    },

    // « Lidl Exempleville · Combino · 500 g · 0,89 € ».
    priceSideText(side) {
        return [side.store, side.article, side.sold].filter(Boolean).join(' · ');
    },

    priceChangeText(change) {
        return {
            store: 'Change de magasin',
            article: 'Change d\'article',
            price: 'Même magasin, même article : le prix a changé',
            new: 'Compté seulement après l\'ajustement',
            lost: 'Ne serait plus compté après l\'ajustement',
        }[change.kind];
    },

    savingText(value) {
        if (Math.abs(value) < 0.005) return 'aucune économie';
        return value > 0 ? this.money(value) + ' économisés' : this.money(-value) + ' de plus';
    },

    // Copie de la liste d'un autre jour (sans reseau, ou page laissee ouverte): ses prix du web ne comptent plus, les
    // prix releves par l'utilisateur, gardes a cote (« recorded »), reprennent leur place. Ses offres finies depuis ne
    // comptent plus non plus: les prix d'apres leur fin (« later ») les remplacent.
    dropPastPrices() {
        const today = isoToday();
        if (!this.state || !this.state.day || this.state.day === today) return;
        this.state.list.dayPrices = null;
        this.state.items.forEach((line) => {
            const { now, later } = pricesOn(line.later, today);
            const prices = now || line.recorded;
            if (!prices) return;
            const { from, ...sides } = prices;
            Object.assign(line, sides, { recorded: null, later });
            this.state.repriced = true;
        });
    },
};
