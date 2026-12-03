import MiniSearch from 'minisearch';

// Recherche dans le catalogue deja charge dans la page (proposition I): tolere les fautes de frappe et les
// accents, et met les habituels d'abord. Tout se passe dans le navigateur, sur les articles de l'ecran
// « Mes courses » (config.catalog.items): { key, name, fold, recent, aliases? ... }.

// « Habituel » = achete au moins deux fois (meme regle que l'onglet « Habituels »).
export const USUAL = 2;

// Lettres sans accent, en minuscules: « Crème fraîche » et « creme fraiche » sont le meme mot.
const MARKS = /\p{M}/gu;
export const plain = (text) => String(text || '')
    .toLowerCase()
    .replace(/œ/g, 'oe').replace(/æ/g, 'ae').replace(/ß/g, 'ss')
    .normalize('NFD').replace(MARKS, '');

// Fautes tolerees selon la longueur du mot (reglage minisearch: distance = longueur x 0,2, arrondie):
// aucune sous 4 lettres, une de 4 a 7 lettres, deux a partir de 8.
const fuzzy = (term) => (term.length < 4 ? false : 0.2);

/** Construit l'index une fois par chargement de la liste d'articles. Rend rank(query) -> articles ranges, ou null si la recherche est vide. */
export function buildSearch(items) {
    const index = new MiniSearch({
        idField: 'key',
        fields: ['name', 'aliases'],
        processTerm: (term) => {
            const folded = plain(term).replace(/[^a-z0-9]+/g, '');
            return folded === '' ? null : folded;
        },
        searchOptions: { prefix: true, fuzzy, combineWith: 'AND', boost: { name: 2 } },
    });
    index.addAll(items.map((item) => ({ key: item.key, name: item.name, aliases: (item.aliases || []).join(' ') })));
    const byKey = new Map(items.map((item) => [item.key, item]));

    return function rank(query) {
        if (plain(query).replace(/[^a-z0-9]+/g, '') === '') return null;
        let found = index.search(query);
        // Rien trouve: on tolere deux fautes (deux lettres inversees comptent pour deux).
        if (found.length === 0) found = index.search(query, { fuzzy: (term) => (term.length < 4 ? false : 2) });
        // Les resultats tres en dessous du meilleur (mots seulement approchants) sont ecartes quand un resultat net existe.
        const top = found.length ? found[0].score : 0;
        const results = found.filter((hit) => hit.score >= top * 0.35).map((hit) => ({ item: byKey.get(hit.id), score: hit.score })).filter((row) => row.item);
        // Les habituels d'abord, puis les autres; dans chaque groupe, le meilleur score d'abord.
        const usual = (row) => ((row.item.recent || 0) >= USUAL ? 0 : 1);
        results.sort((a, b) => usual(a) - usual(b) || b.score - a.score);
        return results.map((row) => row.item);
    };
}
