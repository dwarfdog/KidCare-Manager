// Densite des Courses: ses ecrans ont des espacements plus fins en hauteur que le reste de l'application, pas en largeur.
// Apres Tailwind, chaque marge du haut ou du bas et chaque ecart entre rangees pris dans l'echelle commune (--sp-N, voir
// tailwind.config.js) lit d'abord --v-N, que seul assets/styles/space-courses.css (« Densite ») pose. Ailleurs et a
// l'impression --v-N n'existe pas: la valeur commune sert, rien n'y change.
const VERTICAL = new Set(['padding-top', 'padding-bottom', 'margin-top', 'margin-bottom', 'row-gap']);
const BOTH = new Set(['padding', 'margin', 'gap']); // une seule valeur pour les deux sens: elle est dedoublee (hauteur, largeur)
const finer = (value) => value.replace(/var\(--sp-(\w+)\)/g, (usual, step) => `var(--v-${step}, ${usual})`);
const verticalDensity = {
    postcssPlugin: 'vertical-density',
    OnceExit(root) {
        root.walkDecls((declaration) => {
            const { prop, value } = declaration;
            if (!value.includes('var(--sp-')) return;
            if (VERTICAL.has(prop)) declaration.value = finer(value);
            else if (BOTH.has(prop) && /^(var\(--sp-\w+\)|calc\(var\(--sp-\w+\) \* -1\))$/.test(value)) declaration.value = finer(value) + ' ' + value;
        });
    },
};

module.exports = {
    plugins: [require('tailwindcss'), require('autoprefixer'), verticalDensity],
};