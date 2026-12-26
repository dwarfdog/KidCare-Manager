// Ce que plusieurs parties de l'ecran « Mes courses » et le comparateur ont en commun.

// Identifiant « aucun » (sous-categorie ou article non choisi).
export const ZERO = '00000000000000000000000000';
// Signes diacritiques (accents), une fois les lettres decomposees.
export const MARKS = /\p{M}/gu;
// Quantite la plus grande d'une ligne (App\Service\Course\CourseShopListEditor::MAX_QUANTITY).
export const MAX_QUANTITY = 9999;
export const TOO_MANY = 'La quantité d\'une ligne ne dépasse pas 9 999.';
// Quantites: un seul formateur, cree une fois.
export const QUANTITY = new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 3 });

// « de lait », « d'huile », « de haricots »: le h de la liste ne s'elide pas.
export const de = (name) => (/^(?:[aeiouàâäéèêëîïôöùûüœæ]|h(?!a[clmrs]|o[tu]|oma|éris|uit(?!r)))/i.test(name) ? 'd\'' : 'de ') + name;

export const fold = (text) => String(text || '')
    .toLowerCase()
    .replace(/œ/g, 'oe').replace(/æ/g, 'ae').replace(/ß/g, 'ss')
    .normalize('NFD').replace(MARKS, '')
    .replace(/[^a-z0-9]+/g, '');
