import MiniSearch from 'minisearch';

// La recherche de tous les ecrans de Courses: une liste deja chargee dans la page, filtree pendant la frappe. Une seule
// facon de chercher partout: sans tenir compte des accents ni des majuscules, les mots dans n'importe quel ordre, un
// debut de mot suffit (« mimo »), un morceau de mot aussi (« milch » trouve « Vollmilch »), les petites fautes de
// frappe sont acceptees, et les chiffres se cherchent tels quels (contenu, code-barres).
//
//   const rank = buildSearch(liste);     // une fois, au chargement de la liste
//   rank('lait demi');                   // -> elements de la liste, les meilleurs d'abord; null si rien n'est tape
//
// Un element de la liste: { key, name, extra?, usual? } (et toute autre donnee utile a l'ecran)
//   key     identifiant, unique dans la liste
//   name    le nom affiche: il compte double
//   extra   autres textes ou le retrouver (liste ou texte): libelles des tickets, marque, precision, contenu, nom
//           allemand, code-barres... (« aliases », son ancien nom, est accepte aussi)
//   usual   produit habituel (la regle est au serveur, App\Service\Course\CourseHabit): il passe devant, a qualite
//           egale.

// Lettres sans accent, en minuscules: « Crème fraîche » et « creme fraiche » sont le meme mot.
const MARKS = /\p{M}/gu;
export const plain = (text) => String(text ?? '')
    .toLowerCase()
    .replace(/œ/g, 'oe').replace(/æ/g, 'ae').replace(/ß/g, 'ss')
    .normalize('NFD').replace(MARKS, '');

// Les mots d'un texte, lettres et chiffres separes: « 250g » et « 250 g » sont la meme chose.
const words = (text) => plain(text).match(/[a-z]+|\d+/g) || [];

// Un nom allemand se tape aussi sans trema: « Käse » se trouve avec « kase » et avec « kaese ».
const UMLAUTS = { ä: 'ae', ö: 'oe', ü: 'ue' };
const indexedWords = (text) => {
    const list = words(text);
    const raw = String(text ?? '').toLowerCase().normalize('NFC');
    return /[äöü]/.test(raw) ? list.concat(words(raw.replace(/[äöü]/g, (letter) => UMLAUTS[letter]))) : list;
};

// Petits mots qui ne servent pas a trouver: ignores des qu'un autre mot est tape (« pâte à tartiner »).
const SMALL = new Set(['a', 'au', 'aux', 'd', 'de', 'des', 'du', 'en', 'et', 'la', 'le', 'les']);
const queryWords = (query) => {
    const list = words(String(query ?? '').replace(/(^|[\s-])[dl]['’]/gi, ' '));
    const useful = list.filter((word) => !SMALL.has(word));
    return useful.length ? useful : list;
};

// Fautes tolerees selon la longueur du mot (reglage minisearch: distance = longueur x 0,2, arrondie):
// aucune sous 4 lettres ni dans un nombre, une de 4 a 7 lettres, deux a partir de 8.
const isNumber = (term) => /^\d/.test(term);
const fuzzy = (term) => (term.length < 4 || isNumber(term) ? false : 0.2);
const looser = (term) => (term.length < 4 || isNumber(term) ? false : 2);

const textsOf = (item) => [].concat(item.extra || [], item.aliases || []).join(' ');

/**
 * Construit l'index, une fois par chargement de la liste. Rend rank(query) -> elements ranges, ou null si rien n'est
 * tape.
 */
export function buildSearch(items) {
    const index = new MiniSearch({
        idField: 'key',
        fields: ['name', 'extra'],
        tokenize: indexedWords,
        processTerm: (term) => term,
        searchOptions: { prefix: true, fuzzy, combineWith: 'AND', boost: { name: 2 }, tokenize: queryWords, processTerm: (term) => term },
    });
    const byKey = new Map(items.map((item) => [item.key, item]));
    index.addAll([...byKey.values()].map((item) => ({ key: item.key, name: item.name, extra: textsOf(item) })));
    // Les memes mots a la suite, pour un morceau de mot ou des mots colles (« cocacola »).
    const texts = [...byKey.values()].map((item) => {
        const text = ' ' + indexedWords(item.name).concat(indexedWords(textsOf(item))).join(' ');
        return { item, text, joined: text.replace(/ /g, '') };
    });

    return function rank(query) {
        const wanted = queryWords(query);
        if (wanted.length === 0) return null;
        let found = index.search(query);
        // Rien trouve: deux fautes sont tolerees (deux lettres inversees comptent pour deux).
        if (found.length === 0) found = index.search(query, { fuzzy: looser });

        // Trois sortes de resultats: tous les mots tapes y sont (en entier ou par leur debut), puis un morceau de mot
        // les contient, puis les approchants. Un approchant tres en dessous du meilleur resultat est ecarte.
        const top = found.length ? found[0].score : 0;
        const rows = new Map();
        for (const hit of found) {
            const terms = Object.keys(hit.match);
            const sharp = wanted.every((word) => terms.some((term) => term.startsWith(word)));
            if (sharp || hit.score >= top * 0.35) rows.set(hit.id, { item: byKey.get(hit.id), score: hit.score, rank: sharp ? 0 : 2 });
        }
        const joined = wanted.join('');
        for (const { item, text, joined: whole } of texts) {
            const row = rows.get(item.key);
            if (row && row.rank === 0) continue;
            const inside = wanted.every((word) => text.includes(word.length >= 4 && !isNumber(word) ? word : ' ' + word))
                || (joined.length >= 5 && whole.includes(joined));
            if (inside) rows.set(item.key, { item, score: row ? row.score : 0, rank: 1 });
        }
        // Dans chaque sorte, les habituels d'abord; puis le meilleur score.
        const usual = (row) => (row.item.usual ? 0 : 1);
        return [...rows.values()]
            .sort((a, b) => a.rank - b.rank || usual(a) - usual(b) || b.score - a.score)
            .map((row) => row.item);
    };
}
