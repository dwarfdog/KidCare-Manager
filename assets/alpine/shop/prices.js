import { sessionExpired, showSessionExpired } from '../../lib/session';

// « Mes courses », les prix du jour cherches par Claude (mode avance des reglages): choix des magasins, suivi de la recherche.
// Une partie du composant Alpine « courseShop » (assets/alpine/course_shop.js): « this » est le composant entier.
export default {
    openPrices() {
        const preferred = this.readingStores;
        this.priceStores = (preferred.length ? preferred : this.stores.slice(0, 3).map((row) => row.id)).slice(0, 6);
        this.priceDialog = true;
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
                if (!data.list.refreshing) {
                    window.clearInterval(this.poller);
                    // Les prix du catalogue ont change avec ceux de la liste: la page est relue.
                    window.location.reload();
                }
            } catch (error) { /* on reessaiera au prochain tour */ }
        }, 6000);
    },
};
