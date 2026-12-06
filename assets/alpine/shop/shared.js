// Ce que plusieurs parties de l'ecran « Mes courses » et le comparateur ont en commun.

// Identifiant « aucun » (sous-categorie ou article non choisi).
export const ZERO = '00000000000000000000000000';
// Signes diacritiques (accents), une fois les lettres decomposees.
export const MARKS = /\p{M}/gu;
// Nombres et montants: un seul formateur de chaque, cree une fois.
export const QUANTITY = new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 3 });
export const EUROS = new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'EUR' });

export const fold = (text) => String(text || '')
    .toLowerCase()
    .replace(/œ/g, 'oe').replace(/æ/g, 'ae').replace(/ß/g, 'ss')
    .normalize('NFD').replace(MARKS, '')
    .replace(/[^a-z0-9]+/g, '');
