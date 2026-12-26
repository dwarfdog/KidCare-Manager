// Les declinaisons d'un meme produit (gouts, parfums, tailles) se montrent cote a cote, sous un titre. La regle qui les
// reunit est sur le serveur (src/Service/Course/CourseVariants.php); ici, seulement leur place dans une liste.

/**
 * Decoupe une liste en blocs: un article seul, ou les declinaisons d'un groupe reunies a la place de la premiere
 * rencontree. L'ordre de la liste est garde, entre les blocs comme dans un bloc.
 *
 * @param {Array} rows
 * @param {(row) => ?{id: string}} variantOf le groupe d'une ligne, ou null
 * @returns {Array<{variant: ?object, rows: Array}>}
 */
export const blocks = (rows, variantOf) => {
    const out = [];
    const known = new Map();
    rows.forEach((row) => {
        const variant = variantOf(row) || null;
        if (variant && known.has(variant.id)) {
            known.get(variant.id).rows.push(row);
            return;
        }
        const block = { variant, rows: [row] };
        if (variant) known.set(variant.id, block);
        out.push(block);
    });
    return out;
};
