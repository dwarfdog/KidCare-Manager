import { dayOf, frenchDay } from '../../lib/days';
import { EUROS, WHOLE_EUROS } from '../../lib/money-text';

// « Mes courses », la ligne « Budget courses » sous le total de la liste: ce qui reste de l'objectif de la periode et
// ce que la liste demande encore (lignes pas encore prises). Les chiffres viennent du serveur
// (App\Service\Course\CourseBudgetStatus) avec la page et avec chaque etat de la liste; « aujourd'hui » est celui de
// l'appareil (panelDay, voir panels.js): hors reseau, la ligne dit de quel jour date le dernier chiffre connu. Une
// partie du composant Alpine « courseShop » (assets/alpine/course_shop.js): « this » est le composant entier.
// Euros entiers; les centimes seulement en dessous d'un euro.
const euros = (value) => (Math.abs(value) < 1 && Math.abs(value) > 0.004 ? EUROS : WHOLE_EUROS).format(value);

export default {
    budgetInit: null,

    loadBudget(data) {
        this.budgetInit = data || null;
    },

    // Le plus recent des deux: celui de la page, ou celui du dernier etat de la liste (copie gardee sur l'appareil
    // comprise).
    get budget() {
        const live = (this.state && this.state.budget) || null;
        if (!live || !this.budgetInit) return live || this.budgetInit;
        return live.at >= this.budgetInit.at ? live : this.budgetInit;
    },

    // Ce que les lignes pas encore prises coutent dans la lecture affichee, et la part des familles hors budget.
    get budgetToTake() {
        const excluded = this.budget ? this.budget.excluded : [];
        const sum = { total: 0, outside: 0 };
        for (const line of this.listItems) {
            const price = line.checked ? null : this.priceOf(line);
            if (!price) continue;
            sum.total += price.total;
            if (line.familyId && excluded.includes(line.familyId)) sum.outside += price.total;
        }
        return sum;
    },

    // { tone: 'ok' | 'risk' | 'over', text, warning }, ou null sans objectif.
    get budgetLine() {
        const budget = this.budget;
        if (!budget) return null;
        const left = budget.target - budget.spent;
        const take = this.budgetToTake;
        const list = take.total > 0
            ? ' · cette liste : environ ' + euros(take.total) + ' encore à prendre' + (take.outside > 0 ? ' (dont ' + euros(take.outside) + ' hors budget)' : '')
            : '';
        const amount = left < 0 ? 'Objectif de ' + euros(budget.target) + ' dépassé de ' + euros(-left) : 'Reste ' + euros(left) + ' sur ' + euros(budget.target);
        // Une nouvelle periode a commence depuis le dernier chiffre connu: il ne vaut plus pour elle.
        if (this.panelDay > dayOf(budget.end)) {
            return { tone: 'ok', text: 'Une nouvelle période de paie a commencé : son chiffre s\'affichera avec le réseau. Au ' + frenchDay(budget.day) + ' : ' + amount.charAt(0).toLowerCase() + amount.slice(1) + list, warning: '' };
        }
        const dated = this.offline || this.panelDay !== dayOf(budget.day) ? ' au ' + frenchDay(budget.day) : '';
        const excess = take.total - take.outside - left;
        let warning = '';
        if (left >= 0 && excess >= 1) warning = 'Avec cette liste, l\'objectif serait dépassé d\'environ ' + euros(excess);
        else if (left >= 0 && budget.message) warning = budget.message;
        return { tone: left < 0 ? 'over' : (warning ? 'risk' : 'ok'), text: amount + dated + list, warning };
    },
};
