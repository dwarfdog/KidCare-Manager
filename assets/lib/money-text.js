import { priceDecimals } from './price_axis.js';

// Montants et nombres affiches a la francaise: espace insecable entre les milliers, espace fine insecable devant le
// symbole, pour qu'un montant ne se coupe jamais en fin de ligne. Meme regle que App\Service\FrenchNumber.
const THOUSANDS = '\u{00A0}';
const BEFORE_SYMBOL = '\u{202F}';
const formatters = new Map();
// Espaces reconnues dans une saisie, et plus grand nombre accepte: ceux de App\Service\FrenchNumber.
const SPACES = /[\t\n\v\f\r \u{A0}\u{1680}\u{2000}-\u{200A}\u{2028}\u{2029}\u{202F}\u{205F}\u{3000}]/gu;
const MAXIMUM = 99999999.99;

// Arrondi au demi superieur de round() en PHP: la valeur est comparee au demi, sans l'ecart d'une multiplication
// (1,005 donne 1,01).
export function roundTo(value, decimals = 2) {
    const number = Number(value);
    const scale = 10 ** decimals;
    const size = Math.abs(number);
    const whole = Math.floor(size * scale);
    const rounded = (size >= (whole + 0.5) / scale ? whole + 1 : whole) / scale;
    return number < 0 && rounded > 0 ? -rounded : rounded;
}

// « 1 234,56 »
export function decimalText(value, decimals = 2) {
    if (!formatters.has(decimals)) {
        formatters.set(decimals, new Intl.NumberFormat('fr-FR', { minimumFractionDigits: decimals, maximumFractionDigits: decimals }));
    }
    return formatters.get(decimals).format(roundTo(value, decimals)).replace(/\s/g, THOUSANDS);
}

// Le texte d'un nombre saisi ou copie d'une page (« 1 234,56 € »), le point pour decimales, pret pour Number() ou
// parseFloat(); chaine vide quand ce n'est pas un nombre. percent: « % » accepte a la fin. Meme regle que
// App\Service\FrenchNumber::parse: tests/Fixtures/amounts.json.
export function numberText(typed, percent = false) {
    const number = read(typed, percent);
    return Math.abs(Number(number)) <= MAXIMUM ? number : '';
}

// Pourquoi une saisie est refusee: illisible, ou plus grande que MAXIMUM.
export function numberRefusal(typed, percent = false) {
    const text = '« ' + String(typed).trim().slice(0, 40) + ' » ';
    return read(typed, percent) !== '' ? text + 'est trop grand : le maximum est ' + decimalText(MAXIMUM) + '.' : text + 'n\'est pas un nombre : écrivez par exemple ' + (percent ? '3,5' : '12,50') + '.';
}

function read(typed, percent) {
    let text = String(typed ?? '').replace(SPACES, ' ').replace(/\u{2212}/gu, '-').replace(/^ +| +$/g, '').replace(/ *([€%+-]) */g, '$1');
    if (percent) text = text.replace(/%$/, '');
    // « 12€95 »: le symbole tient lieu de virgule; sinon il est au debut ou a la fin.
    const cents = /^([+-]?[\d ]+)€(\d{2})$/.exec(text);
    text = cents ? cents[1] + '.' + cents[2] : text.replace(/^€|€$/, '');
    // Signe des milliers: le meme devant des groupes de trois chiffres; un point ou une virgule, seulement si l'autre
    // signe porte des decimales. « 3,50. » et « 12 95 » gardent les leurs: illisibles.
    const grouped = /^[+-]?[1-9]\d{0,2}(?:([.,])\d{3}(?:\1\d{3})*(?!\1)[.,]\d+|([ '’])\d{3}(?:\2\d{3})*(?:[.,]\d+)?)$/.exec(text);
    if (grouped) text = text.replaceAll(grouped[1] || grouped[2], '');
    const parts = /^([+-]?)(\d*)(?:\.(\d*))?$/.exec(text.replaceAll(',', '.'));
    if (!parts || parts[2] + (parts[3] || '') === '') return '';
    const number = (parts[1] === '-' ? '-' : '') + (parts[2] || '0') + (parts[3] ? '.' + parts[3] : '');
    return number;
}

// Dit pourquoi un champ de texte marque « data-number » serait refuse (illisible; « zero »: negatif; « positive »: nul ou
// negatif), par la validation ordinaire du navigateur.
export function judgeNumbers(root) {
    root.querySelectorAll('input[data-number]').forEach((field) => {
        const typed = field.value.trim();
        const number = numberText(typed);
        const least = field.dataset.number;
        let refusal = '';
        if (typed !== '' && number === '') refusal = numberRefusal(typed);
        else if (typed !== '' && least === 'zero' && Number(number) < 0) refusal = 'Écrivez un nombre qui n\'est pas négatif.';
        else if (typed !== '' && least === 'positive' && Number(number) <= 0) refusal = 'Écrivez un nombre plus grand que zéro.';
        field.setCustomValidity(refusal);
    });
}

// Un nombre deja ecrit, suivi de son symbole.
export const withSymbol = (number, symbol = '€') => number + BEFORE_SYMBOL + symbol;

// « 1 234,56 € »
export const euros = (value, decimals = 2) => withSymbol(decimalText(value, decimals));

// Les memes montants sous la forme d'un formateur (« format »): au centime, en euros entiers, abreges (« 12,5 k € »).
export const EUROS = { format: (value) => euros(value) };
export const WHOLE_EUROS = { format: (value) => euros(value, 0) };
const compact = new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 1, notation: 'compact' });
export const COMPACT_EUROS = { format: (value) => withSymbol(compact.format(value).replace(/\s/g, THOUSANDS)) };

// Prix a l'unite, ecrit comme le fait le serveur (App\Service\Course\CourseUnits::unitPrice, filtre Twig
// course_unit_price): « 12,95 € / kg », « 0,045 € / pièce », « 0,0125 € / g », et toujours l'unite en clair (« pièce »,
// jamais « piece »). Les deux sont compares a tests/Fixtures/unit_prices.json.
const UNIT_LABELS = { piece: 'pièce', kg: 'kg', g: 'g', l: 'l', ml: 'ml' };

export function unitPriceText(price, unit) {
    if (price === null || price === undefined || price === '') return '—';
    const value = Number(price);
    return euros(value, priceDecimals(value, unit)) + ' / ' + (UNIT_LABELS[unit] || unit);
}
