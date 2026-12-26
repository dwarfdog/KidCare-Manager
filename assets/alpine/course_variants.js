import catalogue from './shop/catalogue';
import { blocks } from '../lib/variants';

// Les declinaisons d'un meme produit (item.variants, App\Service\Course\CourseVariants) dans le catalogue « Au détail »
// et dans le choix d'un article de « Mes courses »: cote a cote, sous un titre. Chacune reste un article, avec ses
// prix. Une partie du composant Alpine « courseShop » (assets/alpine/course_shop.js), posee apres le catalogue dont
// elle range le resultat: « this » est le composant entier.
const found = Object.getOwnPropertyDescriptor(catalogue, 'filtered').get;

// Le groupe de chaque article, relu quand le catalogue change.
let known = { of: null, groups: new Map() };

export default {
    get filtered() {
        const list = found.call(this);
        return this.detail ? blocks(list, (tile) => this.variantOf(tile.key)).flatMap((block) => block.rows) : list;
    },

    variantOf(id) {
        if (known.of !== this.items) {
            known = { of: this.items, groups: new Map(this.items.flatMap((item) => (item.variants || []).flatMap((group) => group.ids.map((one) => [one, group])))) };
        }
        return known.groups.get(id) || null;
    },

    // Une liste d'articles deja rangee, avec le titre a ecrire au-dessus de la premiere declinaison de chaque groupe;
    // « last »: la derniere, apres laquelle le reste repart a la ligne. (x-for ne sait pas renommer: l'article est sous
    // deux noms.)
    withHeads(list, idOf) {
        const groups = list.map((one) => this.variantOf(idOf(one)));
        const same = (a, b) => Boolean(a && b && a.id === b.id);
        return list.map((one, index) => ({ key: idOf(one), tile: one, article: one, variant: groups[index], head: groups[index] !== null && !same(groups[index - 1], groups[index]), last: groups[index] !== null && !same(groups[index + 1], groups[index]) }));
    },

    get articleRows() {
        return this.withHeads(this.articleTiles, (tile) => tile.key);
    },

    // Choix d'un article precis: { groups: [{variant, rows}], alone: [article] } pour une liste deroulante.
    articleChoices(item) {
        const all = blocks(item ? item.articles : [], (article) => this.variantOf(article.id));
        return { groups: all.filter((block) => block.variant), alone: all.filter((block) => !block.variant).map((block) => block.rows[0]) };
    },

    // La meme chose en boutons (« Prix vu en rayon »).
    choiceRows(articles) {
        return this.withHeads(blocks(articles, (article) => this.variantOf(article.id)).flatMap((block) => block.rows), (article) => article.id);
    },
};
