import { dayOf, frenchDay, today } from '../../lib/days';

// « Mes courses », le bloc « Bonnes affaires »: offres et prix bas sur les types habituels
// (App\Service\Course\CourseDeals). Les prix et leurs dates viennent avec la page; ce qui est en cours, a venir ou
// passe se lit au jour de l'appareil. Une partie du composant Alpine « courseShop » (assets/alpine/course_shop.js):
// « this » est le composant entier.
const SEEN = { ticket: 'ticket du ', shelf: 'vu en rayon le ', web: 'trouvé sur le web le ' };
const TINY = 0.00005;

export default {
    deals: { recent: 0, rows: [] },

    loadDeals(data) {
        if (data) this.deals = data;
        this.panelDay = today();
    },

    // Offre pas encore finie; prix releve depuis peu (un prix du web: le jour meme).
    dealAlive(deal) {
        if (deal.kind === 'offer') return dayOf(deal.to) >= this.panelDay;
        return this.panelDay - dayOf(deal.day) <= (deal.source === 'web' ? 0 : this.deals.recent);
    },

    dealStarted(deal) {
        return deal.kind !== 'offer' || dayOf(deal.from) <= this.panelDay;
    },

    // Plusieurs offres en cours pour le meme article dans le meme magasin: seule la moins chere compte, comme sur le
    // serveur (CoursePriceBook::latest()); a prix egal, celle qui dure le plus longtemps. L'autre revient quand
    // celle-ci finit.
    dealBeaten(deal, deals) {
        if (deal.kind !== 'offer' || !this.dealStarted(deal)) return false;
        return deals.some((one, index) => {
            if (one === deal || one.kind !== 'offer' || one.id !== deal.id || !this.dealStarted(one)) return false;
            if (Math.abs(one.price - deal.price) > TINY) return one.price < deal.price;
            return one.to > deal.to || (one.to === deal.to && index < deals.indexOf(deal));
        });
    },

    // Le prix le plus bas du type ailleurs que dans cette affaire: offres en cours, et derniers prix connus.
    dealCheaper(row, deal) {
        const offers = row.deals.filter((one) => one !== deal && one.kind === 'offer' && this.dealAlive(one) && this.dealStarted(one));
        const taken = [deal, ...offers].map((one) => one.id);
        const prices = row.prices.filter((one) => !taken.includes(one.id) && (one.source !== 'web' || dayOf(one.day) === this.panelDay));
        const best = [...offers, ...prices].reduce((low, one) => (low === null || one.price < low.price ? one : low), null);
        if (best === null || best.price >= deal.price - TINY) return '';
        return 'reste moins cher chez ' + best.store + ' : ' + best.text + ' (' + [best.article, best.kind === 'offer' ? 'offre jusqu\'au ' + frenchDay(best.to) : SEEN[best.source] + frenchDay(best.day)].filter(Boolean).join(', ') + ')';
    },

    dealWhen(deal) {
        if (deal.kind !== 'offer') return SEEN[deal.source] + frenchDay(deal.day) + ' · le plus bas relevé en 12 mois, hors promotions';
        return this.dealStarted(deal) ? 'offre jusqu\'au ' + frenchDay(deal.to) : 'à partir du ' + frenchDay(deal.from) + ', jusqu\'au ' + frenchDay(deal.to);
    },

    // Une ligne par type; ce qui est valable aujourd'hui d'abord, puis le plus grand ecart avec le dernier prix paye.
    get dealRows() {
        if (this.state && this.state.list.archived) return [];
        const rows = [];
        for (const row of this.deals.rows) {
            const item = this.catalogItem(row.key);
            const current = row.deals.filter((deal) => this.dealAlive(deal));
            const alive = current.filter((deal) => !this.dealBeaten(deal, current));
            if (!item || alive.length === 0) continue;
            const deals = alive.map((deal, index) => ({
                key: index + deal.id,
                saving: deal.saving,
                note: deal.note ? (deal.kind === 'offer' ? 'note de l\'offre : ' : '') + deal.note : '',
                store: deal.store,
                article: [deal.article, deal.other].filter(Boolean).join(' — '),
                when: this.dealWhen(deal),
                cheaper: this.dealCheaper(row, deal),
                started: this.dealStarted(deal),
                percent: deal.percent,
                add: item.named ? deal.add || null : null,
                // Ce que « Ajouter » ajoute, dit en entier: l'article precis, ou le type.
                what: item.named && deal.add && deal.article ? item.name + ' : ' + deal.article : item.name,
            })).sort((a, b) => b.started - a.started || b.percent - a.percent);
            rows.push({ key: row.key, item, name: item.name, image: item.image, last: row.last, deals });
        }
        return rows.sort((a, b) => b.deals[0].started - a.deals[0].started || b.deals[0].percent - a.deals[0].percent || a.name.localeCompare(b.name, 'fr'));
    },

    // « Ajouter » laisse la place a ce texte quand le type est deja a prendre: avec cet article, ou autrement.
    dealListed(row, deal) {
        const lines = this.listItems.filter((line) => line.key === row.key && !line.checked);
        if (lines.length === 0) return '';
        return !deal.add || lines.some((line) => line.article === deal.add.article) ? 'Déjà dans votre liste' : 'Type déjà dans votre liste';
    },

    // L'article precis de l'affaire (il se change ensuite sur la ligne de la liste); sans article precis, le type.
    async dealAdd(row, deal) {
        const ok = deal.add
            ? await this.call(this.urls.add, { list: this.state ? this.state.list.id : '', key: row.key, article: deal.add.article, quantity: 1, unit: deal.add.unit })
            : await this.add(row.item);
        if (ok && ok !== 'note') this.say('« ' + deal.what + ' » ajouté à votre liste.');
    },
};
