import { decimalText, euros } from './money-text.js';
import { priceDecimals } from './price_axis.js';

// La marque du pluriel, en capitale apres un mot ecrit en capitales.
const mark = (word) => {
    const letter = /(au|eu)$/i.test(word) ? 'x' : 's';
    return word.length > 1 && word === word.toUpperCase() ? letter.toUpperCase() : letter;
};
// Le premier mot au pluriel a partir de deux.
export const plural = (label, count) => (count >= 2 ? label.replace(/^\S+/, (first) => (/[sxz]$/i.test(first) ? first : first + mark(first))) : label);

// Le nom d'unite saisi, « pièce » sans nom.
const nameOf = (label) => {
    const typed = String(label ?? '').trim();
    return typed === '' || /^pi[eè]ces?$/i.test(typed) ? 'pièce' : typed;
};

// Prix d'une unite d'un paquet: « 0,30 € / œuf », « 0,023 € / lavage ». Memes arrondis que CourseUnits::compare() puis
// CourseUnits::price(): les deux sont compares a tests/Fixtures/counted_prices.json.
export function countedPrice(price, count, label) {
    // Arrondi a quatre decimales de round() en PHP: la valeur est comparee au demi, sans l'ecart d'une multiplication.
    const exact = price / count;
    const whole = Math.floor(exact * 10000);
    const each = (exact >= (whole + 0.5) / 10000 ? whole + 1 : whole) / 10000;
    const name = nameOf(label);
    return euros(each, priceDecimals(each, name)) + ' / ' + name;
}

// Le nombre d'unites d'un paquet, a la suite de son prix: « les 6 œufs », « pour 2,5 œufs » (nombre decimal), « les 3
// pièces » sans nom d'unite; vide jusqu'a une unite. Meme regle que App\Service\Course\CourseUnits::phrase(): les deux
// sont compares a tests/Fixtures/count_phrases.json.
export function countPhrase(count, label) {
    if (!(count > 1)) return '';
    const name = nameOf(label);
    const number = decimalText(count, 3).replace(/,?0+$/, '');
    return (number.includes(',') ? 'pour ' : 'les ') + number + ' ' + plural(name, count);
}
