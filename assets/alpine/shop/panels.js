// « Mes courses », les blocs pliables au-dessus du catalogue (« À racheter bientôt »...): ouverts ou fermes, cinq
// lignes puis tout. Le gabarit commun est templates/courses/_prepare_panel.html.twig.
// Une partie du composant Alpine « courseShop » (assets/alpine/course_shop.js): « this » est le composant entier.
import { today } from '../../lib/days';

const KEY = 'courses-blocs';
const SHORT = 5;

const saved = () => {
    try { return JSON.parse(window.localStorage.getItem(KEY) || '{}') || {}; } catch (error) { return {}; }
};

export default {
    // Identifiant du bloc => { open, all }.
    panels: {},
    // Le jour de l'appareil (lib/days.js): il dit ce qui est du, en cours ou passe, meme sur une page gardee hors
    // reseau.
    panelDay: 0,

    // Une page restee ouverte la nuit change de jour a son retour au premier plan.
    watchDay() {
        this.panelDay = today();
        document.addEventListener('visibilitychange', () => { if (!document.hidden) this.panelDay = today(); });
    },

    // Ouvert sur ordinateur, ferme sur telephone (le titre dit combien de lignes attendent); le dernier choix fait sur
    // l'appareil l'emporte.
    addPanel(id) {
        const choice = saved()[id];
        this.panels[id] = { open: typeof choice === 'boolean' ? choice : window.matchMedia('(min-width: 64em)').matches, all: false };
    },

    togglePanel(id) {
        this.panels[id].open = !this.panels[id].open;
        try { window.localStorage.setItem(KEY, JSON.stringify({ ...saved(), [id]: this.panels[id].open })); } catch (error) { /* Choix non garde. */ }
    },

    panelOpen(id) {
        return Boolean(this.panels[id] && this.panels[id].open);
    },

    panelAll(id) {
        return Boolean(this.panels[id] && this.panels[id].all);
    },

    panelRows(id, rows) {
        return this.panelAll(id) ? rows : rows.slice(0, SHORT);
    },

    panelHasMore(rows) {
        return rows.length > SHORT;
    },

    // Une ligne vient de quitter le bloc: le clavier revient a son titre, s'il est encore la.
    panelFocus(id) {
        this.$nextTick(() => {
            const title = document.getElementById('panel-' + id + '-title');
            if (title && title.offsetParent !== null && (!document.activeElement || document.activeElement === document.body)) title.focus({ preventScroll: true });
        });
    },
};
